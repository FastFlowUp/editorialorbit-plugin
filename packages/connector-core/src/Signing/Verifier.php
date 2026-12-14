<?php
/**
 * Verifies signed requests and responses (connector-protocol.md §4).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

use Closure;
use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Version;

defined( 'ABSPATH' ) || exit;

/**
 * Request checks, in order:
 *  0. All six `X-EO-*` headers present and well formed, else `401 eorb_connector_signature`;
 *     protocol within `{min, max}`, else `400 eorb_protocol_unsupported`.
 *  1. Known `key_id` (the resolver returns its public key), else `401 eorb_connector_unpaired`.
 *  2. `|now − timestamp| ≤ 300` s, else `401 eorb_connector_stale`.
 *  3. Nonce not accepted in the last 600 s, else `401 eorb_connector_replay`.
 *  4. Body hash matches and the Ed25519 signature verifies, else `401 eorb_connector_signature`;
 *     only then is the nonce remembered.
 * Running the route as the acts-as user (step 5) is the REST layer's job (Rest\RequestVerifier).
 *
 * Relayed requests (R431, R612): with a relay key (the cloud key a site pinned when it connected
 * to EditorialOrbit Cloud), step 2 also passes a main-site timestamp up to 25 hours old when the
 * request carries a valid relay countersignature (RelayCountersignature); the relay nonce is then
 * checked and remembered like the request nonce.
 */
final class Verifier {

	public const MAX_SKEW = 300;

	/**
	 * Key ID => 32-byte public key, or null when unknown.
	 *
	 * @var Closure(string): ?string
	 */
	private Closure $keys;

	/**
	 * Replay cache.
	 *
	 * @var NonceStore
	 */
	private NonceStore $nonces;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Returns the relay's public key (32 bytes), or the list of keys during a rotation, or null
	 * when relayed requests aren't accepted.
	 *
	 * @var Closure(): (string|array<string>|null)
	 */
	private Closure $relay_key;

	/**
	 * Build a verifier.
	 *
	 * @param Closure      $keys      Key ID => public key or null.
	 * @param NonceStore   $nonces    Replay cache.
	 * @param Closure|null $clock     Returns Unix time; `time()` when null.
	 * @param Closure|null $relay_key Returns the pinned cloud key(s) for relayed requests, or null.
	 * @phpstan-param Closure(string): ?string $keys
	 * @phpstan-param (Closure(): int)|null $clock
	 * @phpstan-param (Closure(): (string|array<string>|null))|null $relay_key
	 */
	public function __construct( Closure $keys, NonceStore $nonces, ?Closure $clock = null, ?Closure $relay_key = null ) {
		$this->keys      = $keys;
		$this->nonces    = $nonces;
		$this->clock     = $clock ?? static fn(): int => time();
		$this->relay_key = $relay_key ?? static fn(): ?string => null;
	}

	/**
	 * Verify a request.
	 *
	 * @param string       $method  HTTP method.
	 * @param string       $path    REST route.
	 * @param array<mixed> $query   Parsed query parameters.
	 * @param string       $body    Raw body.
	 * @param array<mixed> $headers Request headers.
	 */
	public function verify_request( string $method, string $path, array $query, string $body, array $headers ): Verified|SignatureError {
		$parts = self::parts( $headers );
		if ( $parts instanceof SignatureError ) {
			return $parts;
		}

		$public_key = ( $this->keys )( $parts['key_id'] );
		if ( ! is_string( $public_key ) || '' === $public_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
			return SignatureError::unpaired();
		}

		$relay_nonce = null;
		if ( abs( ( $this->clock )() - (int) $parts['timestamp'] ) > self::MAX_SKEW ) {
			$relay_key = ( $this->relay_key )();
			if ( ( ! is_string( $relay_key ) && ! is_array( $relay_key ) ) || array() === $relay_key || ! RelayCountersignature::present( $headers ) ) {
				return SignatureError::stale();
			}
			$relayed = RelayCountersignature::verify( $method, $path, $headers, $relay_key, ( $this->clock )() );
			if ( $relayed instanceof SignatureError ) {
				return $relayed;
			}
			$relay_nonce = $relayed;
		}

		if ( $this->nonces->seen( $parts['nonce'] ) || ( null !== $relay_nonce && $this->nonces->seen( $relay_nonce ) ) ) {
			return SignatureError::replay();
		}

		if ( ! hash_equals( Canonical::body_hash( $body ), $parts['content'] ) ) {
			return SignatureError::signature( 'The body does not match its hash.' );
		}

		// A sent `X-EO-Environment` is always signed (`env:` line), so it can't be rewritten or dropped.
		$environment = Headers::get( $headers, Headers::ENVIRONMENT );
		if ( null !== $environment && 1 !== preg_match( '/^(production|staging|development|local)$/', $environment ) ) {
			return SignatureError::signature( 'The environment header is malformed.' );
		}

		$canonical = Canonical::request( $method, $path, Canonical::query( $query ), $parts['timestamp'], $parts['nonce'], $parts['content'], $environment );
		if ( ! sodium_crypto_sign_verify_detached( $parts['signature'], $canonical, $public_key ) ) {
			return SignatureError::signature();
		}

		$this->nonces->remember( $parts['nonce'] );
		if ( null !== $relay_nonce ) {
			$this->nonces->remember( $relay_nonce );
		}

		return new Verified( $parts['key_id'], $parts['nonce'], $parts['protocol'], $environment );
	}

