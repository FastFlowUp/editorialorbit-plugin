<?php
/**
 * The publishing relay, Cloud side on the site (M8-T09, EO-CLD-010, R612).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Modules\Cloud\CloudRelay;
use EditorialOrbit\Modules\Cloud\CloudService;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Rest\RequestVerifier;

/**
 * Hand-off only while connected with the relay on; follow-up polling tells Sites; the pinned
 * cloud key is offered to connector-core; collect mode runs inbox requests through the REST
 * server and acknowledges them with the status they got.
 */
final class CloudRelayTest extends CloudTestCase {

	private const PUBLICATION = array(
		'reference'        => 'pt7-upsert-abc',
		'target_site_uuid' => '6f1c0b52-7d0e-4a8e-9b1a-0000000000aa',
		'request'          => array(
			'method'  => 'PUT',
			'path'    => '/editorialorbit/v1/connector/publications/pt_7',
			'query'   => array(),
			'headers' => array( 'X-EO-Protocol' => '1' ),
			'body'    => '{}',
		),
	);

	/**
	 * Not connected: no relay and no request; connected: handed off, polled until delivered,
	 * Sites told each time; a refusal (target not in the organisation) answers null.
	 *
	 * @covers TC-CLD-010
	 * @covers TC-CLD-010b
	 */
	public function test_hand_off_and_poll(): void {
		$this->assertNull( apply_filters( 'eorb_sites_relay_publication', null, self::PUBLICATION, 7 ) );
		$this->assertNull( apply_filters( 'eorb_hub_relay_key', null ) );
		$this->assertSame( array(), $this->cloud_requests() );

		$this->connect();
		$this->cloud->routes['POST /v1/relay/publications'] = static fn( array $body ): array => array(
			202,
			array(
				'delivery' => array(
					'id'       => 'd-1',
					'status'   => 'queued',
					'attempts' => 0,
					'ref'      => $body['reference'],
				),
			),
		);
		$delivery = apply_filters( 'eorb_sites_relay_publication', null, self::PUBLICATION, 7 );
		$this->assertSame( 'd-1', $delivery['id'] );
		$this->assertSame( array( 'd-1' => 7 ), CloudRelay::pending() );
		$this->assertNotFalse( wp_next_scheduled( CloudRelay::POLL_JOB ) );
		$sent = $this->cloud->requests_to( '/v1/relay/publications' );
		$this->assertTrue( $sent[0]['verified'] );
		$this->assertSame( self::PUBLICATION['request'], $sent[0]['body']['request'] );

		$told  = array();
		$catch = static function ( $target, $d ) use ( &$told ) {
			$told[] = array( $target, $d['status'] );
		};
		add_action( 'eorb_relay_delivery_updated', $catch, 10, 2 );
		$status = 'waiting';
		$this->cloud->routes['GET /v1/relay/publications'] = static function () use ( &$status ): array {
			return array(
				200,
				array(
					'deliveries' => array(
						array(
							'id'       => 'd-1',
							'status'   => $status,
							'attempts' => 3,
						),
					),
				),
			);
		};
		do_action( CloudRelay::POLL_JOB ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin job hook constant.
		$this->assertSame( array( 'd-1' => 7 ), CloudRelay::pending(), 'Still waiting.' );
		$status = 'delivered';
		do_action( CloudRelay::POLL_JOB ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin job hook constant.
		remove_action( 'eorb_relay_delivery_updated', $catch, 10 );
		$this->assertSame( array( array( 7, 'waiting' ), array( 7, 'delivered' ) ), $told );
		$this->assertSame( array(), CloudRelay::pending() );

		// The target isn't connected to this organisation: direct publishing.
		$this->cloud->routes['POST /v1/relay/publications'] = static fn(): array => array( 404, MockCloud::error( 'eorb_relay_target_unknown', 'Unknown.', 404 ) );
		$this->assertNull( apply_filters( 'eorb_sites_relay_publication', null, self::PUBLICATION, 8 ) );

		// Relay switched off here: never asked.
		$this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'relay' => false ) ) );
		$this->settings()->flush();
		$before = count( $this->cloud->requests_to( '/v1/relay/publications' ) );
		$this->assertNull( apply_filters( 'eorb_sites_relay_publication', null, self::PUBLICATION, 9 ) );
		$this->assertCount( $before, $this->cloud->requests_to( '/v1/relay/publications' ) );
	}

	/**
	 * A connected site offers its pinned cloud key to connector-core; collect mode runs the
	 * inbox through the REST server (only connector routes) and acknowledges every delivery.
	 *
	 * @covers TC-CLD-010
	 */
	public function test_relay_key_and_collect_mode(): void {
		$this->connect();
		$keys = (array) apply_filters( 'eorb_hub_relay_key', null );
		$this->assertSame( $this->cloud->keys->public_key, $keys[0] );
		$this->assertSame( array( $this->cloud->keys->public_key ), RequestVerifier::relay_key() );

		$relay = $this->container()->get( CloudRelay::class );
		$this->assertSame( 0, $relay->collect(), 'Push mode: no polling.' );

		$this->cloud->routes['GET /v1/site'] = fn(): array => array( 200, array_replace_recursive( $this->cloud->summary(), array( 'site' => array( 'relay_mode' => 'collect' ) ) ) );
		$this->container()->get( CloudService::class )->refresh( true );
		$this->settings()->flush();
		$this->assertTrue( $relay->collects() );
		$relay->sync_schedule();
		$this->assertNotFalse( wp_next_scheduled( CloudRelay::COLLECT_JOB ) );

		$this->cloud->routes['GET /v1/relay/inbox']      = static fn(): array => array(
			200,
			array(
				'deliveries' => array(
					array(
						'id'      => 'c-1',
						'request' => self::PUBLICATION['request'],
						'relay'   => array( 'headers' => array( 'X-EO-Relay-Id' => 'c-1' ) ),
					),
					array(
						'id'      => 'c-2',
						'request' => array( 'path' => '/wp/v2/users' ) + self::PUBLICATION['request'],
						'relay'   => array( 'headers' => array() ),
					),
				),
			),
		);
		$this->cloud->routes['POST /v1/relay/inbox/ack'] = static fn( array $body ): array => array( 200, array( 'acknowledged' => count( $body['results'] ) ) );

		$this->assertSame( 2, $relay->collect() );
		$ack = $this->cloud->requests_to( '/v1/relay/inbox/ack' )[0]['body']['results'];
		$this->assertSame( 'c-1', $ack[0]['id'] );
		$this->assertSame( 401, $ack[0]['status'], 'Run as a real connector request: this site isn\'t paired, so it refuses.' );
		$this->assertStringContainsString( 'eorb_connector', $ack[0]['body'] );
		$this->assertSame(
			array(
				'id'     => 'c-2',
				'status' => 400,
			),
			array_intersect_key( $ack[1], array_flip( array( 'id', 'status' ) ) ),
			'Only connector routes run.'
		);

		$this->rest( 'POST', '/cloud/disconnect' );
		$this->settings()->flush();
		$relay->sync_schedule();
		$this->assertFalse( wp_next_scheduled( CloudRelay::COLLECT_JOB ) );
		$this->assertNull( apply_filters( 'eorb_hub_relay_key', null ) );
	}
}
