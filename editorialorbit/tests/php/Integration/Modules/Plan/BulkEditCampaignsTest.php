<?php
/**
 * Bulk edit sets and clears a task's campaign: the immediate and background paths, the
 * preview, per-task results, Undo, permissions and the activity log.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Tasks\BulkEditService;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

/**
 * EO-PLAN-006: "set campaign" in bulk.
 */
final class BulkEditCampaignsTest extends CampaignsTestCase {

	/**
	 * Current time for the undo window.
	 *
	 * @var int
	 */
	private int $now = 0;

	public function set_up(): void {
		parent::set_up();
		$this->now = time();
		$this->container()->get( BulkEditService::class )->set_clock( fn(): int => $this->now );
	}

	/**
	 * `POST /tasks/bulk` or a sub-route.
	 *
	 * @param string               $path    Route after `/tasks/bulk`.
	 * @param int[]                $ids     Task IDs.
	 * @param array<string, mixed> $changes Changes.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function bulk( string $path, array $ids, array $changes ): array {
		$response = $this->call(
			'POST',
			'/tasks/bulk' . $path,
			array(
				'ids'     => $ids,
				'changes' => $changes,
			)
		);

		return array( $response->get_status(), (array) $response->get_data() );
	}

	/**
	 * A task's primary campaign, read fresh.
	 *
	 * @param int $task_id Task ID.
	 */
	private function campaign_of( int $task_id ): ?int {
		$tasks = $this->container()->get( TaskRepository::class );
		$tasks->forget();

		return $tasks->get( $task_id )?->campaign_id;
	}

	/**
	 * A task's linked campaigns, sorted.
	 *
	 * @param int $task_id Task ID.
	 * @return list<int>
	 */
	private function linked_of( int $task_id ): array {
		$ids = $this->container()->get( CampaignRepository::class )->linked_ids( array( $task_id ) )[ $task_id ] ?? array();
		sort( $ids );

		return array_values( $ids );
	}

