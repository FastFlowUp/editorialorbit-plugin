<?php
/**
 * EditorialOrbit Cloud on the site (M8-T06…T11; ADR-024, cloud.md §13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Cloud\Admin\CloudAdmin;
use EditorialOrbit\Modules\Cloud\Admin\ConnectedSiteCloud;
use EditorialOrbit\Modules\Cloud\Admin\PushProfile;
use EditorialOrbit\Modules\Cloud\Backups\BackupCipher;
use EditorialOrbit\Modules\Cloud\Backups\BackupRepository;
use EditorialOrbit\Modules\Cloud\Rest\BackupsController;
use EditorialOrbit\Modules\Cloud\Rest\CloudController;
use EditorialOrbit\Modules\Cloud\Rest\IntakeController;
use EditorialOrbit\Modules\Cloud\Rest\PushController;
use EditorialOrbit\Modules\Cloud\Rest\ReportsController;
use EditorialOrbit\Modules\Cloud\SignIn\AssertionStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity;

defined( 'ABSPATH' ) || exit;

/**
 * Loads with Core (not a module switch): the Settings › EditorialOrbit Cloud screen is always
 * there for administrators, and everything else waits for a connection. On a site that never
 * connected the only work is registering hooks; no request leaves the site (TC-CLD-007).
 *
 * No local feature reads anything from here (ADR-024): the cloud services (What's new, the
 * notification hand-off, the health route, managed updates, the relay) ask CloudSettings
 * themselves and fall back to local behaviour.
 */
final class CloudServiceProvider implements ServiceProvider {

