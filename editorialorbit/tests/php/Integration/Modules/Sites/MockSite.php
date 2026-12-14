<?php
/**
 * A connected site in memory for the main site's integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Pairing\PairingCode;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Verifier;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Pairs with the main site through its real `pair/complete` route, then answers the main
 * site's signed requests (health, structure, publications, previews, events, revoke) through
 * `pre_http_request`, checking every signature with the main site's key and signing every
 * answer with its own, like connector-core does on a real site. Switches: `$unreachable`,
 * `$fail_status` (answer publications with that status), `$reply_url` (answer from another
 * address, the clone case), `$unpaired` (answer `401 eorb_connector_unpaired`).
 */
final class MockSite {

	/**
	 * Key pair.
	 *
	 * @var KeyPair
	 */
	public KeyPair $keys;

	/**
	 * Address.
	 *
	 * @var string
	 */
	public string $url;

	/**
	 * REST root.
	 *
	 * @var string
	 */
	public string $api;

	/**
	 * Site UUID.
	 *
	 * @var string
	 */
	public string $uuid;

	/**
	 * Publications by remote ID.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $posts = array();

	/**
	 * Preview copies by task key.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $previews = array();

	/**
	 * Requests received: `{method, route, query, body, headers}`.
	 *
	 * @var list<array{method: string, route: string, query: array<mixed>, body: string, headers: array<mixed>}>
	 */
	public array $requests = array();

	/**
	 * Events for `GET /connector/events`.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $events = array();

	/**
	 * Health answer extras.
	 *
	 * @var array<string, mixed>
	 */
	public array $health = array();

	/**
	 * Structure.
	 *
	 * @var array<string, list<array<string, mixed>>>
	 */
	public array $structure = array(
		'post_types' => array(
			array(
				'name'  => 'post',
				'label' => 'Posts',
			),
		),
		'categories' => array(
			array(
				'id'   => 4,
				'name' => 'EMEA',
			),
			array(
				'id'   => 5,
				'name' => 'Guides',
			),
		),
		'tags'       => array(
			array(
				'id'   => 9,
				'name' => 'tiers',
			),
		),
		'authors'    => array(
			array(
				'id'   => 7,
				'name' => 'Blog Editor',
			),
		),
		'canonicals' => array(),
	);

	/**
	 * Fail switches.
	 *
	 * @var bool
	 */
	public bool $unreachable = false;

	/**
	 * Answer publications with this status (0 = normal).
	 *
	 * @var int
	 */
	public int $fail_status = 0;

	/**
	 * Warnings to answer publications with (`[{code, field}]`, e.g. `field_ignored`).
	 *
	 * @var list<array<string, string>>
	 */
	public array $publication_warnings = array();

	/**
	 * Answer from another address (clone).
	 *
	 * @var string|null
	 */
	public ?string $reply_url = null;

	/**
	 * Answer `401 eorb_connector_unpaired`.
	 *
	 * @var bool
	 */
	public bool $unpaired = false;

	/**
	 * Refuse writes from a non-production main site (`403 eorb_staging_to_production`).
	 *
	 * @var bool
	 */
	public bool $refuse_staging = false;

	/**
	 * Answer writes with `409 eorb_master_move_pending`.
	 *
	 * @var bool
	 */
	public bool $move_pending = false;

	/**
	 * Report this connector-core version.
	 *
	 * @var string
	 */
	public string $core_version = '1.0.0';

	/**
	 * The main site's public key (from the pairing code).
	 *
	 * @var string
	 */
	private string $master_pk = '';

	/**
	 * The filter.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $filter = null;

	/**
	 * Build a site.
	 *
	 * @param string $url  Address.
	 * @param string $name Seed name.
	 */
	public function __construct( string $url = 'https://blog.lumen.test', string $name = 'blog' ) {
		$this->keys = KeyPair::from_seed( hash( 'sha256', 'editorialorbit-mock-site:' . $name, true ) );
		$this->url  = $url;
		$this->api  = rtrim( $url, '/' ) . '/wp-json/';
		$this->uuid = wp_generate_uuid4();
	}

