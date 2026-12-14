<?php
/**
 * Authenticated encryption for saved secrets (security.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Security;

use Closure;
use SodiumException;

defined( 'ABSPATH' ) || exit;

/**
 * XSalsa20-Poly1305 (`sodium_crypto_secretbox`). The key is `EORB_ENCRYPTION_KEY` (base64 of
 * 32 bytes) or HKDF-SHA256 over the WordPress salts. Stored format
 * `eo1:{kid}:{base64(nonce . ciphertext)}`, `kid` = first 8 hex chars of sha256( key ).
 */
final class Crypto {

	/**
	 * Prefix of every stored value.
	 */
	public const PREFIX = 'eo1:';

	/**
	 * The salt WordPress ships in wp-config-sample.php.
	 */
	private const SAMPLE_SALT = 'put your unique phrase here';

	/**
	 * `fn( string $name ): mixed` reads a constant (null when undefined). Tests swap it.
	 *
	 * @var Closure
	 */
	private Closure $constant;

	/**
	 * Build the service.
	 *
	 * @param Closure|null $constant Constant reader.
	 */
	public function __construct( ?Closure $constant = null ) {
		$this->constant = $constant ?? static fn( string $name ) => defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Whether a value looks like one of ours.
	 *
	 * @param string $value Stored value.
	 */
	public static function is_encrypted( string $value ): bool {
		return str_starts_with( $value, self::PREFIX );
	}

	/**
	 * Whether secrets may be saved: unique salts, or an override key.
	 */
	public function can_encrypt(): bool {
		return null !== $this->key();
	}

	/**
	 * Encrypt a value.
	 *
	 * @param string $plain Plain value.
	 * @throws SecretUnavailable When there is no usable key (weak salts).
	 */
	public function encrypt( string $plain ): string {
		$key = $this->key();
		if ( null === $key ) {
			throw new SecretUnavailable( 'weak_salts' );
		}

		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, $key );
		$kid    = self::kid( $key );
		$this->wipe( $key );

		return self::PREFIX . $kid . ':' . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext in an option.
	}

	/**
	 * Decrypt a stored value.
	 *
	 * @param string $stored Stored value.
	 * @throws SecretUnavailable When the key changed or the value was tampered with.
	 */
	public function decrypt( string $stored ): string {
		$parts = explode( ':', $stored, 3 );
		$key   = $this->key();
		if ( 3 !== count( $parts ) || 'eo1' !== $parts[0] || null === $key || ! hash_equals( self::kid( $key ), $parts[1] ) ) {
			throw new SecretUnavailable( 'key_changed' );
		}

		$raw = base64_decode( $parts[2], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see encrypt().
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			throw new SecretUnavailable( 'corrupt' );
		}

		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		} catch ( SodiumException $e ) {
			$plain = false;
		}
		$this->wipe( $key );

		if ( false === $plain ) {
			throw new SecretUnavailable( 'key_changed' );
		}

		return $plain;
	}

	/**
	 * The current 32-byte key, or null when the salts are weak and there is no override.
	 */
	private function key(): ?string {
		$override = ( $this->constant )( 'EORB_ENCRYPTION_KEY' );
		if ( is_string( $override ) && '' !== $override ) {
			$raw = base64_decode( $override, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- documented constant format.
			$raw = false === $raw ? $override : $raw;
			// 32 bytes as documented; any other length is stretched with SHA-256 rather than refused.
			return SODIUM_CRYPTO_SECRETBOX_KEYBYTES === strlen( $raw ) ? $raw : hash( 'sha256', $raw, true );
		}

		$ikm = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT' ) as $name ) {
			$value = ( $this->constant )( $name );
			if ( ! is_string( $value ) || '' === $value || self::SAMPLE_SALT === $value ) {
				return null;
			}
			if ( 'LOGGED_IN_SALT' !== $name ) {
				$ikm .= $value;
			}
		}

		return hash_hkdf( 'sha256', $ikm, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'editorialorbit/secrets/v1', (string) ( $this->constant )( 'LOGGED_IN_SALT' ) );
	}

	/**
	 * Key ID: first 8 hex chars of sha256( key ).
	 *
	 * @param string $key Key.
	 */
	private static function kid( string $key ): string {
		return substr( hash( 'sha256', $key ), 0, 8 );
	}

	/**
	 * Clear a key from memory where libsodium allows it.
	 *
	 * @param string $key Key.
	 */
	private function wipe( string &$key ): void {
		try {
			sodium_memzero( $key );
		} catch ( SodiumException $e ) {
			$key = '';
		}
	}
}