	/**
	 * The container.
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

		$container->singleton( CloudSettings::class, static fn(): CloudSettings => new CloudSettings() );
		$container->singleton(
			CloudClient::class,
			static fn( Container $c ): CloudClient => new CloudClient(
				$c->get( CloudSettings::class ),
				static function () use ( $c ): string {
					if ( $c->has( InstanceService::class ) ) {
						try {
							return $c->get( InstanceService::class )->current_environment();
						} catch ( \Throwable $error ) {
							unset( $error );
						}
					}
					return Identity::environment();
				}
			)
		);
		$container->singleton(
			CloudService::class,
			static fn( Container $c ): CloudService => new CloudService(
				$c->get( CloudClient::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);
		$container->singleton( HealthCheck::class, static fn(): HealthCheck => new HealthCheck() );
		$container->singleton( Announcements::class, static fn( Container $c ): Announcements => new Announcements( $c->get( CloudClient::class ) ) );
		$container->singleton( CloudNotifications::class, static fn( Container $c ): CloudNotifications => new CloudNotifications( $c->get( CloudClient::class ) ) );
		$container->singleton( CloudRelay::class, static fn( Container $c ): CloudRelay => new CloudRelay( $c->get( CloudClient::class ) ) );
		// The intake API (M9-T03, EO-CLD-033): tasks from other systems, opt-in.
		$container->singleton( CloudIntake::class, static fn( Container $c ): CloudIntake => new CloudIntake( $c->get( CloudClient::class ), static fn(): Container => $c ) );
		$container->singleton( IntakeController::class, static fn( Container $c ): IntakeController => new IntakeController( $c->get( CloudIntake::class ), $c->get( CloudSettings::class ) ) );
		$container->singleton( CloudPush::class, static fn( Container $c ): CloudPush => new CloudPush( $c->get( CloudClient::class ) ) );
		$container->singleton( PushController::class, static fn( Container $c ): PushController => new PushController( $c->get( CloudPush::class ) ) );
		// Reports, Backups and the sign-in broker (M8-T20…T22).
		$container->singleton( CloudReports::class, static fn( Container $c ): CloudReports => new CloudReports( $c->get( CloudClient::class ) ) );
		$container->singleton( ReportsController::class, static fn( Container $c ): ReportsController => new ReportsController( $c->get( CloudReports::class ) ) );
		$container->singleton(
			CloudBackups::class,
			static fn( Container $c ): CloudBackups => new CloudBackups(
				$c->get( CloudClient::class ),
				new BackupRepository(),
				new BackupCipher( $c->get( CloudSettings::class ) ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);
		$container->singleton( BackupsController::class, static fn( Container $c ): BackupsController => new BackupsController( $c->get( CloudBackups::class ) ) );
		$container->singleton( CloudSignIn::class, static fn( Container $c ): CloudSignIn => new CloudSignIn( $c->get( CloudClient::class ), new AssertionStore() ) );
		$container->singleton( ManagedUpdates::class, static fn( Container $c ): ManagedUpdates => new ManagedUpdates( $c->get( CloudClient::class ), $c->get( HealthCheck::class ) ) );
		$container->singleton(
			CloudController::class,
			static fn( Container $c ): CloudController => new CloudController(
				$c->get( CloudService::class ),
				$c->get( Announcements::class ),
				$c->get( HealthCheck::class ),
				$c->get( ManagedUpdates::class )
			)
		);
	}

	/**
	 * Hooks only; services are built inside the callbacks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( CloudController::class, 'serve' ), 999, 3 );
		add_filter( 'rest_pre_serve_request', array( IntakeController::class, 'serve' ), 999, 3 );

		( new CloudAdmin(
			fn(): Announcements => $this->container()->get( Announcements::class ),
			fn(): CloudSettings => $this->container()->get( CloudSettings::class ),
			fn(): ?AssetLoader => $this->container()->has( AssetLoader::class ) ? $this->container()->get( AssetLoader::class ) : ( defined( 'EORB_PATH' ) && defined( 'EORB_URL' ) ? new AssetLoader( EORB_PATH . 'build/', EORB_URL . 'build/' ) : null )
		) )->register();

		( new PushProfile( fn(): CloudPush => $this->container()->get( CloudPush::class ) ) )->register();
		( new ConnectedSiteCloud( fn(): ?AssetLoader => $this->container()->has( AssetLoader::class ) ? $this->container()->get( AssetLoader::class ) : ( defined( 'EORB_PATH' ) && defined( 'EORB_URL' ) ? new AssetLoader( EORB_PATH . 'build/', EORB_URL . 'build/' ) : null ) ) )->register();

		add_filter( 'eorb_pre_notification_email', array( $this, 'notification_email' ), 10, 4 );
		add_filter( 'eorb_sites_relay_publication', array( $this, 'relay_publication' ), 10, 3 );
		add_filter( 'eorb_hub_relay_key', array( $this, 'relay_key' ) );
		add_filter( 'cron_schedules', array( CloudRelay::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the relay's collect mode polls every minute (cloud.md §10.3).
		add_action( CloudRelay::POLL_JOB, array( $this, 'job_relay_poll' ) );
		add_action( CloudRelay::COLLECT_JOB, array( $this, 'job_relay_collect' ) );
		add_action( CloudIntake::COLLECT_JOB, array( $this, 'job_intake_collect' ) );
		add_action( 'update_option_' . CloudSettings::OPTION, array( $this, 'relay_schedule' ) );
		add_action( 'add_option_' . CloudSettings::OPTION, array( $this, 'relay_schedule' ) );
		add_filter( 'eorb_cloud_transport', array( $this, 'reports_transport' ) );
		add_filter( 'eorb_cloud_reports_can_sync', array( $this, 'reports_can_sync' ), 10, 2 );
		add_action( CloudBackups::JOB, array( $this, 'job_backup' ) );
		add_action( 'update_option_' . CloudSettings::OPTION, array( $this, 'backup_schedule' ), 20 );
		add_action( 'add_option_' . CloudSettings::OPTION, array( $this, 'backup_schedule' ), 20 );
		add_action( 'admin_notices', array( $this, 'restore_request_notice' ), 6 );
		add_filter( 'eorb_auth_cloud_broker_available', array( $this, 'broker_available' ) );
		add_filter( 'eorb_auth_cloud_broker_start', array( $this, 'broker_start' ), 10, 5 );
		add_filter( 'eorb_auth_cloud_broker_verify', array( $this, 'broker_verify' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( $this, 'auto_update' ), 20, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'updated' ), 10, 2 );
		add_action( ManagedUpdates::JOB, array( $this, 'job_update_check' ) );
		add_action( Announcements::JOB, array( $this, 'job_announcements' ) );
		add_action( 'eorb_cloud_connected', array( $this, 'connected' ) );
		add_action( 'eorb_cloud_disconnected', array( $this, 'disconnected' ) );
		add_action( 'shutdown', array( $this, 'shutdown' ) );
		add_action( 'eorb_uninstall', array( self::class, 'uninstall' ) );
	}

	/**
	 * Nothing to set up: nothing happens until an administrator connects.
	 */
	public function activate(): void {}

