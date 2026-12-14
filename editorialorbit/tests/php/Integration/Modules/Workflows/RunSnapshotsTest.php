<?php
/**
 * Runs are snapshots, per-post-type workflows (M1-T42).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Workflows\Runs\RunMigrator;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Running tasks keep their version; "Apply to in-flight tasks" moves them; each post type can
 * start its own set; "Re-approve after edits" is per version.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Runs\SnapshotsFeature
 * @covers \EditorialOrbit\Modules\Workflows\Runs\RunMigrator
 */
final class RunSnapshotsTest extends WP_UnitTestCase {

	/**
	 * The admin who builds sets.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * `eorb_settings_workflows` before the test.
	 *
	 * @var mixed
	 */
	private $settings_before = null;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();
		$this->settings_before = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, $this->settings_before );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A run started on one version keeps its steps after the set is edited.
	 *
	 * @covers TC-WF-009
	 */
	public function test_running_task_keeps_its_version_after_an_edit(): void {
		$id      = $this->make_workflow( array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$task_id = $this->make_task_on( $id );
		$before  = $this->run_of( $task_id );

		$steps   = $this->call( 'GET', '/workflows/' . $id )->get_data()['steps'];
		$steps[] = self::work( 'Publish' );
		$saved   = $this->call( 'PUT', '/workflows/' . $id, array( 'steps' => $steps ) );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->assertSame( 0, $saved->get_data()['migrated_runs'] );

		$after = $this->run_of( $task_id );
		$this->assertSame( $before->workflow_version_id, $after->workflow_version_id );
		$this->assertSame( array( 'Draft', 'Approval' ), $this->step_names( $after ) );

		// A new task gets the new version.
		$this->assertSame( array( 'Draft', 'Approval', 'Publish' ), $this->step_names( $this->run_of( $this->make_task_on( $id ) ) ) );
	}

	/**
	 * "Apply to in-flight tasks" moves each running task to the step with the same name, or
	 * step 1, and logs each move.
	 *
	 * @covers TC-WF-009b
	 */
	public function test_apply_to_in_flight_moves_runs_to_the_same_step_or_the_first(): void {
		$id = $this->make_workflow( array( self::work( 'Draft' ), self::work( 'Edit' ), self::approval( 'Approval' ) ) );

		$on_edit = $this->make_task_on( $id );
		$this->service()->submit( $this->task( $on_edit ) ); // Draft → Edit.
		$on_draft = $this->make_task_on( $id );

		// Version 2 renames "Draft" to "Write" (the step keeps its key) and adds "SEO" before "Edit".
		$steps = $this->call( 'GET', '/workflows/' . $id )->get_data()['steps'];
		$next  = array( array( 'name' => 'Write' ) + $steps[0], self::work( 'SEO' ), $steps[1], $steps[2] );
		$saved = $this->call(
			'PUT',
			'/workflows/' . $id,
			array(
				'steps'              => $next,
				'apply_to_in_flight' => true,
			)
		);
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->assertSame( 2, $saved->get_data()['migrated_runs'] );

		$version = $this->workflows()->find( $id )->current_version_id;

		$run = $this->run_of( $on_edit );
		$this->assertSame( $version, $run->workflow_version_id );
		$this->assertSame( 'Edit', $this->current_name( $run ) );
		$this->assertSame( array( StepRun::COMPLETED, StepRun::SKIPPED, StepRun::IN_PROGRESS, StepRun::NOT_STARTED ), $this->step_states( $run ) );

		$run = $this->run_of( $on_draft );
		$this->assertSame( $version, $run->workflow_version_id );
		$this->assertSame( 'Write', $this->current_name( $run ), 'A renamed step keeps its key, so the run stays on it.' );

		$logged = $this->activity( 'run.migrated', $on_edit );
		$this->assertCount( 1, $logged );
		$this->assertSame( 'Edit', $logged[0]['before']['step'] );
		$this->assertSame( 1, $logged[0]['before']['version'] );
		$this->assertSame( 2, $logged[0]['after']['version'] );
		$this->assertCount( 1, $this->activity( 'run.migrated', $on_draft ) );
	}

	/**
	 * When the current step is gone, the run starts at step 1.
	 *
	 * @covers TC-WF-009b
	 */
	public function test_a_run_whose_step_is_gone_starts_at_step_one(): void {
		$id      = $this->make_workflow( array( self::work( 'Draft' ), self::work( 'Edit' ), self::approval( 'Approval' ) ) );
		$task_id = $this->make_task_on( $id );
		$this->service()->submit( $this->task( $task_id ) ); // On "Edit".

		$steps = $this->call( 'GET', '/workflows/' . $id )->get_data()['steps'];
		$this->call(
			'PUT',
			'/workflows/' . $id,
			array(
				'steps'              => array( self::work( 'Outline' ), $steps[0], $steps[2] ),
				'apply_to_in_flight' => true,
			)
		);

		$run = $this->run_of( $task_id );
		$this->assertSame( 'Outline', $this->current_name( $run ) );
		$this->assertSame( array( StepRun::IN_PROGRESS, StepRun::NOT_STARTED, StepRun::NOT_STARTED ), $this->step_states( $run ) );
	}

	/**
	 * A moved run never passes an approval step it didn't get.
	 *
	 * @covers TC-WF-009b
	 */
	public function test_a_moved_run_stops_at_a_new_approval_step_above_it(): void {
		$id      = $this->make_workflow( array( self::work( 'Draft' ), self::work( 'Edit' ), self::approval( 'Final' ) ) );
		$task_id = $this->make_task_on( $id );
		$this->service()->submit( $this->task( $task_id ) ); // On "Edit".

		$steps = $this->call( 'GET', '/workflows/' . $id )->get_data()['steps'];
		$next  = array( $steps[0], self::approval( 'Legal' ), $steps[1], $steps[2] );
		$this->call(
			'PUT',
			'/workflows/' . $id,
			array(
				'steps'              => $next,
				'apply_to_in_flight' => true,
			)
		);

		$run = $this->run_of( $task_id );
		$this->assertSame( 'Legal', $this->current_name( $run ) );
		$this->assertNotSame( Run::GATE_PASSED, $run->gate_state );
	}

	/**
	 * Runs already on the current version, and finished runs, don't move; Apply without a change
	 * moves runs on older versions to the current one.
	 *
	 * @covers TC-WF-009b
	 */
	public function test_apply_without_changes_moves_only_older_runs(): void {
		$id   = $this->make_workflow( array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$old  = $this->make_task_on( $id );
		$body = $this->call( 'GET', '/workflows/' . $id )->get_data();
		$this->call( 'PUT', '/workflows/' . $id, array( 'steps' => array( $body['steps'][0], self::work( 'Edit' ), $body['steps'][1] ) ) );
		$new = $this->make_task_on( $id );

		$response = $this->call( 'PUT', '/workflows/' . $id, array( 'apply_to_in_flight' => true ) );
		$this->assertSame( 1, $response->get_data()['migrated_runs'] );
		$this->assertSame( $body['version'] + 1, $response->get_data()['version'], 'No new version without a change.' );
		$this->assertCount( 1, $this->activity( 'run.migrated', $old ) );
		$this->assertCount( 0, $this->activity( 'run.migrated', $new ) );
	}

	/**
	 * The job moves the rest in batches and skips runs already moved.
	 *
	 * @covers TC-WF-009b
	 */
	public function test_the_job_moves_a_batch_after_the_cursor(): void {
		$id    = $this->make_workflow( array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$first = $this->make_task_on( $id );
		$other = $this->make_task_on( $id );
		$body  = $this->call( 'GET', '/workflows/' . $id )->get_data();
		$this->call( 'PUT', '/workflows/' . $id, array( 'steps' => array( $body['steps'][0], self::work( 'Edit' ), $body['steps'][1] ) ) );

		$migrator = $this->container()->get( RunMigrator::class );
		$cursor   = $this->run_of( $first )->id;
		$moved    = $migrator->run_batch(
			array(
				'workflow_id'  => $id,
				'from_version' => 1,
				'to_version'   => 2,
				'cursor'       => $cursor,
			)
		);
		$this->assertSame( 1, $moved );
		$this->assertCount( 0, $this->activity( 'run.migrated', $first ) );
		$this->assertCount( 1, $this->activity( 'run.migrated', $other ) );

		// A stale job (the set has moved on) does nothing.
		$this->assertSame(
			0,
			$migrator->run_batch(
				array(
					'workflow_id' => $id,
					'to_version'  => 1,
					'cursor'      => 0,
				)
			)
		);
	}

	/**
	 * A post type with its own set starts that set.
	 *
	 * @covers TC-WF-014
	 */
	public function test_a_post_type_with_its_own_set_starts_it(): void {
		$landing = $this->make_workflow( array( self::work( 'Draft' ), self::approval( 'Landing review' ) ) );
		$this->save_settings(
			array(
				'gated_post_types'    => array( 'post', 'page' ),
				'post_type_workflows' => array( 'page' => $landing ),
			)
		);

		$task = $this->container()->get( TaskService::class )->create(
			array(
				'title'     => 'Pricing page',
				'post_type' => 'page',
			)
		);
		$run  = $this->run_of( $task->id );
		$this->assertSame( $landing, $run->workflow_id );

		$listed = $this->call( 'GET', '/workflows/' . $landing )->get_data();
		$this->assertSame( array( 'page' ), $listed['post_types'] );
	}

	/**
	 * A gated type with no set gets the default; a type that isn't gated gets no run; a set that
	 * is turned off falls back to the default.
	 *
	 * @covers TC-WF-014b
	 */
	public function test_default_for_unassigned_types_and_no_run_for_ungated_ones(): void {
		$default = $this->service()->default_workflow_id();
		$landing = $this->make_workflow( array( self::work( 'Draft' ), self::approval( 'Landing review' ) ) );
		$this->save_settings(
			array(
				'gated_post_types'    => array( 'post', 'page' ),
				'post_type_workflows' => array( 'page' => $landing ),
			)
		);

		$post = $this->container()->get( TaskService::class )->create( array( 'title' => 'Blog post' ) );
		$this->assertSame( $default, $this->run_of( $post->id )->workflow_id );

		// A type that isn't gated has no steps: Plan refuses it as a task type (no gate).
		$this->save_settings( array( 'gated_post_types' => array( 'post' ) ) );
		$refused = null;
		try {
			$this->container()->get( TaskService::class )->create(
				array(
					'title'     => 'About page',
					'post_type' => 'page',
				)
			);
		} catch ( RestError $error ) {
			$refused = $error;
		}
		$this->assertInstanceOf( RestError::class, $refused );

		// Turned off: new tasks fall back to the default (WF rule 9).
		$this->save_settings(
			array(
				'gated_post_types'    => array( 'post', 'page' ),
				'post_type_workflows' => array( 'page' => $landing ),
			)
		);
		$this->workflows()->update_flags( $landing, array( 'is_active' => false ) );
		$later = $this->container()->get( TaskService::class )->create(
			array(
				'title'     => 'Careers page',
				'post_type' => 'page',
			)
		);
		$this->assertSame( $default, $this->run_of( $later->id )->workflow_id );
	}

	/**
	 * "Re-approve after edits" is saved on the version; a run keeps the setting it started with.
	 *
	 * @covers TC-WF-009
	 */
	public function test_reapprove_after_edits_is_per_version(): void {
		$id      = $this->make_workflow( array( self::work( 'Draft' ), self::approval( 'Approval' ) ) );
		$task_id = $this->make_task_on( $id );
		$post    = get_post( (int) $this->task( $task_id )->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$run = $this->run_of( $task_id );
		$this->assertTrue( apply_filters( 'eorb_reset_approval_on_edit', true, $run, $post ) );

		$off = $this->call( 'PUT', '/workflows/' . $id, array( 'settings' => array( 'reset_approval_on_edit' => false ) ) );
		$this->assertSame( 200, $off->get_status() );
		$this->assertFalse( $off->get_data()['settings']['reset_approval_on_edit'] );
		$this->assertSame( 2, $off->get_data()['version'] );

		// The running task keeps version 1's setting; a new one gets version 2's.
		$this->assertTrue( apply_filters( 'eorb_reset_approval_on_edit', true, $this->run_of( $task_id ), $post ) );
		$this->assertFalse( apply_filters( 'eorb_reset_approval_on_edit', true, $this->run_of( $this->make_task_on( $id ) ), $post ) );

		// Sending the same value again doesn't make a version.
		$same = $this->call( 'PUT', '/workflows/' . $id, array( 'settings' => array( 'reset_approval_on_edit' => false ) ) );
		$this->assertSame( 2, $same->get_data()['version'] );

		$bad = $this->call( 'PUT', '/workflows/' . $id, array( 'settings' => array( 'reset_approval_on_edit' => 'no' ) ) );
		$this->assertSame( 400, $bad->get_status() );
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
	 * Create a set through the API.
	 *
	 * @param list<array<string, mixed>> $steps Steps.
	 */
	private function make_workflow( array $steps ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Snapshot test ' . wp_generate_password( 4, false ),
				'steps' => $steps,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * A task whose run uses a set.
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
	 * Merge values into `eorb_settings_workflows`.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function save_settings( array $values ): void {
		$current = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );
		update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array_merge( is_array( $current ) ? $current : array(), $values ) );
	}

	/**
	 * The task's current run.
	 *
	 * @param int $task_id Task.
	 */
	private function run_of( int $task_id ): Run {
		$task = $this->task( $task_id );
		$this->assertNotNull( $task->current_run_id );
		$run = $this->container()->get( RunRepository::class )->find( (int) $task->current_run_id );
		$this->assertNotNull( $run );

		return $run;
	}

	/**
	 * Step names of a run's version.
	 *
	 * @param Run $run Run.
	 * @return list<string>
	 */
	private function step_names( Run $run ): array {
		return array_map( static fn( $step ): string => $step->name, $this->service()->steps( $run ) );
	}

	/**
	 * The run's current step name.
	 *
	 * @param Run $run Run.
	 */
	private function current_name( Run $run ): string {
		$step = $this->service()->current_step( $run );

		return null === $step ? '' : $step->name;
	}

	/**
	 * Latest step-run status per step of the run's version.
	 *
	 * @param Run $run Run.
	 * @return list<string>
	 */
	private function step_states( Run $run ): array {
		$latest = $this->service()->latest_step_runs( $run );
		$states = array();
		foreach ( $this->service()->steps( $run ) as $step ) {
			$states[] = isset( $latest[ $step->id ] ) ? $latest[ $step->id ]->status : 'none';
		}

		return $states;
	}

	/**
	 * Before and after values of one action on a task.
	 *
	 * @param string $action  Action.
	 * @param int    $task_id Task.
	 * @return list<array<string, mixed>>
	 */
	private function activity( string $action, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT before_value, after_value FROM %i WHERE action = %s AND object_type = 'task' AND object_id = %d ORDER BY id", $wpdb->prefix . 'eorb_activity', $action, $task_id ), ARRAY_A );

		$decode = static function ( $json ): array {
			$decoded = json_decode( (string) $json, true );

			return is_array( $decoded ) ? $decoded : array();
		};

		return array_map(
			static fn( $row ): array => array(
				'before' => $decode( $row['before_value'] ?? null ),
				'after'  => $decode( $row['after_value'] ?? null ),
			),
			(array) $rows
		);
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
	 * Workflow storage.
	 */
	private function workflows(): WorkflowRepository {
		return $this->container()->get( WorkflowRepository::class );
	}

	/**
	 * The workflow service.
	 */
	private function service(): WorkflowService {
		return $this->container()->get( WorkflowService::class );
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
