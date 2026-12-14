<?php
/**
 * Reads the module switches and loads only the modules that should run.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Modules;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;

defined( 'ABSPATH' ) || exit;

/**
 * The module bootstrap (ADR-006, EO-CORE-001, EO-CORE-003).
 *
 * The method load() lets add-ons register (`eorb_register_modules`), reads `eorb_modules`
 * (falling back to the defaults when it is missing or corrupt), drops modules
 * forced off by `EORB_MODULES_FORCE_OFF` and
 * modules whose provider class is missing, resolves dependencies, then registers
 * every loaded provider before booting them in dependency order. A module that
 * does not load has none of its classes instantiated.
 */
final class ModuleLoader {

	/**
	 * The enabled-modules option.
	 */
	public const OPTION = 'eorb_modules';

	/**
	 * The wp-config constant: comma list of module keys forced off (debugging, R28).
	 */
	public const FORCE_OFF_CONSTANT = 'EORB_MODULES_FORCE_OFF';

	/**
	 * The plugin container, handed to every provider's register().
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * The modules.
	 *
	 * @var ModuleRegistry
	 */
	private ModuleRegistry $registry;

	/**
	 * Dependency logic.
	 *
	 * @var DependencyResolver
	 */
	private DependencyResolver $resolver;

	/**
	 * Keys forced off; null means "read the constant".
	 *
	 * @var array<int, string>|null
	 */
	private ?array $forced_off;

	/**
	 * Whether load() has run.
	 *
	 * @var bool
	 */
	private bool $loaded = false;

	/**
	 * Switch state per key, after normalising the option.
	 *
	 * @var array<string, bool>
	 */
	private array $enabled = array();

	/**
	 * Keys that loaded, in load order.
	 *
	 * @var array<int, string>
	 */
	private array $effective = array();

	/**
	 * Loaded providers (modules and extensions) by class, in load order.
	 *
	 * @var array<string, ServiceProvider>
	 */
	private array $providers = array();

	/**
	 * Whether this request fell back to the defaults.
	 *
	 * @var bool
	 */
	private bool $used_fallback = false;

	/**
	 * Build the loader.
	 *
	 * @param Container               $container The plugin container.
	 * @param ModuleRegistry          $registry  The modules.
	 * @param DependencyResolver      $resolver  Dependency logic over the same registry.
	 * @param array<int, string>|null $forced_off Keys forced off; null reads EORB_MODULES_FORCE_OFF.
	 */
	public function __construct( Container $container, ModuleRegistry $registry, DependencyResolver $resolver, ?array $forced_off = null ) {
		$this->container  = $container;
		$this->registry   = $registry;
		$this->resolver   = $resolver;
		$this->forced_off = $forced_off;
	}

	/**
	 * Load the modules that should run. Runs once per request.
	 */
	public function load(): void {
		if ( $this->loaded ) {
			return;
		}

		$this->loaded = true;

		/**
		 * Register modules and extensions. Add-ons may add their definitions here.
		 *
		 * @param ModuleRegistry $registry The registry.
		 */
		do_action( 'eorb_register_modules', $this->registry );

		$this->enabled   = $this->read_switches();
		$this->effective = $this->resolver->resolve( $this->candidates() );

		$plan = $this->plan();

		foreach ( $plan as $provider ) {
			$provider->register( $this->container );
		}

		$this->boot_extensions( ModuleRegistry::CORE, $plan );

		foreach ( $this->effective as $key ) {
			$definition = $this->registry->get( $key );
			$class_name = null === $definition ? null : $definition->provider();

			if ( null === $definition || null === $class_name || ! isset( $plan[ $class_name ] ) ) {
				continue;
			}

			$plan[ $class_name ]->boot();
			$this->boot_extensions( $key, $plan );

			/**
			 * Fires after a module (and its extensions) booted.
			 *
			 * @param ModuleDefinition $definition The module.
			 */
			do_action( 'eorb_module_loaded_' . $key, $definition );
		}

		/**
		 * Fires once after every module booted.
		 *
		 * @param string[] $effective_keys Keys of the loaded modules, in load order.
		 */
		do_action( 'eorb_modules_loaded', $this->effective );
	}

	/**
	 * Whether load() has run.
	 */
	public function is_loaded(): bool {
		return $this->loaded;
	}

	/**
	 * Switch state per known key (the option, normalised). Not the same as loaded.
	 *
	 * @return array<string, bool>
	 */
	public function enabled(): array {
		return $this->enabled;
	}

	/**
	 * Keys of the modules that loaded, in load order.
	 *
	 * @return array<int, string>
	 */
	public function effective(): array {
		return $this->effective;
	}

	/**
	 * Whether a module loaded.
	 *
	 * @param string $key Module key.
	 */
	public function is_effective( string $key ): bool {
		return in_array( $key, $this->effective, true );
	}

	/**
	 * Every known key => whether it loaded.
	 *
	 * @return array<string, bool>
	 */
	public function states(): array {
		$states = array();

		foreach ( $this->registry->keys() as $key ) {
			$states[ $key ] = $this->is_effective( $key );
		}

		return $states;
	}

	/**
	 * Loaded providers, modules and extensions, in load order.
	 *
	 * @return array<int, ServiceProvider>
	 */
	public function providers(): array {
		return array_values( $this->providers );
	}

	/**
	 * Whether this request found `eorb_modules` missing or corrupt and fell back
	 * to the defaults (the option is then rewritten, so this happens once).
	 */
	public function used_fallback(): bool {
		return $this->used_fallback;
	}