	/**
	 * Stop the cloud jobs (the connection stays; activating again carries on).
	 */
	public function deactivate(): void {
		self::clear_jobs();
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$this->container()->get( CloudController::class )->register_routes();
		$this->container()->get( PushController::class )->register_routes();
		$this->container()->get( ReportsController::class )->register_routes();
		$this->container()->get( BackupsController::class )->register_routes();
		$this->container()->get( IntakeController::class )->register_routes();
	}

	/**
	 * `eorb_pre_notification_email`.
	 *
	 * @param mixed $sent  Null or bool.
	 * @param mixed $mail  Email.
	 * @param mixed $rows  Notifications.
	 * @param mixed $extra Text and link.
	 * @return mixed
	 */
	public function notification_email( $sent, $mail, $rows = array(), $extra = array() ) {
		if ( null !== $sent ) {
			return $sent;
		}

		return $this->container()->get( CloudNotifications::class )->filter( $sent, $mail, $rows, $extra );
	}

	/**
	 * `eorb_sites_relay_publication`: hand a publication to the relay (main site).
	 *
	 * @param mixed $handed      Null or a delivery.
	 * @param mixed $publication The signed publication.
	 * @param mixed $target_id   Publish target.
	 * @return mixed
	 */
	public function relay_publication( $handed, $publication = null, $target_id = 0 ) {
		if ( null !== $handed ) {
			return $handed;
		}

		return $this->container()->get( CloudRelay::class )->hand_off( $handed, $publication, $target_id );
	}

	/**
	 * `eorb_hub_relay_key`: the pinned cloud key (connected site receiving relayed requests).
	 *
	 * @param mixed $key Key so far.
	 * @return mixed
	 */
	public function relay_key( $key ) {
		return $this->container()->get( CloudRelay::class )->relay_key( $key );
	}

	/**
	 * Job `eorb_cloud_relay_poll`.
	 */
	public function job_relay_poll(): void {
		$this->container()->get( CloudRelay::class )->poll();
	}

	/**
	 * Job `eorb_cloud_relay_collect` (every minute in collect mode).
	 */
	public function job_relay_collect(): void {
		$this->container()->get( CloudRelay::class )->collect();
	}

	/**
	 * Job `eorb_cloud_intake_collect` (every minute while intake collects).
	 */
	public function job_intake_collect(): void {
		$this->container()->get( CloudIntake::class )->collect();
	}

	/**
	 * After the connection or its summary changed: schedule collect mode or stop it (relay and intake).
	 */
	public function relay_schedule(): void {
		$relay = $this->container()->get( CloudRelay::class );
		$this->container()->get( CloudSettings::class )->flush();
		$relay->sync_schedule();
		$this->container()->get( CloudIntake::class )->sync_schedule();
	}

