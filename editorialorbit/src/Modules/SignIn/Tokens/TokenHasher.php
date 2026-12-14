<?php
/**
 * Makes and hashes the secret keys of invites and sign-in links (auth.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * A key is 32 random bytes as base64url (43 characters); only
 * `hash_hmac( 'sha256', key, K )` is stored, with
 * `K = hash_hkdf( 'sha256', ikm, 32, 'editorialorbit/auth-tokens/v1', LOGGED_IN_SALT )` and the
 * same `ikm` as Crypto (security.md §2). Comparing uses `hash_equals`.
 */
final class TokenHasher {

	/**
	 * HKDF info string.
	 */
	private const INFO = 'editorialorbit/auth-tokens/v1';

	/**
	 * The derived key, built on first use.
	 *
	 * @var string|null
	 */
	private ?string $key = null;

	/**
	 * Input keying material and salt (tests pass their own).
	 *
	 * @var array{ikm: string, salt: string}|null
	 */
	private ?array $material;

	/**
	 * Build the hasher.
	 *
	 * @param array{ikm: string, salt: string}|null $material Input keying material and salt; null reads the WordPress salts.
	 */
	public function __construct( ?array $material = null ) {
		$this->material = $material;
	}

	/**
	 * A new secret key: 32 random bytes, base64url without padding.
	 */
	public function new_key(): string {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url of random bytes for a link.
	}

	/**
	 * Whether a value looks like a key (43 base64url characters).
	 *
	 * @param string $key Value from a link.
	 */
	public static function is_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $key );
	}

	/**
	 * The stored hash of a key (64 hex characters).
	 *
	 * @param string $key Secret key.
	 */
	public function hash( string $key ): string {
		return hash_hmac( 'sha256', $key, $this->key() );
	}

	/**
	 * Whether a key matches a stored hash, in constant time.
	 *
	 * @param string $key    Secret key.
	 * @param string $stored Stored hash.
	 */
	public function matches( string $key, string $stored ): bool {
		return hash_equals( $stored, $this->hash( $key ) );
	}

	/**
	 * The HMAC key.
	 */
	private function key(): string {
		if ( null === $this->key ) {
			$material  = $this->material ?? self::salts();
			$this->key = hash_hkdf( 'sha256', $material['ikm'], 32, self::INFO, $material['salt'] );
		}

		return $this->key;
	}

	/**
	 * `AUTH_KEY . SECURE_AUTH_KEY . AUTH_SALT . SECURE_AUTH_SALT` and `LOGGED_IN_SALT`.
	 *
	 * @return array{ikm: string, salt: string}
	 */
	private static function salts(): array {
		$ikm = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT' ) as $name ) {
			$ikm .= defined( $name ) ? (string) constant( $name ) : '';
		}

		// Without salts (broken installs), fall back to WordPress's own generated salt.
		if ( '' === $ikm ) {
			$ikm = wp_salt( 'auth' );
		}

		return array(
			'ikm'  => $ikm,
			'salt' => defined( 'LOGGED_IN_SALT' ) ? (string) LOGGED_IN_SALT : wp_salt( 'logged_in' ),
		);
	}
}
