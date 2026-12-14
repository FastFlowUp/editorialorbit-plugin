<?php
/**
 * Base for the Connector's integration tests: a REST server, the mock main site, an HTTP spy.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Connector;
use EditorialOrbit\ConnectorCore\Tests\Mocks\Master\MockMaster;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Every test starts unpaired with a fresh mock main site (`lumen`), an Editor `blog-bot` to act
 * as, and a spy that records every outgoing HTTP request.
 */
abstract class IntegrationTestCase extends \WP_UnitTestCase {

	protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	/**
	 * Connector.
	 *
	 * @var Connector
	 */
	protected Connector $connector;

	/**
	 * Master.
	 *
	 * @var MockMaster
	 */
	protected MockMaster $master;

	/**
	 * Bot.
	 *
	 * @var int
	 */
	protected int $bot = 0;

	/**
	 * Admin.
	 *
	 * @var int
	 */
	protected int $admin = 0;

	/**
	 * Outgoing HTTP requests: `{url, method}`.
	 *
	 * @var list<array{url: string, method: string}>
	 */
	protected array $http = array();

	/**
	 * Filters to remove after the test.
	 *
	 * @var list<array{0: string, 1: callable, 2: int}>
	 */
	private array $added = array();

	public function set_up(): void {
		parent::set_up();

		// These tests describe a connected site (M7-T08).
		SiteMode::set( SiteMode::CONNECTED );

		$connector = Connector::instance();
		$this->assertNotNull( $connector, 'The Connector booted its own copy of connector-core.' );
		$this->connector = $connector;

		foreach ( array( 'eorb_settings_sites', 'eorb_hub_events', 'eorb_hub_log', 'eorb_hub_reported_versions', 'eorb_hub_structure_pending' ) as $option ) {
			delete_option( $option );
		}
		_set_cron_array( array() );

		$this->master = new MockMaster();
		$this->add( 'pre_http_request', $this->master->install(), 10 );
		$this->add(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->http[] = array(
					'url'    => (string) $url,
					'method' => (string) ( $args['method'] ?? 'GET' ),
				);
				return $pre;
			},
			1
		);
		$this->add( 'pre_http_request', array( $this, 'fake_cdn' ), 20 );

		$this->bot   = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'blog-bot-' . wp_generate_password( 6, false ),
				'display_name' => 'blog-bot',
			)
		);
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( 0 );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern.
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down(): void {
		foreach ( $this->added as [ $hook, $callback, $priority ] ) {
			remove_filter( $hook, $callback, $priority );
		}
		$this->added = array();

		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern.

		parent::tear_down();
	}

	/**
	 * Add a filter removed after the test.
	 *
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 */
	protected function add( string $hook, callable $callback, int $priority = 10 ): void {
		add_filter( $hook, $callback, $priority, 3 );
		$this->added[] = array( $hook, $callback, $priority );
	}

	/**
	 * Pair with the mock main site, as the site admin would.
	 *
	 * @return array<string, mixed>
	 */
	protected function pair(): array {
		wp_set_current_user( $this->admin );
		$result = $this->connector->pairing->pair( $this->master->issue_code( 1 ), $this->bot );
		wp_set_current_user( 0 );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() . ' ' . $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * A request from the main site, signed with its key.
	 *
	 * @param string                $method  Method.
	 * @param string                $route   Route under `/editorialorbit/v1`.
	 * @param array<mixed>          $query   Query.
	 * @param array<mixed>|null     $body    JSON body.
	 * @param array<string, string> $headers Header overrides.
	 * @param int|null              $at      Unix time to sign at.
	 */
	protected function signed( string $method, string $route, array $query = array(), ?array $body = null, array $headers = array(), ?int $at = null ): WP_REST_Response {
		$route = '/editorialorbit/v1' . $route;
		$raw   = null === $body ? '' : (string) wp_json_encode( $body );

		return $this->dispatch( $method, $route, $query, $raw, $headers + $this->master->sign( $method, $route, $query, $raw, $at ) );
	}

	/**
	 * Dispatch a raw request as nobody (no cookie).
	 *
	 * @param string                $method  Method.
	 * @param string                $route   Full route.
	 * @param array<mixed>          $query   Query.
	 * @param string                $raw     Body.
	 * @param array<string, string> $headers Headers.
	 */
	protected function dispatch( string $method, string $route, array $query, string $raw, array $headers ): WP_REST_Response {
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $query );
		$request->set_body( $raw );
		$request->set_header( 'content-type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		$response = rest_do_request( $request );
		wp_set_current_user( 0 );

		return $response;
	}

	/**
	 * A cookie-authenticated request by a user.
	 *
	 * @param int                  $user_id User.
	 * @param string               $method  Method.
	 * @param string               $route   Route under `/editorialorbit/v1`.
	 * @param array<string, mixed> $params  Body params.
	 */
	protected function as_user( int $user_id, string $method, string $route, array $params = array() ): WP_REST_Response {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = rest_do_request( $request );
		wp_set_current_user( 0 );

		return $response;
	}

	/**
	 * A publication payload (connector-protocol.md §6 shape).
	 *
	 * @param array<string, mixed> $changes Changes.
	 * @return array<string, mixed>
	 */
	protected function payload( array $changes = array() ): array {
		$payload                 = array_merge(
			array(
				'remote_id'    => 'pt_01',
				'post_type'    => 'post',
				'title'        => 'Q4 pricing explainer',
				'slug'         => 'q4-pricing-explainer',
				'content_html' => '<!-- wp:paragraph --><p>How the new tiers work.</p><!-- /wp:paragraph -->',
				'excerpt'      => 'How the new tiers work.',
				'status'       => 'publish',
			),
			$changes
		);
		$payload['content_hash'] = $changes['content_hash'] ?? hash( 'sha256', (string) wp_json_encode( $payload ) );

		return $payload;
	}

	/**
	 * `pre_http_request`: answer `https://cdn.lumen.test/*` with a 1×1 PNG.
	 *
	 * @param mixed $pre  Short-circuit.
	 * @param mixed $args Args.
	 * @param mixed $url  URL.
	 * @return mixed
	 */
	public function fake_cdn( $pre, $args, $url ) {
		if ( ! is_string( $url ) || ! str_starts_with( $url, 'https://cdn.lumen.test/' ) ) {
			return $pre;
		}
		$bytes = (string) base64_decode( self::PNG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test fixture.
		if ( ! empty( $args['stream'] ) && is_string( $args['filename'] ?? null ) ) {
			file_put_contents( $args['filename'], $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture, as the HTTP API's stream would.
		}

		return array(
			'headers'  => array( 'content-type' => 'image/png' ),
			'body'     => empty( $args['stream'] ) ? $bytes : '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => $args['filename'] ?? null,
		);
	}

	/**
	 * SHA-256 of the fake CDN image.
	 */
	protected static function png_sha256(): string {
		return hash( 'sha256', (string) base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test fixture.
	}

	/**
	 * Allow the fake CDN host (it doesn't resolve).
	 */
	protected function allow_cdn(): void {
		$this->add(
			'eorb_hub_media_url_allowed',
			static fn( $allowed, $url ) => $allowed || str_starts_with( (string) $url, 'https://cdn.lumen.test/' ),
			10
		);
	}
}
