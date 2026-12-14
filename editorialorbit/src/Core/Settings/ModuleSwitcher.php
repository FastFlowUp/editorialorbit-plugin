<?php
/**
 * Switches modules on and off: dependency rules, saving and the toggle hook.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings;

use ActionScheduler;
use ActionScheduler_Store;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by `PUT /modules` and `wp editorialorbit modules` (EO-CORE-002, EO-CORE-003, EO-SET-008).
 *
 * Only the switches in `eorb_modules` change: a module's tables, options and post meta are
 * never touched when it is turned off (EO-CORE-002). Labels are not translated here; the
 * REST controller does that at request time.
 */
final class ModuleSwitcher {

	public const SOURCE_REST = 'rest';
	public const SOURCE_CLI  = 'cli';

	/**
	 * Machine reasons a switch can't be turned on (or, when forced off, can't take effect).
	 */
	public const LOCK_NOT_AVAILABLE = 'not_available';
	public const LOCK_FORCED_OFF    = 'forced_off';

	/**
	 * The plugin container, for providers of modules turned on.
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
	 * Defaults, forced-off keys and this request's loaded providers.
	 *
	 * @var ModuleLoader
	 */
	private ModuleLoader $loader;

	/**
	 * Action Scheduler wrapper, when available.
	 *
	 * @var JobScheduler|null
	 */
	private ?JobScheduler $jobs;

	/**
	 * Build the switcher.
	 *
	 * @param Container          $container The plugin container.
	 * @param ModuleRegistry     $registry  The modules.
	 * @param DependencyResolver $resolver  Dependency logic over the same registry.
	 * @param ModuleLoader       $loader    The module loader.
	 * @param JobScheduler|null  $jobs      Action Scheduler wrapper.
	 */
	public function __construct( Container $container, ModuleRegistry $registry, DependencyResolver $resolver, ModuleLoader $loader, ?JobScheduler $jobs = null ) {
		$this->container = $container;
		$this->registry  = $registry;
		$this->resolver  = $resolver;
		$this->loader    = $loader;
		$this->jobs      = $jobs;
	}

	/**
	 * The modules.
	 */
	public function registry(): ModuleRegistry {
		return $this->registry;
	}

	/**
	 * Saved switch per known key, read now (not the loader's copy from the start of the request).
	 * Missing keys take their default.
	 *
	 * @return array<string, bool>
	 */
	public function switches(): array {
		$raw      = get_option( ModuleLoader::OPTION, null );
		$raw      = is_array( $raw ) ? $raw : array();
		$switches = array();

		foreach ( $this->loader->defaults() as $key => $default ) {
			$switches[ $key ] = array_key_exists( $key, $raw ) ? self::to_bool( $raw[ $key ] ) : $default;
		}

		return $switches;
	}

	/**
	 * Keys that load with these switches, by the loader's rules (switched on, not forced off,
	 * provider available, every dependency effective).
	 *
	 * @param array<string, bool>|null $switches Switches; null reads the saved ones.
	 * @return array<int, string>
	 */
	public function effective( ?array $switches = null ): array {
		$switches   = $switches ?? $this->switches();
		$forced_off = $this->loader->forced_off();
		$candidates = array();

		foreach ( $this->registry->all() as $key => $definition ) {
			$candidates[ $key ] = ! empty( $switches[ $key ] )
				&& ! in_array( $key, $forced_off, true )
				&& self::is_provider_class( $definition->provider() );
		}

		return $this->resolver->resolve( $candidates );
	}

	/**
	 * Why a module's switch is locked, or null.
	 *
	 * @param string $key Module key.
	 * @return string|null One of the LOCK_* constants.
	 */
	public function lock( string $key ): ?string {
		$definition = $this->registry->get( $key );

		if ( null === $definition ) {
			return null;
		}

		if ( in_array( $key, $this->loader->forced_off(), true ) ) {
			return self::LOCK_FORCED_OFF;
		}

		// A module listed for a later milestone has no code yet (ADR-024: no tiers).
		return self::is_provider_class( $definition->provider() ) ? null : self::LOCK_NOT_AVAILABLE;
	}

