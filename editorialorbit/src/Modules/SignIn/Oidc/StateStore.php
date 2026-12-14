<?php
/**
 * Provider sign-in state: `state`, `nonce` and the PKCE verifier (auth.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Oidc;

use EditorialOrbit\Modules\SignIn\Support\Cookies;

defined( 'ABSPATH' ) || exit;

/**
 * State is 32 random bytes; the transient `eorb_auth_st_{sha256(state)}` keeps `{provider, intent,
 * nonce, verifier, redirect_to, extra}` for 10 minutes, and cookie `eorb_auth_b` = sha256(state)
 * binds it to the browser that started (login CSRF). Taking it deletes it (single use).
 */
class StateStore {

	/**
	 * Lifetime (seconds).
	 */
	public const TTL = 600;

	/**
	 * Browser-binding cookie.
	 */
	public const COOKIE = 'eorb_auth_b';

	/**
	 * Transient prefix.
	 */
	private const PREFIX = 'eorb_auth_st_';

	/**
	 * Store a new state.
	 *
	 * @param string               $provider    `google` or `microsoft`.
	 * @param string               $intent      `sign_in`, `invite` or `link`.
	 * @param string               $redirect_to Afterwards.
	 * @param array<string, mixed> $extra       Intent data (invite key and user, linking user).
	 * @return array{state: string, nonce: string, verifier: string, challenge: string}
	 */
	public function create( string $provider, string $intent, string $redirect_to, array $extra = array() ): array {
		$state    = self::random();
		$nonce    = self::random();
		$verifier = self::random() . self::random();

		set_transient(
			self::PREFIX . hash( 'sha256', $state ),
			array(
				'provider'    => $provider,
				'intent'      => $intent,
				'nonce'       => $nonce,
				'verifier'    => $verifier,
				'redirect_to' => $redirect_to,
				'extra'       => $extra,
			),
			self::TTL
		);
		Cookies::set( self::COOKIE, hash( 'sha256', $state ), time() + self::TTL, 'Lax' );

		return array(
			'state'     => $state,
			'nonce'     => $nonce,
			'verifier'  => $verifier,
			'challenge' => self::b64( hash( 'sha256', $verifier, true ) ),
		);
	}

	/**
	 * Take a state once; null when unknown, used, expired or from another browser.
	 *
	 * @param string $state  `state` from the return.
	 * @param string $cookie The browser's `eorb_auth_b`.
	 * @return array{provider: string, intent: string, nonce: string, verifier: string, redirect_to: string, extra: array<string, mixed>}|null
	 */
	public function take( string $state, string $cookie ): ?array {
		if ( '' === $state || strlen( $state ) > 200 ) {
			return null;
		}
		$key  = self::PREFIX . hash( 'sha256', $state );
		$data = get_transient( $key );
		delete_transient( $key );
		Cookies::clear( self::COOKIE );

		if ( ! is_array( $data ) || '' === $cookie || ! hash_equals( hash( 'sha256', $state ), $cookie ) ) {
			return null;
		}

		return array(
			'provider'    => (string) ( $data['provider'] ?? '' ),
			'intent'      => (string) ( $data['intent'] ?? 'sign_in' ),
			'nonce'       => (string) ( $data['nonce'] ?? '' ),
			'verifier'    => (string) ( $data['verifier'] ?? '' ),
			'redirect_to' => (string) ( $data['redirect_to'] ?? '' ),
			'extra'       => isset( $data['extra'] ) && is_array( $data['extra'] ) ? $data['extra'] : array(),
		);
	}

	/**
	 * 32 random bytes as base64url.
	 */
	private static function random(): string {
		return self::b64( random_bytes( 32 ) );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw Bytes.
	 */
	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- random values and the PKCE challenge.
	}
}
