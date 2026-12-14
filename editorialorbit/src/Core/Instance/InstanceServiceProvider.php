<?php
/**
 * Instance identity, clone protection and safe mode (R59a, instances.md): Core, always on.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Instance\Rest\InstanceController;
use EditorialOrbit\Core\Instance\Rest\MeInstancesController;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use EditorialOrbit\Core\SiteHealth\InfoSection;
use EditorialOrbit\Core\SiteHealth\Tests;
use WP_CLI;
use WP_Site;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `eorb_instance` on activation (each site on a network, and each new site), runs
 * CloneGuard, JobGate, the `423` route filter and the release job, shows the banner, and adds
 * `/instance` and `/me/instances` routes, the Instances group of the account menu,
 * `wp editorialorbit instance`, a Site Health › Info section and the
 * `eorb_instance_check_off` test.
 */
final class InstanceServiceProvider implements ServiceProvider {

	/**
	 * Site Health test shown when `EORB_INSTANCE_CHECK` is false.
	 */
	public const TEST_CHECK_OFF = 'eorb_instance_check_off';

	/**
	 * The container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Put the instance services into the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( InstanceIdentity::class, static fn(): InstanceIdentity => new InstanceIdentity() );
		$container->singleton(
			InstanceService::class,
			static fn( Container $c ): InstanceService => new InstanceService(
				$c->get( InstanceIdentity::class ),
				static fn(): ?ActivityLogger => $c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null,
				static fn(): ?Notifier => $c->has( Notifier::class ) ? $c->get( Notifier::class ) : null,
				static function ( string $key, ...$value ) use ( $c ) {
					if ( ! $c->has( SettingsRepository::class ) ) {
						return null;
					}
					$settings = $c->get( SettingsRepository::class );
					if ( array() === $value ) {
						return $settings->get( GeneralTab::KEY, $key );
					}
					$settings->save( GeneralTab::KEY, array( $key => $value[0] ), get_current_user_id() );

					return $value[0];
				}
			)
		);
		$container->singleton( CloneGuard::class, static fn( Container $c ): CloneGuard => new CloneGuard( $c->get( InstanceService::class ) ) );
		$container->singleton( JobGate::class, static fn( Container $c ): JobGate => new JobGate( $c->get( InstanceService::class ), $c->get( CloneGuard::class ) ) );
		$container->singleton( SafeModeRoutes::class, static fn( Container $c ): SafeModeRoutes => new SafeModeRoutes( $c->get( InstanceService::class ), $c->get( CloneGuard::class ) ) );
		$container->singleton( ReleaseJob::class, static fn( Container $c ): ReleaseJob => new ReleaseJob( $c->get( InstanceService::class ) ) );
		$container->singleton( PausedWork::class, static fn(): PausedWork => new PausedWork() );
		$container->singleton(
			InstanceBanner::class,
			static fn( Container $c ): InstanceBanner => new InstanceBanner( $c->get( InstanceService::class ), $c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null )
		);
		$container->singleton( InstanceController::class, static fn( Container $c ): InstanceController => new InstanceController( $c->get( InstanceService::class ), $c->get( PausedWork::class ) ) );
		$container->singleton(
			InstanceList::class,
			static fn( Container $c ): InstanceList => new InstanceList( $c->get( InstanceService::class ), $c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class ) : null )
		);
		$container->singleton(
			InstancesMenu::class,
			static fn( Container $c ): InstancesMenu => new InstancesMenu( $c->get( InstanceList::class ), $c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null )
		);
		$container->singleton( MeInstancesController::class, static fn( Container $c ): MeInstancesController => new MeInstancesController( $c->get( InstanceList::class ) ) );
		$container->singleton(
			InstanceCommand::class,
			static fn( Container $c ): InstanceCommand => new InstanceCommand( $c->get( InstanceService::class ), $c->get( CloneGuard::class ), $c->get( PausedWork::class ) )
		);
	}

	/**
	 * Hook everything.
	 */
	public function boot(): void {
		$c = $this->container();

		$c->get( CloneGuard::class )->register();
		$c->get( JobGate::class )->register();
		$c->get( SafeModeRoutes::class )->register();
		$c->get( ReleaseJob::class )->register();
		$c->get( InstanceBanner::class )->register();
		$c->get( InstancesMenu::class )->register();

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_notification_emails_allowed', array( $this, 'emails_allowed' ) );
		add_filter( 'debug_information', array( $this, 'site_health_info' ), 20 );
		add_filter( 'eorb_site_health_tests', array( $this, 'site_health_tests' ) );
		add_action( 'wp_initialize_site', array( $this, 'on_initialize_site' ), 20, 1 );

		if ( is_multisite() ) {
			( new NetworkDefaults() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'editorialorbit instance', $c->get( InstanceCommand::class ) );
			// Scripted refreshes see the state: every `wp editorialorbit …` runs the check first.
			WP_CLI::add_hook( 'before_invoke:editorialorbit', array( $this, 'check' ) );
		}
	}

	/**
	 * Record this site's identity (kept when it exists, TC-CORE-017f).
	 */
	public function activate(): void {
		$this->container()->get( InstanceService::class )->ensure();
	}

	/**
	 * Nothing to undo: the identity stays.
	 */
	public function deactivate(): void {
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$this->container()->get( InstanceController::class )->register_routes();
		$this->container()->get( MeInstancesController::class )->register_routes();
	}

