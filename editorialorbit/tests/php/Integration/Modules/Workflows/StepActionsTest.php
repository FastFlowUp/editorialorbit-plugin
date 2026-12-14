<?php
/**
 * Complete, Ask for changes to any step (send back) and skip (M1-T43).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * EO-WF-010, EO-WF-011, EO-WF-012 through the run routes.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Runs\StepActions
 * @covers \EditorialOrbit\Modules\Workflows\Runs\StepActionsController
 */
final class StepActionsTest extends WP_UnitTestCase {

	/**
	 * The approver (Approver role).
	 *
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * An editor: edits every task, can't approve.
	 *
	 * @var int
	 */
	private int $editor = 0;

	/**
	 * The administrator who writes the tasks.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->editor   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Pro replaces the free plugin's answers: one handler each.
	 */
	public function test_pro_owns_send_back_and_skip(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		foreach ( array( 'send-back', 'skip' ) as $action ) {
			$route = '/editorialorbit/v1/tasks/(?P<id>\d+)/run/' . $action;
			$this->assertArrayHasKey( $route, $routes );
			$this->assertCount( 1, $routes[ $route ] );
			$this->assertNotNull( $routes[ $route ][0]['permission_callback'] );
		}
	}

	/**
	 * Complete a work step: completed with name and time, the next step starts and its
	 * assignee is notified; the Run lists Complete (not Submit) before another work step.
	 *
	 * @covers TC-WF-010
	 */
	public function test_complete_starts_the_next_step(): void {
		$id = $this->task_on( array( self::work( 'Draft' ), self::work( 'Edit', $this->editor ), self::approval( 'Approval' ) ) );

		$run = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data();
		$this->assertContains( 'complete', $run['available_actions'] );
		$this->assertNotContains( 'submit', $run['available_actions'] );

		$response = $this->call( 'POST', '/tasks/' . $id . '/run/complete' );
		$this->assert_status( 200, $response );
		$steps = $response->get_data()['run']['steps'];
		$this->assertSame( 'completed', $steps[0]['run']['status'] );
		$this->assertSame( $this->admin, $steps[0]['run']['completed_by']['id'] );
		$this->assertNotNull( $steps[0]['run']['completed_at'] );
		$this->assertSame( 'in_progress', $steps[1]['run']['status'] );
		$this->assertSame( 'draft', $response->get_data()['task']['status'] );
		$this->assertSame( array( $this->editor ), $this->notified( 'assigned', $id ) );

		// Before the approval step the button is Submit for review.
		wp_set_current_user( $this->editor );
		$this->assertContains( 'submit', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/complete' ) );
		$this->assertSame( 'in-review', $this->task( $id )->status );
	}

	/**
	 * The last step completes the run; the task is Approved because the gate passed.
	 *
	 * @covers TC-WF-010d
	 */
	public function test_completing_the_last_step_completes_the_run(): void {
		$id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Approval' ), self::work( 'Publish' ) ) );
		$this->call( 'POST', '/tasks/' . $id . '/run/complete' );

		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $id ) );

