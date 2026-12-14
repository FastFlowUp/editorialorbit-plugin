<?php
/**
 * A stand-in for api.editorialorbit.com in the Cloud integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Verifier;

/**
 * Answers the cloud contract (cloud.md §10) through `pre_http_request`, verifying every signed
 * request exactly as the Worker does (EO1, key id, ±300 s, nonce, body hash, signature) and
 * signing every answer with its own key (EO1R). Each route answers from `$routes` (a callable
 * per "METHOD /path") or the defaults below.
 */
final class MockCloud {

	public const API = 'https://api.cloud.test';

	/**
	 * The cloud's key.
	 *
	 * @var KeyPair
	 */
	public KeyPair $keys;

	/**
	 * The connected site's public key (32 bytes), once connected.
	 *
	 * @var string|null
	 */
	public ?string $site_key = null;

	/**
	 * Every request: method, path, query, body (decoded), headers, verified.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $requests = array();

	/**
	 * Route overrides: "METHOD /path" => fn( array $body, array $request ): array{0: int, 1: array}.
	 *
	 * @var array<string, callable>
	 */
	public array $routes = array();

	/**
	 * No answer at all.
	 *
	 * @var bool
	 */
	public bool $unreachable = false;

	/**
	 * Answers aren't signed (a man in the middle).
	 *
	 * @var bool
	 */
	public bool $unsigned = false;

	/**
	 * The plan the organisation has (null = none).
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $plan = array(
		'id'                   => 'sites-5',
		'name'                 => '5 sites',
		'interval'             => 'year',
		'status'               => 'active',
		'renews_at'            => '2028-03-03T00:00:00.000Z',
		'cancel_at_period_end' => false,
		'active'               => true,
	);

	/**
	 * Services on at the cloud.
	 *
	 * @var array<string, bool>
	 */
	public array $services = array(
		'relay'         => true,
		'notifications' => true,
		'monitoring'    => true,
		'managed_ai'    => true,
	);

	/**
	 * Extra fields of `GET /v1/site`.
	 *
	 * @var array<string, mixed>
	 */
	public array $extra = array();

	/**
	 * The filter.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $filter = null;

	/**
	 * Nonces seen.
	 *
	 * @var NonceStore
	 */
	private NonceStore $nonces;

	/**
	 * Build the mock.
	 */
	public function __construct() {
		$this->keys   = KeyPair::from_seed( str_repeat( "\x07", 32 ) );
		$this->nonces = NonceStore::memory();
	}

	/**
	 * Route requests to the mock and point the plugin at it.
	 */
	public function install(): void {
		$this->filter = function ( $pre, $args, $url ) {
			if ( ! is_string( $url ) || ! str_starts_with( $url, self::API ) ) {
				return $pre;
			}
			if ( $this->unreachable ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
			}
			$path  = (string) substr( (string) strtok( $url, '?' ), strlen( self::API ) );
			$query = array();
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$headers = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();

			return $this->answer( (string) ( $args['method'] ?? 'GET' ), $path, $query, is_string( $args['body'] ?? null ) ? $args['body'] : '', $headers, (string) ( $headers['User-Agent'] ?? $args['user-agent'] ?? '' ) );
		};
		add_filter( 'pre_http_request', $this->filter, 10, 3 );
		add_filter( 'eorb_cloud_api_url', array( self::class, 'api' ) );
	}

	/**
	 * Stop routing.
	 */
	public function uninstall(): void {
		if ( null !== $this->filter ) {
			remove_filter( 'pre_http_request', $this->filter, 10 );
		}
		remove_filter( 'eorb_cloud_api_url', array( self::class, 'api' ) );
	}

	/**
	 * `eorb_cloud_api_url`.
	 */
	public static function api(): string {
		return self::API;
	}

	/**
	 * Requests to a path.
	 *
	 * @param string $path Path.
	 * @return list<array<string, mixed>>
	 */
	public function requests_to( string $path ): array {
		return array_values( array_filter( $this->requests, static fn( array $r ): bool => $r['path'] === $path ) );
	}

	/**
	 * A valid-looking cloud code.
	 *
	 * @param string $tail 32 base64url characters' worth of variation.
	 */
	public static function code( string $tail = 'a' ): string {
		return 'eoc1.' . substr( str_pad( $tail, 32, 'x' ), 0, 32 );
	}

	/**
	 * The `GET /v1/site` body.
	 *
	 * @return array<string, mixed>
	 */
	public function summary(): array {
		return array(
			'site'           => array(
				'id'          => 'site-1',
				'url'         => home_url( '/' ),
				'name'        => 'Lumen',
				'environment' => 'production',
				'relay_mode'  => 'push',
			),
			'organization'   => array(
				'id'   => 'org_1',
				'name' => 'Lumen Media',
			),
			'plan'           => $this->plan,
			'sites_used'     => 1,
			'site_allowance' => 5,
			'services'       => $this->services,
			'usage'          => array(
				'period'             => '2026-12',
				'relayed'            => 214,
				'notifications_sent' => 1302,
				'monitor_checks'     => 40,
			),
			'credits'        => null === $this->plan ? null : array(
				'left'              => 1199,
				'monthly_left'      => 1199,
				'monthly_allowance' => 1200,
				'pack_left'         => 0,
				'resets_at'         => '2027-01-01T00:00:00.000Z',
			),
		) + $this->extra;
	}