	/**
	 * Run CloneGuard now (WP-CLI).
	 */
	public function check(): void {
		$this->container()->get( CloneGuard::class )->check();
	}

	/**
	 * `eorb_notification_emails_allowed`: a copy sends no emails until switched on.
	 *
	 * @param mixed $allowed Whether emails are queued.
	 * @return mixed
	 */
	public function emails_allowed( $allowed ) {
		return $allowed && $this->container()->get( InstanceService::class )->emails_allowed();
	}

	/**
	 * `wp_initialize_site` p20 (after the tables): a new site on a network where the plugin
	 * is network-active gets its own identity (EO-CORE-021).
	 *
	 * @param WP_Site $site The new site.
	 */
	public function on_initialize_site( WP_Site $site ): void {
		if ( ! defined( 'EORB_FILE' ) ) {
			return;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( (string) constant( 'EORB_FILE' ) ) ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		$this->container()->get( InstanceService::class )->ensure();
		restore_current_blog();
	}

	/**
	 * `debug_information` p20: install ID, recorded and current address, environment and role
	 * in the EditorialOrbit section (EO-CORE-017). Nothing is sent anywhere.
	 *
	 * @param mixed $info Sections.
	 * @return mixed
	 */
	public function site_health_info( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}

		$service  = $this->container()->get( InstanceService::class );
		$instance = $service->ensure();
		$labels   = NetworkDefaults::environment_labels();
		$current  = $service->current_environment();
		$fields   = array(
			'install_id'        => array(
				'label' => __( 'Install ID', 'editorialorbit' ),
				'value' => $instance['install_id'],
			),
			'recorded_address'  => array(
				'label' => __( 'Recorded address', 'editorialorbit' ),
				'value' => $instance['url'],
			),
			'current_address'   => array(
				'label' => __( 'Current address', 'editorialorbit' ),
				'value' => $service->identity()->current_url(),
			),
			'environment'       => array(
				'label' => __( 'Environment (recorded / now)', 'editorialorbit' ),
				'value' => ( $labels[ $instance['environment'] ] ?? $instance['environment'] ) . ' / ' . ( $labels[ $current ] ?? $current ),
				'debug' => $instance['environment'] . ' / ' . $current,
			),
			'instance_role'     => array(
				'label' => __( 'This site is', 'editorialorbit' ),
				'value' => self::role_label( $instance['role'] ),
				'debug' => $instance['role'],
			),
			'publishing_paused' => array(
				'label' => __( 'Publishing paused because the address changed', 'editorialorbit' ),
				'value' => $instance['safe_mode']['on'] ? __( 'Yes', 'editorialorbit' ) : __( 'No', 'editorialorbit' ),
				'debug' => $instance['safe_mode']['on'] ? 'true' : 'false',
			),
			'instance_check'    => array(
				'label' => InstanceIdentity::CHECK_CONSTANT,
				'value' => $service->identity()->check_enabled() ? 'true' : 'false',
			),
		);

		$section                      = isset( $info[ InfoSection::SECTION ] ) && is_array( $info[ InfoSection::SECTION ] ) ? $info[ InfoSection::SECTION ] : array(
			'label'  => 'EditorialOrbit',
			'fields' => array(),
		);
		$section['fields']            = ( isset( $section['fields'] ) && is_array( $section['fields'] ) ? $section['fields'] : array() ) + $fields;
		$info[ InfoSection::SECTION ] = $section;

		return $info;
	}

	/**
	 * `eorb_site_health_tests`: "Recommended" when clone protection is off (TC-CORE-018n).
	 *
	 * @param mixed $tests Tests by ID.
	 * @return mixed
	 */
	public function site_health_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$tests[ self::TEST_CHECK_OFF ] = array(
			'label' => __( 'EditorialOrbit clone protection', 'editorialorbit' ),
			'test'  => array( $this, 'check_off_test' ),
		);

		return $tests;
	}

	/**
	 * The test.
	 *
	 * @return array<string, mixed>
	 */
	public function check_off_test(): array {
		if ( $this->container()->get( InstanceIdentity::class )->check_enabled() ) {
			return Tests::result(
				self::TEST_CHECK_OFF,
				'good',
				__( 'EditorialOrbit notices when this site is copied or moved', 'editorialorbit' ),
				__( 'If this site\'s address or environment changes, EditorialOrbit pauses publishing until an administrator says what the site is.', 'editorialorbit' )
			);
		}

		return Tests::result(
			self::TEST_CHECK_OFF,
			'recommended',
			__( 'EditorialOrbit clone protection is off', 'editorialorbit' ),
			__( 'EORB_INSTANCE_CHECK is false in wp-config.php, so a copy of this site (a staging copy or a restored backup) can publish, send emails and update your other sites. Remove the line unless this host changes addresses on purpose.', 'editorialorbit' )
		);
	}

	/**
	 * The role as people read it.
	 *
	 * @param string $role Role.
	 */
	private static function role_label( string $role ): string {
		switch ( $role ) {
			case InstanceService::ROLE_COPY:
				return __( 'A copy', 'editorialorbit' );
			case InstanceService::ROLE_MOVED:
				return __( 'Moved here', 'editorialorbit' );
			default:
				return __( 'The original', 'editorialorbit' );
		}
	}

	/**
	 * The container given to register().
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->register( new Container() );
		}

		return $this->container ?? new Container();
	}
}
