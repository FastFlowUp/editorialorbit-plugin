<?php
/**
 * `state`, `nonce` and the PKCE verifier of an OpenID Connect sign-in in progress.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Modules\Sso\Connections\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * The record lives server-side in a 10-minute transient keyed by `sha256(state)`; the browser
 * gets the same hash in the cookie `eorb_sso_b` (HttpOnly, SameSite=Lax), so a `state` only
 * works in the browser that started the sign-in (login CSRF, sso.md §6). Records are single
 * use: taking one deletes it, whether or not the cookie matches.
 */
class StateStore {

	public const TTL    = 600;
	public const COOKIE = 'eorb_sso_b';
	private const KEY   = 'eorb_sso_st_';

	/**
	 * Start a sign-in.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $relay      RelayState payload (`c`, `r`, `t`).
	 * @return array{state: string, nonce: string, verifier: string, challenge: string}
	 */
	public function create( Connection $connection, array $relay ): array {
		$state    = Jwt::b64_encode( random_bytes( 32 ) );
		$nonce    = Jwt::b64_encode( random_bytes( 16 ) );
		$verifier = Jwt::b64_encode( random_bytes( 32 ) );
		$hash     = hash( 'sha256', $state );

		set_transient(
			self::KEY . $hash,
			array(
				'connection_id' => $connection->id(),
				'scope'         => $connection->scope(),
				'nonce'         => $nonce,
				'verifier'      => $verifier,
				'relay'         => $relay,
			),
			self::TTL
		);
		$this->set_cookie( $hash, time() + self::TTL );

		return array(
			'state'     => $state,
			'nonce'     => $nonce,
			'verifier'  => $verifier,
			'challenge' => Jwt::b64_encode( hash( 'sha256', $verifier, true ) ),
		);
	}

	/**
	 * Take the record for a `state` returned by the provider; null when unknown, used,
	 * expired or started in another browser.
	 *
	 * @param string $state  `state` from the callback.
	 * @param string $cookie The `eorb_sso_b` cookie.
	 * @return array{connection_id: int, scope: string, nonce: string, verifier: string, relay: array<string, mixed>}|null
	 */
	public function take( string $state, string $cookie ): ?array {
		if ( '' === $state || strlen( $state ) > 128 ) {
			return null;
		}
		$hash   = hash( 'sha256', $state );
		$record = get_transient( self::KEY . $hash );
		delete_transient( self::KEY . $hash );
		$this->set_cookie( '', time() - HOUR_IN_SECONDS );
		if ( ! is_array( $record ) || '' === $cookie || ! hash_equals( $hash, $cookie ) ) {
			return null;
		}

		return array(
			'connection_id' => (int) ( $record['connection_id'] ?? 0 ),
			'scope'         => (string) ( $record['scope'] ?? 'site' ),
			'nonce'         => (string) ( $record['nonce'] ?? '' ),
			'verifier'      => (string) ( $record['verifier'] ?? '' ),
			'relay'         => is_array( $record['relay'] ?? null ) ? $record['relay'] : array(),
		);
	}

	/**
	 * Set (or clear) the browser cookie. Also updates `$_COOKIE` for the rest of this request.
	 *
	 * @param string $value   Value ('' clears).
	 * @param int    $expires Expiry.
	 */
	protected function set_cookie( string $value, int $expires ): void {
		if ( '' === $value ) {
			unset( $_COOKIE[ self::COOKIE ] );
		} else {
			$_COOKIE[ self::COOKIE ] = $value;
		}
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'SITECOOKIEPATH' ) && '' !== SITECOOKIEPATH ? SITECOOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
}
