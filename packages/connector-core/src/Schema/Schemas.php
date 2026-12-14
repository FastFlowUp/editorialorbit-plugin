<?php
/**
 * Validation against the protocol's JSON Schemas (connector-protocol.md §9).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Schema;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * `Schemas::validate( 'publication', $payload )` returns the list of errors (empty when valid).
 */
final class Schemas {

	/**
	 * Decoded schemas by name.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $decoded = array();

	/**
	 * Names of every schema.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return array_keys( Documents::all() );
	}

	/**
	 * One schema, decoded.
	 *
	 * @param string $name Schema name.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException For an unknown name.
	 */
	public static function get( string $name ): array {
		if ( ! isset( self::$decoded[ $name ] ) ) {
			$all = Documents::all();
			if ( ! isset( $all[ $name ] ) ) {
				throw new InvalidArgumentException( 'Unknown schema.' );
			}
			$schema = json_decode( $all[ $name ], true );

			self::$decoded[ $name ] = is_array( $schema ) ? $schema : array();
		}

		return self::$decoded[ $name ];
	}

	/**
	 * Validate a value.
	 *
	 * @param string $name  Schema name.
	 * @param mixed  $value Decoded JSON.
	 * @return list<array{path: string, message: string}>
	 */
	public static function validate( string $name, mixed $value ): array {
		return ( new Validator() )->validate( $value, self::get( $name ) );
	}
}