	/**
	 * Activity rows (`action`, `object_type`, `object_id`) since an ID.
	 *
	 * @param int $after Last ID before the change.
	 * @return list<array{action: string, object_type: string, object_id: int}>
	 */
	private function activity_since( int $after ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT action, object_type, object_id FROM %i WHERE id > %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $after ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'action'      => (string) $row['action'],
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
			),
			$rows
		);
	}

	/**
	 * The last activity ID.
	 */
	private function last_activity(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $wpdb->prefix . 'eorb_activity' ) );
	}

	/**
	 * Set a campaign on several tasks, then clear it; each task logs `task.bulk_edited` (not
	 * `task.updated`), the campaigns log Campaign History, and Undo puts back the old primary
	 * and linked campaigns.
	 *
	 * @covers TC-PLAN-006
	 * @covers TC-PLAN-006l
	 * @covers TC-PLAN-006d
	 */
	public function test_set_and_clear_campaign_with_undo(): void {
		$this->sign_in( 'editor' );
		$launch  = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$pricing = $this->make_campaign( array( 'title' => 'Pricing' ) );
		$none    = $this->make_task();
		$other   = $this->make_task( array( 'campaign_id' => $launch ) );
		$linked  = $this->make_task();
		$this->link( $linked, array( $pricing ) );
		$same = $this->make_task( array( 'campaign_id' => $pricing ) );
		$ids  = array( $none, $other, $linked, $same );

		$last              = $this->last_activity();
		[ $status, $data ] = $this->bulk( '', $ids, array( 'campaign_id' => $pricing ) );

		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $none, $other, $linked ), $data['updated'], 'A task already in the campaign is not changed.' );
		$this->assertSame( array(), $data['failed'] );
		$this->assertIsString( $data['undo_token'] );
		foreach ( $ids as $id ) {
			$this->assertSame( $pricing, $this->campaign_of( $id ) );
		}
		$this->assertSame( array(), $this->linked_of( $linked ), 'The primary campaign is never also linked.' );

		$rows   = $this->activity_since( $last );
		$edited = array_column( array_filter( $rows, static fn( array $row ): bool => 'task.bulk_edited' === $row['action'] ), 'object_id' );
		$this->assertSame( array( $none, $other, $linked ), $edited );
		$this->assertNotContains( 'task.updated', array_column( $rows, 'action' ), 'Bulk edit logs task.bulk_edited, not task.updated.' );
		$this->assertContains(
			array(
				'action'      => 'campaign.updated',
				'object_type' => 'campaign',
				'object_id'   => $launch,
			),
			$rows,
			'The campaign the task left records it.'
		);

		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$this->assertSame( 200, $undo->get_status(), (string) wp_json_encode( $undo->get_data() ) );
		$this->assertEqualsCanonicalizing( array( $none, $other, $linked ), $undo->get_data()['restored'] );
		$this->assertNull( $this->campaign_of( $none ) );
		$this->assertSame( $launch, $this->campaign_of( $other ) );
		$this->assertNull( $this->campaign_of( $linked ) );
		$this->assertSame( array( $pricing ), $this->linked_of( $linked ), 'Undo puts the linked campaign back.' );
		$this->assertSame( $pricing, $this->campaign_of( $same ) );

		// Clear: `null` (or 0) takes the tasks out of their campaign.
		[ $status, $data ] = $this->bulk( '', array( $other, $same, $none ), array( 'campaign_id' => 0 ) );
		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $other, $same ), $data['updated'] );
		$this->assertNull( $this->campaign_of( $other ) );
		$this->assertNull( $this->campaign_of( $same ) );

		$this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$this->assertSame( $launch, $this->campaign_of( $other ) );
		$this->assertSame( $pricing, $this->campaign_of( $same ) );
	}

	/**
	 * The campaign must be live and visible to the person (`eorb_view_campaign`), else the
	 * whole request is refused; tasks the person can't edit are reported, the others saved.
	 *
	 * @covers TC-PLAN-006m
	 * @group security
	 */
	public function test_campaign_permissions(): void {
		$editor  = $this->sign_in( 'editor' );
		$member  = self::factory()->user->create( array( 'role' => 'author' ) );
		$private = $this->make_campaign(
			array(
				'title'   => 'Board only',
				'members' => array(
					'users' => array( $member ),
					'roles' => array(),
				),
			)
		);
		$open    = $this->make_campaign( array( 'title' => 'Open' ) );
		$theirs  = $this->make_task();

		$this->sign_in( 'author' );
		$mine = $this->make_task();

		foreach ( array( $private, 999999, 'nope' ) as $campaign ) {
			[ $status, $data ] = $this->bulk( '', array( $mine ), array( 'campaign_id' => $campaign ) );
			$this->assertSame( 400, $status, (string) $campaign );
			$this->assertArrayHasKey( 'campaign_id', $data['data']['params'] );
			[ $status ] = $this->bulk( '/preview', array( $mine ), array( 'campaign_id' => $campaign ) );
			$this->assertSame( 400, $status, 'Preview: ' . $campaign );
		}
		$this->assertNull( $this->campaign_of( $mine ) );

		[ $status, $data ] = $this->bulk( '', array( $mine, $theirs ), array( 'campaign_id' => $open ) );
		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $mine ), $data['updated'] );
		$this->assertSame( array( $theirs ), array_column( $data['failed'], 'id' ) );
		$this->assertContains( $data['failed'][0]['code'], array( 'rest_forbidden', 'eorb_not_found' ) );
		$this->assertSame( $open, $this->campaign_of( $mine ) );
		$this->assertNull( $this->campaign_of( $theirs ) );

		// The undo token is the author's own.
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) )->get_status() );
		$this->assertSame( $open, $this->campaign_of( $mine ) );
	}

	/**
	 * The preview counts the tasks the campaign change would move and changes nothing; the
	 * dialog's options list the campaigns.
	 *
	 * @covers TC-PLAN-006n
	 */
	public function test_preview_and_options(): void {
		$this->sign_in( 'editor' );
		$launch = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$in     = $this->make_task( array( 'campaign_id' => $launch ) );
		$out    = $this->make_task();
		$also   = $this->make_task();

		[ $status, $data ] = $this->bulk( '/preview', array( $in, $out, $also, 999999 ), array( 'campaign_id' => $launch ) );
		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( 4, $data['total'] );
		$this->assertSame( 2, $data['will_change'] );
		$this->assertSame( 1, $data['unchanged'] );
		$this->assertSame( 1, $data['blocked'] );
		$this->assertNull( $this->campaign_of( $out ) );

		[ , $data ] = $this->bulk( '/preview', array( $in, $out ), array( 'campaign_id' => null ) );
		$this->assertSame( 1, $data['will_change'] );
		$this->assertSame( $launch, $this->campaign_of( $in ) );

		$options = (array) $this->call( 'GET', '/tasks/bulk/options' )->get_data();
		$this->assertContains( 'campaign_id', $options['changes'] );
		$this->assertContains( $launch, array_column( $options['campaigns'], 'id' ) );
	}

	/**
	 * More than 50 tasks: the campaign is set by the background job, batch by batch, with
	 * per-task results; Undo starts when it's done.
	 *
	 * @covers TC-PLAN-006n
	 */
	public function test_background_campaign_change(): void {
		$this->sign_in( 'editor' );
		$launch = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$ids    = array();
		for ( $i = 0; $i < BulkEditService::SYNC_LIMIT + 5; $i++ ) {
			$ids[] = $this->make_task();
		}

		$response = $this->call(
			'POST',
			'/tasks/bulk',
			array(
				'ids'     => $ids,
				'changes' => array( 'campaign_id' => $launch ),
			)
		);
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$job = (array) $response->get_data();
		$this->assertNull( $this->campaign_of( $ids[0] ), 'Nothing changes before the job runs.' );

		$bulk     = $this->container()->get( BulkEditService::class );
		$progress = $job;
		for ( $i = 0; $i < 5 && 'done' !== $progress['status']; $i++ ) {
			$bulk->run_job( array( 'job_id' => $job['job_id'] ) );
			$progress = $bulk->job( $job['job_id'] );
		}
		$this->assertSame( 'done', $progress['status'] );
		$this->assertCount( count( $ids ), $progress['updated'] );
		$this->assertSame( array(), $progress['failed'] );
		$this->assertSame( $launch, $this->campaign_of( $ids[54] ) );

		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $progress['undo_token'] ) );
		$this->assertSame( 200, $undo->get_status() );
		$this->assertCount( count( $ids ), $undo->get_data()['restored'] );
		$this->assertNull( $this->campaign_of( $ids[54] ) );
	}
}
