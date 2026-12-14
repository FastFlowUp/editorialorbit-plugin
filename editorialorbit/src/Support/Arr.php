<?php
/**
 * Array helpers.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Small, pure array functions.
 */
final class Arr {

	/**
	 * Read a nested value with a dot path, e.g. `notifications.email`.
	 *
	 * @param array<mixed> $data    Array to read.
	 * @param string       $path    Dot path.
	 * @param mixed        $fallback Returned when the path doesn't exist.
	 * @return mixed
	 */
	public static function get( array $data, string $path, $fallback = null ) {
		if ( '' === $path ) {
			return $data;
		}

		$value = $data;

		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return $fallback;
			}
			$value = $value[ $key ];
		}

		return $value;
	}

	/**
	 * Keep only the given keys.
	 *
	 * @param array<mixed>      $data Array to filter.
	 * @param array<int|string> $keys Keys to keep.
	 * @return array<mixed>
	 */
	public static function only( array $data, array $keys ): array {
		return array_intersect_key( $data, array_flip( $keys ) );
	}

	/**
	 * Merge defaults into an array, recursively for nested associative arrays.
	 * Lists in $data replace lists in $defaults instead of being merged.
	 *
	 * @param array<mixed> $data     Stored values.
	 * @param array<mixed> $defaults Defaults.
	 * @return array<mixed>
	 */
	public static function with_defaults( array $data, array $defaults ): array {
		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $data ) ) {
				$data[ $key ] = $default;
				continue;
			}

			if ( is_array( $default ) && is_array( $data[ $key ] ) && ! array_is_list( $default ) ) {
				$data[ $key ] = self::with_defaults( $data[ $key ], $default );
			}
		}

		return $data;
	}
}