	/**
	 * Apply a change. Keys left out keep their switch. Turning a module on turns on what it
	 * needs; turning one off turns off what needs it, but only with $confirm when that adds
	 * modules the caller didn't name (EO-CORE-003).
	 *
	 * @param array<string, bool>  $requested Key => on.
	 * @param bool                 $confirm   Whether dependants may be turned off too.
	 * @param int                  $user_id   Who made the change.
	 * @param string               $source    `rest` or `cli`.
	 * @param array<string, mixed> $options  Extra choices for `eorb_module_disable_error`, e.g. `copy_back_first` (R16).
	 * @return array{added: array<int, string>, removed: array<int, string>} Keys turned on and off, in load order.
	 * @throws RestError `400 rest_invalid_param`, `409 eorb_module_unavailable`, `409 eorb_confirm_required`, or a module's own refusal.
	 */
	public function change( array $requested, bool $confirm, int $user_id, string $source, array $options = array() ): array {
		$this->validate( $requested );

		$current = $this->switches();
		$target  = $current;
		$cascade = array();

		foreach ( $requested as $key => $on ) {
			if ( ! $on ) {
				continue;
			}

			$target[ $key ] = true;

			foreach ( $this->resolver->dependencies( $key ) as $dependency ) {
				$target[ $dependency ] = true;
			}
		}

		foreach ( $requested as $key => $on ) {
			if ( $on ) {
				continue;
			}

			$target[ $key ] = false;

			foreach ( $this->resolver->dependants( $key ) as $dependant ) {
				if ( ! array_key_exists( $dependant, $requested ) && self::LOCK_NOT_AVAILABLE === $this->lock( $dependant ) ) {
					// A module without code yet isn't running and can't be switched here: its
					// saved switch is left as it is and it isn't listed.
					continue;
				}

				if ( ! empty( $target[ $dependant ] ) && ! array_key_exists( $dependant, $requested ) ) {
					$cascade[ $dependant ] = true;
				}
				$target[ $dependant ] = false;
			}
		}

		$order   = $this->resolver->order();
		$added   = array_values( array_filter( $order, static fn( string $key ): bool => ! empty( $target[ $key ] ) && empty( $current[ $key ] ) ) );
		$removed = array_values( array_filter( $order, static fn( string $key ): bool => empty( $target[ $key ] ) && ! empty( $current[ $key ] ) ) );

		$this->check_available( $added );

		if ( array() !== $cascade && ! $confirm ) {
			$dependants = array_values( array_intersect( $order, array_keys( $cascade ) ) );

			$error = new RestError(
				'eorb_confirm_required',
				/* translators: %s: comma-separated module keys. */
				sprintf( __( 'Turning this off also turns off: %s. Confirm to continue.', 'editorialorbit' ), implode( ', ', $dependants ) ),
				409,
				array( 'dependants' => $dependants )
			);

			throw $error;
		}

		$this->check_removable( $removed, $requested, $confirm, $options );

		if ( array() === $added && array() === $removed ) {
			return array(
				'added'   => array(),
				'removed' => array(),
			);
		}

		$this->save( $target );

		foreach ( $removed as $key ) {
			$this->switched_off( $key );
		}

		foreach ( $added as $key ) {
			$this->switched_on( $key, $target );
		}

		foreach ( array_merge( $added, $removed ) as $key ) {
			$enabled = in_array( $key, $added, true );

			// TODO(M1-T13): write the activity entry `module.enabled` / `module.disabled` with the
			// module key, new state, user ID and source (EO-CORE-002, TC-CORE-002d) once the activity log exists.

			/**
			 * Fires after a module's switch was saved (EO-CORE-002, EO-SET-008).
			 *
			 * @param string $key     Module key.
			 * @param bool   $enabled New state.
			 * @param int    $user_id Who changed it (0 for WP-CLI without --user).
			 * @param string $source  `rest` or `cli`.
			 */
			do_action( 'eorb_module_toggled', $key, $enabled, $user_id, $source );
		}

		return array(
			'added'   => $added,
			'removed' => $removed,
		);
	}

