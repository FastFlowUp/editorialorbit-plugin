<?php
/**
 * Schedule on approval (R170): a future publish time set before approval schedules the task
 * when the last approval passes.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Support\Dates;

/**
 * Approve with Undo answers `scheduled_at`; closing the Undo window schedules; Undo reverts
 * both; without a future time, or with nobody who can publish, the task stays Approved.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Runs\WorkflowService
 * @covers \EditorialOrbit\Modules\Workflows\Rest\RunController
 */
final class ScheduleOnApprovalTest extends WorkflowsTestCase {

	/**
	 * A submitted task created by someone with `$owner_role`: [task ID, approver ID].
	 *
	 * @param string      $owner_role Role of the task's creator.
	 * @param string|null $planned    Publish time (ISO), or null.
	 * @return array{0: int, 1: int}
	 */
	private function submitted( string $owner_role, ?string $planned ): array {
		$this->sign_in( $owner_role );
		$id = $this->make_task( null === $planned ? array() : array( 'planned_at' => $planned ) );
		$this->workflows()->submit( $this->task( $id ) );

		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		wp_set_current_user( $approver );

		return array( $id, $approver );
	}

	/**
	 * A week from now at 09:00 UTC: [ISO, stored UTC].
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function next_week(): array {
		$time = strtotime( gmdate( 'Y-m-d 09:00:00', time() + WEEK_IN_SECONDS ) . ' UTC' );

		return array( gmdate( 'Y-m-d\TH:i:s\Z', $time ), gmdate( 'Y-m-d H:i:s', $time ) );
	}

	/**
	 * Close the approver's Undo window now (the `eorb_approval_finalize` job).
	 *
	 * @param int $task_id  Task.
	 * @param int $approver Approver.
	 */
	private function close_undo_window( int $task_id, int $approver ): bool {
		$row = $this->workflows()->undoable_approval( $this->task( $task_id ), $approver );
		$this->assertNotNull( $row );

		return $this->workflows()->finalize_approval( $row->id );
	}

	/**
	 * The last approval with a future publish time: the answer says when, the task is
	 * scheduled once the Undo window closes, by the creator who can publish.
	 *
	 * @covers TC-WF-006 (R170)
	 */
	public function test_closing_the_undo_window_schedules_the_task(): void {
		list( $iso, $gmt )     = self::next_week();
		list( $id, $approver ) = $this->submitted( 'editor', $iso );
		$creator               = $this->task( $id )->created_by;

		$approved = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assertSame( 200, $approved->get_status(), (string) wp_json_encode( $approved->get_data() ) );
		$this->assertSame( Dates::to_iso( $gmt ), $approved->get_data()['scheduled_at'] );
		$this->assertSame( 'approved', $this->task( $id )->status, 'Nothing is scheduled during the Undo window.' );

		$this->assertTrue( $this->close_undo_window( $id, $approver ) );

		$task = $this->task( $id );
		$this->assertSame( 'scheduled', $task->status );
		$post = get_post( (int) $task->post_id );
		$this->assertSame( 'future', $post?->post_status );
		$this->assertSame( $gmt, $post?->post_date_gmt );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$by = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT scheduled_by FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_tasks', $id ) );
		$this->assertSame( $creator, $by, 'The approver can\'t publish, so the creator schedules it.' );
	}

	/**
	 * Undo inside the window reverts the approval and the scheduling with it.
	 *
	 * @covers TC-WF-006 (R170)
	 */
	public function test_undo_reverts_the_approval_and_the_scheduling(): void {
		list( $iso )           = self::next_week();
		list( $id, $approver ) = $this->submitted( 'editor', $iso );

		$approved = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assertSame( 200, $approved->get_status() );
		$row = $this->workflows()->undoable_approval( $this->task( $id ), $approver );
		$this->assertNotNull( $row );

		$undone = $this->call( 'POST', '/tasks/' . $id . '/run/undo-approve', array( 'undo_token' => $approved->get_data()['undo_token'] ) );
		$this->assertSame( 200, $undone->get_status(), (string) wp_json_encode( $undone->get_data() ) );

		$this->assertFalse( $this->workflows()->finalize_approval( $row->id ), 'The job finds nothing to finalize.' );
		$task = $this->task( $id );
		$this->assertSame( 'in-review', $task->status );
		$this->assertNotSame( 'future', get_post_status( (int) $task->post_id ) );
	}

	/**
	 * Without a future publish time the task stays Approved.
	 *
	 * @covers TC-WF-006 (R170)
	 */
	public function test_without_a_future_time_it_stays_approved(): void {
		list( $id, $approver ) = $this->submitted( 'editor', null );

		$approved = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assertNull( $approved->get_data()['scheduled_at'] );
		$this->assertTrue( $this->close_undo_window( $id, $approver ) );

		$this->assertSame( 'approved', $this->task( $id )->status );
	}

	/**
	 * When neither the approver nor the creator can publish, nobody could publish it at its
	 * time, so it stays Approved for a publisher to schedule.
	 *
	 * @covers TC-WF-006 (R170)
	 */
	public function test_nobody_who_can_publish_leaves_it_approved(): void {
		list( $iso )           = self::next_week();
		list( $id, $approver ) = $this->submitted( 'author', $iso );

		$approved = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assertNull( $approved->get_data()['scheduled_at'] );
		$this->assertTrue( $this->close_undo_window( $id, $approver ) );

		$this->assertSame( 'approved', $this->task( $id )->status );
	}

	/**
	 * Approving without Undo (`PATCH status: approved`) schedules at once.
	 *
	 * @covers TC-WF-006 (R170)
	 */
	public function test_approving_without_undo_schedules_at_once(): void {
		list( $iso, $gmt ) = self::next_week();
		list( $id )        = $this->submitted( 'editor', $iso );

		$done = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'approved' ) );

		$this->assertSame( 200, $done->get_status(), (string) wp_json_encode( $done->get_data() ) );
		$this->assertSame( 'scheduled', $this->task( $id )->status );
		$this->assertSame( $gmt, get_post( (int) $this->task( $id )->post_id )?->post_date_gmt );
	}
}
