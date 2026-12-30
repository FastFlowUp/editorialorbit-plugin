<?php
/**
 * Wires notifications: storage, the notifier, emails, the daily digest, the bell, the routes and
 * the profile section (M1-T14 back end, M1-T15).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\Screen;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Jobs\DailyDigestJob;
use EditorialOrbit\Core\Notifications\Jobs\SendEmailJob;
use EditorialOrbit\Core\Notifications\Rest\NotificationsController;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Core\ServiceProvider;
use WP_Admin_Bar;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider. Register it after JobsServiceProvider (JobScheduler) and RestServiceProvider
 * (UserPreferences). Producers get the notifier with
 * `Plugin::instance()->container()->get( Notifier::class )`.
 */
final class NotificationsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		if ( ! $container->has( UserPreferences::class ) ) {
			$container->singleton( UserPreferences::class, static fn(): UserPreferences => new UserPreferences() );
		}
		if ( ! $container->has( JobScheduler::class ) ) {
			$container->singleton( JobScheduler::class, static fn(): JobScheduler => new JobScheduler() );
		}

		$container->singleton( NotificationRepository::class, static fn(): NotificationRepository => new NotificationRepository() );
		$container->singleton( EmailRenderer::class, static fn(): EmailRenderer => new EmailRenderer() );
		$container->singleton(
			SendEmailJob::class,
			static fn( Container $c ): SendEmailJob => new SendEmailJob(
				$c->get( NotificationRepository::class ),
				$c->get( EmailRenderer::class ),
				$c->get( JobScheduler::class )
			)
		);
		$container->singleton(
			Notifier::class,
			static fn( Container $c ): Notifier => new Notifier(
				$c->get( NotificationRepository::class ),
				$c->get( UserPreferences::class ),
				$c->get( SendEmailJob::class )
			)
		);
		$container->singleton( DailyDigestJob::class, static fn( Container $c ): DailyDigestJob => new DailyDigestJob( $c->get( Notifier::class ) ) );
		$container->singleton( AdminBarItem::class, static fn( Container $c ): AdminBarItem => new AdminBarItem( $c->get( NotificationRepository::class ) ) );
		$container->singleton( ProfileSection::class, static fn( Container $c ): ProfileSection => new ProfileSection( $c->get( UserPreferences::class ) ) );
		$container->singleton(
			NotificationsController::class,
			static fn( Container $c ): NotificationsController => new NotificationsController(
				$c->get( NotificationRepository::class ),
				$c->get( EmailRenderer::class )
			)
		);
	}

	/**
	 * Hook the routes, jobs, bell and profile section.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( SendEmailJob::HOOK, array( $this, 'run_send_email' ) );
		add_action( DailyDigestJob::HOOK, array( $this, 'run_daily_digest' ) );
		add_action( 'action_scheduler_init', array( $this, 'ensure_recurring' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 80 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_drawer' ) );
		( new ToolbarPreference() )->register();
		add_action( 'show_user_profile', array( $this, 'render_profile' ) );
		add_action( 'edit_user_profile', array( $this, 'render_profile' ) );
		add_action( 'personal_options_update', array( $this, 'save_profile' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_profile' ) );
		add_action( 'admin_post_nopriv_' . Unsubscribe::ACTION, array( $this, 'unsubscribe' ) );
		add_action( 'admin_post_' . Unsubscribe::ACTION, array( $this, 'unsubscribe' ) );
	}

	/**
	 * `admin-post.php?action=eorb_unsubscribe`: one-click unsubscribe from notification emails.
	 */
	public function unsubscribe(): void {
		( new Unsubscribe( $this->container()->get( UserPreferences::class ) ) )->handle();
	}

	/**
	 * Schedule the daily digest.
	 */
	public function activate(): void {
		$this->container()->get( JobScheduler::class )->schedule_daily( DailyDigestJob::HOOK, DailyDigestJob::TIME, 'core' );
	}

	/**
	 * Recurring jobs are stopped by JobsServiceProvider for every group.
	 */
	public function deactivate(): void {
	}

	/**
	 * Keep `eorb_daily_digest` scheduled (admin, cron and WP-CLI requests only).
	 */
	public function ensure_recurring(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->activate();
		}
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$this->container()->get( NotificationsController::class )->register_routes();
	}

	/**
	 * Handler for the `eorb_notification_email` job.
	 *
	 * @param mixed $payload `{group_key, attempt?}`.
	 */
	public function run_send_email( $payload = array() ): void {
		if ( is_array( $payload ) && isset( $payload['group_key'] ) ) {
			$this->container()->get( SendEmailJob::class )->run( $payload );
		}
	}

	/**
	 * Handler for `eorb_daily_digest`.
	 *
	 * @param mixed $payload `{date?}`.
	 */
	public function run_daily_digest( $payload = array() ): void {
		$this->container()->get( DailyDigestJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * `admin_bar_menu`: the bell.
	 *
	 * @param mixed $admin_bar The admin bar.
	 */
	public function admin_bar( $admin_bar ): void {
		if ( $admin_bar instanceof WP_Admin_Bar ) {
			$this->container()->get( AdminBarItem::class )->add_node( $admin_bar );
		}
	}

	/**
	 * `admin_enqueue_scripts`: the bell drawer (`assets/src/notifications/`, SCR-CORE-02) on every
	 * wp-admin page that shows the bell. It loads like a screen bundle, on top of Orbit UI.
	 */
	public function enqueue_drawer(): void {
		if ( ! is_admin_bar_showing() || ! AdminBarItem::is_editorial_user( wp_get_current_user() ) || ! ToolbarPreference::shows( get_current_user_id() ) ) {
			return;
		}

		$container = $this->container();
		$assets    = $container->has( AssetLoader::class )
			? $container->get( AssetLoader::class )
			: new AssetLoader( EORB_PATH . 'build/', EORB_URL . 'build/' );

		$assets->enqueue_screen( new Screen( AdminBarItem::MOUNT_ID, __( 'Notifications', 'editorialorbit' ), 'read', null, 'notifications' ) );
	}

	/**
	 * Profile section.
	 *
	 * @param mixed $user Profile user.
	 */
	public function render_profile( $user ): void {
		if ( $user instanceof WP_User ) {
			$this->container()->get( ProfileSection::class )->render( $user );
		}
	}

	/**
	 * Save the profile section.
	 *
	 * @param mixed $user_id Profile user ID.
	 */
	public function save_profile( $user_id ): void {
		if ( is_numeric( $user_id ) ) {
			$this->container()->get( ProfileSection::class )->save( (int) $user_id );
		}
	}

	/**
	 * The container given to register(); a fresh one if register() was never called.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->register( new Container() );
		}

		return $this->container ?? new Container();
	}
}
