<?php
/**
 * The plugin: builds the container, registers and boots every provider.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * One instance per request, reached through Plugin::instance().
 */
final class Plugin {

	/**
	 * Core providers, in boot order. Modules come through the module loader (M1-T05).
	 *
	 * @var array<int, class-string<ServiceProvider>>
	 */
	private array $core_providers = array(
		Core\Database\DatabaseServiceProvider::class,
		Core\Jobs\JobsServiceProvider::class,
		Core\Capabilities\CapabilitiesServiceProvider::class,
		Core\Activity\ActivityServiceProvider::class,
		Core\Auth\AuthServiceProvider::class,
		Core\Teams\TeamsServiceProvider::class,
		Core\Labels\LabelsServiceProvider::class,
		Core\Statuses\StatusesServiceProvider::class,
		Core\Rest\RestServiceProvider::class,
		Core\Notifications\NotificationsServiceProvider::class,
		Core\Instance\InstanceServiceProvider::class,
		Core\Admin\AdminServiceProvider::class,
		Core\Admin\ColorSchemeServiceProvider::class,
		Core\Settings\SettingsServiceProvider::class,
		Core\Articles\ArticlesServiceProvider::class, // Related posts and Updated dates (EO-CORE-023, EO-CORE-024).
		Modules\Import\ImportServiceProvider::class, // Core, never switched off (prd/importer.md).
		Core\Redirects\RedirectsServiceProvider::class, // Core, never switched off (EO-CORE-022).
		// Keep last: its boot() loads the modules once every core area is ready.
		Core\Modules\ModulesServiceProvider::class,
	);

	/**
	 * The single instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * The service container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Providers, registered but maybe not yet booted.
	 *
	 * @var array<class-string<ServiceProvider>, ServiceProvider>
	 */
	private array $providers = array();

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Build the plugin with its container.
	 *
	 * @param Container|null                                 $container      Container to use; a new one when null.
	 * @param array<int, class-string<ServiceProvider>>|null $core_providers Core providers to use instead of the built-in list (tests).
	 */
	public function __construct( ?Container $container = null, ?array $core_providers = null ) {
		$this->container = $container ?? new Container();

		if ( null !== $core_providers ) {
			$this->core_providers = $core_providers;
		}

		$this->container->instance( self::class, $this );
		$this->container->instance( Container::class, $this->container );
	}

	/**
	 * The plugin for this request.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Entry point on `plugins_loaded`.
	 */
	public static function load(): void {
		self::instance()->boot();
	}

	/**
	 * Forget the current instance. Tests only.
	 */
	public static function reset(): void {
		self::$instance = null;
	}

	/**
	 * The service container.
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Add a provider. Its register() runs now; its boot() runs with the others,
	 * or at once when the plugin has already booted.
	 *
	 * @param ServiceProvider $provider Provider to add.
	 */
	public function add_provider( ServiceProvider $provider ): void {
		$class = get_class( $provider );

		if ( isset( $this->providers[ $class ] ) ) {
			return;
		}

		$this->providers[ $class ] = $provider;
		$provider->register( $this->container );

		if ( $this->booted ) {
			$provider->boot();
		}
	}

	/**
	 * Every provider added so far, in the order they were added.
	 *
	 * @return array<int, ServiceProvider>
	 */
	public function providers(): array {
		return array_values( $this->providers );
	}

	/**
	 * Register the core providers, boot them all, then announce `eorb_loaded`.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->register_core_providers();

		foreach ( $this->providers as $provider ) {
			$provider->boot();
		}

		$this->booted = true;

		/**
		 * Fires once EditorialOrbit has booted. Modules and add-ons hook in here.
		 *
		 * @param Plugin $plugin The plugin.
		 */
		do_action( 'eorb_loaded', $this );
	}

	/**
	 * Register the core providers without booting them (activation uses this too).
	 */
	public function register_core_providers(): void {
		foreach ( $this->core_providers as $class ) {
			$this->add_provider( new $class() );
		}
	}
}
