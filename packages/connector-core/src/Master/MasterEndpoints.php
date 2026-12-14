<?php
/**
 * The main site's half of pairing and revoke (connector-protocol.md §3).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Master;

use Closure;
use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Pairing\PairingCode;
use EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\ConnectorCore\Signing\Verified;
use EditorialOrbit\ConnectorCore\Signing\Verifier;
use EditorialOrbit\ConnectorCore\Version;

defined( 'ABSPATH' ) || exit;

/**
 * Plain PHP over a MasterStore, so Pro's REST controllers (M2-T34) and the mock main site share it:
 *
 * - `issue_code( $site_id )`: a signed pairing code valid 10 minutes, single use.
 * - `pair_complete( … )`: `POST /connector/v1/pair/complete`. The body carries the site's new public
 *   key and the code's nonce; the request must be signed by that key (proof the site holds it).
 *   Unknown nonce `400 eorb_pairing_invalid`, expired `400 eorb_pairing_expired`, spent
 *   `400 eorb_pairing_used`. Answers `{master_key_id, hub_id, accepted_protocol, min_connector_core}`.
 * - `revoke( … )`: `POST /connector/v1/revoke`, signed by a paired site's key.
 * - `verify_site_request( … )`: the check for any other request a site signs (webhooks).
 * Each method returns `{status, body}`; `sign_response()` gives the answer's headers.
 */
final class MasterEndpoints {

	/**
	 * Storage.
	 *
	 * @var MasterStore
	 */
	private MasterStore $store;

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
	 * Build the endpoints.
	 *
	 * @param MasterStore  $store  Storage.
	 * @param NonceStore   $nonces Replay cache.
	 * @param Closure|null $clock  Returns Unix time.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( MasterStore $store, NonceStore $nonces, ?Closure $clock = null ) {
		$this->store  = $store;
		$this->nonces = $nonces;
		$this->clock  = $clock ?? static fn(): int => time();
	}

	/**
	 * Issue a pairing code for a site row.
	 *
	 * @param mixed $site_id Site row.
	 * @return array{code: string, nonce: string, expires: int}
	 */
	public function issue_code( mixed $site_id ): array {
		$nonce   = Base64Url::encode( random_bytes( 16 ) );
		$expires = ( $this->clock )() + PairingCode::TTL;
		$this->store->add_code( $nonce, $expires, $site_id );

		return array(
			'code'    => PairingCode::create(
				$this->store->master_identity() + array(
					'nonce' => $nonce,
					'exp'   => $expires,
				),
				$this->store->master_keys()
			),
			'nonce'   => $nonce,
			'expires' => $expires,
		);
	}

