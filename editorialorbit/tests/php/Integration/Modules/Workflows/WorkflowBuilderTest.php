<?php
/**
 * The multi-step engine and the builder's saves (M1-T41).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Engine\WorkflowEngine;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Workflows\MultiStepEngine;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Pro builds, reorders and runs sets of several steps.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Builder\BuilderFeature
 * @covers \EditorialOrbit\Modules\Workflows\Builder\WorkflowValidator
 * @covers \EditorialOrbit\Modules\Workflows\MultiStepEngine
 */
final class WorkflowBuilderTest extends WP_UnitTestCase {

	/**
	 * The admin who builds sets.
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

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Pro swaps in the multi step engine.
	 *
	 * @covers TC-WF-008
	 */
	public function test_pro_swaps_in_the_multi_step_engine(): void {
		$this->assertInstanceOf( MultiStepEngine::class, $this->container()->get( WorkflowEngine::class ) );
	}

	/**
	 * Create stores every step field.
	 *
	 * @covers TC-WF-008
	 * @covers TC-WF-021
	 */
	public function test_create_stores_every_step_field(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$team     = $this->make_team( 'Lumen Legal' );

		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Blog review',
				'steps' => array(
					array(
						'name'                 => 'Draft',
						'description'          => 'Write the first version.',
						'assignees'            => array( array( 'type' => 'author' ) ),
						'actions'              => array( 'writeEditContent', 'selectImage' ),
						'due_offset_days'      => 3,
						'require_skip_comment' => true,
					),
					array(
						'name'            => 'Legal review',
						'is_approval'     => true,
						'assignees'       => array(
							array(
								'type'  => 'team',
								'value' => $team,
							),
						),
						'assignee_locked' => true,
						'actions'         => array( 'approve' ),
						'due_offset_days' => 1,
						'due_mode'        => 'before_planned',
					),
					array(
						'name'        => 'Final approval',
						'is_approval' => true,
						'assignees'   => array(
							array(
								'type'  => 'user',
								'value' => $approver,
							),
						),
						'actions'     => array( 'approve', 'setPublishDate' ),
					),
				),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$steps = $response->get_data()['steps'];
		$this->assertSame( array( 'Draft', 'Legal review', 'Final approval' ), array_column( $steps, 'name' ) );
		$this->assertSame( 'Write the first version.', $steps[0]['description'] );
		$this->assertSame( array( 'writeEditContent', 'selectImage' ), $steps[0]['actions'] );
		$this->assertSame( 3, $steps[0]['due_offset_days'] );
		$this->assertTrue( $steps[0]['require_skip_comment'] );
		$this->assertFalse( $steps[0]['is_approval'] );
		$this->assertSame( 'team', $steps[1]['assignees'][0]['type'] );
		$this->assertSame( 'Lumen Legal', $steps[1]['assignees'][0]['name'] );
		$this->assertTrue( $steps[1]['assignee_locked'] );
		$this->assertSame( 'before_planned', $steps[1]['due_mode'] );
		$this->assertSame( array( 'approve', 'setPublishDate' ), $steps[2]['actions'] );
	}

