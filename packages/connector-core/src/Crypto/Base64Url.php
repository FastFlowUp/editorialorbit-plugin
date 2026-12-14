<?php
/**
 * Base64url without padding (RFC 4648 §5), used for keys, nonces and signatures on the wire.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * Encode and strictly decode base64url. Decoding refuses padding, `+`, `/` and whitespace, so one
 * value has exactly one text form (signatures and keys compare byte for byte).
 */
final class Base64Url {

	/**
	 * Encode bytes.
	 *
	 * @param string $bytes Raw bytes.
	 */
	public static function encode( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- wire encoding of keys and signatures, not obfuscation.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Decode text; null when it isn't canonical base64url.
	 *
	 * @param string $text Encoded text.
	 */
	public static function decode( string $text ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]*$/', $text ) || 1 === strlen( $text ) % 4 ) {
			return null;
		}

		$padded = strtr( $text, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- wire encoding of keys and signatures, not obfuscation.
		$bytes = base64_decode( $padded, true );
		if ( false === $bytes || self::encode( $bytes ) !== $text ) {
			return null;
		}

		return $bytes;
	}
}
