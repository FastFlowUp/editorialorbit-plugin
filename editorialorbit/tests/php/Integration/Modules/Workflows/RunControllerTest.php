<?php
/**
 * Run routes: submit, withdraw, approve with Undo, Ask for changes (M1-T32).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Support\ReviewSteps;
use WP_REST_Response;

/**
 * EO-WF-002, EO-WF-003 (R17, R48, R51e, R90).
 */
final class RunControllerTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();

		// The routes are built from the fresh services the parent registered.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		ReviewSteps::reset_to( 'post' );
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
	 * POST a run action.
	 *
	 * @param int                  $task_id Task.
	 * @param string               $action  Action path.
	 * @param array<string, mixed> $params  Body.
	 */
	private function act( int $task_id, string $action, array $params = array() ): WP_REST_Response {
		return $this->call( 'POST', '/tasks/' . $task_id . '/run/' . $action, $params );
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
	 * Move an approval's time back, as if `$seconds` had passed.
	 *
	 * @param int $task_id Task.
	 * @param int $seconds Seconds.
	 */
	private function age_approval( int $task_id, int $seconds ): void {
		$run = $this->run_of( $task_id );
		$this->assertNotNull( $run );
		foreach ( $this->workflows()->latest_step_runs( $run ) as $row ) {
			if ( null !== $row->completed_at && 'approved' === $row->status ) {
				Plugin::instance()->container()->get( StepRunRepository::class )->update( $row->id, array( 'completed_at' => gmdate( 'Y-m-d H:i:s', strtotime( $row->completed_at . ' UTC' ) - $seconds ) ) );
			}
		}
	}

	/**
	 * Submit through the route: Draft completes, In review, approvers notified; the run shape;
	 * a second submit is refused without a second notification.
	 *
	 * @covers TC-WF-002
	 * @covers TC-WF-002g
	 */
	public function test_submit_route(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$id = $this->make_task();

		$run = $this->call( 'GET', '/tasks/' . $id . '/run' );
		$this->assert_status( 200, $run );
		$this->assertSame( array( 'submit', 'reassign', 'skip', 'switch_workflow' ), $run->get_data()['available_actions'] );
		$this->assertSame( 'Review and approve', $run->get_data()['workflow']['name'] );
		$this->assertSame( array( 'draft', 'approval' ), array_column( $run->get_data()['steps'], 'step_key' ) );
		$this->assertFalse( $run->get_data()['gate']['passed'] );

		$response = $this->act( $id, 'submit' );
		$this->assert_status( 200, $response );
		$this->assertSame( 'in-review', $response->get_data()['task']['status'] );
		$this->assertSame( 'in_progress', $response->get_data()['run']['steps'][1]['run']['status'] );
		$this->assertSame( 'completed', $response->get_data()['run']['steps'][0]['run']['status'] );
		$this->assertContains( 'withdraw', $response->get_data()['run']['available_actions'] );
		$this->assertSame( array( $approver ), $this->notified( 'submitted_for_review', $id ) );

		// The author can no longer act on the step: 403, nothing changes.
		$again = $this->act( $id, 'submit' );
		$this->assert_status( 403, $again );
		$this->assertSame( array( $approver ), $this->notified( 'submitted_for_review', $id ) );

		// An editor (edits all tasks) gets the transition refusal instead.
		$this->sign_in( 'editor' );
		$again = $this->act( $id, 'submit' );
		$this->assert_status( 409, $again );
		$this->assertSame( 'eorb_transition_invalid', $again->get_data()['code'] );
		$this->assertSame( array( $approver ), $this->notified( 'submitted_for_review', $id ) );
	}

	/**
	 * Submit with something missing: `409` with `data.missing[]`, still Draft.
	 *
	 * @covers TC-WF-002b
	 */
	public function test_submit_lists_missing(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task( array( 'create_post' => false ) );

		$response = $this->act( $id, 'submit' );
		$this->assert_status( 409, $response );
		$this->assertSame( 'eorb_transition_invalid', $response->get_data()['code'] );
		$this->assertSame( 'post', $response->get_data()['data']['missing'][0]['type'] );
		$this->assertSame( 'draft', $this->task( $id )->status );
	}

	/**
	 * Withdraw through the route; someone else's task can't be submitted or withdrawn.
	 *
	 * @covers TC-WF-002d
	 * @covers TC-WF-002f
	 */
	public function test_withdraw_route_and_refusals(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$other  = $this->make_task();
		$author = $this->sign_in( 'author' );
		$id     = $this->make_task();
		$this->assert_status( 200, $this->act( $id, 'submit' ) );

		// Carla: not the author, not assigned, no eorb_edit_all_tasks.
		$carla = $this->sign_in( 'author' );
		$this->assertContains( $this->act( $id, 'withdraw' )->get_status(), array( 403, 404 ) );
		$this->assertContains( $this->act( $other, 'submit' )->get_status(), array( 403, 404 ) );
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertSame( 'draft', $this->task( $other )->status );
		unset( $carla );

		wp_set_current_user( $author );
		$response = $this->act( $id, 'withdraw' );
		$this->assert_status( 200, $response );
		$this->assertSame( 'draft', $response->get_data()['task']['status'] );
		$this->assertSame(
			array(
				'draft'    => 'in_progress#2',
				'approval' => 'reset#1',
			),
			$this->step_states( $id )
		);
		$this->assertContains( 'task.withdrawn', $this->actions( $id ) );
		$this->assertSame( array( $approver ), $this->notified( 'withdrawn', $id ) );

		// Withdrawing a Draft task is refused.
		$this->assert_status( 409, $this->act( $id, 'withdraw' ) );
	}

	/**
	 * Approve: saved at once (Approved, step approved with name and time) with an Undo token;
	 * the gate stays pending and nobody is notified until the window closes; then
	 * `eorb_approval_finalize` passes the gate and notifies author and publishers once.
	 *
	 * @covers TC-WF-003
	 * @covers TC-WF-003l
	 */
	public function test_approve_waits_for_the_undo_window(): void {
		$publisher = self::factory()->user->create( array( 'role' => 'editor' ) );
		$approver  = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$author    = $this->sign_in( 'author' );
		$id        = $this->make_task();
		$this->assert_status( 200, $this->act( $id, 'submit' ) );

		wp_set_current_user( $approver );
		$run = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data();
		$this->assertSame( array( 'approve', 'request_changes', 'reassign', 'send_back', 'skip', 'switch_workflow' ), $run['available_actions'] );
		$this->assertFalse( $run['self_approval'] );

		$response = $this->act( $id, 'approve' );
		$this->assert_status( 200, $response );
		$data = $response->get_data();
		$this->assertSame( 'approved', $data['task']['status'] );
		$this->assertSame( 32, strlen( (string) $data['undo_token'] ) );
		$this->assertNotNull( $data['undo_expires_at'] );
		$this->assertSame( 'approved', $data['run']['steps'][1]['run']['status'] );
		$this->assertSame( $approver, $data['run']['steps'][1]['run']['completed_by']['id'] );
		$this->assertNotNull( $data['run']['steps'][1]['run']['completed_at'] );
		$this->assertContains( 'undo_approve', $data['run']['available_actions'] );
		$this->assertFalse( $data['run']['gate']['passed'] );
		$this->assertContains( 'step.approved', $this->actions( $id ) );

		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertNotSame( Run::GATE_PASSED, $run->gate_state );
		$this->assertNull( $run->approved_at );
		$this->assertSame( array(), $this->notified( 'approved', $id ), 'Nobody is told before the window closes.' );

		// The window closes: the job finalizes.
		$step_run_id = (int) $data['run']['steps'][1]['run']['id'];
		do_action(
			'eorb_approval_finalize',
			array(
				'task_id'     => $id,
				'run_id'      => $run->id,
				'step_run_id' => $step_run_id,
			)
		);

		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::GATE_PASSED, $run->gate_state );
		$this->assertNotNull( $run->approved_at );
		$notified = $this->notified( 'approved', $id );
		$this->assertContains( $author, $notified );
		$this->assertContains( $publisher, $notified );
		$this->assertNotContains( $approver, $notified );

		// Running it again changes nothing.
		do_action( 'eorb_approval_finalize', array( 'step_run_id' => $step_run_id ) );
		$this->assertSame( $notified, $this->notified( 'approved', $id ) );
	}

	/**
	 * Undo inside the window: step reopens, In review, `step.approval_undone`, no notification.
	 *
	 * @covers TC-WF-003j
	 */
	public function test_undo_approve(): void {
		self::factory()->user->create( array( 'role' => 'editor' ) );
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->act( $id, 'submit' );

		wp_set_current_user( $approver );
		$token = (string) $this->act( $id, 'approve' )->get_data()['undo_token'];

		$this->assert_status( 400, $this->act( $id, 'undo-approve' ) );
		$this->assert_status( 409, $this->act( $id, 'undo-approve', array( 'undo_token' => 'not-the-token' ) ) );

		// Another approver can't use someone else's token.
		$this->sign_in( 'eorb_approver' );
		$this->assert_status( 409, $this->act( $id, 'undo-approve', array( 'undo_token' => $token ) ) );

		wp_set_current_user( $approver );
		$response = $this->act( $id, 'undo-approve', array( 'undo_token' => $token ) );
		$this->assert_status( 200, $response );
		$this->assertSame( 'in-review', $response->get_data()['task']['status'] );
		$this->assertSame( 'in_progress', $response->get_data()['run']['steps'][1]['run']['status'] );
		$this->assertSame( 'active', $response->get_data()['run']['status'] );
		$this->assertContains( 'approve', $response->get_data()['run']['available_actions'] );
		$this->assertContains( 'step.approval_undone', $this->actions( $id ) );
		$this->assertSame( 'eorb-in-review', get_post_status( (int) $this->task( $id )->post_id ) );

		// A late job does nothing.
		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertFalse( $this->workflows()->finalize_approval( (int) $response->get_data()['run']['steps'][1]['run']['id'] ) );
		$this->assertSame( array(), $this->notified( 'approved', $id ) );
		$this->assertNotSame( Run::GATE_PASSED, $run->gate_state );

		// Approving again works.
		$this->assert_status( 200, $this->act( $id, 'approve' ) );
	}

	/**
	 * During the window the gate refuses scheduling; after it, Undo is `410` and the approval stands.
	 *
	 * @covers TC-WF-003k
	 */
	public function test_gate_waits_and_undo_expires(): void {
		$leo      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$id = $this->make_task( array( 'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + WEEK_IN_SECONDS ) ) );
		$this->act( $id, 'submit' );

		wp_set_current_user( $approver );
		$token = (string) $this->act( $id, 'approve' )->get_data()['undo_token'];

		wp_set_current_user( $leo );
		$scheduled = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'scheduled' ) );
		$this->assert_status( 403, $scheduled );
		$this->assertSame( 'eorb_publish_gate', $scheduled->get_data()['code'] );
		$this->assertSame( 'approved', $this->task( $id )->status );

		// Nine seconds later.
		$this->age_approval( $id, 9 );
		wp_set_current_user( $approver );
		$late = $this->act( $id, 'undo-approve', array( 'undo_token' => $token ) );
		$this->assert_status( 410, $late );
		$this->assertSame( 'eorb_undo_expired', $late->get_data()['code'] );
		$this->assertSame( 'approved', $this->task( $id )->status );

		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::GATE_PASSED, $run->gate_state );

		// Now Leo can schedule.
		wp_set_current_user( $leo );
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'scheduled' ) ) );
	}

	/**
	 * Approve refusals through the route.
	 *
	 * @covers TC-WF-003b
	 * @covers TC-WF-003c
	 * @covers TC-WF-003d
	 * @covers TC-WF-003i
	 */
	public function test_approve_refusals(): void {
		$priya = $this->sign_in( 'eorb_approver' );
		$own   = $this->make_task();
		$this->sign_in( 'author' );
		$id = $this->make_task();

		wp_set_current_user( $priya );
		$draft = $this->act( $id, 'approve' );
		$this->assert_status( 409, $draft ); // Still in Draft.

		wp_set_current_user( (int) $this->task( $id )->created_by );
		$this->act( $id, 'submit' );
		wp_set_current_user( $priya );
		$this->act( $own, 'submit' );

		$this->sign_in( 'editor' ); // Maya: no eorb_approve.
		$this->assert_status( 403, $this->act( $id, 'approve' ) );
		$this->assertNotContains( 'approve', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );

		$this->sign_in( 'editor' ); // Sam: sees the task and has eorb_approve, but isn't an approver of this step.
		wp_get_current_user()->add_cap( 'eorb_approve' );
		$not = $this->act( $id, 'approve' );
		$this->assert_status( 403, $not );
		$this->assertSame( 'eorb_not_approver', $not->get_data()['code'] );

		wp_set_current_user( $priya );
		$self = $this->act( $own, 'approve' );
		$this->assert_status( 403, $self );
		$this->assertSame( 'eorb_self_approval', $self->get_data()['code'] );
		$this->assertNotContains( 'approve', $this->call( 'GET', '/tasks/' . $own . '/run' )->get_data()['available_actions'] );

		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertSame( 'in-review', $this->task( $own )->status );
	}

	/**
	 * An Administrator's own task: allowed and flagged as self-approval; with `self_approval_admins` off, refused.
	 *
	 * @covers TC-WF-003e
	 */
	public function test_administrator_self_approval(): void {
		$this->sign_in( 'administrator' );
		$id = $this->make_task();
		$this->act( $id, 'submit' );

		$run = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data();
		$this->assertContains( 'approve', $run['available_actions'] );
		$this->assertTrue( $run['self_approval'] );

		update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array( 'self_approval_admins' => false ) + (array) get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() ) );
		$refused = $this->act( $id, 'approve' );
		$this->assert_status( 403, $refused );
		$this->assertSame( 'eorb_self_approval', $refused->get_data()['code'] );

		update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array( 'self_approval_admins' => true ) + (array) get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() ) );
		$this->assert_status( 200, $this->act( $id, 'approve' ) );
		$this->assertContains( 'step.self_approved', $this->actions( $id ) );
	}

	/**
	 * Ask for changes: comment posted with `kind = request_changes`, approval step
	 * `changes_requested`, Draft restarts, task Draft + Needs changes, author notified, logged.
	 *
	 * @covers TC-WF-003f
	 */
	public function test_ask_for_changes(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$author   = $this->sign_in( 'author' );
		$id       = $this->make_task();
		$this->act( $id, 'submit' );

		wp_set_current_user( $approver );
		$response = $this->act( $id, 'request-changes', array( 'comment' => 'Tighten the intro, please.' ) );
		$this->assert_status( 200, $response );
		$data = $response->get_data();

		$this->assertSame( 'draft', $data['task']['status'] );
		$this->assertTrue( $data['task']['is_sent_back'] );
		$this->assertSame( 'Needs changes', $data['task']['status_label'] );
		$this->assertTrue( $this->task( $id )->is_sent_back );
		$this->assertSame( 'draft', get_post_status( (int) $this->task( $id )->post_id ) );
		$this->assertSame( 'request_changes', $data['comment']['kind'] );
		$this->assertSame(
			array(
				'draft'    => 'in_progress#2',
				'approval' => 'changes_requested#1',
			),
			$this->step_states( $id )
		);
		$this->assertContains( 'step.changes_requested', $this->actions( $id ) );
		$this->assertSame( array( $author ), $this->notified( 'changes_requested', $id ) );
		$this->assertSame( array(), $this->notified( 'assigned', $id ), 'The author gets one notification, not two.' );

		// Submitting again clears Needs changes and opens a second approval attempt.
		wp_set_current_user( $author );
		$again = $this->act( $id, 'submit' );
		$this->assert_status( 200, $again );
		$this->assertFalse( $again->get_data()['task']['is_sent_back'] );
		$this->assertSame( 'in_progress#2', $this->step_states( $id )['approval'] );
	}

	/**
	 * Ask for changes needs a comment of 1–5,000 characters; nothing changes otherwise.
	 *
	 * @covers TC-WF-003g
	 */
	public function test_ask_for_changes_needs_a_comment(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->act( $id, 'submit' );

		wp_set_current_user( $approver );
		$empty = $this->act( $id, 'request-changes', array( 'comment' => '  ' ) );
		$this->assert_status( 400, $empty );
		$this->assertSame( 'eorb_comment_required', $empty->get_data()['code'] );
		$this->assert_status( 400, $this->act( $id, 'request-changes' ) );

		$long = $this->act( $id, 'request-changes', array( 'comment' => str_repeat( 'a', 5001 ) ) );
		$this->assert_status( 400, $long );

		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertNotContains( 'step.changes_requested', $this->actions( $id ) );
	}

	/**
	 * Complete on a work step completes it with the user's name and time and starts the next
	 * step (here Free's approval step, so the task is In review and the approver is notified).
	 *
	 * @covers TC-WF-010
	 */
	public function test_complete_a_work_step(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$author   = $this->sign_in( 'author' );
		$id       = $this->make_task();

		$response = $this->act( $id, 'complete', array( 'comment' => 'Ready for a look.' ) );
		$this->assert_status( 200, $response );
		$data = $response->get_data();
		$this->assertSame( 'in-review', $data['task']['status'] );
		$this->assertSame( 'completed', $data['run']['steps'][0]['run']['status'] );
		$this->assertSame( $author, $data['run']['steps'][0]['run']['completed_by']['id'] );
		$this->assertNotNull( $data['run']['steps'][0]['run']['completed_at'] );
		$this->assertSame( 'in_progress', $data['run']['steps'][1]['run']['status'] );
		$this->assertSame( array( $approver ), $this->notified( 'submitted_for_review', $id ) );
		$this->assertContains( 'step.completed', $this->actions( $id ) );
	}

	/**
	 * Complete with something missing: `409 eorb_step_incomplete` with `data.missing[]`.
	 *
	 * @covers TC-WF-010b
	 */
	public function test_complete_lists_missing(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task( array( 'create_post' => false ) );

		$response = $this->act( $id, 'complete' );
		$this->assert_status( 409, $response );
		$this->assertSame( 'eorb_step_incomplete', $response->get_data()['code'] );
		$this->assertSame( 'post', $response->get_data()['data']['missing'][0]['type'] );
		$this->assertSame( 'in_progress#1', $this->step_states( $id )['draft'] );
	}

	/**
	 * Complete on an approval step approves it and needs `eorb_approve`: an editor who edits
	 * every task but can't approve gets `403`; the approver's complete is recorded Approved.
	 *
	 * @covers TC-WF-010c
	 * @covers TC-WF-010d
	 */
	public function test_complete_an_approval_step_approves_it(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->act( $id, 'submit' );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $editor )->add_cap( 'eorb_approve', false );
		wp_set_current_user( $editor );
		$this->assertFalse( current_user_can( 'eorb_approve' ) );
		$this->assert_status( 403, $this->act( $id, 'complete' ) );
		$this->assertSame( 'in_progress#1', $this->step_states( $id )['approval'] );

		wp_set_current_user( $approver );
		$response = $this->act( $id, 'complete' );
		$this->assert_status( 200, $response );
		$this->assertSame( 'approved#1', $this->step_states( $id )['approval'] );
		$this->assertNotNull( $response->get_data()['undo_token'], 'Completing an approval step is Approve, with its Undo.' );
		$this->assertSame( 'approved', $response->get_data()['task']['status'] );
		$this->assertSame( Run::COMPLETED, $this->run_of( $id )?->status );
	}

	/**
	 * Someone who isn't on the step and doesn't edit every task can't complete it.
	 *
	 * @covers TC-WF-010e
	 */
	public function test_complete_needs_the_assignee(): void {
		$this->sign_in( 'author' );
		$id = $this->make_task();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertContains( $this->act( $id, 'complete' )->get_status(), array( 403, 404 ) );
		$this->assertSame( 'in_progress#1', $this->step_states( $id )['draft'] );
	}

	/**
	 * The run says whether editing the approved text sends it back to review (R18, R765): the
	 * Steps panel warns about it on an approved task, and not when the set of steps keeps
	 * approvals or the task has no linked post.
	 *
	 * @covers TC-WF-004af
	 * @covers TC-WF-004ae
	 */
	public function test_run_says_whether_edits_reset_the_approval(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->assertGreaterThan( 0, (int) $this->task( $id )->post_id );
		$this->assert_status( 200, $this->act( $id, 'submit' ) );
		wp_set_current_user( $approver );
		$this->assert_status( 200, $this->act( $id, 'approve' ) );

		$run = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data();
		$this->assertTrue( $run['resets_on_edit'] );

		add_filter( 'eorb_reset_approval_on_edit', '__return_false' );
		$run = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data();
		remove_filter( 'eorb_reset_approval_on_edit', '__return_false' );
		$this->assertFalse( $run['resets_on_edit'] );

		// Nothing to reset without a linked post.
		$this->sign_in( 'editor' );
		$page = $this->repository()->insert(
			array(
				'post_type'  => 'post',
				'title'      => 'No post yet',
				'status'     => 'draft',
				'created_by' => get_current_user_id(),
			)
		);
		$this->workflows()->start_run( $this->task( $page ) );
		$run = $this->call( 'GET', '/tasks/' . $page . '/run' )->get_data();
		$this->assertIsArray( $run );
		$this->assertFalse( $run['resets_on_edit'] );
	}

	/**
	 * Without a run (ungated type) the run is null; signed out is 401.
	 */
	public function test_run_of_ungated_task_and_signed_out(): void {
		$this->sign_in( 'editor' );
		$id = $this->repository()->insert(
			array(
				'post_type'  => 'page',
				'title'      => 'About us',
				'status'     => 'draft',
				'created_by' => get_current_user_id(),
			)
		);

		$response = $this->call( 'GET', '/tasks/' . $id . '/run' );
		$this->assert_status( 200, $response );
		$this->assertNull( $response->get_data() );

		wp_set_current_user( 0 );
		$this->assert_status( 401, $this->act( $id, 'request-changes' ) );

		try {
			$this->workflows()->undo_approval( $this->task( $id ), 'x' );
			$this->fail( 'No approval to undo.' );
		} catch ( RestError $error ) {
			$this->assertSame( 409, $error->status() );
		}
	}
}
