<?php
/**
 * Pairing codes (connector-protocol.md §3, EO-HUB-001).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Pairing;

use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Signing\Signer;

defined( 'ABSPATH' ) || exit;

/**
 * `code = base64url( JSON payload ) . "." . base64url( Ed25519 signature of the first part's
 * ASCII bytes, by the main site's secret key )`. Payload keys:
 * `v` (1), `master_id` (UUID), `master_url`, `master_name`, `master_pk` (base64url, 32 bytes),
 * `api` (the main site's REST root, `rest_url()`), `nonce` (base64url, 16 bytes, single use) and
 * `exp` (Unix seconds, issued + 600). The signature is checked with the `master_pk` inside the
 * code: it proves the code wasn't altered (a changed `master_url` fails, TC-HUB-001g), while the
 * single-use nonce is what the main site trusts.
 */
final class PairingCode {

	public const VERSION = 1;

	public const TTL = 600;

	public const MAX_LENGTH = 4096;

	/**
	 * Build a code (main site side, and the mock main site in tests).
	 *
	 * @param array<string, mixed> $payload Payload (`v` defaults to 1; `master_pk` comes from the keys).
	 * @param KeyPair              $keys    The main site's key pair.
	 */
	public static function create( array $payload, KeyPair $keys ): string {
		$payload = array_merge( array( 'v' => self::VERSION ), $payload, array( 'master_pk' => Base64Url::encode( $keys->public_key ) ) );
		$body    = Base64Url::encode( (string) json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- plain PHP (also runs outside WordPress).

		return $body . '.' . Signer::signature( $body, $keys->secret_key );
	}

	/**
	 * Parse and check a code: signature, version, shape. Expiry is checked by the caller
	 * (`is_expired()`), so an expired code can still say whose it was.
	 *
	 * @param string $code Pasted code.
	 * @return array{v: int, master_id: string, master_url: string, master_name: string, master_pk: string, api: string, nonce: string, exp: int}|string The payload (`master_pk` decoded to raw bytes), or an error key: `invalid`, `version`.
	 */
	public static function parse( string $code ): array|string {
		$code = trim( $code );
		if ( '' === $code || strlen( $code ) > self::MAX_LENGTH || 1 !== substr_count( $code, '.' ) ) {
			return 'invalid';
		}

		[ $body, $signature ] = explode( '.', $code );
		$json                 = Base64Url::decode( $body );
		$raw_signature        = Base64Url::decode( $signature );
		if ( null === $json || null === $raw_signature || '' === $raw_signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $raw_signature ) ) {
			return 'invalid';
		}

		$payload = json_decode( $json, true );
		if ( ! is_array( $payload ) ) {
			return 'invalid';
		}

		$public_key = is_string( $payload['master_pk'] ?? null ) ? Base64Url::decode( $payload['master_pk'] ) : null;
		if ( null === $public_key || '' === $public_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
			return 'invalid';
		}
		if ( ! sodium_crypto_sign_verify_detached( $raw_signature, $body, $public_key ) ) {
			return 'invalid';
		}
		if ( self::VERSION !== ( $payload['v'] ?? null ) ) {
			return 'version';
		}

		foreach ( array( 'master_id', 'master_url', 'master_name', 'api', 'nonce' ) as $key ) {
			if ( ! is_string( $payload[ $key ] ?? null ) || '' === $payload[ $key ] ) {
				return 'invalid';
			}
		}
		if ( ! is_int( $payload['exp'] ?? null ) ) {
			return 'invalid';
		}
		if ( 1 !== preg_match( '#^https?://#i', $payload['master_url'] ) || 1 !== preg_match( '#^https?://#i', $payload['api'] ) ) {
			return 'invalid';
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $payload['nonce'] ) || 1 !== preg_match( '/^[A-Za-z0-9-]{8,64}$/', $payload['master_id'] ) ) {
			return 'invalid';
		}

		return array(
			'v'           => self::VERSION,
			'master_id'   => $payload['master_id'],
			'master_url'  => $payload['master_url'],
			'master_name' => mb_substr( $payload['master_name'], 0, 200 ),
			'master_pk'   => $public_key,
			'api'         => $payload['api'],
			'nonce'       => $payload['nonce'],
			'exp'         => $payload['exp'],
		);
	}

	/**
	 * Whether a parsed code has expired.
	 *
	 * @param array{exp: int} $payload Parsed code.
	 * @param int             $now     Unix time.
	 */
	public static function is_expired( array $payload, int $now ): bool {
		return $payload['exp'] <= $now;
	}

	/**
	 * Hash of a code's nonce (what the site remembers to refuse a spent code).
	 *
	 * @param string $nonce Code nonce.
	 */
	public static function nonce_hash( string $nonce ): string {
		return hash( 'sha256', 'eorb-pairing-code|' . $nonce );
	}
}