	/**
	 * `eorb_cloud_transport`: the signed client for Reports (Analytics), while connected.
	 *
	 * @param mixed $transport Transport so far.
	 * @return mixed
	 */
	public function reports_transport( $transport ) {
		if ( null !== $transport || ! interface_exists( 'EditorialOrbit\\Modules\\Analytics\\Provider\\CloudTransport' ) ) {
			return $transport;
		}
		$client = $this->container()->get( CloudClient::class );

		return $client->settings()->service_enabled( 'reports' ) ? new CloudReportsTransport( $client ) : null;
	}

	/**
	 * `eorb_cloud_reports_can_sync`: Google is connected through the cloud for this source.
	 *
	 * @param mixed $can    Can so far.
	 * @param mixed $source `ga4` or `gsc`.
	 */
	public function reports_can_sync( $can, $source = '' ): bool {
		return (bool) $can && is_string( $source ) && $this->container()->get( CloudReports::class )->can_sync( $source );
	}

	/**
	 * Job `eorb_cloud_backup` (nightly while Backups is on).
	 */
	public function job_backup(): void {
		$this->container()->get( CloudBackups::class )->job();
	}

	/**
	 * After the connection or its summary changed: schedule the nightly backup or stop it.
	 */
	public function backup_schedule(): void {
		$this->container()->get( CloudSettings::class )->flush();
		$this->container()->get( CloudBackups::class )->schedule();
	}

