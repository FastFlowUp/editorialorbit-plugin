<?php
/**
 * Helpers for the SCIM integration tests: a connection with automatic account updates on,
 * a provisioning key and a SCIM client.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Scim\ScimTokenRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Requests go through the REST server with `rest_post_dispatch` applied, as serve_request does.
 */
abstract class ScimTestCase extends SsoTestCase {

	/**
	 * The connection.
	 *
	 * @var int
	 */
	protected int $connection_id = 0;

	/**
	 * The provisioning key.
	 *
	 * @var string
	 */
	protected string $key = '';

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$_SERVER['HTTPS']       = 'on';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
		$this->connection_id    = $this->connection( array( 'scim_enabled' => 1 ) );
		$this->key              = ( new ScimTokenRepository() )->create( $this->connection_id, 'Okta', 1 )['key'];
		foreach ( array( 'eorb_scim_errors', 'eorb_scim_errors_notified' ) as $transient ) {
			delete_transient( $transient );
		}
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		unset( $_SERVER['HTTPS'] );
		parent::tear_down();
	}

	/**
	 * A SCIM request.
	 *
	 * @param string                   $method Method.
	 * @param string                   $path   Path under `/scim/v2`.
	 * @param array<mixed>|string|null $body Body (array → JSON).
	 * @param string|null              $key    Key ('' for none); the test key when null.
	 * @param array<string, string>    $query Query args.
	 */
	protected function scim( string $method, string $path, $body = null, ?string $key = null, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1/scim/v2' . $path );
		$key     = $key ?? $this->key;
		if ( '' !== $key ) {
			$request->set_header( 'Authorization', 'Bearer ' . $key );
		}
		$request->set_query_params( $query );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/scim+json' );
			$request->set_body( is_string( $body ) ? $body : (string) wp_json_encode( $body ) );
		}
		$server   = rest_get_server();
		$response = rest_ensure_response( $server->dispatch( $request ) );

		return apply_filters( 'rest_post_dispatch', $response, $server, $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, applied as serve_request does.
	}

	/**
	 * A recorded request sequence from tests/fixtures/scim/.
	 *
	 * @param string $name File name without `.json`.
	 * @return array<string, mixed>
	 */
	protected function fixture( string $name ): array {
		$data = json_decode( (string) file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/scim/' . $name . '.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Create a SCIM user and return its SCIM ID.
	 *
	 * @param string $user_name userName (an email).
	 * @param string $given     Given name.
	 * @param string $family    Family name.
	 */
	protected function scim_user( string $user_name, string $given = 'Test', string $family = 'Person' ): string {
		$response = $this->scim(
			'POST',
			'/Users',
			array(
				'schemas'  => array( 'urn:ietf:params:scim:schemas:core:2.0:User' ),
				'userName' => $user_name,
				'name'     => array(
					'givenName'  => $given,
					'familyName' => $family,
				),
				'emails'   => array(
					array(
						'value'   => $user_name,
						'primary' => true,
					),
				),
				'active'   => true,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (string) $response->get_data()['id'];
	}
}
