<?php
/**
 * Reopen a finished task (M1-T96, EO-WF-022), and what a published task offers.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledPublishJob;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use WP_REST_Response;

/**
 * `POST /tasks/{id}/run/reopen`, the `reopen` action, and no step actions on a published task.
 */
final class ReopenRunTest extends WorkflowsTestCase {

	public function tear_down(): void {
		as_unschedule_all_actions( '', array(), JobScheduler::group( ScheduledPublishJob::MODULE ) );
		delete_option( DefaultWorkflowInstaller::SETTINGS_OPTION );
		parent::tear_down();
	}

	/**
	 * Notifications of an event, as user IDs.
	 *
	 * @param string $event   Event key.
	 * @param int    $task_id Task.
	 * @return list<int>
	 */
	private function notified( string $event, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE event_type = %s AND task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_notifications', $event, $task_id ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Reopen the task.
	 *
	 * @param int                  $task_id Task.
	 * @param array<string, mixed> $params  Body.
	 */
	private function reopen( int $task_id, array $params = array() ): WP_REST_Response {
		return $this->call( 'POST', '/tasks/' . $task_id . '/run/reopen', $params );
	}

	/**
	 * Available actions for the current user.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function actions_now( int $task_id ): array {
		return $this->call( 'GET', '/tasks/' . $task_id . '/run' )->get_data()['available_actions'];
	}

	/**
	 * Assert a response status, showing the body on failure.
	 *
	 * @param int              $status   Expected status.
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_status( int $status, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * An approved task (run complete) written by an editor: [task ID, approver ID].
	 *
	 * @return array{0: int, 1: int}
	 */
	private function approved_task(): array {
		$this->sign_in( 'editor' );
		$id       = $this->make_task();
		$approver = $this->approve( $id );
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertSame( Run::COMPLETED, $this->run_of( $id )?->status );

		return array( $id, $approver );
	}

	/**
	 * Approved, not published: Reopen returns the approval step to In progress, the task to
	 * In review, the approval resets and closes the approval check; logged with the reason, and
	 * the step's approver is told.
	 *
	 * @covers TC-WF-022
	 */
	public function test_reopen_an_approved_task(): void {
		list( $id, $priya ) = $this->approved_task();
		$this->assertContains( 'reopen', $this->actions_now( $id ) );

		$response = $this->reopen( $id, array( 'reason' => 'Approved the wrong draft.' ) );
		$this->assert_status( 200, $response );
		$this->assertSame( 'in-review', $response->get_data()['task']['status'] );
		$this->assertSame( 'active', $response->get_data()['run']['status'] );
		$this->assertNotNull( $response->get_data()['run']['reopened_at'] );
		$this->assertSame( 'in_progress#2', $this->step_states( $id )['approval'] );
		$this->assertSame( Run::GATE_RESET, $this->run_of( $id )?->gate_state );
		$this->assertNull( $this->task( $id )->completed_at );
		$this->assertNotNull( $this->task( $id )->reopened_at );

		$this->assertContains( 'run.reopened', $this->actions( $id ) );
		$this->assertSame( 'Approved the wrong draft.', $this->gate_entries( 'run.reopened' )[0]['reason'] );
		$this->assertSame( 'reopened', $this->gate_entries( 'approval.reset' )[0]['reason'] );
		$this->assertContains( $priya, $this->notified( 'submitted_for_review', $id ) );

		// Once it is open again there is nothing to reopen.
		$again = $this->reopen( $id );
		$this->assert_status( 409, $again );
		$this->assertSame( 'eorb_run_not_complete', $again->get_data()['code'] );

		wp_set_current_user( $priya );
		$this->assertContains( 'approve', $this->actions_now( $id ) );
	}

	/**
	 * Published: Reopen needs `confirm_published`; the post stays published, the run reopens at
	 * its last step with the approval standing, and the next content edit resets it (R18).
	 *
	 * @covers TC-WF-022b
	 */
	public function test_reopen_a_published_task(): void {
		list( $id, $approver ) = $this->approved_task();
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) ) );
		$post_id = (int) $this->task( $id )->post_id;
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( array( 'reopen' ), $this->actions_now( $id ) );

		$refused = $this->reopen( $id );
		$this->assert_status( 409, $refused );
		$this->assertSame( 'eorb_confirm_required', $refused->get_data()['code'] );
		$this->assertNull( $this->task( $id )->reopened_at );

		$response = $this->reopen( $id, array( 'confirm_published' => true ) );
		$this->assert_status( 200, $response );
		$this->assertSame( 'published', $response->get_data()['task']['status'] );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$run = $this->run_of( $id );
		$this->assertSame( Run::ACTIVE, $run?->status );
		$this->assertSame( Run::GATE_PASSED, $run?->gate_state, 'The approval stands until the content changes.' );
		$this->assertSame( 'approved#1', $this->step_states( $id )['approval'] );
		$this->assertTrue( $this->gate_entries( 'run.reopened' )[0]['still_published'] );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Q4 pricing explainer, updated',
			)
		);
		$this->assertSame( 'publish', get_post_status( $post_id ), 'The post stays live.' );
		$this->assertSame( 'published', $this->task( $id )->status );
		$this->assertSame( Run::GATE_RESET, $this->run_of( $id )?->gate_state );
		$this->assertSame( 'in_progress#2', $this->step_states( $id )['approval'] );
		$this->assertSame( 'content_changed', $this->gate_entries( 'approval.reset' )[0]['reason'] );

		// Approving it again keeps the post published and finishes the run.
		wp_set_current_user( $approver );
		$this->assertContains( 'approve', $this->actions_now( $id ) );
		$this->workflows()->approve( $this->task( $id ) );
		$this->assertSame( 'published', $this->task( $id )->status );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( Run::COMPLETED, $this->run_of( $id )?->status );
	}

	/**
	 * Not the last step's assignee and no `eorb_edit_all_tasks`: `403`.
	 *
	 * @covers TC-WF-022c
	 */
	public function test_reopen_needs_the_assignee(): void {
		// Carla writes the task (so she sees it), but the last step is the approvers'.
		$carla = $this->sign_in( 'author' );
		$id    = $this->make_task();
		$this->approve( $id );

		wp_set_current_user( $carla );
		$this->assertNotContains( 'reopen', $this->actions_now( $id ) );
		$this->assert_status( 403, $this->reopen( $id ) );
		$this->assertSame( Run::COMPLETED, $this->run_of( $id )?->status );
	}

	/**
	 * A task published without approval (R19) offers no step actions: no Approve, Ask for
	 * changes or Reassign until someone reopens it; then the approver can approve after all and
	 * the post stays published.
	 *
	 * @covers TC-WF-019
	 */
	public function test_published_task_offers_only_reopen(): void {
		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );

		$this->sign_in( 'administrator' );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/gate/override', array( 'reason' => 'Embargo lifted early by partner' ) ) );
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) ) );
		$this->assertSame( 'published', $this->task( $id )->status );
		$this->assertSame( Run::ACTIVE, $this->run_of( $id )?->status );

		wp_set_current_user( $approver );
		$this->assertSame( array( 'reopen' ), $this->actions_now( $id ) );
		$approve = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 409, $approve );
		$this->assertSame( 'eorb_transition_invalid', $approve->get_data()['code'] );

		$this->sign_in( 'editor' );
		$this->assertSame( array( 'reopen' ), $this->actions_now( $id ) );
		$this->assert_status( 200, $this->reopen( $id, array( 'confirm_published' => true ) ) );

		wp_set_current_user( $approver );
		$this->assertContains( 'approve', $this->actions_now( $id ) );
		$this->workflows()->approve( $this->task( $id ) );
		$this->assertSame( 'published', $this->task( $id )->status );
		$this->assertSame( 'publish', get_post_status( (int) $this->task( $id )->post_id ) );
	}
}