	/**
	 * `admin_notices` p6: a restore asked for from the account waits for an administrator here.
	 */
	public function restore_request_notice(): void {
		if ( ! CloudAdmin::on_editorialorbit_screen() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$requests = $this->container()->get( CloudBackups::class )->requests();
		if ( array() === $requests ) {
			return;
		}
		printf(
			'<!--eorb-page-banner--><div class="eo-root eo-cloud-notice" data-eo-restore-request="%1$s"><div class="eo-cloud-notice__inner" role="note"><span class="eo-cloud-notice__icon dashicons dashicons-backup" aria-hidden="true"></span><div class="eo-cloud-notice__text"><strong class="eo-cloud-notice__title">%2$s</strong><p>%3$s <a href="%4$s">%5$s</a></p></div></div></div><!--/eorb-page-banner-->',
			esc_attr( (string) ( $requests[0]['id'] ?? '' ) ),
			esc_html__( 'A restore is waiting for you', 'editorialorbit' ),
			esc_html__( 'Someone asked in your EditorialOrbit account to restore a backup of this site. Nothing changes until an administrator checks what it would do and confirms.', 'editorialorbit' ),
			esc_url( admin_url( 'admin.php?page=eorb-settings&tab=cloud#eo-cloud-backups' ) ),
			esc_html__( 'Review the restore', 'editorialorbit' )
		);
	}

	/**
	 * `eorb_auth_cloud_broker_available`.
	 *
	 * @param mixed $available So far.
	 */
	public function broker_available( $available ): bool {
		return (bool) $available || $this->container()->get( CloudSignIn::class )->available();
	}

	/**
	 * `eorb_auth_cloud_broker_start`.
	 *
	 * @param mixed  $url        So far.
	 * @param string $provider   Provider.
	 * @param string $state      State.
	 * @param string $nonce      Nonce.
	 * @param string $return_url Return address.
	 * @return mixed
	 */
	public function broker_start( $url, $provider = '', $state = '', $nonce = '', $return_url = '' ) {
		if ( null !== $url ) {
			return $url;
		}

		return $this->container()->get( CloudSignIn::class )->start_url( (string) $provider, (string) $state, (string) $nonce, (string) $return_url );
	}

	/**
	 * `eorb_auth_cloud_broker_verify`.
	 *
	 * @param mixed  $claims    So far.
	 * @param string $assertion Assertion.
	 * @param string $nonce     Nonce.
	 * @param string $provider  Provider.
	 * @return mixed
	 */
	public function broker_verify( $claims, $assertion = '', $nonce = '', $provider = '' ) {
		if ( null !== $claims ) {
			return $claims;
		}
		$sign_in = $this->container()->get( CloudSignIn::class );
		if ( ! $sign_in->available() ) {
			return new \WP_Error( 'provider_error', 'broker unavailable' );
		}

		return $sign_in->verify( (string) $assertion, (string) $nonce, (string) $provider );
	}

	/**
	 * `auto_update_plugin`.
	 *
	 * @param mixed $update Update.
	 * @param mixed $item   Offer.
	 * @return mixed
	 */
	public function auto_update( $update, $item ) {
		if ( ! is_object( $item ) || ( $item->plugin ?? '' ) !== ManagedUpdates::basename() ) {
			return $update;
		}

		return $this->container()->get( ManagedUpdates::class )->auto_update( $update, $item );
	}

	/**
	 * `upgrader_process_complete`.
	 *
	 * @param mixed $upgrader   Upgrader.
	 * @param mixed $hook_extra Details.
	 */
	public function updated( $upgrader, $hook_extra = array() ): void {
		$this->container()->get( ManagedUpdates::class )->updated( $upgrader, $hook_extra );
	}

	/**
	 * Job `eorb_cloud_update_check`.
	 */
	public function job_update_check(): void {
		$this->container()->get( ManagedUpdates::class )->check();
	}

	/**
	 * Job `eorb_cloud_announcements_fetch` (twice a day while connected).
	 */
	public function job_announcements(): void {
		$settings = $this->container()->get( CloudSettings::class );
		if ( ! $settings->is_connected() ) {
			self::clear_jobs();
			return;
		}
		$this->container()->get( Announcements::class )->fetch();
	}

	/**
	 * `eorb_cloud_connected`: start the feed (first fetch now, then twice a day).
	 */
	public function connected(): void {
		if ( ! wp_next_scheduled( Announcements::JOB ) ) {
			wp_schedule_event( time() + 30, 'twicedaily', Announcements::JOB );
		}
		$this->container()->get( Announcements::class )->fetch( true );
	}

	/**
	 * `eorb_cloud_disconnected`: stop the jobs, drop the feed.
	 */
	public function disconnected(): void {
		self::clear_jobs();
		delete_option( Announcements::OPTION );
		delete_option( CloudReports::OPTION );
		// Push sign-ups belonged to that connection: browsers sign up again after a new one.
		delete_metadata( 'user', 0, CloudPush::META, '', true );
		delete_transient( CloudPush::KEY_TRANSIENT );
	}

	/**
	 * `shutdown`: remember a fatal error for the health report, on connected sites only.
	 */
	public function shutdown(): void {
		$error = error_get_last();
		if ( ! is_array( $error ) || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
			return;
		}
		try {
			if ( $this->container()->get( CloudSettings::class )->is_connected() ) {
				HealthCheck::record_fatal();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Clear the cloud's scheduled events.
	 */
	public static function clear_jobs(): void {
		wp_clear_scheduled_hook( Announcements::JOB );
		wp_clear_scheduled_hook( ManagedUpdates::JOB );
		wp_clear_scheduled_hook( CloudRelay::COLLECT_JOB );
		wp_clear_scheduled_hook( CloudIntake::COLLECT_JOB );
		wp_clear_scheduled_hook( CloudBackups::JOB );
	}

	/**
	 * `eorb_uninstall`: delete the connection, the feed and the per-user dismissals.
	 */
	public static function uninstall(): void {
		self::clear_jobs();
		foreach ( array( CloudSettings::OPTION, CloudSettings::DEV_API_OPTION, Announcements::OPTION, ManagedUpdates::OPTION, HealthCheck::FATALS_OPTION, CloudRelay::PENDING_OPTION, CloudReports::OPTION, CloudBackups::OPTION ) as $option ) {
			delete_option( $option );
		}
		delete_metadata( 'user', 0, Announcements::DISMISS_META, '', true );
		delete_metadata( 'user', 0, CloudPush::META, '', true );
		delete_transient( CloudPush::KEY_TRANSIENT );
	}
}
