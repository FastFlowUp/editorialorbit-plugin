<?php
/**
 * Reassign a step (M1-T37, EO-WF-016).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;
use WP_REST_Response;

/**
 * `POST /tasks/{id}/run/reassign`: who may, who can take the step, notifications and the log.
 */
final class ReassignStepTest extends WorkflowsTestCase {

	public function tear_down(): void {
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
	 * Reassign the task's current step.
	 *
	 * @param int $task_id Task.
	 * @param int $user_id New assignee.
	 */
	private function reassign( int $task_id, int $user_id ): WP_REST_Response {
		return $this->call( 'POST', '/tasks/' . $task_id . '/run/reassign', array( 'user_id' => $user_id ) );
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
	 * Daniel writes; an editor moves his Draft step to Maya: the step is hers, both are told,
	 * `step.reassigned` is logged and Daniel can no longer act on it.
	 *
	 * @covers TC-WF-016
	 */
	public function test_reassign_a_work_step(): void {
		$daniel = $this->sign_in( 'author' );
		$id     = $this->make_task();
		$this->assertContains( 'reassign', $this->actions_now( $id ), 'The assignee may reassign.' );

		$maya   = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Maya Chen',
			)
		);
		$editor = $this->sign_in( 'editor' );

		$response = $this->reassign( $id, $maya );
		$this->assert_status( 200, $response );
		$draft = $response->get_data()['run']['steps'][0];
		$this->assertSame( $maya, $draft['run']['assignee']['id'] );
		$this->assertSame( 'Maya Chen', $draft['assignees'][0]['name'], 'The step names who has it now.' );
		$this->assertSame( 'Maya Chen', $response->get_data()['task']['run']['current_step']['assignees'][0]['name'] );

		$this->assertSame( array( $maya ), $this->notified( 'assigned', $id ) );
		$this->assertSame( array( $daniel ), $this->notified( 'reassigned_away', $id ) );
		$this->assertContains( 'step.reassigned', $this->actions( $id ) );
		$entry = $this->gate_entries( 'step.reassigned' );
		$this->assertSame( $maya, end( $entry )['to_user_id'] );
		$this->assertSame( $editor, end( $entry )['actor_id'] );

		wp_set_current_user( $daniel );
		$this->assertNotContains( 'submit', $this->actions_now( $id ) );
		$this->assert_status( 403, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );

		wp_set_current_user( $maya );
		$this->assertContains( 'submit', $this->actions_now( $id ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );
	}

	/**
	 * An approval step goes only to people who can approve: someone without `eorb_approve` is
	 * refused and not offered; the chosen approver alone may approve, also on the next attempt.
	 *
	 * @covers TC-WF-016b
	 */
	public function test_approval_step_needs_an_approver(): void {
		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );

		$first  = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$second = self::factory()->user->create(
			array(
				'role'         => 'eorb_approver',
				'display_name' => 'Priya Approver',
			)
		);
		$maya   = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Maya Author',
			)
		);
		$this->sign_in( 'editor' );

		$refused = $this->reassign( $id, $maya );
		$this->assert_status( 400, $refused );
		$this->assertSame( 'eorb_assignee_lacks_cap', $refused->get_data()['code'] );
		$picker = $this->call(
			'GET',
			'/users',
			array(
				'search' => 'Maya',
				'can'    => 'approve',
			)
		);
		$this->assertNotContains( $maya, array_column( $picker->get_data(), 'id' ), 'Maya is not in the picker.' );

		$this->assert_status( 200, $this->reassign( $id, $second ) );

		wp_set_current_user( $first );
		$this->assertNotContains( 'approve', $this->actions_now( $id ), 'The other approver no longer has the step.' );
		wp_set_current_user( $second );
		$this->assertContains( 'approve', $this->actions_now( $id ) );

		// Withdrawn and submitted again, the new attempt stays with Priya and only she is told.
		$this->sign_in( 'editor' );
		$before = count( $this->notified( 'submitted_for_review', $id ) );
		$this->workflows()->withdraw( $this->task( $id ) );
		$this->workflows()->submit( $this->task( $id ) );
		$this->assertSame( array( $second ), array_slice( $this->notified( 'submitted_for_review', $id ), $before ) );
	}

	/**
	 * A locked assignee (Pro sets the flag): reassign isn't offered to someone without
	 * `eorb_manage_workflows` and is refused; an administrator may.
	 *
	 * @covers TC-WF-016c
	 */
	public function test_locked_step(): void {
		$workflow_id = $this->workflows()->default_workflow_id();
		$templates   = Plugin::instance()->container()->get( WorkflowRepository::class );
		$workflow    = $templates->find( $workflow_id );
		$this->assertNotNull( $workflow );
		$steps = array();
		foreach ( $templates->steps( (int) $workflow->current_version_id ) as $step ) {
			$definition                    = $step->to_definition();
			$definition['assignee_locked'] = $step->is_approval;
			$steps[]                       = $definition;
		}
		$this->workflows()->publish_version( $workflow_id, $steps, null, null, false );

		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );

		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$other    = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		wp_set_current_user( $approver );
		$this->assertContains( 'approve', $this->actions_now( $id ) );
		$this->assertNotContains( 'reassign', $this->actions_now( $id ) );
		$locked = $this->reassign( $id, $other );
		$this->assert_status( 403, $locked );
		$this->assertSame( 'eorb_assignee_locked', $locked->get_data()['code'] );

		$this->sign_in( 'administrator' );
		$this->assertContains( 'reassign', $this->actions_now( $id ) );
		$this->assert_status( 200, $this->reassign( $id, $other ) );
	}

	/**
	 * Someone who isn't the assignee and lacks `eorb_edit_all_tasks` gets `403`.
	 *
	 * @covers TC-WF-016d
	 */
	public function test_not_the_assignee(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		// Carla approves, so she can see the task, but the Draft step isn't hers.
		$carla = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$maya  = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $carla );
		$this->assertNotContains( 'reassign', $this->actions_now( $id ) );
		$this->assert_status( 403, $this->reassign( $id, $maya ) );
		$this->assertSame( array(), $this->notified( 'assigned', $id ) );
	}
}
