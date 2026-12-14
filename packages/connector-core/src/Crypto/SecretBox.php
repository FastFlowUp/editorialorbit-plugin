<?php
/**
 * Encryption of stored secrets (security.md §2 "Key encryption").
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * XSalsa20-Poly1305 (`sodium_crypto_secretbox`) with the key the full plugin's
 * `Core\Security\Crypto` uses, so a value one writes the other can read:
 * `EORB_ENCRYPTION_KEY` (base64 of 32 bytes) when set, else
 * `hash_hkdf( 'sha256', AUTH_KEY . SECURE_AUTH_KEY . AUTH_SALT . SECURE_AUTH_SALT, 32,
 * 'editorialorbit/secrets/v1', LOGGED_IN_SALT )`. Stored form `eo1:{kid}:{base64(nonce . box)}`,
 * `kid` = first 8 hex characters of `sha256( key )`. A wrong key or a changed value decrypts to
 * null; callers fail safe (the pairing then reads as unpaired).
 */
final class SecretBox {

	public const PREFIX = 'eo1';

	private const INFO = 'editorialorbit/secrets/v1';

	private const WEAK = 'put your unique phrase here';

	/**
	 * 32-byte key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Use a raw 32-byte key.
	 *
	 * @param string $key Key.
	 */
	public function __construct( string $key ) {
		$this->key = 32 === strlen( $key ) ? $key : hash( 'sha256', $key, true );
	}

	/**
	 * The site's box, or null when the salts are weak and no `EORB_ENCRYPTION_KEY` is set
	 * ("Set unique WordPress salts or EORB_ENCRYPTION_KEY first").
	 */
	public static function from_wordpress(): ?self {
		if ( defined( 'EORB_ENCRYPTION_KEY' ) && is_string( constant( 'EORB_ENCRYPTION_KEY' ) ) && '' !== constant( 'EORB_ENCRYPTION_KEY' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the constant is documented as base64.
			$raw = base64_decode( (string) constant( 'EORB_ENCRYPTION_KEY' ), true );
			if ( false !== $raw && '' !== $raw ) {
				return new self( 32 === strlen( $raw ) ? $raw : hash_hkdf( 'sha256', $raw, 32, self::INFO ) );
			}
		}

		$parts = array();
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT' ) as $name ) {
			$value = defined( $name ) ? constant( $name ) : '';
			if ( ! is_string( $value ) || '' === $value || self::WEAK === $value ) {
				return null;
			}
			$parts[ $name ] = $value;
		}

		$ikm = $parts['AUTH_KEY'] . $parts['SECURE_AUTH_KEY'] . $parts['AUTH_SALT'] . $parts['SECURE_AUTH_SALT'];

		return new self( hash_hkdf( 'sha256', $ikm, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::INFO, $parts['LOGGED_IN_SALT'] ) );
	}

	/**
	 * Key ID (first 8 hex characters of the key's SHA-256).
	 */
	public function kid(): string {
		return substr( hash( 'sha256', $this->key ), 0, 8 );
	}

	/**
	 * Encrypt a value.
	 *
	 * @param string $plain Secret.
	 */
	public function encrypt( string $plain ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, $this->key );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage encoding of ciphertext.
		return self::PREFIX . ':' . $this->kid() . ':' . base64_encode( $nonce . $box );
	}

	/**
	 * Decrypt a stored value; null for another key, a changed value or a wrong format.
	 *
	 * @param string $stored `eo1:{kid}:{base64}`.
	 */
	public function decrypt( string $stored ): ?string {
		$parts = explode( ':', $stored, 3 );
		if ( 3 !== count( $parts ) || self::PREFIX !== $parts[0] || ! hash_equals( $this->kid(), $parts[1] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage encoding of ciphertext.
		$raw = base64_decode( $parts[2], true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key );

		return false === $plain ? null : $plain;
	}
}
