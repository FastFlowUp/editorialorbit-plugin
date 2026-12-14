<?php
/**
 * Campaign health: the recalculation job, the manual setting and its notifications (M1-T104).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignHealth;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Jobs\CampaignHealthJob;

/**
 * EO-PLAN-027 and EO-PLAN-020 through `/campaigns` and `eorb_campaign_health_recalc`.
 */
final class CampaignHealthTest extends CampaignsTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->clear_jobs();
	}

	public function tear_down(): void {
		$this->clear_jobs();
		parent::tear_down();
	}

	/**
	 * A task in sub-campaign C changes; the per-campaign job is queued once (debounced) for C,
	 * and running it updates the health of C and its parent P.
	 *
	 * @covers TC-PLAN-020c
	 */
	public function test_job_updates_the_parent_after_a_task_change(): void {
		$this->sign_in( 'editor' );
		$parent = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$child  = $this->make_campaign(
			array(
				'title'     => 'EMEA push',
				'parent_id' => $parent,
			)
		);
		$this->make_task( array( 'campaign_id' => $child ) );
		$late = $this->make_task(
			array(
				'campaign_id' => $child,
				'due_at'      => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);

		$task = $this->container()->get( TaskRepository::class )->get( $late );
		$this->assertNotNull( $task );
		do_action( 'eorb_task_updated', $task, array( 'due_at' => array( null, $task->due_at ) ), 'ui' );
		$this->container()->get( CampaignHealthJob::class )->task_status_changed( $task );

		if ( ( new JobScheduler() )->is_ready() ) {
			$pending = ( new JobScheduler() )->pending( CampaignHealthJob::HOOK, array( 'campaign_id' => $child ), CampaignHealthJob::MODULE );
			$this->assertCount( 1, $pending );
			$this->assertGreaterThan( time() + 30, array_values( $pending )[0]['timestamp'] );
		}

		do_action( 'eorb_campaign_health_recalc', array( 'campaign_id' => $child ) );

		// 1 of 2 overdue: more than 25%, so Off track on both levels.
		$this->assertSame( 'off_track', $this->stored( $child )->health );
		$this->assertSame( 'off_track', $this->stored( $parent )->health );
		$data = $this->call( 'GET', '/campaigns/' . $parent )->get_data();
		$this->assertSame( 'off_track', $data['health'] );
		$this->assertSame( 1, $data['progress']['late'] );
		$this->assertNotNull( $data['health_updated_at'] );

		// The late task is published: back on track after the next run.
		$this->container()->get( TaskRepository::class )->update(
			$late,
			array(
				'status'       => 'published',
				'published_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		do_action( 'eorb_campaign_health_recalc', array( 'campaign_id' => $child ) );
		$this->assertSame( 'on_track', $this->stored( $parent )->health );
	}

	/**
	 * The owner sets the health by hand with a note; it shows until the tasks change, then
	 * it is worked out again. The daily run leaves it alone.
	 *
	 * @covers TC-PLAN-027b
	 */
	public function test_manual_setting_wins_until_the_tasks_change(): void {
		$this->sign_in( 'administrator' );
		$owner    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$campaign = $this->make_campaign(
			array(
				'title'    => 'CPN-3 launch',
				'owner_id' => $owner,
			)
		);
		wp_set_current_user( $owner );

		$response = $this->call(
			'PATCH',
			'/campaigns/' . $campaign,
			array(
				'health'      => 'at_risk',
				'health_note' => 'Legal review is slow',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 'at_risk', $data['health'] );
		$this->assertTrue( $data['health_manual'] );
		$this->assertSame( 'Legal review is slow', $data['health_note'] );

		// Daily run: still manual.
		do_action( 'eorb_campaign_health_recalc', array() );
		$this->assertTrue( $this->stored( $campaign )->health_manual );
		$this->assertSame( 'at_risk', $this->stored( $campaign )->health );

		// A task joins the campaign: recalculated, the note goes.
		$task = $this->make_task();
		$this->link( $task, array( $campaign ) );
		do_action( 'eorb_campaign_health_recalc', array( 'campaign_id' => $campaign ) );

		$after = $this->stored( $campaign );
		$this->assertSame( 'on_track', $after->health );
		$this->assertFalse( $after->health_manual );
		$this->assertNull( $after->health_note );

		$entries = $this->entries( $campaign, 'campaign.health_changed' );
		$this->assertCount( 2, $entries );
		$this->assertSame(
			array(
				'health' => 'at_risk',
				'manual' => true,
			),
			json_decode( (string) $entries[0]['after_value'], true )
		);
		$this->assertSame( 'Legal review is slow', json_decode( (string) $entries[0]['meta'], true )['note'] );
		$this->assertSame( $owner, (int) $entries[0]['actor_id'] );
		$this->assertSame( 0, (int) $entries[1]['actor_id'] );
	}

	/**
	 * Back to automatic with `health: null`; the value is worked out at once.
	 *
	 * @covers TC-PLAN-027b
	 */
	public function test_null_goes_back_to_automatic(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();
		$this->call(
			'PATCH',
			'/campaigns/' . $campaign,
			array(
				'health'      => 'off_track',
				'health_note' => 'Budget cut',
			)
		);
		$this->assertSame( 'off_track', $this->stored( $campaign )->health );

		$data = $this->call( 'PATCH', '/campaigns/' . $campaign, array( 'health' => null ) )->get_data();

		$this->assertSame( 'on_track', $data['health'] );
		$this->assertFalse( $data['health_manual'] );
		$this->assertNull( $data['health_note'] );
	}

	/**
	 * A health change is logged and sent to the owner and followers, not to the person who
	 * made it, and not to a follower who can no longer see the campaign.
	 *
	 * @covers TC-PLAN-027c
	 */
	public function test_change_is_logged_and_notified(): void {
		$manager  = $this->sign_in( 'editor' );
		$owner    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$writer   = self::factory()->user->create( array( 'role' => 'author' ) );
		$campaign = $this->make_campaign(
			array(
				'title'    => 'CPN-3 launch',
				'owner_id' => $owner,
			)
		);
		$this->container()->get( WatcherRepository::class )->set( 'campaign', $campaign, $writer, WatcherRepository::SOURCE_MANUAL );
		$this->container()->get( WatcherRepository::class )->set( 'campaign', $campaign, $manager, WatcherRepository::SOURCE_MANUAL );

		$fired = array();
		$watch = static function ( Campaign $changed, string $old, string $next, bool $manual ) use ( &$fired ): void {
			$fired[] = array( $changed->id, $old, $next, $manual );
		};
		add_action( 'eorb_campaign_health_changed', $watch, 10, 4 );

		// Worked out: a task is overdue.
		$this->make_task(
			array(
				'campaign_id' => $campaign,
				'due_at'      => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);
		$this->make_task( array( 'campaign_id' => $campaign ) );
		$this->make_task( array( 'campaign_id' => $campaign ) );
		$this->make_task( array( 'campaign_id' => $campaign ) );
		do_action( 'eorb_campaign_health_recalc', array( 'campaign_id' => $campaign ) );

		remove_action( 'eorb_campaign_health_changed', $watch, 10 );

		$this->assertSame( array( array( $campaign, 'on_track', 'at_risk', false ) ), $fired );
		$this->assertCount( 1, $this->entries( $campaign, 'campaign.health_changed' ) );
		$this->assertEqualsCanonicalizing( array( $owner, $writer, $manager ), $this->notified( $campaign ) );

		// Set by hand by the manager: the owner and the writer hear, the manager doesn't.
		$this->call(
			'PATCH',
			'/campaigns/' . $campaign,
			array(
				'health'      => 'off_track',
				'health_note' => 'The launch slipped',
			)
		);
		$this->assertEqualsCanonicalizing( array( $owner, $writer ), array_slice( $this->notified( $campaign ), 3 ) );

		// Nothing changes: nothing is logged or sent.
		do_action( 'eorb_campaign_health_recalc', array() );
		$this->assertCount( 2, $this->entries( $campaign, 'campaign.health_changed' ) );
		$this->assertCount( 5, $this->notified( $campaign ) );
	}

	/**
	 * New dates recalculate at once: the end date passed with a task not done is Off track
	 * (TC-PLAN-013d); a campaign that ended with every task published is On track.
	 *
	 * @covers TC-PLAN-013d
	 * @covers TC-PLAN-013e
	 */
	public function test_dates_recalculate_at_once(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign( array( 'start_date' => '2026-01-01' ) );
		$task     = $this->make_task( array( 'campaign_id' => $campaign ) );

		$yesterday = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -1 day' ) );
		$data      = $this->call( 'PATCH', '/campaigns/' . $campaign, array( 'end_date' => $yesterday ) )->get_data();
		$this->assertSame( 'off_track', $data['health'] );

		$this->container()->get( TaskRepository::class )->update(
			$task,
			array(
				'status'       => 'published',
				'published_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		do_action( 'eorb_campaign_health_recalc', array() );
		$data = $this->call( 'GET', '/campaigns/' . $campaign )->get_data();
		$this->assertSame( 'on_track', $data['health'] );
		$this->assertSame( 1, $data['progress']['done'] );
		$this->assertSame( 100, $data['rollup']['published_pct'] );
	}

	/**
	 * Who may set health: `eorb_manage_campaigns`, or the owner for `health` and
	 * `health_note` only. Permission comes before validation.
	 *
	 * @covers TC-PLAN-027b
	 */
	public function test_permissions_and_validation(): void {
		$this->sign_in( 'administrator' );
		$owner    = self::factory()->user->create( array( 'role' => 'author' ) );
		$other    = self::factory()->user->create( array( 'role' => 'author' ) );
		$campaign = $this->make_campaign( array( 'owner_id' => $owner ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'PATCH', '/campaigns/' . $campaign, array( 'health' => 'nonsense' ) )->get_status() );

		wp_set_current_user( $other );
		$this->assertSame( 403, $this->call( 'PATCH', '/campaigns/' . $campaign, array( 'health' => 'nonsense' ) )->get_status() );

		wp_set_current_user( $owner );
		$shape = $this->call( 'GET', '/campaigns/' . $campaign )->get_data();
		$this->assertTrue( $shape['can']['set_health'] );
		$this->assertFalse( $shape['can']['edit'] );
		$this->assertSame(
			403,
			$this->call(
				'PATCH',
				'/campaigns/' . $campaign,
				array(
					'health'      => 'at_risk',
					'health_note' => 'x',
					'title'       => 'Renamed',
				)
			)->get_status()
		);
		$this->assertSame( 403, $this->call( 'PATCH', '/campaigns/' . $campaign, array( 'title' => 'Renamed' ) )->get_status() );

		$bad = $this->call( 'PATCH', '/campaigns/' . $campaign, array( 'health' => 'nonsense' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'rest_invalid_param', $bad->get_data()['code'] );
		$this->assertArrayHasKey( 'health', $bad->get_data()['data']['params'] );

		$no_note = $this->call( 'PATCH', '/campaigns/' . $campaign, array( 'health' => 'at_risk' ) );
		$this->assertSame( 400, $no_note->get_status() );
		$this->assertArrayHasKey( 'health_note', $no_note->get_data()['data']['params'] );
		$this->assertSame( 'on_track', $this->stored( $campaign )->health );

		$long = $this->call(
			'PATCH',
			'/campaigns/' . $campaign,
			array(
				'health'      => 'at_risk',
				'health_note' => str_repeat( 'a', 501 ),
			)
		);
		$this->assertSame( 400, $long->get_status() );

		$ok = $this->call(
			'PATCH',
			'/campaigns/' . $campaign,
			array(
				'health'      => 'at_risk',
				'health_note' => 'Waiting on legal',
			)
		);
		$this->assertSame( 200, $ok->get_status(), (string) wp_json_encode( $ok->get_data() ) );
		$this->assertSame( 'at_risk', $ok->get_data()['health'] );

		// A manager's PATCH with a bad health saves nothing else either.
		$this->sign_in( 'editor' );
		$refused = $this->call(
			'PATCH',
			'/campaigns/' . $campaign,
			array(
				'title'  => 'Renamed',
				'health' => 'nonsense',
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertNotSame( 'Renamed', $this->stored( $campaign )->title );
	}

	/**
	 * Debounce: two changes queue one run per campaign; moving a sub-campaign queues the old
	 * and new parents.
	 */
	public function test_queue_is_one_run_per_campaign(): void {
		if ( ! ( new JobScheduler() )->is_ready() ) {
			$this->markTestSkipped( 'Action Scheduler is not ready.' );
		}

		$this->sign_in( 'editor' );
		$first  = $this->make_campaign( array( 'title' => 'First' ) );
		$second = $this->make_campaign( array( 'title' => 'Second' ) );
		$child  = $this->make_campaign(
			array(
				'title'     => 'Child',
				'parent_id' => $first,
			)
		);

		$job = new CampaignHealthJob(
			$this->container()->get( CampaignHealth::class ),
			$this->container()->get( CampaignRepository::class ),
			new JobScheduler()
		);
		$job->queue( array( $first ) );
		$job2 = new CampaignHealthJob(
			$this->container()->get( CampaignHealth::class ),
			$this->container()->get( CampaignRepository::class ),
			new JobScheduler()
		);
		$job2->queue( array( $first ) );

		$scheduler = new JobScheduler();
		$this->assertCount( 1, $scheduler->pending( CampaignHealthJob::HOOK, array( 'campaign_id' => $first ), CampaignHealthJob::MODULE ) );

		$this->call( 'POST', '/campaigns/' . $child . '/move', array( 'parent_id' => $second ) );
		$this->assertCount( 1, $scheduler->pending( CampaignHealthJob::HOOK, array( 'campaign_id' => $first ), CampaignHealthJob::MODULE ) );
		$this->assertCount( 1, $scheduler->pending( CampaignHealthJob::HOOK, array( 'campaign_id' => $second ), CampaignHealthJob::MODULE ) );
	}

	/**
	 * The campaign as stored now.
	 *
	 * @param int $id Campaign ID.
	 */
	private function stored( int $id ): Campaign {
		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$campaign = $campaigns->get( $id );
		$this->assertNotNull( $campaign );

		return $campaign;
	}

	/**
	 * Who got `campaign_health_changed` for a campaign, oldest first.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<int>
	 */
	private function notified( int $campaign_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM %i WHERE event_type = 'campaign_health_changed' AND object_type = 'campaign' AND object_id = %d ORDER BY id", $wpdb->prefix . 'eorb_notifications', $campaign_id ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Activity rows for a campaign, oldest first.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $action      Only this action.
	 * @return list<array<string, mixed>>
	 */
	private function entries( int $campaign_id, string $action ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE object_type = 'campaign' AND object_id = %d AND action = %s ORDER BY id", $wpdb->prefix . 'eorb_activity', $campaign_id, $action ), ARRAY_A );

		return array_values( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Cancel queued health runs.
	 */
	private function clear_jobs(): void {
		$scheduler = new JobScheduler();
		foreach ( array_keys( $scheduler->pending( CampaignHealthJob::HOOK, array(), CampaignHealthJob::MODULE ) ) as $action_id ) {
			\ActionScheduler::store()->cancel_action( $action_id );
		}
	}
}
