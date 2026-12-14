<?php
/**
 * A main site in memory, for contract and integration tests (TC-HUB shared preconditions).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Mocks\Master;

use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\ConnectorCore\Master\MasterEndpoints;
use EditorialOrbit\ConnectorCore\Master\MasterStore;
use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\ConnectorCore\Signing\Signer;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed Ed25519 key pair (seed `sha256( "editorialorbit-mock-master:" . name )`), fixed
 * `master_id`, every request recorded. It answers the three main-site routes with
 * MasterEndpoints (the code Pro uses), and signs requests to a site. In WordPress, `install()`
 * routes `wp_remote_*` calls aimed at its REST root to it through `pre_http_request`.
 *
 * Switches: `$webhook_status` (answer to webhooks, e.g. 503), `$unreachable` (no answer at all),
 * `$sign_answers` (false sends unsigned answers).
 */
final class MockMaster implements MasterStore {

	/**
	 * Key pair.
	 *
	 * @var KeyPair
	 */
	public KeyPair $keys;

	/**
	 * Identity.
	 *
	 * @var array{master_id: string, master_url: string, master_name: string, api: string}
	 */
	public array $identity;

	/**
	 * Issued codes by nonce.
	 *
	 * @var array<string, array{site_id: mixed, expires: int, used: bool}>
	 */
	public array $codes = array();

	/**
	 * Paired sites by key ID: `{site_id, public_key, site, revoked}`.
	 *
	 * @var array<string, array{site_id: mixed, public_key: string, site: array<string, mixed>, revoked: bool}>
	 */
	public array $sites = array();

	/**
	 * Every request received: `{method, route, query, headers, body, status}`.
	 *
	 * @var list<array{method: string, route: string, query: array<mixed>, headers: array<mixed>, body: string, status: int}>
	 */
	public array $requests = array();

	/**
	 * Webhooks accepted, by event ID (de-duplicated, as the real main site does).
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $webhooks = array();

	/**
	 * Status the webhook route answers.
	 *
	 * @var int
	 */
	public int $webhook_status = 202;

	/**
	 * Whether the main site is down (requests fail without an answer).
	 *
	 * @var bool
	 */
	public bool $unreachable = false;

	/**
	 * Whether answers are signed.
	 *
	 * @var bool
	 */
	public bool $sign_answers = true;

	/**
	 * Lowest connector-core accepted.
	 *
	 * @var string|null
	 */
	public ?string $min_core = '1.0.0';

	/**
	 * Clock.
	 *
	 * @var \Closure(): int
	 */
	public \Closure $clock;

	/**
	 * Endpoints (shared with Pro).
	 *
	 * @var MasterEndpoints
	 */
	private MasterEndpoints $endpoints;

	/**
	 * Build a mock main site.
	 *
	 * @param string $name Short name; `lumen` (default) or `labs` for the second main site.
	 * @param string $url  Address.
	 */
	public function __construct( string $name = 'lumen', string $url = 'https://lumen.test' ) {
		$this->keys      = KeyPair::from_seed( hash( 'sha256', 'editorialorbit-mock-master:' . $name, true ) );
		$this->identity  = array(
			'master_id'   => 'lumen' === $name ? '6f1c0b52-7d0e-4a8e-9b1a-000000000001' : '6f1c0b52-7d0e-4a8e-9b1a-000000000002',
			'master_url'  => $url,
			'master_name' => 'lumen' === $name ? 'Lumen' : 'Lumen Labs',
			'api'         => rtrim( $url, '/' ) . '/wp-json/',
		);
		$this->clock     = static fn(): int => time();
		$this->endpoints = new MasterEndpoints( $this, NonceStore::memory(), fn(): int => ( $this->clock )() );
	}

	/**
	 * Issue a pairing code.
	 *
	 * @param mixed $site_id Site row.
	 */
	public function issue_code( mixed $site_id = 1 ): string {
		return $this->endpoints->issue_code( $site_id )['code'];
	}