		wp_set_current_user( $this->admin );
		$response = $this->call( 'POST', '/tasks/' . $id . '/run/complete' );
		$this->assert_status( 200, $response );
		$this->assertSame( Run::COMPLETED, $this->run_of( $id )->status );
		$this->assertSame( Run::GATE_PASSED, $this->run_of( $id )->gate_state );
		$this->assertSame( 'approved', $response->get_data()['task']['status'] );
		$this->assertSame( 'completed', $response->get_data()['run']['status'] );
	}

	/**
	 * Ask for changes back to Draft from the approval step: Draft restarts, the steps after it
	 * reset, the comment is posted, Draft's assignee is notified and the task shows Needs
	 * changes until Draft is completed again.
	 *
	 * @covers TC-WF-011
	 * @covers TC-WF-011d
	 */
	public function test_send_back_to_an_earlier_step(): void {
		$id    = $this->task_on( array( self::work( 'Draft' ), self::work( 'Edit' ), self::approval( 'Approval' ) ) );
		$steps = $this->step_ids( $id );
		$this->call( 'POST', '/tasks/' . $id . '/run/complete' );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );
		$this->assertSame( 'in-review', $this->task( $id )->status );

		wp_set_current_user( $this->approver );
		$actions = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'];
		$this->assertContains( 'send_back', $actions );
		$this->assertContains( 'skip', $actions );

		$response = $this->call(
			'POST',
			'/tasks/' . $id . '/run/send-back',
			array(
				'to_step_id' => $steps['Draft'],
				'comment'    => 'Lead with the 40% number.',
			)
		);
		$this->assert_status( 200, $response );
		$data = $response->get_data();
		$this->assertSame( 'draft', $data['task']['status'] );
		$this->assertTrue( $data['task']['is_sent_back'] );
		$this->assertSame( 'Needs changes', $data['task']['status_label'] );
		$this->assertSame( 'request_changes', $data['comment']['kind'] );
		$this->assertSame(
			array(
				'Draft'    => 'in_progress#2',
				'Edit'     => 'reset#1',
				'Approval' => 'sent_back#1',
			),
			$this->states( $id )
		);
		$this->assertSame( $steps['Draft'], $data['run']['current_step_id'] );
		$this->assertSame( $steps['Draft'], $data['run']['steps'][2]['run']['sent_back_to'] );
		$this->assertSame( array( $this->admin ), $this->notified( 'sent_back', $id ) );
		$this->assertContains( 'step.sent_back', $this->logged( $id ) );
		$this->assertSame( $this->approver, $data['task']['changes_requested_by']['id'] ?? null );

		// Completing Draft again clears Needs changes; Edit starts as a new attempt.
		wp_set_current_user( $this->admin );
		$again = $this->call( 'POST', '/tasks/' . $id . '/run/complete' );
		$this->assert_status( 200, $again );
		$this->assertFalse( $again->get_data()['task']['is_sent_back'] );
		$this->assertSame( 'in_progress#2', $this->states( $id )['Edit'] );
	}

	/**
	 * Sending back past an approved approval step resets it and closes the gate.
	 *
	 * @covers TC-WF-011
	 */
	public function test_send_back_resets_approvals_after_the_step(): void {
		$id    = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Review' ), self::work( 'Fix' ), self::approval( 'Final' ) ) );
		$steps = $this->step_ids( $id );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );
		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $id ) );
		wp_set_current_user( $this->admin );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );
		$this->assertSame( 'in-review', $this->task( $id )->status );

		wp_set_current_user( $this->approver );
		$response = $this->call(
			'POST',
			'/tasks/' . $id . '/run/send-back',
			array(
				'to_step_id' => $steps['Review'],
				'comment'    => 'Review it again, please.',
			)
		);
		$this->assert_status( 200, $response );
		$this->assertSame( 'in-review', $response->get_data()['task']['status'], 'Sent back to an approval step: In review.' );
		$this->assertSame(
			array(
				'Draft'  => 'completed#1',
				'Review' => 'in_progress#2',
				'Fix'    => 'reset#1',
				'Final'  => 'sent_back#1',
			),
			$this->states( $id )
		);
		$this->assertNotSame( Run::GATE_PASSED, $this->run_of( $id )->gate_state );

		// Now back to Draft: the restarted Review is the current step, Review was not approved again.
		$response = $this->call(
			'POST',
			'/tasks/' . $id . '/run/send-back',
			array(
				'to_step_id' => $steps['Draft'],
				'comment'    => 'Start over.',
			)
		);
		$this->assert_status( 200, $response );
		$this->assertSame( 'in_progress#2', $this->states( $id )['Draft'] );
		$this->assertSame( 'sent_back#2', $this->states( $id )['Review'] );
	}

	/**
	 * The chosen step must come before the current one.
	 *
	 * @covers TC-WF-011b
	 */
	public function test_send_back_needs_an_earlier_step(): void {
		$id    = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Approval' ), self::work( 'Publish' ) ) );
		$steps = $this->step_ids( $id );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );

		wp_set_current_user( $this->approver );
		foreach ( array( $steps['Approval'], $steps['Publish'], 999999 ) as $to ) {
			$response = $this->call(
				'POST',
				'/tasks/' . $id . '/run/send-back',
				array(
					'to_step_id' => $to,
					'comment'    => 'Fix it',
				)
			);
			$this->assert_status( 400, $response );
			$this->assertSame( 'eorb_step_not_earlier', $response->get_data()['code'] );
		}
		$this->assertSame( 'in_progress#1', $this->states( $id )['Approval'] );
		$this->assertSame( array(), $this->notified( 'sent_back', $id ) );
	}

	/**
	 * No comment: refused, nothing changes.
	 *
	 * @covers TC-WF-011c
	 */
	public function test_send_back_needs_a_comment(): void {
		$id    = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$steps = $this->step_ids( $id );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );

		wp_set_current_user( $this->approver );
		foreach ( array( '', '   ', '<p></p>' ) as $comment ) {
			$response = $this->call(
				'POST',
				'/tasks/' . $id . '/run/send-back',
				array(
					'to_step_id' => $steps['Draft'],
					'comment'    => $comment,
				)
			);
			$this->assert_status( 400, $response );
			$this->assertSame( 'eorb_comment_required', $response->get_data()['code'] );
		}
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertNotContains( 'step.sent_back', $this->logged( $id ) );
	}

	/**
	 * Someone not on the step can't send it back.
	 *
	 * @covers TC-WF-011
	 */
	public function test_send_back_needs_the_assignee(): void {
		$id    = $this->task_on( array( self::work( 'Draft' ), self::work( 'Edit' ), self::approval( 'Approval' ) ) );
		$steps = $this->step_ids( $id );
		$this->call( 'POST', '/tasks/' . $id . '/run/complete' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$response = $this->call(
			'POST',
			'/tasks/' . $id . '/run/send-back',
			array(
				'to_step_id' => $steps['Draft'],
				'comment'    => 'Back',
			)
		);
		$this->assertContains( $response->get_status(), array( 403, 404 ) );
		$this->assertSame( 'in_progress#1', $this->states( $id )['Edit'] );
	}

	/**
	 * An editor who edits every task skips a work step: skipped, the next step starts, logged.
	 *
	 * @covers TC-WF-012
	 */
	public function test_skip_a_work_step(): void {
		$id = $this->task_on( array( self::work( 'Draft' ), self::work( 'Legal' ), self::approval( 'Approval' ) ) );
		$this->call( 'POST', '/tasks/' . $id . '/run/complete' );

		wp_set_current_user( $this->editor );
		$this->assertContains( 'skip', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );
		$response = $this->call( 'POST', '/tasks/' . $id . '/run/skip', array( 'comment' => 'No legal claims here.' ) );
		$this->assert_status( 200, $response );
		$data = $response->get_data();
		$this->assertSame( 'skipped', $data['run']['steps'][1]['run']['status'] );
		$this->assertSame( 'No legal claims here.', $data['run']['steps'][1]['run']['skipped_reason'] );
		$this->assertSame( 'in_progress', $data['run']['steps'][2]['run']['status'] );
		$this->assertSame( 'in-review', $data['task']['status'] );
		$this->assertContains( 'step.skipped', $this->logged( $id ) );
		$this->assertSame( array( $this->approver ), $this->notified( 'submitted_for_review', $id ) );
	}

	/**
	 * A step with "require comment to skip" refuses a skip without one.
	 *
	 * @covers TC-WF-012b
	 */
	public function test_skip_needs_a_comment_when_the_step_says_so(): void {
		$legal                         = self::work( 'Legal' );
		$legal['require_skip_comment'] = true;
		$id                            = $this->task_on( array( self::work( 'Draft' ), $legal, self::approval( 'Approval' ) ) );
		$this->call( 'POST', '/tasks/' . $id . '/run/complete' );

		$this->assertTrue( $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['steps'][1]['require_skip_comment'] );
		$response = $this->call( 'POST', '/tasks/' . $id . '/run/skip' );
		$this->assert_status( 400, $response );
		$this->assertSame( 'eorb_comment_required', $response->get_data()['code'] );
		$this->assertSame( 'in_progress#1', $this->states( $id )['Legal'] );

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/skip', array( 'comment' => 'Checked already.' ) ) );
		$this->assertSame( 'skipped#1', $this->states( $id )['Legal'] );
	}

	/**
	 * An approval step can't be skipped without `eorb_approve`.
	 *
	 * @covers TC-WF-012c
	 */
	public function test_skipping_an_approval_step_needs_an_approver(): void {
		$id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );

		wp_set_current_user( $this->editor );
		$this->assertNotContains( 'skip', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );
		$response = $this->call( 'POST', '/tasks/' . $id . '/run/skip', array( 'comment' => 'Fine' ) );
		$this->assert_status( 403, $response );
		$this->assertSame( 'eorb_not_approver', $response->get_data()['code'] );
		$this->assertSame( 'in_progress#1', $this->states( $id )['Approval'] );
	}

	/**
	 * The only approval step skipped: the gate stays closed.
	 *
	 * @covers TC-WF-012d
	 */
	public function test_skipped_only_approval_keeps_the_gate_closed(): void {
		$id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );

		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/skip', array( 'comment' => 'Skip' ) ) );
		$this->assertSame( Run::COMPLETED, $this->run_of( $id )->status );
		$this->assertNotSame( Run::GATE_PASSED, $this->run_of( $id )->gate_state );
		$this->assertNotSame( 'approved', $this->task( $id )->status );

		$this->assertContains( GateResult::APPROVAL_PENDING, $this->gate( $id )->reasons() );
	}

	/**
	 * Two approval steps, one approved and one skipped: the gate passes.
	 *
	 * @covers TC-WF-012e
	 */
	public function test_skipped_and_approved_passes_the_gate(): void {
		$id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Editor review' ), self::approval( 'Final' ) ) );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );

		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $id ) );
		$this->age_approvals( $id );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/skip' ) );

		$this->assertSame( Run::COMPLETED, $this->run_of( $id )->status );
		$this->assertSame( Run::GATE_PASSED, $this->run_of( $id )->gate_state );
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertNotContains( GateResult::APPROVAL_PENDING, $this->gate( $id )->reasons() );
	}

	// Helpers.

	/**
	 * Call a route.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Body.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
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
	 * A task on a new set of steps, written by the administrator.
	 *
	 * @param list<array<string, mixed>> $steps Steps.
	 */
	private function task_on( array $steps ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Step actions ' . wp_generate_password( 4, false ),
				'steps' => $steps,
			)
		);
		$this->assert_status( 201, $response );

		$id   = (int) $response->get_data()['id'];
		$pick = static fn(): int => $id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Step actions' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * A work step for the task's author, or for one person.
	 *
	 * @param string   $name    Name.
	 * @param int|null $user_id Person.
	 * @return array<string, mixed>
	 */
	private static function work( string $name, ?int $user_id = null ): array {
		return array(
			'name'      => $name,
			'assignees' => array(
				null === $user_id ? array( 'type' => 'author' ) : array(
					'type'  => 'user',
					'value' => $user_id,
				),
			),
			'actions'   => array( 'writeEditContent' ),
		);
	}

	/**
	 * An approval step for the Approver role.
	 *
	 * @param string $name Name.
	 * @return array<string, mixed>
	 */
	private static function approval( string $name ): array {
		return array(
			'name'        => $name,
			'is_approval' => true,
			'assignees'   => array(
				array(
					'type'  => 'role',
					'value' => 'eorb_approver',
				),
			),
			'actions'     => array( 'approve' ),
		);
	}

	/**
	 * Step IDs of the task's run by name.
	 *
	 * @param int $task_id Task.
	 * @return array<string, int>
	 */
	private function step_ids( int $task_id ): array {
		$ids = array();
		foreach ( $this->service()->steps( $this->run_of( $task_id ) ) as $step ) {
			$ids[ $step->name ] = $step->id;
		}

		return $ids;
	}

	/**
	 * `status#attempt` of each step's latest run, by step name.
	 *
	 * @param int $task_id Task.
	 * @return array<string, string>
	 */
	private function states( int $task_id ): array {
		$run    = $this->run_of( $task_id );
		$latest = $this->service()->latest_step_runs( $run );
		$states = array();
		foreach ( $this->service()->steps( $run ) as $step ) {
			$row                   = $latest[ $step->id ] ?? null;
			$states[ $step->name ] = null === $row ? 'none' : $row->status . '#' . $row->attempt;
		}

		return $states;
	}

	/**
	 * Move every approval of the task back 10 seconds, past the Undo window (R51e).
	 *
	 * @param int $task_id Task.
	 */
	private function age_approvals( int $task_id ): void {
		foreach ( $this->service()->latest_step_runs( $this->run_of( $task_id ) ) as $row ) {
			if ( 'approved' === $row->status && null !== $row->completed_at ) {
				$this->container()->get( StepRunRepository::class )->update( $row->id, array( 'completed_at' => gmdate( 'Y-m-d H:i:s', (int) strtotime( $row->completed_at . ' UTC' ) - 10 ) ) );
			}
		}
	}

	/**
	 * The publish gate's answer for the task's post, for the administrator.
	 *
	 * @param int $task_id Task.
	 */
	private function gate( int $task_id ): GateResult {
		$post = get_post( (int) $this->task( $task_id )->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return $this->container()->get( PublishGate::class )->evaluate( $post, $this->admin, 'rest' );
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
	 * Activity actions logged on the task.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function logged( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $task_id ) );

		return array_values( array_map( 'strval', $actions ) );
	}

	/**
	 * The task's run.
	 *
	 * @param int $task_id Task.
	 */
	private function run_of( int $task_id ): Run {
		$run = $this->container()->get( RunRepository::class )->find( (int) $this->task( $task_id )->current_run_id );
		$this->assertNotNull( $run );

		return $run;
	}

	/**
	 * A fresh task.
	 *
	 * @param int $task_id Task.
	 */
	private function task( int $task_id ): Task {
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$task = $repository->get( $task_id );
		$this->assertNotNull( $task );

		return $task;
	}

	/**
	 * The workflow service.
	 */
	private function service(): WorkflowService {
		return $this->container()->get( WorkflowService::class );
	}

	/**
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
