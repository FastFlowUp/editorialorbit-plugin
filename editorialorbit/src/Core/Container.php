<?php
/**
 * A tiny dependency injection container: closures and singletons, nothing more.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core;

use Closure;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Holds factories by ID (usually a class name) and builds services on demand.
 */
final class Container {

	/**
	 * Factories by ID.
	 *
	 * @var array<string, Closure(Container): mixed>
	 */
	private array $factories = array();

	/**
	 * IDs whose result is built once and reused.
	 *
	 * @var array<string, true>
	 */
	private array $shared = array();

	/**
	 * Built shared services by ID.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Register a factory that builds a new value on every get().
	 *
	 * @param string  $id      Service ID.
	 * @param Closure $factory Builds the service; receives the container.
	 * @phpstan-param Closure(Container): mixed $factory
	 */
	public function bind( string $id, Closure $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->shared[ $id ], $this->instances[ $id ] );
	}

	/**
	 * Register a factory whose value is built once, on first get().
	 *
	 * @param string  $id      Service ID.
	 * @param Closure $factory Builds the service; receives the container.
	 * @phpstan-param Closure(Container): mixed $factory
	 */
	public function singleton( string $id, Closure $factory ): void {
		$this->bind( $id, $factory );
		$this->shared[ $id ] = true;
	}

	/**
	 * Register a value that already exists.
	 *
	 * @param string $id    Service ID.
	 * @param mixed  $value The service.
	 */
	public function instance( string $id, $value ): void {
		$this->factories[ $id ] = static fn() => $value;
		$this->shared[ $id ]    = true;
		$this->instances[ $id ] = $value;
	}

	/**
	 * Whether an ID is registered.
	 *
	 * @param string $id Service ID.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Build or return a service.
	 *
	 * @template T of object
	 * @param string|class-string<T> $id Service ID.
	 * @return ($id is class-string<T> ? T : mixed)
	 * @throws InvalidArgumentException When nothing is registered under the ID.
	 */
	public function get( string $id ) {
		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new InvalidArgumentException( sprintf( 'Nothing is registered as "%s".', esc_html( $id ) ) );
		}

		$value = ( $this->factories[ $id ] )( $this );

		if ( isset( $this->shared[ $id ] ) ) {
			$this->instances[ $id ] = $value;
		}

		return $value;
	}
}