	/**
	 * Pair with the main site using a code from `POST /sites`.
	 *
	 * @param string $code Pairing code.
	 */
	public function pair( string $code ): WP_REST_Response {
		$parsed = PairingCode::parse( $code );
		if ( is_array( $parsed ) ) {
			$this->master_pk = (string) $parsed['master_pk'];
		}
		$nonce = is_array( $parsed ) ? (string) $parsed['nonce'] : 'x';
		$body  = array(
			'nonce'                  => $nonce,
			'hub_url'                => $this->url . '/',
			'hub_api'                => $this->api,
			'hub_pk'                 => Base64Url::encode( $this->keys->public_key ),
			'hub_name'               => 'Lumen Blog',
			'site_uuid'              => $this->uuid,
			'acts_as'                => array(
				'id'   => 3,
				'name' => 'blog-bot',
			),
			'connector_version'      => '0.2.0',
			'connector_core_version' => $this->core_version,
			'plugin'                 => 'editorialorbit-connector',
			'seo_plugin'             => 'yoast',
			'locale'                 => 'en_GB',
			'protocol'               => 1,
		);

		return $this->send( Endpoint::MASTER_PAIR_COMPLETE, $body );
	}

	/**
	 * Send a webhook to the main site.
	 *
	 * @param string               $event    Event.
	 * @param array<string, mixed> $data     Data.
	 * @param string|null          $event_id Event ID.
	 * @param KeyPair|null         $keys     Sign with other keys.
	 */
	public function webhook( string $event, array $data, ?string $event_id = null, ?KeyPair $keys = null ): WP_REST_Response {
		return $this->send( Endpoint::MASTER_WEBHOOKS, $this->envelope( $event, $data, $event_id ), $keys );
	}

	/**
	 * A webhook envelope.
	 *
	 * @param string               $event    Event.
	 * @param array<string, mixed> $data     Data.
	 * @param string|null          $event_id Event ID.
	 * @return array<string, mixed>
	 */
	public function envelope( string $event, array $data, ?string $event_id = null ): array {
		return array(
			'event_id'    => $event_id ?? wp_generate_uuid4(),
			'event'       => $event,
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'hub_url'     => ( $this->reply_url ?? $this->url ) . '/',
			'site_uuid'   => $this->uuid,
			'protocol'    => 1,
			'data'        => $data,
		);
	}

	/**
	 * Revoke from the site.
	 */
	public function revoke(): WP_REST_Response {
		return $this->send( Endpoint::MASTER_REVOKE, array( 'reason' => 'site_admin' ) );
	}

	/**
	 * Route `wp_remote_*` calls to this site.
	 */
	public function install(): void {
		$this->filter = function ( $pre, $args, $url ) {
			if ( ! is_string( $url ) || ! str_starts_with( $url, rtrim( $this->api, '/' ) ) ) {
				return $pre;
			}
			if ( $this->unreachable ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
			}
			$path  = (string) substr( (string) strtok( $url, '?' ), strlen( rtrim( $this->api, '/' ) ) );
			$query = array();
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$headers = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
			$body    = is_string( $args['body'] ?? null ) ? $args['body'] : '';
			$method  = (string) ( $args['method'] ?? 'GET' );

			return $this->answer( $method, $path, $query, $body, $headers );
		};
		add_filter( 'pre_http_request', $this->filter, 10, 3 );
	}

	/**
	 * Stop routing.
	 */
	public function uninstall(): void {
		if ( null !== $this->filter ) {
			remove_filter( 'pre_http_request', $this->filter, 10 );
		}
	}

	/**
	 * Requests on a route prefix.
	 *
	 * @param string $prefix Route prefix.
	 * @return list<array{method: string, route: string, query: array<mixed>, body: string, headers: array<mixed>}>
	 */
	public function requests_to( string $prefix ): array {
		return array_values( array_filter( $this->requests, static fn( array $r ): bool => str_starts_with( $r['route'], $prefix ) ) );
	}

