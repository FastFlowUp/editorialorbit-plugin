<?php
/**
 * The task's status follows the type of its current step (R136).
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
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Work step: Draft. Approval step: In review. After the last approval step: Approved, even
 * with a work step still open.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Runs\WorkflowService
 */
final class TaskStatusByStepTest extends WP_UnitTestCase {

	/**
	 * The approver.
	 *
	 * @var int
	 */
	private int $approver = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Draft → Edit → Approval: Draft until the approval step, then In review.
	 *
	 * @covers TC-WF-010
	 */
	public function test_work_steps_keep_the_task_in_draft_until_an_approval_step(): void {
		$task_id = $this->task_on( array( self::work( 'Draft' ), self::work( 'Edit' ), self::approval( 'Approval' ) ) );
		$this->assertSame( 'draft', $this->task( $task_id )->status );

		$this->service()->submit( $this->task( $task_id ) );
		$this->assertSame( 'Edit', $this->current( $task_id ) );
		$this->assertSame( 'draft', $this->task( $task_id )->status, 'A work step is current: still Draft.' );

		$this->service()->submit( $this->task( $task_id ) );
		$this->assertSame( 'Approval', $this->current( $task_id ) );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );

		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $task_id ) );
		$this->assertSame( 'approved', $this->task( $task_id )->status );
	}

	/**
	 * … → Approval → Publish: Approved after the approval, with Publish still open; finishing
	 * Publish completes the run and keeps Approved.
	 *
	 * @covers TC-WF-010
	 */
	public function test_after_the_last_approval_the_task_is_approved_with_publish_open(): void {
		$task_id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Approval' ), self::work( 'Publish' ) ) );

		$this->service()->submit( $this->task( $task_id ) );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );

		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $task_id ) );
		$this->assertSame( 'approved', $this->task( $task_id )->status );
		$this->assertSame( 'Publish', $this->current( $task_id ) );
		$run = $this->run_of( $task_id );
		$this->assertSame( Run::GATE_PASSED, $run->gate_state );
		$this->assertSame( Run::ACTIVE, $run->status );

		wp_set_current_user( (int) $this->task( $task_id )->created_by );
		$this->service()->submit( $this->task( $task_id ) );
		$this->assertSame( 'approved', $this->task( $task_id )->status );
		$this->assertSame( Run::COMPLETED, $this->run_of( $task_id )->status );
	}

	/**
	 * Approval → work → approval: back to Draft between the two approvals.
	 *
	 * @covers TC-WF-010
	 */
	public function test_a_work_step_between_approvals_is_draft(): void {
		$task_id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Editor review' ), self::work( 'Fix' ), self::approval( 'Final' ) ) );
		$this->service()->submit( $this->task( $task_id ) );

		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $task_id ) );
		$this->assertSame( 'Fix', $this->current( $task_id ) );
		$this->assertSame( 'draft', $this->task( $task_id )->status );
		$this->assertNotSame( Run::GATE_PASSED, $this->run_of( $task_id )->gate_state );
	}

	/**
	 * Editing approved content with Publish open resets the approval and closes Publish.
	 *
	 * @covers TC-WF-010
	 */
	public function test_resetting_the_approval_reopens_it_and_closes_publish(): void {
		$task_id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Approval' ), self::work( 'Publish' ) ) );
		$this->service()->submit( $this->task( $task_id ) );
		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $task_id ) );

		$this->service()->reset_approval( $this->task( $task_id ), 'content_changed' );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );
		$this->assertSame( 'Approval', $this->current( $task_id ) );
		$latest = $this->service()->latest_step_runs( $this->run_of( $task_id ) );
		$states = array();
		foreach ( $this->service()->steps( $this->run_of( $task_id ) ) as $step ) {
			$states[ $step->name ] = $latest[ $step->id ]->status ?? 'none';
		}
		$this->assertSame( 'in_progress', $states['Approval'] );
		$this->assertSame( 'reset', $states['Publish'] );
	}

	/**
	 * Two approval steps: a reset restarts only the first; the second waits until the first
	 * is approved again (R18 with R136).
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_a_reset_restarts_only_the_first_approval_step(): void {
		$task_id = $this->approved_twice();

		$this->service()->reset_approval( $this->task( $task_id ), 'content_changed' );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );
		$this->assertSame( 'Editor review', $this->current( $task_id ) );
		$states = $this->states( $task_id );
		$this->assertSame( 'in_progress', $states['Editor review'] );
		$this->assertSame( 'reset', $states['Final'], 'The later approval waits.' );
		$this->assertSame( Run::GATE_RESET, $this->run_of( $task_id )->gate_state );
		$this->assertSame( 1, count( array_keys( $states, 'in_progress', true ) ), 'Exactly one step is in progress.' );

		$this->service()->approve( $this->task( $task_id ) );
		$this->assertSame( 'Final', $this->current( $task_id ) );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );
		$this->assertSame( 'in_progress', $this->states( $task_id )['Final'] );

		$this->service()->approve( $this->task( $task_id ) );
		$this->assertSame( 'approved', $this->task( $task_id )->status );
	}

	/**
	 * `PATCH status: in-review` on an approved task takes the same reset path.
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_patching_back_to_in_review_restarts_only_the_first_approval_step(): void {
		$task_id = $this->approved_twice();

		$request = new WP_REST_Request( 'PATCH', '/editorialorbit/v1/tasks/' . $task_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'status' => 'in-review' ) ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->assertSame( 'Editor review', $this->current( $task_id ) );
		$states = $this->states( $task_id );
		$this->assertSame( 'in_progress', $states['Editor review'] );
		$this->assertSame( 'reset', $states['Final'] );
		$this->assertSame( 'reset', $states['Publish'] );
	}

	/**
	 * Draft → Editor review → Final → Publish, both approvals given (task Approved, Publish open).
	 */
	private function approved_twice(): int {
		$task_id = $this->task_on( array( self::work( 'Draft' ), self::approval( 'Editor review' ), self::approval( 'Final' ), self::work( 'Publish' ) ) );
		$this->service()->submit( $this->task( $task_id ) );

		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $task_id ) );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );
		$this->service()->approve( $this->task( $task_id ) );
		$this->assertSame( 'approved', $this->task( $task_id )->status );
		$this->assertSame( 'Publish', $this->current( $task_id ) );

		return $task_id;
	}

	/**
	 * The latest step run status per step name.
	 *
	 * @param int $task_id Task.
	 * @return array<string, string>
	 */
	private function states( int $task_id ): array {
		$run    = $this->run_of( $task_id );
		$latest = $this->service()->latest_step_runs( $run );
		$states = array();
		foreach ( $this->service()->steps( $run ) as $step ) {
			$states[ $step->name ] = $latest[ $step->id ]->status ?? 'none';
		}

		return $states;
	}

	/**
	 * A task on a new set of steps.
	 *
	 * @param list<array<string, mixed>> $steps Steps.
	 */
	private function task_on( array $steps ): int {
		$request = new WP_REST_Request( 'POST', '/editorialorbit/v1/workflows' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'name'  => 'Status test ' . wp_generate_password( 4, false ),
					'steps' => $steps,
				)
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$id   = (int) $response->get_data()['id'];
		$pick = static fn(): int => $id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Status by step' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * A work step for the task's author.
	 *
	 * @param string $name Name.
	 * @return array<string, mixed>
	 */
	private static function work( string $name ): array {
		return array(
			'name'      => $name,
			'assignees' => array( array( 'type' => 'author' ) ),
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
	 * Name of the task's current step.
	 *
	 * @param int $task_id Task.
	 */
	private function current( int $task_id ): string {
		$step = $this->service()->current_step( $this->run_of( $task_id ) );

		return null === $step ? '' : $step->name;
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
