<?php
/**
 * The provider's signing keys (JWKS), cached for 24 hours.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

defined( 'ABSPATH' ) || exit;

/**
 * Keys are cached per `jwks_uri`. A token signed with a key we don't know triggers one
 * re-read of the JWKS; the same unknown `kid` can't trigger another for 5 minutes, so a flood
 * of forged tokens can't make us hammer the provider (EO-SSO-003, TC-SSO-003c).
 */
class JwksCache {

	public const TTL         = DAY_IN_SECONDS;
	public const REFETCH_GAP = 5 * MINUTE_IN_SECONDS;

	/**
	 * HTTP client.
	 *
	 * @var Http|null
	 */
	private ?Http $http;

	/**
	 * Build.
	 *
	 * @param Http|null $http HTTP client.
	 */
	public function __construct( ?Http $http = null ) {
		$this->http = $http;
	}

	/**
	 * The JWK for a `kid` (or the only key when the token has no `kid`), or null.
	 *
	 * @param string      $jwks_uri JWKS address.
	 * @param string|null $kid      Key ID from the token header.
	 * @return array<string, mixed>|null
	 */
	public function key( string $jwks_uri, ?string $kid ): ?array {
		$keys  = $this->load( self::cache_key( $jwks_uri ) );
		$fresh = null === $keys;
		if ( $fresh ) {
			$keys = $this->refresh( $jwks_uri );
		}
		$found = self::pick( $keys ?? array(), $kid );
		if ( null !== $found || $fresh ) {
			return $found;
		}

		// Unknown key: re-read once per kid per 5 minutes (the provider may have rotated).
		$gap_key = self::cache_key( $jwks_uri . '|' . (string) $kid ) . '_rf';
		if ( null !== $this->load( $gap_key ) ) {
			return null;
		}
		$this->save( $gap_key, array( 1 ), self::REFETCH_GAP );

		return self::pick( $this->refresh( $jwks_uri ) ?? array(), $kid );
	}

	/**
	 * Read the JWKS and cache it.
	 *
	 * @param string $jwks_uri Address.
	 * @return list<array<string, mixed>>|null
	 */
	public function refresh( string $jwks_uri ): ?array {
		$doc = $this->fetch( $jwks_uri );
		if ( null === $doc || ! isset( $doc['keys'] ) || ! is_array( $doc['keys'] ) ) {
			return null;
		}
		$keys = array();
		foreach ( $doc['keys'] as $jwk ) {
			$clean = is_array( $jwk ) && 'enc' !== ( $jwk['use'] ?? 'sig' ) ? self::clean( $jwk ) : null;
			if ( null !== $clean ) {
				$keys[] = $clean;
			}
		}
		$this->save( self::cache_key( $jwks_uri ), $keys, self::TTL );

		return $keys;
	}

	/**
	 * The public-key fields of a JWK, each checked against its own alphabet, or null when one is
	 * wrong. Key material is base64url (RFC 7518), so a pattern checks it without changing it.
	 *
	 * @param array<mixed> $jwk Key from the provider.
	 * @return array<string, string>|null
	 */
	private static function clean( array $jwk ): ?array {
		$out = array();
		foreach ( array(
			'kty' => '/^[A-Za-z]{2,8}$/D',
			'use' => '/^[a-z]{1,8}$/D',
			'alg' => '/^[A-Za-z0-9+-]{2,20}$/D',
			'crv' => '/^[A-Za-z0-9-]{2,20}$/D',
			'kid' => '/^[\x21-\x7E]{1,255}$/D',
			'n'   => '/^[A-Za-z0-9_=-]{1,2048}$/D',
			'e'   => '/^[A-Za-z0-9_=-]{1,64}$/D',
			'x'   => '/^[A-Za-z0-9_=-]{1,256}$/D',
			'y'   => '/^[A-Za-z0-9_=-]{1,256}$/D',
		) as $field => $pattern ) {
			if ( ! isset( $jwk[ $field ] ) ) {
				continue;
			}
			if ( ! is_string( $jwk[ $field ] ) || 1 !== preg_match( $pattern, $jwk[ $field ] ) ) {
				return null;
			}
			$out[ $field ] = $jwk[ $field ];
		}

		return isset( $out['kty'] ) ? $out : null;
	}

	/**
	 * Pick a key.
	 *
	 * @param array<int, array<string, mixed>> $keys Keys.
	 * @param string|null                      $kid  Key ID.
	 * @return array<string, mixed>|null
	 */
	private static function pick( array $keys, ?string $kid ): ?array {
		if ( null === $kid || '' === $kid ) {
			return 1 === count( $keys ) ? $keys[0] : null;
		}
		foreach ( $keys as $jwk ) {
			if ( isset( $jwk['kid'] ) && $kid === $jwk['kid'] ) {
				return $jwk;
			}
		}

		return null;
	}

	/**
	 * Transient key.
	 *
	 * @param string $seed Seed.
	 */
	private static function cache_key( string $seed ): string {
		return 'eorb_sso_jwks_' . md5( $seed );
	}

	/**
	 * Fetch a document (overridden in unit tests).
	 *
	 * @param string $url Address.
	 * @return array<mixed>|null
	 */
	protected function fetch( string $url ): ?array {
		return ( $this->http ?? new Http() )->get_json( $url );
	}

	/**
	 * Read a cached value (overridden in unit tests).
	 *
	 * @param string $key Key.
	 * @return array<mixed>|null
	 */
	protected function load( string $key ): ?array {
		$value = get_transient( $key );

		return is_array( $value ) ? $value : null;
	}

	/**
	 * Cache a value (overridden in unit tests).
	 *
	 * @param string       $key   Key.
	 * @param array<mixed> $value Value.
	 * @param int          $ttl   Seconds.
	 */
	protected function save( string $key, array $value, int $ttl ): void {
		set_transient( $key, $value, $ttl );
	}
}
