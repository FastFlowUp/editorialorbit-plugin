<?php
/**
 * Cleans what another server answered before it is stored.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Support;

defined( 'ABSPATH' ) || exit;

/**
 * For answers of EditorialOrbit Cloud and connected sites that are kept as nested lists. Each
 * caller picks the parts it needs first; this cleans every value of those parts by its kind.
 * Never for data that must stay byte for byte (signatures, encrypted blobs, JSON to decode).
 */
final class RemoteData {

	/**
	 * Clean a decoded JSON value: text as plain text, addresses as URLs, slugs as slugs, numbers
	 * and booleans as they are, anything else dropped.
	 *
	 * @param mixed      $value Value.
	 * @param int        $depth Levels of nesting kept.
	 * @param string|int $name  The value's key.
	 * @return mixed
	 */
	public static function clean( $value, int $depth = 6, string|int $name = '' ) {
		if ( is_array( $value ) ) {
			if ( $depth <= 0 ) {
				return array();
			}
			$out = array();
			foreach ( $value as $key => $item ) {
				$key = is_int( $key ) ? $key : (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', $key );
				if ( '' !== $key ) {
					$out[ $key ] = self::clean( $item, $depth - 1, $key );
				}
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			if ( 1 === preg_match( '#^https?://#i', $value ) ) {
				return esc_url_raw( $value, array( 'http', 'https' ) );
			}
			// A slug may hold percent-encoded letters (Bengali, Arabic…), which plain text loses.
			return 'slug' === $name ? sanitize_title( $value ) : self::text( $value );
		}

		return is_int( $value ) || is_float( $value ) || is_bool( $value ) ? $value : null;
	}

	/**
	 * Plain text on one line, cut at a length.
	 *
	 * @param mixed $value  Value.
	 * @param int   $length Most characters.
	 */
	public static function text( $value, int $length = 2000 ): string {
		return is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, $length ) : '';
	}

	/**
	 * A list of records, each cleaned.
	 *
	 * @param mixed $value List.
	 * @return list<array<string, mixed>>
	 */
	public static function records( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			if ( is_array( $item ) ) {
				$out[] = (array) self::clean( $item );
			}
		}

		return $out;
	}
}