	/**
	 * A set without an approval step is refused and nothing is saved.
	 *
	 * @covers TC-WF-008b
	 */
	public function test_a_set_without_an_approval_step_is_refused_and_nothing_is_saved(): void {
		$before = count( $this->container()->get( WorkflowRepository::class )->all() );

		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'No review',
				'steps' => array( self::work( 'Draft' ), self::work( 'Edit' ) ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_workflow_needs_approval', $response->get_data()['code'] );
		$this->assertSame( 'A workflow needs at least one approval step.', $response->get_data()['message'] );
		$this->assertCount( $before, $this->container()->get( WorkflowRepository::class )->all() );
	}

	/**
	 * Step names must be one to one hundred characters.
	 *
	 * @covers TC-WF-008c
	 */
	public function test_step_names_must_be_one_to_one_hundred_characters(): void {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Names',
				'steps' => array( self::work( '' ), self::work( str_repeat( 'x', 101 ) ), self::approval() ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$marked = (array) $data['data']['steps'];
		$this->assertArrayHasKey( 'name', (array) $marked[0] );
		$this->assertArrayHasKey( 'name', (array) $marked[1] );
		$this->assertArrayNotHasKey( 2, $marked );
		$this->assertArrayHasKey( 'steps', $data['data']['params'] );
	}

	/**
	 * Unknown actions and bad due offsets are marked.
	 *
	 * @covers TC-WF-008
	 */
	public function test_unknown_actions_and_bad_due_offsets_are_marked(): void {
		$step                    = self::work( 'Draft' );
		$step['actions']         = array( 'writeEditContent', 'launchRocket' );
		$step['due_offset_days'] = 400;

		$response = $this->call( 'POST', '/workflows', array( 'steps' => array( $step, self::approval() ) ) );

		$this->assertSame( 400, $response->get_status() );
		$marked = (array) ( (array) $response->get_data()['data']['steps'] )[0];
		$this->assertArrayHasKey( 'actions', $marked );
		$this->assertArrayHasKey( 'due_offset_days', $marked );
	}

	/**
	 * People without manage workflows are refused.
	 *
	 * @covers TC-WF-008f
	 */
	public function test_people_without_manage_workflows_are_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->call( 'POST', '/workflows', array( 'steps' => array( self::work( 'Draft' ), self::approval() ) ) );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Reorder saves a new version and running tasks keep theirs.
	 *
	 * @covers TC-WF-021
	 * @covers TC-WF-009
	 */
	public function test_reorder_saves_a_new_version_and_running_tasks_keep_theirs(): void {
		$id      = $this->make_workflow( array( self::work( 'Draft' ), self::work( 'Edit' ), self::approval( 'Approval' ) ) );
		$task_id = $this->make_task_on( $id );
		$run     = $this->run_of( $task_id );
		$this->assertNotNull( $run );
		$version = $run->workflow_version_id;

		$detail = $this->call( 'GET', '/workflows/' . $id )->get_data();
		$steps  = $detail['steps'];
		$moved  = array( $steps[0], $steps[2], $steps[1] );

		$response = $this->call(
			'PUT',
			'/workflows/' . $id,
			array( 'steps' => $moved )
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'Draft', 'Approval', 'Edit' ), array_column( $response->get_data()['steps'], 'name' ) );
		$this->assertSame( $detail['version'] + 1, $response->get_data()['version'] );
		$this->assertSame( array( 'draft', 'approval', 'edit' ), array_column( $response->get_data()['steps'], 'step_key' ), 'Keys stay with their steps.' );

		$run = $this->run_of( $task_id );
		$this->assertNotNull( $run );
		$this->assertSame( $version, $run->workflow_version_id );
	}

	/**
	 * A deleted team is refused and nothing is saved.
	 *
	 * @covers TC-WF-021d
	 */
	public function test_a_deleted_team_is_refused_and_nothing_is_saved(): void {
		$id   = $this->make_workflow( array( self::work( 'Draft' ), self::approval() ) );
		$team = $this->make_team( 'Gone' );
		$this->container()->get( TeamRepository::class )->soft_delete( $team );
		$detail = $this->call( 'GET', '/workflows/' . $id )->get_data();

		$steps                 = $detail['steps'];
		$steps[1]['assignees'] = array(
			array(
				'type'  => 'team',
				'value' => $team,
			),
		);
		$response              = $this->call( 'PUT', '/workflows/' . $id, array( 'steps' => $steps ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'assignees', (array) ( (array) $response->get_data()['data']['steps'] )[1] );
		$this->assertSame( $detail['version'], $this->call( 'GET', '/workflows/' . $id )->get_data()['version'] );
	}

	/**
	 * A task goes Draft → Editor review → Final approval; the gate passes only after both.
	 *
	 * @covers TC-WF-008
	 * @covers TC-WF-010
	 */
	public function test_a_task_runs_through_three_steps(): void {
		$first  = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$second = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$id     = $this->make_workflow(
			array(
				self::work( 'Draft' ),
				self::approval( 'Editor review', $first ),
				self::approval( 'Final approval', $second ),
			)
		);

		$task_id  = $this->make_task_on( $id );
		$service  = $this->container()->get( WorkflowService::class );
		$statuses = fn(): array => $this->step_states( $task_id );

		$this->assertSame( array( StepRun::IN_PROGRESS, StepRun::NOT_STARTED, StepRun::NOT_STARTED ), $statuses() );

		$service->submit( $this->task( $task_id ) );
		$this->assertSame( array( StepRun::COMPLETED, StepRun::IN_PROGRESS, StepRun::NOT_STARTED ), $statuses() );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );

		wp_set_current_user( $first );
		$service->approve( $this->task( $task_id ) );
		$this->assertSame( array( StepRun::COMPLETED, StepRun::APPROVED, StepRun::IN_PROGRESS ), $statuses() );
		$this->assertSame( 'in-review', $this->task( $task_id )->status );
		$run = $this->run_of( $task_id );
		$this->assertNotNull( $run );
		$this->assertNotSame( Run::GATE_PASSED, $run->gate_state );

		wp_set_current_user( $second );
		$service->approve( $this->task( $task_id ) );
		$this->assertSame( array( StepRun::COMPLETED, StepRun::APPROVED, StepRun::APPROVED ), $statuses() );
		$this->assertSame( 'approved', $this->task( $task_id )->status );
		$run = $this->container()->get( RunRepository::class )->find( $run->id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::GATE_PASSED, $run->gate_state );
		$this->assertSame( Run::COMPLETED, $run->status );
	}

	/**
	 * A work step.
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
	 * An approval step for a person, or the Approver role.
	 *
	 * @param string   $name    Name.
	 * @param int|null $user_id Approver.
	 * @return array<string, mixed>
	 */
	private static function approval( string $name = 'Approval', ?int $user_id = null ): array {
		return array(
			'name'        => $name,
			'is_approval' => true,
			'assignees'   => array(
				null === $user_id ? array(
					'type'  => 'role',
					'value' => 'eorb_approver',
				) : array(
					'type'  => 'user',
					'value' => $user_id,
				),
			),
			'actions'     => array( 'approve' ),
		);
	}

	/**
	 * Create a set through the API.
	 *
	 * @param list<array<string, mixed>> $steps Steps.
	 */
	private function make_workflow( array $steps ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Built in a test',
				'steps' => $steps,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * A task (with a draft post) whose run uses a set.
	 *
	 * @param int $workflow_id Set.
	 */
	private function make_task_on( int $workflow_id ): int {
		$pick = static fn(): int => $workflow_id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Pricing explainer' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * A team with no members.
	 *
	 * @param string $name Name.
	 */
	private function make_team( string $name ): int {
		return $this->container()->get( TeamRepository::class )->insert( $name, sanitize_title( $name . '-' . wp_generate_password( 6, false ) ), '', $this->admin );
	}

	/**
	 * The task's open (or last) run.
	 *
	 * @param int $task_id Task.
	 */
	private function run_of( int $task_id ): ?Run {
		$task = $this->task( $task_id );

		return null === $task->current_run_id ? null : $this->container()->get( RunRepository::class )->find( $task->current_run_id );
	}

	/**
	 * Latest step-run status per step, in step order.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function step_states( int $task_id ): array {
		$run = $this->run_of( $task_id );
		$this->assertNotNull( $run );
		$service = $this->container()->get( WorkflowService::class );
		$latest  = $service->latest_step_runs( $run );
		$states  = array();
		foreach ( $service->steps( $run ) as $step ) {
			$states[] = isset( $latest[ $step->id ] ) ? $latest[ $step->id ]->status : 'none';
		}

		return $states;
	}

	/**
	 * A fresh task.
	 *
	 * @param int $task_id Task.
	 */
	private function task( int $task_id ): \EditorialOrbit\Modules\Plan\Tasks\Task {
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$task = $repository->get( $task_id );
		$this->assertNotNull( $task );

		return $task;
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Query or JSON body params.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