	/**
	 * Verify a response against the public key the caller expects (no key lookup, no replay
	 * cache: the request nonce binds it).
	 *
	 * @param int          $status        HTTP status.
	 * @param string       $path          The request's REST route.
	 * @param string       $request_nonce The request's nonce.
	 * @param string       $body          Raw body.
	 * @param array<mixed> $headers       Response headers.
	 * @param string       $public_key    Expected signer's public key.
	 */
	public function verify_response( int $status, string $path, string $request_nonce, string $body, array $headers, string $public_key ): Verified|SignatureError {
		$parts = self::parts( $headers );
		if ( $parts instanceof SignatureError ) {
			return $parts;
		}
		if ( '' === $public_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
			return SignatureError::signature( 'No key to check the answer with.' );
		}

		if ( ! hash_equals( substr( hash( 'sha256', $public_key ), 0, 16 ), $parts['key_id'] ) ) {
			return SignatureError::signature( 'The answer was signed by another key.' );
		}
		if ( abs( ( $this->clock )() - (int) $parts['timestamp'] ) > self::MAX_SKEW ) {
			return SignatureError::stale();
		}
		if ( ! hash_equals( Canonical::body_hash( $body ), $parts['content'] ) ) {
			return SignatureError::signature( 'The body does not match its hash.' );
		}

		$canonical = Canonical::response( $status, $path, $request_nonce, $parts['timestamp'], $parts['nonce'], $parts['content'] );
		if ( ! sodium_crypto_sign_verify_detached( $parts['signature'], $canonical, $public_key ) ) {
			return SignatureError::signature();
		}

		return new Verified( $parts['key_id'], $parts['nonce'], $parts['protocol'] );
	}

	/**
	 * Read and check the six headers.
	 *
	 * @param array<mixed> $headers Headers.
	 * @return array{protocol: int, key_id: string, timestamp: string, nonce: string, content: string, signature: non-empty-string}|SignatureError
	 */
	private static function parts( array $headers ): array|SignatureError {
		$protocol  = Headers::get( $headers, Headers::PROTOCOL );
		$key_id    = Headers::get( $headers, Headers::KEY_ID );
		$timestamp = Headers::get( $headers, Headers::TIMESTAMP );
		$nonce     = Headers::get( $headers, Headers::NONCE );
		$content   = Headers::get( $headers, Headers::CONTENT );
		$signature = Headers::get( $headers, Headers::SIGNATURE );

		if ( null === $protocol || null === $key_id || null === $timestamp || null === $nonce || null === $content || null === $signature ) {
			return SignatureError::signature( 'The request is not signed.' );
		}
		if ( 1 !== preg_match( '/^[0-9]{1,3}$/', $protocol ) ) {
			return SignatureError::signature( 'The protocol header is malformed.' );
		}
		if ( (int) $protocol < Version::PROTOCOL_MIN || (int) $protocol > Version::PROTOCOL_MAX ) {
			return SignatureError::protocol();
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{16}$/', $key_id )
			|| 1 !== preg_match( '/^[0-9]{1,12}$/', $timestamp )
			|| 1 !== preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce )
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/', $content ) ) {
			return SignatureError::signature( 'A signature header is malformed.' );
		}

		$raw_signature = Base64Url::decode( $signature );
		if ( null === $raw_signature || '' === $raw_signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $raw_signature ) ) {
			return SignatureError::signature( 'The signature is malformed.' );
		}

		return array(
			'protocol'  => (int) $protocol,
			'key_id'    => $key_id,
			'timestamp' => $timestamp,
			'nonce'     => $nonce,
			'content'   => $content,
			'signature' => $raw_signature,
		);
	}
}
