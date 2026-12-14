<?php
/**
 * Signed requests through the real REST routes (M2-T25; connector-protocol.md §4–§5).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Rest\ResponseSigner;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Signing\Verified;
use EditorialOrbit\ConnectorCore\Signing\Verifier;

/**
 * Stale and replayed requests, tampering, query order, signed answers, and the routes on the
 * Connector always being registered.
 *
 * @covers TC-HUB-SIG-01
 * @covers TC-HUB-SIG-02
 * @covers TC-HUB-SIG-03
 * @covers TC-HUB-SIG-05
 * @covers TC-HUB-SIG-06
 */
final class SigningTest extends IntegrationTestCase {

	public function test_stale_requests_are_refused_without_side_effects(): void {
		$this->pair();

		foreach ( array( -301, 301 ) as $offset ) {
			$response = $this->signed( 'PUT', '/connector/publications/pt_1', array(), $this->payload( array( 'remote_id' => 'pt_1' ) ), array(), time() + $offset );
			$this->assertSame( 401, $response->get_status() );
			$this->assertSame( 'eorb_connector_stale', $response->get_data()['code'] );
		}
		$this->assertSame( 0, $this->connector->receiver()->find( 'pt_1' ) );
	}

	public function test_a_replayed_request_is_refused_and_the_post_written_once(): void {
		$this->pair();
		$route   = '/editorialorbit/v1/connector/publications/pt_1';
		$raw     = (string) wp_json_encode( $this->payload( array( 'remote_id' => 'pt_1' ) ) );
		$headers = $this->master->sign( 'PUT', $route, array(), $raw );

		$first  = $this->dispatch( 'PUT', $route, array(), $raw, $headers );
		$replay = $this->dispatch( 'PUT', $route, array(), $raw, $headers );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 401, $replay->get_status() );
		$this->assertSame( 'eorb_connector_replay', $replay->get_data()['code'] );
		$this->assertCount(
			1,
			get_posts(
				array(
					'meta_key'    => '_eorb_hub_remote_id',
					'meta_value'  => 'pt_1',
					'post_status' => 'any',
				)
			)
		);
	}

	/**
	 * Tampered signed requests are refused.
	 *
	 * @group security
	 */
	public function test_tampered_requests_are_refused(): void {
		$this->pair();
		$route = '/editorialorbit/v1/connector/structure';

		// 1. Body changed after signing.
		$raw     = (string) wp_json_encode( $this->payload() );
		$headers = $this->master->sign( 'PUT', '/editorialorbit/v1/connector/publications/pt_9', array(), $raw );
		$this->assertSame( 401, $this->dispatch( 'PUT', '/editorialorbit/v1/connector/publications/pt_9', array(), str_replace( 'tiers', 'TIERS', $raw ), $headers )->get_status() );

		// 2. Right key ID, wrong key.
		$other                 = \EditorialOrbit\ConnectorCore\Crypto\KeyPair::from_seed( str_repeat( "\x09", 32 ) );
		$forged                = ( new \EditorialOrbit\ConnectorCore\Signing\Signer( $other ) )->sign_request( 'GET', $route, array(), '' );
		$forged['X-EO-Key-Id'] = $this->master->keys->id();
		$this->assertSame( 'eorb_connector_signature', $this->dispatch( 'GET', $route, array(), '', $forged )->get_data()['code'] );

		// 3. Unknown key ID.
		$this->assertSame( 'eorb_connector_unpaired', $this->dispatch( 'GET', $route, array(), '', ( new \EditorialOrbit\ConnectorCore\Signing\Signer( $other ) )->sign_request( 'GET', $route, array(), '' ) )->get_data()['code'] );

		// 4. One header missing.
		$headers = $this->master->sign( 'GET', $route, array(), '' );
		unset( $headers['X-EO-Timestamp'] );
		$this->assertSame( 401, $this->dispatch( 'GET', $route, array(), '', $headers )->get_status() );

		// 5. Reordered query passes; an altered value doesn't.
		$query   = array(
			'include' => array( 'tags', 'categories' ),
			'page'    => '1',
		);
		$headers = $this->master->sign( 'GET', $route, $query, '' );
		$this->assertSame(
			200,
			$this->dispatch(
				'GET',
				$route,
				array(
					'page'    => '1',
					'include' => array( 'categories', 'tags' ),
				),
				'',
				$headers
			)->get_status()
		);
		$headers = $this->master->sign( 'GET', $route, $query, '' );
		$this->assertSame(
			401,
			$this->dispatch(
				'GET',
				$route,
				array(
					'page'    => '2',
					'include' => array( 'categories', 'tags' ),
				),
				'',
				$headers
			)->get_status()
		);
		$this->assertCount( 5, $this->connector->log->find( 'hub.request_refused' ) );
	}

	public function test_site_answers_are_signed_and_verify(): void {
		$this->pair();
		$route = '/editorialorbit/v1/connector/health';
		$sent  = $this->master->sign( 'GET', $route, array(), '' );

		$response = $this->dispatch( 'GET', $route, array(), '', $sent );
		$headers  = $response->get_headers();
		$site_key = $this->connector->settings->hub_keys();

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotNull( $site_key );
		$check = ( new Verifier( static fn(): ?string => null, NonceStore::memory() ) )
			->verify_response( 200, $route, $sent[ Headers::NONCE ], ResponseSigner::body( $response ), $headers, $site_key->public_key );
		$this->assertInstanceOf( Verified::class, $check );
		$this->assertSame( $this->connector->settings->pairing()['site_uuid'], $headers['X-EO-Site-UUID'] );
		$this->assertSame( home_url( '/' ), $headers['X-EO-Site-Url'] );

		$put = $this->signed( 'PUT', '/connector/publications/pt_5', array(), $this->payload( array( 'remote_id' => 'pt_5' ) ) );
		$this->assertArrayHasKey( 'X-EO-Signature', $put->get_headers() );
	}

	public function test_connector_routes_are_always_registered(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );

		foreach ( array( '/editorialorbit/v1/connector/health', '/editorialorbit/v1/connector/structure', '/editorialorbit/v1/connector/media', '/editorialorbit/v1/connector/revoke', '/editorialorbit/v1/connector/events', '/editorialorbit/v1/pairing', '/editorialorbit/v1/pairing/webhooks/failed' ) as $route ) {
			$this->assertArrayHasKey( $route, $routes, $route );
		}
	}
}
