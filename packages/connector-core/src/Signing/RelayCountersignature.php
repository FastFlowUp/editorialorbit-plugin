<?php
/**
 * The publishing relay's countersignature (connector-protocol.md §4.1, cloud.md §10.3; R431).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

use EditorialOrbit\ConnectorCore\Crypto\Base64Url;

defined( 'ABSPATH' ) || exit;

/**
 * EO1 signatures go stale after 300 s, so EditorialOrbit Cloud's relay forwards the main site's
 * signed request unchanged and adds four headers, signed by the cloud key over
 *
 *   EO1RELAY\n{delivery id}\n{METHOD}\n{path}\n{original X-EO-Nonce}\n{relay timestamp}\n{relay nonce}\n{X-EO-Content-SHA256}
 *
 * A site connected to the cloud (it pinned the cloud key) accepts the main site's signature up to
 * 25 hours old when this countersignature verifies and its own timestamp is within 300 s. Every
 * other check (key, body hash, signature, nonce) is unchanged; the relay nonce is remembered too.
 * The TypeScript port is `cloud/api/src/relay-sign.ts`; both run `tests/vectors/relay.json`.
 */
final class RelayCountersignature {

	public const TAG       = 'EO1RELAY';
	public const MAX_AGE   = 90000;
	public const ID        = 'X-EO-Relay-Id';
	public const TIMESTAMP = 'X-EO-Relay-Timestamp';
	public const NONCE     = 'X-EO-Relay-Nonce';
	public const SIGNATURE = 'X-EO-Relay-Signature';

	/**
	 * The string the cloud signs.
	 *
	 * @param string $delivery_id    Delivery ID.
	 * @param string $method         HTTP method.
	 * @param string $path           REST route.
	 * @param string $original_nonce The main site's `X-EO-Nonce`.
	 * @param string $timestamp      Relay timestamp.
	 * @param string $nonce          Relay nonce.
	 * @param string $content_sha256 `X-EO-Content-SHA256`.
	 */
	public static function canonical( string $delivery_id, string $method, string $path, string $original_nonce, string $timestamp, string $nonce, string $content_sha256 ): string {
		return implode( "\n", array( self::TAG, $delivery_id, strtoupper( $method ), $path, $original_nonce, $timestamp, $nonce, $content_sha256 ) );
	}

	/**
	 * The four headers for one delivery attempt (the cloud's side; used here for vectors and tests).
	 *
	 * @param string               $secret_key  64-byte secret key.
	 * @param string               $delivery_id Delivery ID.
	 * @param string               $method      HTTP method.
	 * @param string               $path        REST route.
	 * @param array<string, mixed> $headers     The main site's signed headers.
	 * @param int                  $timestamp   Relay timestamp.
	 * @param string               $nonce       Relay nonce.
	 * @return array<string, string>
	 */
	public static function sign( string $secret_key, string $delivery_id, string $method, string $path, array $headers, int $timestamp, string $nonce ): array {
		$canonical = self::canonical( $delivery_id, $method, $path, (string) Headers::get( $headers, Headers::NONCE ), (string) $timestamp, $nonce, (string) Headers::get( $headers, Headers::CONTENT ) );

		return array(
			self::ID        => $delivery_id,
			self::TIMESTAMP => (string) $timestamp,
			self::NONCE     => $nonce,
			self::SIGNATURE => Signer::signature( $canonical, $secret_key ),
		);
	}

	/**
	 * Whether a request carries relay headers at all.
	 *
	 * @param array<mixed> $headers Request headers.
	 */
	public static function present( array $headers ): bool {
		return null !== Headers::get( $headers, self::SIGNATURE );
	}

	/**
	 * Check the countersignature: the relay nonce on success, else the refusal.
	 *
	 * @param string       $method     HTTP method.
	 * @param string       $path       REST route.
	 * @param array<mixed> $headers    Request headers.
	 * @param string|array $cloud_keys The pinned cloud public key (32 bytes), or the pinned keys
	 *                                 during a key rotation (any of them may countersign).
	 * @param int          $now        Unix time.
	 * @phpstan-param string|array<string> $cloud_keys
	 */
	public static function verify( string $method, string $path, array $headers, string|array $cloud_keys, int $now ): string|SignatureError {
		$id        = Headers::get( $headers, self::ID );
		$timestamp = Headers::get( $headers, self::TIMESTAMP );
		$nonce     = Headers::get( $headers, self::NONCE );
		$signature = Headers::get( $headers, self::SIGNATURE );
		$original  = Headers::get( $headers, Headers::NONCE );
		$content   = Headers::get( $headers, Headers::CONTENT );
		$signed_at = Headers::get( $headers, Headers::TIMESTAMP );
		if ( null === $id || null === $timestamp || null === $nonce || null === $signature || null === $original || null === $content || null === $signed_at
			|| 1 !== preg_match( '/^[0-9]{1,12}$/', $timestamp ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce ) || 1 !== preg_match( '/^[A-Za-z0-9-]{1,64}$/', $id ) ) {
			return SignatureError::stale();
		}
		$keys = array_values( array_filter( (array) $cloud_keys, static fn( $k ): bool => is_string( $k ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $k ) ) );
		if ( array() === $keys ) {
			return SignatureError::stale();
		}
		if ( abs( $now - (int) $timestamp ) > Verifier::MAX_SKEW ) {
			return SignatureError::stale();
		}
		// The main site's own signature: not from the future, and no older than 25 hours.
		if ( (int) $signed_at - $now > Verifier::MAX_SKEW || $now - (int) $signed_at > self::MAX_AGE ) {
			return SignatureError::stale();
		}
		$raw = Base64Url::decode( $signature );
		if ( null === $raw || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $raw ) ) {
			return SignatureError::signature( 'The relay signature is malformed.' );
		}
		$canonical = self::canonical( $id, $method, $path, $original, $timestamp, $nonce, $content );
		foreach ( $keys as $key ) {
			if ( sodium_crypto_sign_verify_detached( $raw, $canonical, $key ) ) {
				return $nonce;
			}
		}

		return SignatureError::signature( 'The relay signature is not valid.' );
	}
}