	/**
	 * Headers that sign a request to a site.
	 *
	 * @param string       $method Method.
	 * @param string       $route  Route.
	 * @param array<mixed> $query  Query.
	 * @param string       $body   Body.
	 * @param int|null     $at     Unix time to sign at.
	 * @param string|null  $nonce  Nonce to use.
	 * @param string|null  $environment The main site's `X-EO-Environment` (signed).
	 * @return array<string, string>
	 */
	public function sign( string $method, string $route, array $query, string $body, ?int $at = null, ?string $nonce = null, ?string $environment = null ): array {
		$signer = new Signer(
			$this->keys,
			null === $at ? $this->clock : static fn(): int => $at,
			null === $nonce ? null : static fn(): string => $nonce
		);

		return $signer->sign_request( $method, $route, $query, $body, $environment ) + array( Headers::MIN_CONNECTOR_CORE => (string) $this->min_core );
	}

	/**
	 * Handle a request to one of the main site's routes.
	 *
	 * @param string       $method  Method.
	 * @param string       $route   Route.
	 * @param array<mixed> $query   Query.
	 * @param string       $body    Body.
	 * @param array<mixed> $headers Headers.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public function handle( string $method, string $route, array $query, string $body, array $headers ): array {
		switch ( $route ) {
			case Endpoint::MASTER_PAIR_COMPLETE:
				$result = $this->endpoints->pair_complete( $route, $query, $body, $headers );
				break;
			case Endpoint::MASTER_REVOKE:
				$result = $this->endpoints->revoke( $route, $query, $body, $headers );
				break;
			case Endpoint::MASTER_WEBHOOKS:
				$result = $this->webhook( $method, $route, $query, $body, $headers );
				break;
			default:
				$result = array(
					'status' => 404,
					'body'   => array( 'code' => 'rest_no_route' ),
				);
		}

		$this->requests[] = array(
			'method'  => $method,
			'route'   => $route,
			'query'   => $query,
			'headers' => $headers,
			'body'    => $body,
			'status'  => $result['status'],
		);

		$encoded = MasterEndpoints::encode( $result['body'] );
		$signed  = $this->sign_answers ? $this->endpoints->sign_response( $result['status'], $route, $headers, $result['body'] ) : array();

		return array(
			'status'  => $result['status'],
			'headers' => $signed + array( 'content-type' => 'application/json' ),
			'body'    => $encoded,
		);
	}

	/**
	 * Requests received on one route.
	 *
	 * @param string $route Route.
	 * @return list<array{method: string, route: string, query: array<mixed>, headers: array<mixed>, body: string, status: int}>
	 */
	public function requests_to( string $route ): array {
		return array_values( array_filter( $this->requests, static fn( array $r ): bool => $route === $r['route'] ) );
	}