	/**
	 * Answer one request.
	 *
	 * @param string       $method  Method.
	 * @param string       $route   Route.
	 * @param array<mixed> $query   Query.
	 * @param string       $body    Body.
	 * @param array<mixed> $headers Headers.
	 * @return array<string, mixed>
	 */
	private function answer( string $method, string $route, array $query, string $body, array $headers ): array {
		$this->requests[] = array(
			'method'  => $method,
			'route'   => $route,
			'query'   => $query,
			'body'    => $body,
			'headers' => $headers,
		);

		$master  = $this->master_pk;
		$checked = ( new Verifier( static fn( string $id ): ?string => '' !== $master && substr( hash( 'sha256', $master ), 0, 16 ) === $id ? $master : null, NonceStore::memory() ) )
			->verify_request( $method, $route, $query, $body, $headers );
		if ( $checked instanceof SignatureError || $this->unpaired ) {
			return $this->reply(
				401,
				$route,
				$headers,
				array(
					'code'    => 'eorb_connector_unpaired',
					'message' => 'Not paired.',
				)
			);
		}

		$data = json_decode( $body, true );
		$data = is_array( $data ) ? $data : array();

		if ( 'GET' !== $method && $this->refuse_staging && 'production' !== (string) Headers::get( $headers, 'X-EO-Environment' ) ) {
			return $this->reply( 403, $route, $headers, array( 'code' => 'eorb_staging_to_production', 'message' => 'This site takes content only from a production main site.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		if ( '/editorialorbit/v1/connector/master-moved' === $route ) {
			return $this->reply( 202, $route, $headers, array( 'pending' => true ) );
		}
		if ( '/editorialorbit/v1/connector/master-moved/status' === $route ) {
			return $this->reply( 200, $route, $headers, array( 'pending' => $this->move_pending ) );
		}
		if ( 'GET' !== $method && $this->move_pending ) {
			return $this->reply( 409, $route, $headers, array( 'code' => 'eorb_master_move_pending', 'message' => 'The main site\'s new address isn\'t approved here yet.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}

		if ( '/editorialorbit/v1/connector/health' === $route ) {
			return $this->reply(
				200,
				$route,
				$headers,
				$this->health + array(
					'paired'                 => true,
					'wp_version'             => '6.8',
					'php_version'            => '8.3',
					'connector_core_version' => $this->core_version,
					'plugin_version'         => '0.2.0',
					'plugin'                 => 'editorialorbit-connector',
					'seo_plugin'             => 'yoast',
					'timezone'               => 'Europe/London',
					'locale'                 => 'en_GB',
					'reachable'              => true,
					'home_url'               => ( $this->reply_url ?? $this->url ) . '/',
					'site_uuid'              => $this->uuid,
					'outdated'               => false,
					'features'               => array( 'env', 'master-moved' ),
					'environment'            => 'local', // Like the test site itself (wp-env is `local`).
				)
			);
		}
		if ( '/editorialorbit/v1/connector/structure' === $route ) {
			return $this->reply( 200, $route, $headers, $this->structure + array( 'page' => 1, 'per_page' => 100, 'total_pages' => array( 'categories' => 1 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		if ( '/editorialorbit/v1/connector/events' === $route ) {
			$since = (string) ( $query['since_event_id'] ?? '' );
			$out   = array();
			$after = '' === $since;
			foreach ( $this->events as $event ) {
				if ( $after ) {
					$out[] = $event;
				}
				if ( $event['event_id'] === $since ) {
					$after = true;
				}
			}
			return $this->reply( 200, $route, $headers, $after ? $out : $this->events );
		}
		if ( '/editorialorbit/v1/connector/revoke' === $route ) {
			return $this->reply( 200, $route, $headers, array( 'revoked' => true ) );
		}
		if ( str_starts_with( $route, '/editorialorbit/v1/connector/previews/' ) ) {
			$key = substr( $route, strlen( '/editorialorbit/v1/connector/previews/' ) );
			if ( 'DELETE' === $method ) {
				$had = isset( $this->previews[ $key ] );
				unset( $this->previews[ $key ] );
				return $this->reply( 200, $route, $headers, array( 'deleted' => $had ) );
			}
			$created                = ! isset( $this->previews[ $key ] );
			$this->previews[ $key ] = $data;
			return $this->reply( $created ? 201 : 200, $route, $headers, array( 'post_id' => 77, 'preview_url' => $this->url . '/?eorb_preview=77&eorb_exp=1&eorb_sig=x', 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3600 ), 'created' => $created, 'warnings' => array() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		if ( str_starts_with( $route, '/editorialorbit/v1/connector/publications/' ) ) {
			$rest = substr( $route, strlen( '/editorialorbit/v1/connector/publications/' ) );
			if ( str_ends_with( $rest, '/resolve' ) ) {
				$remote                 = substr( $rest, 0, -8 );
				$this->posts[ $remote ] = is_array( $data['payload'] ?? null ) ? $data['payload'] : ( $this->posts[ $remote ] ?? array() );
				return $this->reply( 200, $route, $headers, array( 'post_id' => 40, 'content_hash' => (string) ( $data['payload']['content_hash'] ?? '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			}
			if ( $this->fail_status > 0 ) {
				return $this->reply( $this->fail_status, $route, $headers, array( 'code' => 'eorb_invalid_payload', 'message' => 'The post type doesn\'t exist here.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			}
			if ( 'DELETE' === $method ) {
				if ( isset( $this->posts[ $rest ] ) ) {
					$this->posts[ $rest ]['status'] = 'trash' === ( $query['mode'] ?? '' ) ? 'trash' : 'draft';
				}
				return $this->reply( 200, $route, $headers, array( 'post_id' => 40, 'status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			}
			$created              = ! isset( $this->posts[ $rest ] );
			$unchanged            = ! $created && ( $this->posts[ $rest ]['content_hash'] ?? '' ) === ( $data['content_hash'] ?? '' );
			$this->posts[ $rest ] = $data;
			$status               = isset( $data['schedule'] ) && strtotime( (string) $data['schedule'] ) > time() ? 'future' : (string) ( $data['status'] ?? 'publish' );
			return $this->reply(
				$created ? 201 : 200,
				$route,
				$headers,
				array(
					'post_id'      => 40,
					'url'          => $this->url . '/' . ( $data['slug'] ?? 'post' ) . '/',
					'status'       => $status,
					'content_hash' => (string) ( $data['content_hash'] ?? '' ),
					'slug'         => (string) ( $data['slug'] ?? '' ),
					'unchanged'    => $unchanged,
					'warnings'     => $this->publication_warnings,
				)
			);
		}

		return $this->reply( 404, $route, $headers, array( 'code' => 'rest_no_route' ) );
	}

	/**
	 * A signed answer in `wp_remote_*` form.
	 *
	 * @param int          $status  Status.
	 * @param string       $route   Route.
	 * @param array<mixed> $headers Request headers.
	 * @param array<mixed> $body    Body.
	 * @return array<string, mixed>
	 */
	private function reply( int $status, string $route, array $headers, array $body ): array {
		$raw     = (string) wp_json_encode( $body );
		$signed  = ( new Signer( $this->keys ) )->sign_response( $status, $route, (string) Headers::get( $headers, Headers::NONCE ), $raw );
		$signed += Identity::headers( $this->uuid, ( $this->reply_url ?? $this->url ) . '/' );

		return array(
			'headers'  => $signed + array( 'content-type' => 'application/json' ),
			'body'     => $raw,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Send a signed request to one of the main site's routes.
	 *
	 * @param string               $route Route.
	 * @param array<string, mixed> $body  Body.
	 * @param KeyPair|null         $keys  Keys.
	 */
	private function send( string $route, array $body, ?KeyPair $keys = null ): WP_REST_Response {
		$raw     = (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$headers = ( new Signer( $keys ?? $this->keys ) )->sign_request( 'POST', $route, array(), $raw ) + Identity::headers( $this->uuid, ( $this->reply_url ?? $this->url ) . '/' );
		$request = new WP_REST_Request( 'POST', $route );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $raw );

		return rest_get_server()->dispatch( $request );
	}
}
