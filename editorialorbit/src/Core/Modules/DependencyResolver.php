<?php
/**
 * Works out which modules can load, and in what order, from the dependency graph.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * Pure graph logic over a ModuleRegistry (EO-CORE-003).
 *
 * A module is effective only when it is a candidate (switched on, entitled,
 * provider available) and every dependency is effective. Unknown dependencies
 * and cycles never load and never throw. Order is deterministic: dependencies
 * first, otherwise table order.
 */
final class DependencyResolver {

	/**
	 * The modules.
	 *
	 * @var ModuleRegistry
	 */
	private ModuleRegistry $registry;

	/**
	 * Build a resolver for a registry.
	 *
	 * @param ModuleRegistry $registry The modules.
	 */
	public function __construct( ModuleRegistry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * The modules that may load, dependencies first.
	 *
	 * @param array<string, bool> $candidates Key => whether it may load on its own merits.
	 * @return array<int, string>
	 */
	public function resolve( array $candidates ): array {
		$state = array();

		foreach ( $this->registry->keys() as $key ) {
			$this->is_effective( $key, $candidates, $state, array() );
		}

		$effective = array_keys( array_filter( $state ) );

		return array_values( array_intersect( $this->order(), $effective ) );
	}

	/**
	 * Every key in load order: dependencies before dependants, otherwise table order.
	 * A cycle is broken where the walk meets it again (its keys never load anyway).
	 *
	 * @return array<int, string>
	 */
	public function order(): array {
		$order = array();
		$done  = array();

		foreach ( $this->registry->keys() as $key ) {
			$this->visit( $key, $order, $done, array() );
		}

		return $order;
	}

	/**
	 * Everything a module needs, directly or not, dependencies first.
	 * Used when a module is turned on: these are turned on too.
	 *
	 * @param string $key Module key.
	 * @return array<int, string>
	 */
	public function dependencies( string $key ): array {
		$found = array();
		$this->collect_dependencies( $key, $found );
		unset( $found[ $key ] );

		return array_values( array_intersect( $this->order(), array_keys( $found ) ) );
	}

	/**
	 * Every module that needs this one, directly or not, in load order.
	 * Used when a module is turned off: these turn off too.
	 *
	 * @param string $key Module key.
	 * @return array<int, string>
	 */
	public function dependants( string $key ): array {
		$found = array();
		$queue = array( $key );

		while ( array() !== $queue ) {
			$current = array_shift( $queue );

			foreach ( $this->registry->all() as $candidate => $definition ) {
				if ( isset( $found[ $candidate ] ) || $candidate === $key ) {
					continue;
				}

				if ( in_array( $current, $definition->depends_on(), true ) ) {
					$found[ $candidate ] = true;
					$queue[]             = $candidate;
				}
			}
		}

		return array_values( array_intersect( $this->order(), array_keys( $found ) ) );
	}

	/**
	 * Decide one key, memoised in $state.
	 *
	 * @param string              $key        Module key.
	 * @param array<string, bool> $candidates Key => may load on its own merits.
	 * @param array<string, bool> $state      Decided keys (by reference).
	 * @param array<string, true> $path       Keys on the current path, to stop cycles.
	 */
	private function is_effective( string $key, array $candidates, array &$state, array $path ): bool {
		if ( array_key_exists( $key, $state ) ) {
			return $state[ $key ];
		}

		$definition = $this->registry->get( $key );

		if ( null === $definition || empty( $candidates[ $key ] ) ) {
			$state[ $key ] = false;
			return false;
		}

		if ( isset( $path[ $key ] ) ) {
			// A cycle: nothing in it can load. The caller records the result.
			return false;
		}

		$path[ $key ] = true;
		$effective    = true;

		foreach ( $definition->depends_on() as $dependency ) {
			if ( ! $this->is_effective( $dependency, $candidates, $state, $path ) ) {
				$effective = false;
			}
		}

		$state[ $key ] = $effective;
		return $effective;
	}

	/**
	 * Depth-first post-order walk, so dependencies land before dependants.
	 *
	 * @param string              $key   Module key.
	 * @param array<int, string>  $order Keys in order (by reference).
	 * @param array<string, bool> $done  Visited keys (by reference).
	 * @param array<string, true> $path  Keys on the current path, to stop cycles.
	 */
	private function visit( string $key, array &$order, array &$done, array $path ): void {
		$definition = $this->registry->get( $key );

		if ( null === $definition || isset( $done[ $key ] ) || isset( $path[ $key ] ) ) {
			return;
		}

		$path[ $key ] = true;

		foreach ( $definition->depends_on() as $dependency ) {
			$this->visit( $dependency, $order, $done, $path );
		}

		$done[ $key ] = true;
		$order[]      = $key;
	}

	/**
	 * Collect dependencies of a key, transitively.
	 *
	 * @param string              $key   Module key.
	 * @param array<string, true> $found Keys found so far (by reference).
	 */
	private function collect_dependencies( string $key, array &$found ): void {
		if ( isset( $found[ $key ] ) ) {
			return;
		}

		$found[ $key ] = true;
		$definition    = $this->registry->get( $key );

		if ( null === $definition ) {
			return;
		}

		foreach ( $definition->depends_on() as $dependency ) {
			$this->collect_dependencies( $dependency, $found );
		}
	}
}