	/**
	 * Route `wp_remote_*` calls to this mock (WordPress only). Returns the filter to remove.
	 */
	public function install(): \Closure {
		$filter = function ( $pre, $args, $url ) {
			$api = $this->identity['api'];
			if ( ! is_string( $url ) || ! str_starts_with( $url, rtrim( $api, '/' ) ) ) {
				return $pre;
			}
			if ( $this->unreachable ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
			}

			$path  = (string) substr( (string) strtok( $url, '?' ), strlen( rtrim( $api, '/' ) ) );
			$query = array();
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$headers = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
			$body    = is_string( $args['body'] ?? null ) ? $args['body'] : '';
			$answer  = $this->handle( (string) ( $args['method'] ?? 'GET' ), $path, $query, $body, $headers );

			return array(
				'headers'  => $answer['headers'],
				'body'     => $answer['body'],
				'response' => array(
					'code'    => $answer['status'],
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $filter, 10, 3 );

		return $filter;
	}

	/**
	 * Webhook route: verify, de-duplicate, record.
	 *
	 * @param string       $method  Method.
	 * @param string       $route   Route.
	 * @param array<mixed> $query   Query.
	 * @param string       $body    Body.
	 * @param array<mixed> $headers Headers.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function webhook( string $method, string $route, array $query, string $body, array $headers ): array {
		$checked = $this->endpoints->verify_site_request( $method, $route, $query, $body, $headers );
		if ( $checked instanceof SignatureError ) {
			return array(
				'status' => $checked->status,
				'body'   => array( 'code' => $checked->code ),
			);
		}
		if ( $this->webhook_status >= 300 ) {
			return array(
				'status' => $this->webhook_status,
				'body'   => array( 'code' => 'unavailable' ),
			);
		}

		$event = json_decode( $body, true );
		if ( is_array( $event ) && is_string( $event['event_id'] ?? null ) ) {
			$this->webhooks[ $event['event_id'] ] = $event;
		}

		return array(
			'status' => $this->webhook_status,
			'body'   => array( 'received' => true ),
		);
	}

	// MasterStore.

	/**
	 * Key pair.
	 */
	public function master_keys(): KeyPair {
		return $this->keys;
	}

	/**
	 * Identity.
	 *
	 * @return array{master_id: string, master_url: string, master_name: string, api: string}
	 */
	public function master_identity(): array {
		return $this->identity;
	}

	/**
	 * Lowest connector-core.
	 */
	public function min_connector_core(): ?string {
		return $this->min_core;
	}

	/**
	 * Remember a code.
	 *
	 * @param string $nonce   Nonce.
	 * @param int    $expires Expiry.
	 * @param mixed  $site_id Site.
	 */
	public function add_code( string $nonce, int $expires, mixed $site_id ): void {
		$this->codes[ $nonce ] = array(
			'site_id' => $site_id,
			'expires' => $expires,
			'used'    => false,
		);
	}

	/**
	 * A code.
	 *
	 * @param string $nonce Nonce.
	 * @return array{site_id: mixed, expires: int, used: bool}|null
	 */
	public function find_code( string $nonce ): ?array {
		return $this->codes[ $nonce ] ?? null;
	}

	/**
	 * Spend a code.
	 *
	 * @param string $nonce Nonce.
	 */
	public function spend_code( string $nonce ): bool {
		if ( ! isset( $this->codes[ $nonce ] ) || $this->codes[ $nonce ]['used'] ) {
			return false;
		}
		$this->codes[ $nonce ]['used'] = true;

		return true;
	}

	/**
	 * Store a paired site (a re-pair of the same row replaces its key).
	 *
	 * @param mixed                $site_id    Site.
	 * @param array<string, mixed> $site       Body.
	 * @param string               $public_key Key.
	 */
	public function complete_site( mixed $site_id, array $site, string $public_key ): string|int {
		foreach ( $this->sites as $key_id => $existing ) {
			if ( $existing['site_id'] === $site_id ) {
				unset( $this->sites[ $key_id ] );
			}
		}
		$this->sites[ KeyPair::key_id( $public_key ) ] = array(
			'site_id'    => $site_id,
			'public_key' => $public_key,
			'site'       => $site,
			'revoked'    => false,
		);

		return is_int( $site_id ) || is_string( $site_id ) ? $site_id : 1;
	}

	/**
	 * A site's key.
	 *
	 * @param string $key_id Key ID.
	 */
	public function site_key( string $key_id ): ?string {
		$site = $this->sites[ $key_id ] ?? null;

		return null !== $site && ! $site['revoked'] ? $site['public_key'] : null;
	}

	/**
	 * A site revoked.
	 *
	 * @param string $key_id Key ID.
	 * @param string $reason Reason.
	 */
	public function revoke_site( string $key_id, string $reason ): void {
		unset( $reason );
		if ( isset( $this->sites[ $key_id ] ) ) {
			$this->sites[ $key_id ]['revoked'] = true;
		}
	}
}