	/**
	 * Refuse unknown keys and requests that turn a module on while turning off something it needs.
	 *
	 * @param array<string, bool> $requested Key => on.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function validate( array $requested ): void {
		$unknown = array_values( array_filter( array_map( 'strval', array_keys( $requested ) ), fn( string $key ): bool => ! $this->registry->has( $key ) ) );

		if ( array() !== $unknown ) {
			$error = self::invalid(
				/* translators: %s: comma-separated module keys. */
				sprintf( __( 'Unknown module: %s.', 'editorialorbit' ), implode( ', ', $unknown ) )
			);

			throw $error;
		}

		foreach ( $requested as $key => $on ) {
			if ( ! $on ) {
				continue;
			}

			foreach ( $this->resolver->dependencies( (string) $key ) as $dependency ) {
				if ( array_key_exists( $dependency, $requested ) && ! $requested[ $dependency ] ) {
					$error = self::invalid(
						/* translators: 1: module key turned on, 2: module key it needs. */
						sprintf( __( '%1$s needs %2$s, which this change turns off.', 'editorialorbit' ), $key, $dependency )
					);

					throw $error;
				}
			}
		}
	}

	/**
	 * Refuse turning on a module that has no code yet.
	 *
	 * @param array<int, string> $added Keys being turned on.
	 * @throws RestError `409 eorb_module_unavailable`.
	 */
	private function check_available( array $added ): void {
		foreach ( $added as $key ) {
			if ( self::LOCK_NOT_AVAILABLE === $this->lock( $key ) ) {
				$error = new RestError(
					'eorb_module_unavailable',
					/* translators: %s: module key. */
					sprintf( __( '%s isn\'t available yet.', 'editorialorbit' ), $key ),
					409
				);

				throw $error;
			}

			$refusal = $this->enable_error( $key );
			if ( null !== $refusal ) {
				$data  = $refusal->get_error_data();
				$error = new RestError(
					(string) $refusal->get_error_code(),
					$refusal->get_error_message(),
					is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 409,
					is_array( $data ) ? array_diff_key( $data, array( 'status' => true ) ) : array()
				);

				throw $error;
			}
		}
	}

	/**
	 * Let a module refuse being turned off (Storage with files only in the bucket, R16), through
	 * `eorb_module_disable_error`. Dependants turned off by the cascade are asked too, so the
	 * refusal can't be bypassed by turning off what they need (TC-STO-009g).
	 *
	 * @param array<int, string>   $removed   Keys being turned off.
	 * @param array<string, bool>  $requested Keys the caller named.
	 * @param bool                 $confirm   Whether the caller confirmed.
	 * @param array<string, mixed> $options   Extra choices.
	 * @throws RestError The module's refusal (status from its data, 409 by default).
	 */
	private function check_removable( array $removed, array $requested, bool $confirm, array $options ): void {
		foreach ( $removed as $key ) {
			/**
			 * Filters whether a module may be turned off now. Return a WP_Error (with `status`) to refuse.
			 *
			 * @param \WP_Error|null       $error   Null to allow.
			 * @param string               $key     Module key.
			 * @param array<string, mixed> $options `requested`, `confirm` and the caller's extra choices.
			 */
			$refusal = apply_filters(
				'eorb_module_disable_error',
				null,
				$key,
				array(
					'requested' => $requested,
					'confirm'   => $confirm,
				) + $options
			);
			if ( $refusal instanceof \WP_Error ) {
				$data  = $refusal->get_error_data();
				$error = new RestError(
					(string) $refusal->get_error_code(),
					$refusal->get_error_message(),
					is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 409,
					is_array( $data ) ? array_diff_key( $data, array( 'status' => true ) ) : array()
				);

				throw $error;
			}
		}
	}

	/**
	 * Why a module may not be turned on right now (no image editor, a conflicting plugin), through
	 * `eorb_module_enable_error`; null when it may.
	 *
	 * @param string $key Module key.
	 */
	public function enable_error( string $key ): ?\WP_Error {
		/**
		 * Filters whether a module may be turned on now. Return a WP_Error (with `status`, 409 by
		 * default) to refuse, e.g. `409 eorb_module_conflict` (EO-IMG-008, EO-STO-010).
		 *
		 * @param \WP_Error|null $error Null to allow.
		 * @param string         $key   Module key.
		 */
		$error = apply_filters( 'eorb_module_enable_error', null, $key );

		return $error instanceof \WP_Error ? $error : null;
	}

	/**
	 * Save the switches. Keys the registry doesn't know this request (an add-on that's off) are kept.
	 *
	 * @param array<string, bool> $target Switch per known key.
	 */
	private function save( array $target ): void {
		$raw = get_option( ModuleLoader::OPTION, null );
		$raw = is_array( $raw ) ? $raw : array();

		update_option( ModuleLoader::OPTION, array_merge( $raw, $target ) );
	}

	/**
	 * Undo a module's runtime state: its provider's deactivate() when it loaded this request,
	 * then any recurring job left in its group (overview.md §2.2). Data is kept (EO-CORE-002).
	 *
	 * @param string $key Module key.
	 */
	private function switched_off( string $key ): void {
		$class_name = $this->registry->get( $key )?->provider();

		foreach ( $this->loader->providers() as $provider ) {
			if ( null !== $class_name && $provider instanceof $class_name ) {
				$provider->deactivate();
			}
		}

		if ( null === $this->jobs || ! $this->jobs->is_ready() || ! in_array( $key, JobScheduler::MODULES, true ) ) {
			return;
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'    => JobScheduler::group( $key ),
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);

		foreach ( $actions as $action_id => $action ) {
			if ( $action->get_schedule()->is_recurring() ) {
				ActionScheduler::store()->cancel_action( (int) $action_id );
			}
		}
	}

	/**
	 * Run a module's activate() (it schedules its jobs again, overview.md §2.2) when it will load
	 * with the new switches. It boots on the next request.
	 *
	 * @param string              $key    Module key.
	 * @param array<string, bool> $target The new switches.
	 */
	private function switched_on( string $key, array $target ): void {
		$class_name = $this->registry->get( $key )?->provider();

		if ( null === $class_name || ! self::is_provider_class( $class_name ) || ! in_array( $key, $this->effective( $target ), true ) ) {
			return;
		}

		foreach ( $this->loader->providers() as $loaded ) {
			if ( $loaded instanceof $class_name ) {
				return;
			}
		}

		$provider = new $class_name();

		if ( $provider instanceof ServiceProvider ) {
			$provider->register( $this->container );
			$provider->activate();
		}
	}

	/**
	 * A `400 rest_invalid_param` on the `modules` field. The field message is also the
	 * error message, so WP-CLI can print it.
	 *
	 * @param string $message Plain message.
	 */
	private static function invalid( string $message ): RestError {
		return new RestError(
			'rest_invalid_param',
			$message,
			400,
			array( 'params' => array( 'modules' => $message ) )
		);
	}

	/**
	 * Whether a class name is a concrete ServiceProvider that can be built with no arguments
	 * (the same test as ModuleLoader's).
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
	 * Read a stored switch as a bool (the same rules as ModuleLoader's).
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
