<?php
/**
 * Publishing through EditorialOrbit Cloud's relay, Sites side (M8-T09, EO-CLD-010, R612).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Modules\Sites\Targets\Pusher;

/**
 * The pusher hands the signed request to the relay when it takes it, shows "Waiting to deliver"
 * with the attempt while the relay retries, records the site's answer when it was delivered, and
 * publishes directly when the relay isn't there.
 */
final class RelayTest extends SitesTestCase {

	/**
	 * Publications handed to the relay.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $handed = array();

	/**
	 * What the relay answers (null: publish directly).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $relay_answer = null;

	/**
	 * The relay filter.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $relay = null;

	/**
	 * Set up: a stand-in for the Cloud module's relay hand-off.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->relay = function ( $handed, $publication = null ) {
			$this->handed[] = is_array( $publication ) ? $publication : array();
			return $this->relay_answer;
		};
		add_filter( 'eorb_sites_relay_publication', $this->relay, 5, 2 );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_filter( 'eorb_sites_relay_publication', $this->relay, 5 );
		parent::tear_down();
	}

	/**
	 * Waiting with attempts while the target is down, then delivered on a later attempt with
	 * the same signed payload.
	 *
	 * @covers TC-CLD-010
	 */
	public function test_relayed_publication_waits_then_lands(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'publish' );
		$target = $this->add_target( $task, $id );

		$this->relay_answer = array(
			'id'       => '3f6c2b1e-8a4d-4c5e-9f70-1b2c3d4e5f60',
			'status'   => 'queued',
			'attempts' => 0,
		);
		$this->assertSame( 'relaying', $this->push( $target ) );
		$this->assertSame( array(), $mock->requests_to( '/editorialorbit/v1/connector/publications' ), 'Nothing went to the site directly.' );

		$publication = $this->handed[0];
		$this->assertSame( $mock->uuid, $publication['target_site_uuid'] );
		$this->assertSame( 'PUT', $publication['request']['method'] );
		$this->assertStringStartsWith( '/editorialorbit/v1/connector/publications/', $publication['request']['path'] );
		foreach ( array_keys( $publication['request']['headers'] ) as $name ) {
			$this->assertMatchesRegularExpression( '/^X-EO-/', (string) $name );
		}

		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'relaying', $card['display_status'] );
		$this->assertSame( 0, $card['relay']['attempts'] );

		// Three failed attempts on the relay's side.
		$pusher = $this->container()->get( Pusher::class );
		$this->assertSame(
			'relaying',
			$pusher->relay_result(
				$target,
				array(
					'id'          => $this->relay_answer['id'],
					'status'      => 'waiting',
					'attempts'    => 3,
					'last_status' => 503,
					'last_error'  => 'The site answered 503',
				)
			)
		);
		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame(
			array(
				'status'     => 'waiting',
				'attempts'   => 3,
				'last_error' => 'The site answered 503',
			),
			$card['relay']
		);
		$this->assertSame(
			'skipped',
			$pusher->relay_result(
				$target,
				array(
					'id'     => 'another-delivery',
					'status' => 'delivered',
				)
			),
			'Only its own delivery counts.'
		);

		// The 4th attempt: the relay forwards the same signed request, the site answers.
		$request  = $publication['request'];
		$response = wp_remote_request(
			rtrim( $mock->api, '/' ) . $request['path'],
			array(
				'method'  => $request['method'],
				'headers' => $request['headers'] + array( 'Content-Type' => 'application/json' ),
				'body'    => $request['body'],
			)
		);
		$this->assertSame( 201, wp_remote_retrieve_response_code( $response ) );
		$this->assertCount( 1, $mock->requests_to( '/editorialorbit/v1/connector/publications' ) );

		$this->assertSame(
			'live',
			$pusher->relay_result(
				$target,
				array(
					'id'           => $this->relay_answer['id'],
					'status'       => 'delivered',
					'attempts'     => 4,
					'last_status'  => 201,
					'delivered_at' => gmdate( 'c' ),
					'response'     => wp_remote_retrieve_body( $response ),
				)
			)
		);
		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'live', $card['display_status'] );
		$this->assertNull( $card['relay'] );
		$this->assertSame( 'https://blog.lumen.test/q4-pricing-explainer/', $card['permalink'] );
		$this->assertSame( 'skipped', $this->push( $target ), 'Same content: nothing to send again.' );
	}

	/**
	 * No relay (not connected, not in the plan, or unreachable): published directly, no error.
	 *
	 * @covers TC-CLD-010b
	 */
	public function test_without_the_relay_publishes_directly(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'publish' );
		$target = $this->add_target( $task, $id );

		$this->relay_answer = null;
		$this->assertSame( 'live', $this->push( $target ) );
		$this->assertCount( 1, $this->handed, 'The relay was asked first.' );
		$this->assertCount( 1, $mock->requests_to( '/editorialorbit/v1/connector/publications' ) );
		$this->assertNull( $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0]['relay'] );
	}

	/**
	 * The relay gave up after 24 hours: Couldn't publish with its last error.
	 *
	 * @covers TC-CLD-010
	 */
	public function test_relay_failure_fails_the_target(): void {
		[ , $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'publish' );
		$target = $this->add_target( $task, $id );

		$this->relay_answer = array(
			'id'       => '9a1b2c3d-0000-4000-8000-000000000001',
			'status'   => 'queued',
			'attempts' => 0,
		);
		$this->assertSame( 'relaying', $this->push( $target ) );
		$result = $this->container()->get( Pusher::class )->relay_result(
			$target,
			array(
				'id'          => '9a1b2c3d-0000-4000-8000-000000000001',
				'status'      => 'failed',
				'attempts'    => 12,
				'last_status' => 503,
				'last_error'  => 'The site answered 503',
			)
		);
		$this->assertSame( 'failed', $result );
		$row = $this->container()->get( PublishTargetRepository::class )->find( $target );
		$this->assertNotNull( $row );
		$this->assertSame( 'The site answered 503', $row->last_error );
		$this->assertNull( $row->relay() );
	}

	/**
	 * Add a target.
	 *
	 * @param int $task    Task.
	 * @param int $site_id Site.
	 */
	private function add_target( int $task, int $site_id ): int {
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $site_id ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $site_id );
		$this->assertNotNull( $target );

		return $target->id;
	}
}