	/**
	 * Handle `POST /connector/v1/pair/complete`.
	 *
	 * @param string       $route   Route the request came in on.
	 * @param array<mixed> $query   Query parameters.
	 * @param string       $body    Raw body.
	 * @param array<mixed> $headers Headers.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public function pair_complete( string $route, array $query, string $body, array $headers ): array {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return self::error( 'eorb_invalid_payload', 'The body is not JSON.', 400 );
		}
		$errors = Schemas::validate( 'pair-complete', $data );
		if ( array() !== $errors ) {
			return self::error( 'eorb_invalid_payload', 'The pairing request is not valid.', 400, array( 'errors' => $errors ) );
		}

		$hub_pk = Base64Url::decode( (string) $data['hub_pk'] );
		if ( null === $hub_pk || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $hub_pk ) ) {
			return self::error( 'eorb_invalid_payload', 'The public key is not valid.', 400 );
		}

		$key_id   = KeyPair::key_id( $hub_pk );
		$verifier = new Verifier( static fn( string $id ): ?string => $id === $key_id ? $hub_pk : null, $this->nonces, $this->clock );
		$checked  = $verifier->verify_request( 'POST', $route, $query, $body, $headers );
		if ( $checked instanceof SignatureError ) {
			return self::error( $checked->code, $checked->message, $checked->status );
		}

		$code = $this->store->find_code( (string) $data['nonce'] );
		if ( null === $code ) {
			return self::error( 'eorb_pairing_invalid', 'This pairing code is not valid.', 400 );
		}
		if ( $code['used'] ) {
			return self::error( 'eorb_pairing_used', 'This code was already used.', 400 );
		}
		if ( $code['expires'] <= ( $this->clock )() ) {
			return self::error( 'eorb_pairing_expired', 'This code has expired.', 400 );
		}
		if ( ! $this->store->spend_code( (string) $data['nonce'] ) ) {
			return self::error( 'eorb_pairing_used', 'This code was already used.', 400 );
		}

		$accepted = min( Version::PROTOCOL_MAX, (int) $data['protocol'] );
		if ( $accepted < Version::PROTOCOL_MIN ) {
			return self::error( 'eorb_protocol_unsupported', 'This protocol version is not supported.', 400 );
		}

		$hub_id = $this->store->complete_site( $code['site_id'], $data, $hub_pk );

		return array(
			'status' => 200,
			'body'   => array(
				'master_key_id'      => $this->store->master_keys()->id(),
				'hub_id'             => $hub_id,
				'accepted_protocol'  => $accepted,
				'min_connector_core' => $this->store->min_connector_core(),
			),
		);
	}

	/**
	 * Handle `POST /connector/v1/revoke` from a site.
	 *
	 * @param string       $route   Route.
	 * @param array<mixed> $query   Query parameters.
	 * @param string       $body    Raw body.
	 * @param array<mixed> $headers Headers.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public function revoke( string $route, array $query, string $body, array $headers ): array {
		$checked = $this->verify_site_request( 'POST', $route, $query, $body, $headers );
		if ( $checked instanceof SignatureError ) {
			return self::error( $checked->code, $checked->message, $checked->status );
		}

		$data   = json_decode( $body, true );
		$reason = is_array( $data ) && is_string( $data['reason'] ?? null ) ? $data['reason'] : '';
		$this->store->revoke_site( $checked->key_id, $reason );

		return array(
			'status' => 200,
			'body'   => array( 'revoked' => true ),
		);
	}

	/**
	 * Verify any request a paired site signed (webhooks, revoke).
	 *
	 * @param string       $method  Method.
	 * @param string       $route   Route.
	 * @param array<mixed> $query   Query parameters.
	 * @param string       $body    Raw body.
	 * @param array<mixed> $headers Headers.
	 */
	public function verify_site_request( string $method, string $route, array $query, string $body, array $headers ): Verified|SignatureError {
		$store = $this->store;

		return ( new Verifier( static fn( string $id ): ?string => $store->site_key( $id ), $this->nonces, $this->clock ) )
			->verify_request( $method, $route, $query, $body, $headers );
	}

	/**
	 * Headers that sign an answer.
	 *
	 * @param int                  $status  Status.
	 * @param string               $route   Request route.
	 * @param array<mixed>         $headers Request headers (for the nonce).
	 * @param array<string, mixed> $body    Answer body.
	 * @return array<string, string>
	 */
	public function sign_response( int $status, string $route, array $headers, array $body ): array {
		$nonce = Headers::get( $headers, Headers::NONCE ) ?? '';

		return ( new Signer( $this->store->master_keys(), $this->clock ) )->sign_response( $status, $route, $nonce, self::encode( $body ) );
	}

	/**
	 * The exact JSON an answer must carry for its signature to verify.
	 *
	 * @param array<string, mixed> $body Body.
	 */
	public static function encode( array $body ): string {
		return (string) json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- plain PHP shared with the mock main site.
	}

	/**
	 * A WordPress-style error answer.
	 *
	 * @param string               $code    Code.
	 * @param string               $message Message.
	 * @param int                  $status  Status.
	 * @param array<string, mixed> $data    More data.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function error( string $code, string $message, int $status, array $data = array() ): array {
		return array(
			'status' => $status,
			'body'   => array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ) + $data,
			),
		);
	}
}
