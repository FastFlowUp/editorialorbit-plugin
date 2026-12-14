<?php
/**
 * Webhooks out and event pull (M2-T29; EO-HUB-004).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Webhooks\EventLog;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Webhooks\WebhookDispatcher;

/**
 * Edits, trash and unpublish on the site reach the main site signed; connector edits and local
 * posts don't; retries with backoff then failed and Retry; drift resolution; the pull route.
 *
 * @covers TC-HUB-004
 * @covers TC-HUB-004b
 * @covers TC-HUB-004c
 * @covers TC-HUB-004d
 * @covers TC-HUB-004e
 * @covers TC-HUB-004f
 */
final class WebhooksTest extends IntegrationTestCase {

	/**
	 * Post id.
	 *
	 * @var int
	 */
	private int $post_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->pair();
		$this->post_id = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload() )->get_data()['post_id'];
	}

	/**
	 * Run every queued delivery job once.
	 */
	private function deliver_all(): void {
		foreach ( _get_cron_array() as $time => $hooks ) {
			foreach ( $hooks[ WebhookDispatcher::JOB ] ?? array() as $key => $event ) {
				wp_unschedule_event( (int) $time, WebhookDispatcher::JOB, $event['args'] );
				$this->connector->webhooks->deliver( $event['args'][0] );
			}
		}
	}

	public function test_edits_trash_and_unpublish_on_the_site_send_signed_webhooks(): void {
		$this->markTestSkipped( 'M7-T11: needs a real connected site (no editorial modules); in this suite the main site\'s modules are loaded.' );

		$this->assertSame( array(), $this->connector->events->all(), 'The connector request itself raised nothing.' );

		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Blog Editor',
			)
		);
		wp_set_current_user( $editor );
		wp_update_post(
			array(
				'ID'         => $this->post_id,
				'post_title' => 'Edited on the blog',
			)
		);
		wp_trash_post( $this->post_id );
		wp_untrash_post( $this->post_id );
		wp_update_post(
			array(
				'ID'          => $this->post_id,
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $this->post_id,
				'post_status' => 'draft',
			)
		);
		wp_set_current_user( 0 );
		$this->deliver_all();

		$events = array_column( $this->master->webhooks, 'event' );
		$this->assertContains( 'post.updated', $events );
		$this->assertContains( 'post.trashed', $events );
		$this->assertContains( 'post.unpublished', $events );
		$this->assertSame( count( $this->master->webhooks ), count( array_unique( array_keys( $this->master->webhooks ) ) ) );

		$updated = array_values( array_filter( $this->master->webhooks, static fn( array $e ): bool => 'post.updated' === $e['event'] ) )[0];
		$this->assertSame( array(), Schemas::validate( 'webhook-event', $updated ) );
		$this->assertSame( 'pt_01', $updated['data']['remote_id'] );
		$this->assertSame( $this->post_id, $updated['data']['post_id'] );
		$this->assertSame( 'Blog Editor', $updated['data']['editor']['name'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $updated['data']['content_hash'] );
		$this->assertSame( 'drifted', get_post_meta( $this->post_id, '_eorb_hub_drift', true ) );

		foreach ( $this->master->requests_to( Endpoint::MASTER_WEBHOOKS ) as $request ) {
			$this->assertSame( 202, $request['status'], 'Every webhook verified on the main site.' );
		}
	}

	public function test_local_posts_and_connector_edits_send_nothing(): void {
		$local = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_update_post(
			array(
				'ID'         => $local,
				'post_title' => 'Changed',
			)
		);
		wp_trash_post( $local );

		$this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload( array( 'title' => 'From the main site' ) ) );
		$this->signed( 'DELETE', '/connector/publications/pt_01', array( 'mode' => 'unpublish' ) );

		$this->assertSame( array(), $this->connector->events->all() );
	}

	public function test_failures_retry_with_backoff_for_24_hours_then_fail_and_retry_works(): void {
		$this->master->webhook_status = 503;
		wp_update_post(
			array(
				'ID'         => $this->post_id,
				'post_title' => 'Edited while the main site is down',
			)
		);
		$event    = $this->connector->events->all()[0];
		$start    = (int) strtotime( $event['occurred_at'] );
		$expected = array( 60, 300, 1800, 7200, 21600, 43200 );

		$now                 = $start;
		$clock               = static function () use ( &$now ): int {
			return $now;
		};
		$this->master->clock = $clock;
		$dispatcher          = new WebhookDispatcher( $this->connector->settings, $this->connector->events, $this->connector->log, $this->connector->health, $clock );

		$delays = array();
		do {
			$state = $dispatcher->deliver( $event['event_id'] );
			$fresh = $this->connector->events->get( $event['event_id'] );
			if ( EventLog::PENDING === $state ) {
				$delays[] = (int) $fresh['next_at'] - $now;
				$now      = (int) $fresh['next_at'];
			}
		} while ( EventLog::PENDING === $state );

		$this->assertSame( $expected, $delays );
		$this->assertSame( EventLog::FAILED, $state );
		$this->assertSame( 7, $this->connector->events->get( $event['event_id'] )['attempts'] );
		$this->assertCount( 7, $this->master->requests_to( Endpoint::MASTER_WEBHOOKS ) );
		$this->assertSame( array(), $this->master->webhooks );

		$failed = $this->as_user( $this->admin, 'GET', '/pairing/webhooks/failed' )->get_data();
		$this->assertCount( 1, $failed );
		$this->assertSame( $event['event_id'], $failed[0]['event_id'] );
		$this->assertSame( 1, $this->as_user( $this->admin, 'GET', '/pairing' )->get_data()['failed_webhooks'] );

		$this->master->webhook_status = 202;
		$this->master->clock          = static fn(): int => time();
		$retry                        = $this->as_user( $this->admin, 'POST', '/pairing/webhooks/' . $event['event_id'] . '/retry' );
		$this->assertSame( array( 'queued' => true ), $retry->get_data() );
		$this->deliver_all();

		$this->assertArrayHasKey( $event['event_id'], $this->master->webhooks, 'Same event_id, delivered.' );
		$this->assertSame( 0, $this->as_user( $this->admin, 'GET', '/pairing' )->get_data()['failed_webhooks'] );
		$this->assertSame( 404, $this->as_user( $this->admin, 'POST', '/pairing/webhooks/' . $event['event_id'] . '/retry' )->get_status() );
	}

	public function test_master_wins_overwrites_the_drifted_post(): void {
		wp_update_post(
			array(
				'ID'         => $this->post_id,
				'post_title' => 'Edited on the blog',
			)
		);
		$this->assertSame( 'drifted', get_post_meta( $this->post_id, '_eorb_hub_drift', true ) );
		$events = count( $this->connector->events->all() );

		$response = $this->signed(
			'POST',
			'/connector/publications/pt_01/resolve',
			array(),
			array(
				'winner'  => 'master',
				'payload' => $this->payload( array( 'title' => 'The main site version' ) ),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'The main site version', get_post( $this->post_id )->post_title );
		$this->assertSame( 'none', get_post_meta( $this->post_id, '_eorb_hub_drift', true ) );
		$this->assertSame( 'master', $this->connector->log->find( 'hub.drift_resolved' )[0]['meta']['winner'] );
		$this->assertCount( $events, $this->connector->events->all(), 'Resolving raises no webhook.' );
	}

	public function test_missed_events_are_pulled_in_order(): void {
		$this->master->unreachable = true;
		wp_update_post(
			array(
				'ID'         => $this->post_id,
				'post_title' => 'One',
			)
		);
		wp_trash_post( $this->post_id );
		$this->deliver_all();
		$this->master->unreachable = false;
		$all                       = $this->connector->events->all();
		$this->assertCount( 2, $all );

		$pulled = $this->signed( 'GET', '/connector/events' )->get_data();
		$this->assertSame( array( 'post.updated', 'post.trashed' ), array_column( $pulled, 'event' ) );

		$since = $this->signed( 'GET', '/connector/events', array( 'since_event_id' => $all[0]['event_id'] ) )->get_data();
		$this->assertSame( array( $all[1]['event_id'] ), array_column( $since, 'event_id' ) );
		$this->assertSame( array(), Schemas::validate( 'webhook-event', $since[0] ) );
	}

	public function test_structure_changes_are_debounced_into_one_event(): void {
		self::factory()->category->create( array( 'name' => 'New' ) );
		self::factory()->tag->create( array( 'name' => 'tag-new' ) );
		$this->assertNotFalse( wp_next_scheduled( WebhookDispatcher::STRUCTURE_JOB ) );

		$this->connector->webhooks->structure_due();

		$events = $this->connector->events->all();
		$this->assertSame( 'structure.changed', $events[ count( $events ) - 1 ]['event'] );
		$this->assertSame( array( 'categories', 'tags' ), $events[ count( $events ) - 1 ]['data']['changed'] );
	}
}