	/**
	 * Answer one request.
	 *
	 * @param string       $method  Method.
	 * @param string       $path    Path.
	 * @param array<mixed> $query   Query.
	 * @param string       $raw     Body.
	 * @param array<mixed> $headers Headers.
	 * @param string       $agent   User agent.
	 * @return array<string, mixed>
	 */
	private function answer( string $method, string $path, array $query, string $raw, array $headers, string $agent ): array {
		$body    = json_decode( '' === $raw ? '{}' : $raw, true );
		$body    = is_array( $body ) ? $body : array();
		$request = array(
			'method'  => $method,
			'path'    => $path,
			'query'   => $query,
			'body'    => $body,
			'headers' => $headers,
			'agent'   => $agent,
		);

		if ( 'GET /v1/health' === "$method $path" ) {
			$this->requests[] = $request;
			return self::raw(
				200,
				array(
					'ok'         => true,
					'protocol'   => 1,
					'key_id'     => $this->keys->id(),
					'public_key' => Base64Url::encode( $this->keys->public_key ),
				)
			);
		}

		// The connect route is signed with the key in its body.
		$key = $this->site_key;
		if ( '/v1/sites/connect' === $path ) {
			$key = is_string( $body['public_key'] ?? null ) ? Base64Url::decode( $body['public_key'] ) : null;
		}
		$verifier = new Verifier(
			static fn( string $id ): ?string => null !== $key && KeyPair::key_id( $key ) === $id ? $key : null,
			$this->nonces
		);
		$verdict  = $verifier->verify_request( $method, $path, $query, $raw, $headers );

		$request['verified'] = ! $verdict instanceof SignatureError;
		$this->requests[]    = $request;
		if ( $verdict instanceof SignatureError ) {
			return self::raw(
				$verdict->status,
				array(
					'code'    => $verdict->code,
					'message' => $verdict->message,
					'data'    => array( 'status' => $verdict->status ),
				)
			);
		}

		$route = "$method $path";
		if ( isset( $this->routes[ $route ] ) ) {
			[ $status, $out ] = ( $this->routes[ $route ] )( $body, $request );
			return $this->signed( $status, $path, $headers, $out );
		}

		switch ( $route ) {
			case 'POST /v1/sites/connect':
				if ( null === $this->plan ) {
					return $this->signed( 402, $path, $headers, self::error( 'eorb_cloud_no_plan', 'This organisation has no plan.', 402 ) );
				}
				$this->site_key = $key;
				return $this->signed(
					201,
					$path,
					$headers,
					array(
						'site'           => array(
							'id'          => 'site-1',
							'url'         => $body['site_url'] ?? '',
							'environment' => $body['environment'] ?? 'production',
						),
						'organization'   => array(
							'id'   => 'org_1',
							'name' => 'Lumen Media',
						),
						'plan'           => $this->plan,
						'sites_used'     => 1,
						'site_allowance' => 5,
						'cloud_key'      => array(
							'key_id'     => $this->keys->id(),
							'public_key' => Base64Url::encode( $this->keys->public_key ),
						),
					)
				);
			case 'GET /v1/site':
				return $this->signed( 200, $path, $headers, $this->summary() );
			case 'PUT /v1/site/services':
				foreach ( (array) ( $body['services'] ?? array() ) as $service => $on ) {
					$this->services[ (string) $service ] = (bool) $on;
				}
				return $this->signed( 200, $path, $headers, $this->summary() );
			case 'POST /v1/sites/disconnect':
				$this->site_key = null;
				return $this->signed( 200, $path, $headers, array( 'disconnected' => true ) );
			case 'GET /v1/announcements':
				return $this->signed(
					200,
					$path,
					$headers,
					array(
						'announcements'    => array(),
						'next_check_after' => gmdate( 'c', time() + 43200 ),
					)
				);
			case 'POST /v1/notifications':
				return $this->signed(
					202,
					$path,
					$headers,
					array(
						'deliveries' => array(
							array(
								'channel'   => 'email',
								'recipient' => $body['messages'][0]['to'] ?? '',
								'status'    => 'sent',
							),
						),
					)
				);
			case 'POST /v1/monitoring/report':
				return $this->signed( 200, $path, $headers, array( 'received' => true ) );
		}

		return $this->signed( 404, $path, $headers, self::error( 'eorb_not_found', 'Not found.', 404 ) );
	}

	/**
	 * An error body.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  Status.
	 * @return array<string, mixed>
	 */
	public static function error( string $code, string $message, int $status ): array {
		return array(
			'code'    => $code,
			'message' => $message,
			'data'    => array( 'status' => $status ),
		);
	}

	/**
	 * A signed answer.
	 *
	 * @param int          $status  Status.
	 * @param string       $path    Path.
	 * @param array<mixed> $headers Request headers.
	 * @param array<mixed> $body    Body.
	 * @return array<string, mixed>
	 */
	private function signed( int $status, string $path, array $headers, array $body ): array {
		$raw    = (string) wp_json_encode( $body );
		$signed = $this->unsigned ? array() : ( new Signer( $this->keys ) )->sign_response( $status, $path, (string) Headers::get( $headers, Headers::NONCE ), $raw );

		return self::raw( $status, $body, $signed, $raw );
	}

	/**
	 * An answer in `wp_remote_*` form.
	 *
	 * @param int                   $status  Status.
	 * @param array<mixed>          $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @param string|null           $raw     Exact body.
	 * @return array<string, mixed>
	 */
	private static function raw( int $status, array $body, array $headers = array(), ?string $raw = null ): array {
		return array(
			'headers'  => $headers + array( 'content-type' => 'application/json' ),
			'body'     => $raw ?? (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
