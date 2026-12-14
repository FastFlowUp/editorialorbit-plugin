<?php
/**
 * Tokens and hashes for links, previews and secrets.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Random tokens and timing-safe comparisons.
 */
final class Hash {

	/**
	 * A URL-safe random token, hex-encoded.
	 *
	 * @param int $bytes Random bytes before encoding (at least 16).
	 */
	public static function token( int $bytes = 32 ): string {
		return bin2hex( random_bytes( max( 16, $bytes ) ) );
	}

	/**
	 * Hash a token for storage, so the database never holds the token itself.
	 *
	 * @param string $token Token to hash.
	 */
	public static function for_storage( string $token ): string {
		return hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
	}

	/**
	 * Check a token against a stored hash in constant time.
	 *
	 * @param string $token  Token presented.
	 * @param string $stored Hash from for_storage().
	 */
	public static function matches( string $token, string $stored ): bool {
		return hash_equals( $stored, self::for_storage( $token ) );
	}
}
