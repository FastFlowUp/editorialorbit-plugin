<?php
/**
 * Signed, short-lived state carried through the provider (SAML RelayState, OIDC state record).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Modules\Sso\Support\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * `base64url(json) . '.' . base64url(hmac)` with a key derived from the site's salts
 * (sso.md §6 "Login CSRF"). Payload keys: `c` connection slug, `r` redirect, `n` nonce, `e`
 * expiry (Unix time), `t` test ID (test sign-in), `x` the request ID it answers.
 */
final class RelayState {

	public const TTL = 600;

	/**
	 * Sign a payload; `e` is added when missing.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param int|null             $now     Clock (tests).
	 */
	public static function encode( array $payload, ?int $now = null ): string {
		$payload['e'] ??= ( $now ?? time() ) + self::TTL;
		$payload['n'] ??= bin2hex( random_bytes( 8 ) );
		$body           = self::b64( (string) wp_json_encode( $payload ) );

		return $body . '.' . self::b64( hash_hmac( 'sha256', $body, Keys::derived_key( Keys::INFO_RELAY ), true ) );
	}

	/**
	 * Check and open a value; null when forged, broken or expired.
	 *
	 * @param string   $value Value.
	 * @param int|null $now   Clock (tests).
	 * @return array<string, mixed>|null
	 */
	public static function decode( string $value, ?int $now = null ): ?array {
		$parts = explode( '.', $value );
		if ( 2 !== count( $parts ) || strlen( $value ) > 4096 ) {
			return null;
		}
		$expected = self::b64( hash_hmac( 'sha256', $parts[0], Keys::derived_key( Keys::INFO_RELAY ), true ) );
		if ( ! hash_equals( $expected, $parts[1] ) ) {
			return null;
		}
		$json    = base64_decode( strtr( $parts[0], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- signed state.
		$payload = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $payload ) || (int) ( $payload['e'] ?? 0 ) < ( $now ?? time() ) ) {
			return null;
		}

		return $payload;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw Bytes.
	 */
	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encoding.
	}
}