	/**
	 * Keys forced off for this request.
	 *
	 * @return array<int, string>
	 */
	public function forced_off(): array {
		if ( null === $this->forced_off ) {
			$value            = defined( self::FORCE_OFF_CONSTANT ) ? constant( self::FORCE_OFF_CONSTANT ) : '';
			$this->forced_off = self::parse_key_list( $value );

			// A connected site receives content from its main site: no editorial modules (ADR-024).
			if ( SiteMode::is_connected() ) {
				$this->forced_off = $this->registry->keys();
			}
		}

		return $this->forced_off;
	}

	/**
	 * Default switch state for every known key, after `eorb_module_defaults`.
	 *
	 * @return array<string, bool>
	 */
	public function defaults(): array {
		$defaults = $this->registry->defaults();

		/**
		 * Filter the module defaults used when `eorb_modules` is missing or lacks a key.
		 *
		 * @param array<string, bool> $defaults Key => on.
		 */
		$filtered = apply_filters( 'eorb_module_defaults', $defaults );

		if ( ! is_array( $filtered ) ) {
			return $defaults;
		}

		foreach ( array_keys( $defaults ) as $key ) {
			if ( array_key_exists( $key, $filtered ) ) {
				$defaults[ $key ] = self::to_bool( $filtered[ $key ] );
			}
		}

		return $defaults;
	}

	/**
	 * Turn `EORB_MODULES_FORCE_OFF` into keys: comma list, spaces ignored.
	 *
	 * @param mixed $value Constant value.
	 * @return array<int, string>
	 */
	public static function parse_key_list( $value ): array {
		if ( is_array( $value ) ) {
			$value = implode( ',', array_filter( $value, 'is_string' ) );
		}

		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return array();
		}

		$keys = array_map( static fn( string $key ): string => strtolower( trim( $key ) ), explode( ',', $value ) );

		return array_values( array_unique( array_filter( $keys, static fn( string $key ): bool => '' !== $key ) ) );
	}

	/**
	 * Read and normalise `eorb_modules`. Missing or corrupt → defaults, written back once.
	 *
	 * @return array<string, bool>
	 */
	private function read_switches(): array {
		$defaults = $this->defaults();
		$raw      = get_option( self::OPTION, null );

		if ( ! is_array( $raw ) ) {
			$this->used_fallback = true;
			// Written back so the fallback (and its activity entry) happens once, not on every request.
			update_option( self::OPTION, $defaults );

			if ( $this->container->has( ActivityLogger::class ) ) {
				$this->container->get( ActivityLogger::class )->log(
					'module.defaults_restored',
					'module',
					0,
					array(
						'after'    => $defaults,
						'actor_id' => 0,
					)
				);
			}

			return $defaults;
		}

		$switches = array();

		foreach ( $defaults as $key => $default ) {
			$switches[ $key ] = array_key_exists( $key, $raw ) ? self::to_bool( $raw[ $key ] ) : $default;
		}

		return $switches;
	}

	/**
	 * Which keys may load on their own merits: switched on, not forced off,
	 * provider class available.
	 *
	 * @return array<string, bool>
	 */
	private function candidates(): array {
		$forced_off = $this->forced_off();
		$candidates = array();

		foreach ( $this->registry->all() as $key => $definition ) {
			$candidates[ $key ] = ! empty( $this->enabled[ $key ] )
				&& ! in_array( $key, $forced_off, true )
				&& self::is_provider_class( $definition->provider() );
		}

		return $candidates;
	}

	/**
	 * Instantiate every provider that will load: Core extensions, then each
	 * effective module followed by its extensions.
	 *
	 * @return array<string, ServiceProvider> By class, in load order.
	 */
	private function plan(): array {
		$parents = array_merge( array( ModuleRegistry::CORE ), $this->effective );

		foreach ( $parents as $parent_key ) {
			$definition = $this->registry->get( $parent_key );
			$class_name = null === $definition ? null : $definition->provider();

			if ( null !== $class_name ) {
				$this->instantiate( $class_name );
			}

			foreach ( $this->registry->extensions_of( $parent_key ) as $extension ) {
				$this->instantiate( $extension );
			}
		}

		return $this->providers;
	}

	/**
	 * Create a provider once, if its class is a usable ServiceProvider.
	 *
	 * @param string $class_name Provider class.
	 */
	private function instantiate( string $class_name ): void {
		if ( isset( $this->providers[ $class_name ] ) || ! self::is_provider_class( $class_name ) ) {
			return;
		}

		$provider = new $class_name();

		if ( $provider instanceof ServiceProvider ) {
			$this->providers[ $class_name ] = $provider;
		}
	}

	/**
	 * Boot the extensions of one parent.
	 *
	 * @param string                         $parent_key Parent key or ModuleRegistry::CORE.
	 * @param array<string, ServiceProvider> $plan   Providers by class.
	 */
	private function boot_extensions( string $parent_key, array $plan ): void {
		foreach ( $this->registry->extensions_of( $parent_key ) as $extension ) {
			if ( isset( $plan[ $extension ] ) ) {
				$plan[ $extension ]->boot();
			}
		}
	}

	/**
	 * Whether a class name is a concrete ServiceProvider that can be built with no arguments.
	 *
	 * @param string|null $class_name Class name.
	 */
	private static function is_provider_class( ?string $class_name ): bool {
		if ( null === $class_name || ! class_exists( $class_name ) || ! is_subclass_of( $class_name, ServiceProvider::class ) ) {
			return false;
		}

		$reflection  = new \ReflectionClass( $class_name );
		$constructor = $reflection->getConstructor();

		return $reflection->isInstantiable() && ( null === $constructor || 0 === $constructor->getNumberOfRequiredParameters() );
	}

	/**
	 * Read a stored switch as a bool.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return 1 === $value;
		}

		return is_string( $value ) && in_array( strtolower( $value ), array( '1', 'true', 'yes', 'on' ), true );
	}
}
