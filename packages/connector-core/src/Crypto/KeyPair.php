<?php
/**
 * Ed25519 key pairs and key IDs (connector-protocol.md §2).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Crypto;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Each side holds one Ed25519 key pair (`sodium_crypto_sign_*`, PHP's ext-sodium or WordPress's
 * bundled sodium_compat). `key_id` = the first 16 hex characters of `sha256( public_key )`.
 */
final class KeyPair {

	/**
	 * 32-byte public key.
	 *
	 * @var non-empty-string
	 */
	public readonly string $public_key;

	/**
	 * 64-byte secret key.
	 *
	 * @var non-empty-string
	 */
	public readonly string $secret_key;

	/**
	 * Wrap raw keys.
	 *
	 * @param string $public_key 32 bytes.
	 * @param string $secret_key 64 bytes.
	 * @throws InvalidArgumentException When a key has the wrong length.
	 */
	public function __construct( string $public_key, string $secret_key ) {
		if ( '' === $public_key || '' === $secret_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret_key ) ) {
			throw new InvalidArgumentException( 'Ed25519 keys have the wrong length.' );
		}
		$this->public_key = $public_key;
		$this->secret_key = $secret_key;
	}

	/**
	 * A new random key pair.
	 */
	public static function generate(): self {
		$pair = sodium_crypto_sign_keypair();

		return new self( sodium_crypto_sign_publickey( $pair ), sodium_crypto_sign_secretkey( $pair ) );
	}

	/**
	 * The key pair of a 32-byte seed (test vectors and the mock main site use fixed seeds).
	 *
	 * @param string $seed 32 bytes.
	 * @throws InvalidArgumentException When the seed has the wrong length.
	 */
	public static function from_seed( string $seed ): self {
		if ( '' === $seed || SODIUM_CRYPTO_SIGN_SEEDBYTES !== strlen( $seed ) ) {
			throw new InvalidArgumentException( 'An Ed25519 seed is 32 bytes.' );
		}
		$pair = sodium_crypto_sign_seed_keypair( $seed );

		return new self( sodium_crypto_sign_publickey( $pair ), sodium_crypto_sign_secretkey( $pair ) );
	}

	/**
	 * The key pair of a stored secret key (the public key is its last 32 bytes).
	 *
	 * @param string $secret_key 64 bytes.
	 * @throws InvalidArgumentException When the key has the wrong length.
	 */
	public static function from_secret_key( string $secret_key ): self {
		if ( '' === $secret_key || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret_key ) ) {
			throw new InvalidArgumentException( 'An Ed25519 secret key is 64 bytes.' );
		}
		return new self( sodium_crypto_sign_publickey_from_secretkey( $secret_key ), $secret_key );
	}

	/**
	 * Key ID of a public key: first 16 hex characters of its SHA-256.
	 *
	 * @param string $public_key 32 bytes.
	 */
	public static function key_id( string $public_key ): string {
		return substr( hash( 'sha256', $public_key ), 0, 16 );
	}

	/**
	 * This pair's key ID.
	 */
	public function id(): string {
		return self::key_id( $this->public_key );
	}
}
