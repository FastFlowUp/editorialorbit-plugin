<?php
/**
 * JSON that fails loudly.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Support;

use JsonException;

defined( 'ABSPATH' ) || exit;

/**
 * Encode and decode with exceptions instead of silent nulls.
 */
final class Json {

	/**
	 * Encode a value.
	 *
	 * @param mixed $value Value to encode.
	 * @throws JsonException When it can't be encoded.
	 */
	public static function encode( $value ): string {
		return (string) json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() can't throw.
	}

	/**
	 * Decode to arrays.
	 *
	 * @param string $json JSON text.
	 * @return mixed
	 * @throws JsonException When it isn't valid JSON.
	 */
	public static function decode( string $json ) {
		return json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Decode, returning a fallback instead of throwing. For stored columns that may be empty.
	 *
	 * @param string|null $json     JSON text.
	 * @param mixed       $fallback Returned for empty or invalid JSON.
	 * @return mixed
	 */
	public static function decode_or( ?string $json, $fallback ) {
		if ( null === $json || '' === $json ) {
			return $fallback;
		}

		try {
			return self::decode( $json );
		} catch ( JsonException $e ) {
			return $fallback;
		}
	}
}
