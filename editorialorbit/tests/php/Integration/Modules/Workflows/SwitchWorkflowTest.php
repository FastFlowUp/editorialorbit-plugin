<?php
/**
 * Switch workflow on a task ("Change steps", M1-T97).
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
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Support\ReviewSteps;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * EO-WF-023 (and EO-WF-009's switch rule, EO-WF-014's type change) through
 * `POST /tasks/{id}/run/switch`.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Runs\SwitchController
 * @covers \EditorialOrbit\Modules\Workflows\Runs\WorkflowService::switch_workflow
 */
final class SwitchWorkflowTest extends WP_UnitTestCase {

	/**
	 * The approver (Approver role).
	 *
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * Leo, an editor: edits every task, isn't an administrator.
	 *
	 * @var int
	 */
	private int $leo = 0;

	/**
	 * The administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Settings before the test.
	 *
	 * @var mixed
	 */
	private $settings = null;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();
		$this->settings = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, null );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->leo      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		if ( null === $this->settings ) {
			ReviewSteps::reset_to( 'post' );
		} else {
			update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, $this->settings );
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Pro replaces the free plugin's answer: one handler.
	 */
	public function test_pro_owns_switch(): void {
		$route  = '/editorialorbit/v1/tasks/(?P<id>\d+)/run/switch';
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$this->assertArrayHasKey( $route, $routes );
		$this->assertCount( 1, $routes[ $route ] );
		$this->assertNotNull( $routes[ $route ][0]['permission_callback'] );
	}

	/**
	 * Leo switches a task at step 2 of "Blog — 3 steps" to "Landing review": confirmation
	 * needed; then the old run is closed `switched`, the new one starts at step 1 without the
	 * approvals, its first assignee is told, and `run.switched` is logged.
	 *
	 * @covers TC-WF-023
	 */
	public function test_switch_closes_the_run_and_starts_step_one(): void {
		$blog    = $this->make_workflow( 'Blog — 3 steps', array( self::work( 'Draft' ), self::work( 'Edit', $this->leo ), self::approval( 'Approval' ) ) );
		$landing = $this->make_workflow( 'Landing review', array( self::work( 'Brief', $this->approver ), self::approval( 'Landing approval' ) ) );
		$id      = $this->task_on( $blog );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/complete' ) );
		$old = $this->run_of( $id );

		wp_set_current_user( $this->leo );
		$run = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data();
		$this->assertContains( 'switch_workflow', $run['available_actions'] );

		$unconfirmed = $this->call( 'POST', '/tasks/' . $id . '/run/switch', array( 'workflow_id' => $landing ) );
		$this->assert_status( 409, $unconfirmed );
		$this->assertSame( 'eorb_confirm_required', $unconfirmed->get_data()['code'] );
		$this->assertSame( $old->id, $this->run_of( $id )->id );

		$response = $this->switch_to( $id, $landing );
		$this->assert_status( 200, $response );
		$this->assertSame( 'Landing review', $response->get_data()['run']['workflow']['name'] );
		$this->assertSame( 'draft', $response->get_data()['task']['status'] );

		$closed = $this->container()->get( RunRepository::class )->find( $old->id );
		$this->assertSame( Run::CLOSED, $closed?->status );
		$this->assertSame( 'switched', $closed?->closed_reason );

		$new = $this->run_of( $id );
		$this->assertNotSame( $old->id, $new->id );
		$this->assertSame( $landing, $new->workflow_id );
		$this->assertSame( Run::GATE_PENDING, $new->gate_state );
		$this->assertSame(
			array(
				'Brief'            => 'in_progress#1',
				'Landing approval' => 'not_started#1',
			),
			$this->states( $id )
		);
		$this->assertContains( $this->approver, $this->notified( 'assigned', $id ), 'The first assignee is told.' );
		$this->assertContains( 'run.switched', $this->logged( $id ) );

		// Nothing waits on the old run.
		foreach ( $this->service()->latest_step_runs( $closed ) as $row ) {
			$this->assertNotSame( 'in_progress', $row->status );
		}

		// Same set again: refused.
		$same = $this->switch_to( $id, $landing );
		$this->assert_status( 400, $same );
	}

	/**
	 * A Scheduled task answers `409 eorb_unschedule_first`; the action stays listed so the
	 * Steps panel can say "Unschedule first".
	 *
	 * @covers TC-WF-023b
	 */
	public function test_scheduled_task_must_be_unscheduled_first(): void {
		$blog    = $this->make_workflow( 'Blog', array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$landing = $this->make_workflow( 'Landing', array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$id      = $this->approved_task_on( $blog );

		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ) ) ) );
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'scheduled' ) ) );
		$this->assertSame( 'scheduled', $this->task( $id )->status );
		$this->assertContains( 'switch_workflow', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );

		$refused = $this->switch_to( $id, $landing );
		$this->assert_status( 409, $refused );
		$this->assertSame( 'eorb_unschedule_first', $refused->get_data()['code'] );
		$this->assertSame( $blog, $this->run_of( $id )->workflow_id );
	}

	/**
	 * Published: Leo `403`, an administrator may; the post stays published.
	 *
	 * @covers TC-WF-023c
	 */
	public function test_published_task_only_for_administrators(): void {
		$blog    = $this->make_workflow( 'Blog', array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$landing = $this->make_workflow( 'Landing', array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$id      = $this->approved_task_on( $blog );
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) ) );
		$post_id = (int) $this->task( $id )->post_id;

		wp_set_current_user( $this->leo );
		$this->assertNotContains( 'switch_workflow', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );
		$this->assert_status( 403, $this->switch_to( $id, $landing ) );

		wp_set_current_user( $this->admin );
		$this->assertSame( array( 'reopen', 'switch_workflow' ), $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );
		$this->assert_status( 200, $this->switch_to( $id, $landing ) );
		$this->assertSame( $landing, $this->run_of( $id )->workflow_id );
		$this->assertSame( 'published', $this->task( $id )->status );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	/**
	 * The task's type changes to one with its own set: the Run suggests that set (the Steps
	 * panel asks whether to switch), and switching follows EO-WF-009's rules.
	 *
	 * @covers TC-WF-014c
	 */
	public function test_type_change_suggests_the_type_set(): void {
		$landing = $this->make_workflow( 'Landing review', array( self::work( 'Draft' ), self::approval( 'Landing approval' ) ) );
		$this->save_settings(
			array(
				'gated_post_types'    => array( 'post', 'page' ),
				'post_type_workflows' => array( 'page' => $landing ),
			)
		);
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Pricing' ) );
		$this->assertNull( $this->call( 'GET', '/tasks/' . $task->id . '/run' )->get_data()['suggested_workflow'] );

		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $task->id, array( 'post_type' => 'page' ) ) );
		$run = $this->call( 'GET', '/tasks/' . $task->id . '/run' )->get_data();
		$this->assertSame(
			array(
				'id'   => $landing,
				'name' => 'Landing review',
			),
			$run['suggested_workflow']
		);

		$this->assert_status( 200, $this->switch_to( $task->id, $landing ) );
		$after = $this->call( 'GET', '/tasks/' . $task->id . '/run' )->get_data();
		$this->assertSame( 'Landing review', $after['workflow']['name'] );
		$this->assertNull( $after['suggested_workflow'] );
	}

	// Helpers.

	/**
	 * Switch the task's workflow, confirmed.
	 *
	 * @param int $task_id     Task.
	 * @param int $workflow_id Workflow.
	 */
	private function switch_to( int $task_id, int $workflow_id ): WP_REST_Response {
		return $this->call(
			'POST',
			'/tasks/' . $task_id . '/run/switch',
			array(
				'workflow_id' => $workflow_id,
				'confirm'     => true,
			)
		);
	}

	/**
	 * A new set of steps; returns its ID.
	 *
	 * @param string                     $name  Name.
	 * @param list<array<string, mixed>> $steps Steps.
	 */
	private function make_workflow( string $name, array $steps ): int {
		$previous = get_current_user_id();
		wp_set_current_user( $this->admin );
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => $name,
				'steps' => $steps,
			)
		);
		wp_set_current_user( $previous );
		$this->assert_status( 201, $response );

		return (int) $response->get_data()['id'];
	}

	/**
	 * A task on a set, written by the administrator.
	 *
	 * @param int $workflow_id Workflow.
	 */
	private function task_on( int $workflow_id ): int {
		$pick = static fn(): int => $workflow_id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Switch me' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * A task on a Draft → Approval set, submitted and approved past the Undo window.
	 *
	 * @param int $workflow_id Workflow.
	 */
	private function approved_task_on( int $workflow_id ): int {
		$id = $this->task_on( $workflow_id );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );
		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $id ) );
		wp_set_current_user( $this->admin );
		$this->assertSame( 'approved', $this->task( $id )->status );

		return $id;
	}

	/**
	 * Merge into the workflow settings.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function save_settings( array $values ): void {
		$current = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );
		update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array_merge( is_array( $current ) ? $current : array(), $values ) );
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
	 * The task's current run.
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
