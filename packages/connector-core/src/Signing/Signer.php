<?php
/**
 * Signs requests and responses (connector-protocol.md §4).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

use Closure;
use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Version;

defined( 'ABSPATH' ) || exit;

/**
 * Produces the six `X-EO-*` headers: protocol, the signer's key ID, Unix timestamp, 16 random
 * bytes of nonce (base64url), the body's hex SHA-256 and the base64url Ed25519 signature of the
 * canonical string (Canonical). Clock and nonce source are injectable for the test vectors.
 */
final class Signer {

	/**
	 * Signing key pair.
	 *
	 * @var KeyPair
	 */
	private KeyPair $keys;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * New nonce.
	 *
	 * @var Closure(): string
	 */
	private Closure $nonces;

	/**
	 * Build a signer.
	 *
	 * @param KeyPair      $keys   The sender's key pair.
	 * @param Closure|null $clock  Returns Unix time; `time()` when null.
	 * @param Closure|null $nonces Returns a nonce; 16 random bytes, base64url, when null.
	 * @phpstan-param (Closure(): int)|null $clock
	 * @phpstan-param (Closure(): string)|null $nonces
	 */
	public function __construct( KeyPair $keys, ?Closure $clock = null, ?Closure $nonces = null ) {
		$this->keys   = $keys;
		$this->clock  = $clock ?? static fn(): int => time();
		$this->nonces = $nonces ?? static fn(): string => Base64Url::encode( random_bytes( 16 ) );
	}

	/**
	 * The signer's key ID.
	 */
	public function key_id(): string {
		return $this->keys->id();
	}

	/**
	 * Headers for a request.
	 *
	 * @param string       $method HTTP method.
	 * @param string       $path   REST route.
	 * @param array<mixed> $query  Query parameters.
	 * @param string       $body   Raw body ("" for none).
	 * @param string|null  $environment      The sender's environment for `X-EO-Environment`; null sends none.
	 * @param bool         $sign_environment Whether the receiver advertises `features: ["env"]`, so the header is signed
	 *                                       (`env:` line); an older receiver gets it unsigned (TC-HUB-019h).
	 * @return array<string, string>
	 */
	public function sign_request( string $method, string $path, array $query, string $body, ?string $environment = null, bool $sign_environment = true ): array {
		$timestamp = (string) ( $this->clock )();
		$nonce     = ( $this->nonces )();
		$hash      = Canonical::body_hash( $body );
		$canonical = Canonical::request( $method, $path, Canonical::query( $query ), $timestamp, $nonce, $hash, null !== $environment && $sign_environment ? $environment : null );

		$headers = $this->headers( $timestamp, $nonce, $hash, $canonical );
		if ( null !== $environment ) {
			$headers[ Headers::ENVIRONMENT ] = $environment;
		}

		return $headers;
	}

	/**
	 * Headers for a response.
	 *
	 * @param int    $status        HTTP status.
	 * @param string $path          The request's REST route.
	 * @param string $request_nonce The request's nonce.
	 * @param string $body          Raw response body.
	 * @return array<string, string>
	 */
	public function sign_response( int $status, string $path, string $request_nonce, string $body ): array {
		$timestamp = (string) ( $this->clock )();
		$nonce     = ( $this->nonces )();
		$hash      = Canonical::body_hash( $body );
		$canonical = Canonical::response( $status, $path, $request_nonce, $timestamp, $nonce, $hash );

		return $this->headers( $timestamp, $nonce, $hash, $canonical );
	}

	/**
	 * Base64url Ed25519 signature of a canonical string.
	 *
	 * @param string $canonical  Canonical string.
	 * @param string $secret_key 64-byte secret key.
	 */
	public static function signature( string $canonical, string $secret_key ): string {
		if ( '' === $secret_key ) {
			return '';
		}

		return Base64Url::encode( sodium_crypto_sign_detached( $canonical, $secret_key ) );
	}

	/**
	 * The header set.
	 *
	 * @param string $timestamp Timestamp.
	 * @param string $nonce     Nonce.
	 * @param string $hash      Body hash.
	 * @param string $canonical Canonical string.
	 * @return array<string, string>
	 */
	private function headers( string $timestamp, string $nonce, string $hash, string $canonical ): array {
		return array(
			Headers::PROTOCOL  => (string) Version::PROTOCOL_MAX,
			Headers::KEY_ID    => $this->keys->id(),
			Headers::TIMESTAMP => $timestamp,
			Headers::NONCE     => $nonce,
			Headers::CONTENT   => $hash,
			Headers::SIGNATURE => self::signature( $canonical, $this->keys->secret_key ),
		);
	}
}
