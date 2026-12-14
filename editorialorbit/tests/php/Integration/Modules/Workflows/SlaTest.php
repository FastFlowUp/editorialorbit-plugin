<?php
/**
 * Step due offsets, SLA warnings and escalation (M1-T44).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Jobs\DueCheckJob;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Workflows\Sla\SlaCalculator;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * EO-WF-013 through the builder routes, the run and the hourly due check.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Jobs\SlaCheckJob
 * @covers \EditorialOrbit\Modules\Workflows\Sla\SlaFeature
 * @covers \EditorialOrbit\Modules\Workflows\Builder\WorkflowValidator
 */
final class SlaTest extends WP_UnitTestCase {

	/**
	 * The administrator who writes the tasks (the Draft step goes to the author).
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Maya, who hears when Draft is a day late.
	 *
	 * @var int
	 */
	private int $maya = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->maya  = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Maya Chen',
			)
		);
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The builder keeps who to tell and after how many days; a bad entry is marked on its step.
	 */
	public function test_builder_saves_escalation(): void {
		$id = $this->workflow( array( $this->draft( 1, 'after_start', 2 ), self::approval() ) );

		$step = $this->call( 'GET', '/workflows/' . $id )->get_data()['steps'][0];
		$this->assertSame( 1, $step['due_offset_days'] );
		$this->assertSame( 2, $step['escalation_delay_days'] );
		$this->assertSame( 'user', $step['escalate_to'][0]['type'] );
		$this->assertSame( $this->maya, $step['escalate_to'][0]['value'] );
		$this->assertSame( 'Maya Chen', $step['escalate_to'][0]['name'] );

		$bad                  = $this->draft( 1, 'after_start', 31 );
		$bad['escalate_to'][] = array( 'type' => 'role' );
		$response             = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Bad SLA',
				'steps' => array( $bad, self::approval() ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$marked = (array) ( (array) $response->get_data()['data']['steps'] )[0];
		$this->assertArrayHasKey( 'escalate_to', $marked );
		$this->assertArrayHasKey( 'escalation_delay_days', $marked );
	}

	/**
	 * A starting step's due date comes from SlaCalculator; "before the planned date" moves
	 * with the planned date.
	 *
	 * @covers TC-WF-013
	 */
	public function test_due_date_when_the_step_starts(): void {
		$task = $this->task_on( array( $this->draft( 1, 'after_start' ), self::approval() ) );
		$row  = $this->open_row( $task->id );
		$this->assertNotNull( $row->started_at );
		$this->assertSame( SlaCalculator::for_site()->due_at( 1, 'after_start', false, (string) $row->started_at, null ), $row->due_at );

		$planned = gmdate( 'Y-m-d', time() + 10 * DAY_IN_SECONDS ) . 'T09:00:00Z';
		$task    = $this->task_on( array( $this->draft( 2, 'before_planned' ), self::approval() ), array( 'planned_at' => $planned ) );
		$row     = $this->open_row( $task->id );
		$this->assertSame( SlaCalculator::for_site()->due_at( 2, 'before_planned', false, (string) $row->started_at, (string) $task->planned_at ), $row->due_at );

		$later = gmdate( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ) . 'T09:00:00Z';
		$this->container()->get( TaskService::class )->update( $task, array( 'planned_at' => $later ) );
		$moved = $this->task( $task->id );
		$this->assertSame( SlaCalculator::for_site()->due_at( 2, 'before_planned', false, (string) $row->started_at, (string) $moved->planned_at ), $this->open_row( $task->id )->due_at );
	}

	/**
	 * Due in 23 hours: one "due soon" however often the job runs.
	 *
	 * @covers TC-WF-013b
	 */
	public function test_due_soon_once(): void {
		$task = $this->task_on( array( $this->draft( 1, 'after_start' ), self::approval() ) );
		$row  = $this->open_row( $task->id );
		$this->set_due( $row->id, '+23 hours' );

		$this->due_check( 'now' );
		$this->due_check( 'now' );

		$this->assertSame( array( $this->admin ), $this->notified( 'due_soon', $task->id ) );
		$this->assertNotNull( $this->stamp( $row->id, 'due_soon_notified_at' ) );
		$this->assertSame( array(), $this->notified( 'overdue', $task->id ) );
		$this->assertFalse( $this->task( $task->id )->is_overdue );
	}

	/**
	 * Overdue: the task shows Overdue, the assignee hears once; a day later Maya hears once.
	 * Completing the step clears the flag.
	 *
	 * @covers TC-WF-013c
	 */
	public function test_overdue_then_escalation(): void {
		$task = $this->task_on( array( $this->draft( 1, 'after_start', 1 ), self::approval() ) );
		$row  = $this->open_row( $task->id );
		$this->set_due( $row->id, '-1 hour' );

		$this->due_check( 'now' );
		$this->due_check( 'now' );
		$this->assertTrue( $this->task( $task->id )->is_overdue );
		$this->assertSame( array( $this->admin ), $this->notified( 'overdue', $task->id ) );
		$this->assertSame( array(), $this->notified( 'escalated', $task->id ) );

		$run  = $this->call( 'GET', '/tasks/' . $task->id . '/run' )->get_data();
		$open = array_values( array_filter( $run['steps'], static fn( array $step ): bool => 'in_progress' === ( $step['run']['status'] ?? '' ) ) );
		$this->assertTrue( $open[0]['run']['is_overdue'] );
		$this->assertTrue( $this->call( 'GET', '/tasks/' . $task->id )->get_data()['is_overdue'] );

		$this->due_check( '+1 day +1 hour' );
		$this->due_check( '+1 day +2 hours' );
		$this->assertSame( array( $this->maya ), $this->notified( 'escalated', $task->id ) );
		$this->assertSame( array( $this->admin ), $this->notified( 'overdue', $task->id ) );
		$this->assertNotNull( $this->stamp( $row->id, 'escalated_at' ) );

		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' )->get_status() );
		$this->assertFalse( $this->task( $task->id )->is_overdue );
	}

	/**
	 * Run the hourly due check at a time relative to now.
	 *
	 * @param string $shift E.g. `+1 day`.
	 */
	private function due_check( string $shift ): void {
		$this->container()->get( DueCheckJob::class )->run( new DateTimeImmutable( $shift, new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * A Draft step for the task's author with a due offset and, optionally, escalation to Maya.
	 *
	 * @param int      $days  Due offset.
	 * @param string   $mode  Due mode.
	 * @param int|null $delay Escalation delay; null: no escalation.
	 * @return array<string, mixed>
	 */
	private function draft( int $days, string $mode, ?int $delay = null ): array {
		$step = array(
			'name'            => 'Draft',
			'assignees'       => array( array( 'type' => 'author' ) ),
			'actions'         => array( 'writeEditContent' ),
			'due_offset_days' => $days,
			'due_mode'        => $mode,
		);
		if ( null !== $delay ) {
			$step['escalate_to']           = array(
				array(
					'type'  => 'user',
					'value' => $this->maya,
				),
			);
			$step['escalation_delay_days'] = $delay;
		}

		return $step;
	}

	/**
	 * An approval step for the Approver role.
	 *
	 * @return array<string, mixed>
	 */
	private static function approval(): array {
		return array(
			'name'        => 'Approval',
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
	 * Save a set of steps.
	 *
	 * @param list<array<string, mixed>> $steps Steps.
	 */
	private function workflow( array $steps ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'SLA ' . wp_generate_password( 4, false ),
				'steps' => $steps,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * A task on a new set of steps.
	 *
	 * @param list<array<string, mixed>> $steps Steps.
	 * @param array<string, mixed>       $input More task input.
	 */
	private function task_on( array $steps, array $input = array() ): Task {
		$id   = $this->workflow( $steps );
		$pick = static fn(): int => $id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( $input + array( 'title' => 'SLA task' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $this->task( $task->id );
	}

	/**
	 * The task's open step run.
	 *
	 * @param int $task_id Task.
	 */
	private function open_row( int $task_id ): StepRun {
		$run = $this->container()->get( RunRepository::class )->find( (int) $this->task( $task_id )->current_run_id );
		$this->assertNotNull( $run );
		foreach ( $this->container()->get( WorkflowService::class )->latest_step_runs( $run ) as $row ) {
			if ( StepRun::IN_PROGRESS === $row->status ) {
				return $row;
			}
		}
		$this->fail( 'No open step.' );
	}

	/**
	 * Move a step run's due date.
	 *
	 * @param int    $step_run_id Step run.
	 * @param string $when        Relative time.
	 */
	private function set_due( int $step_run_id, string $when ): void {
		$this->container()->get( StepRunRepository::class )->update( $step_run_id, array( 'due_at' => gmdate( 'Y-m-d H:i:s', (int) strtotime( $when ) ) ) );
	}

	/**
	 * A step run's stamp column.
	 *
	 * @param int    $step_run_id Step run.
	 * @param string $column      Column.
	 */
	private function stamp( int $step_run_id, string $column ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test read of a known column.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT $column FROM %i WHERE id = %d", $wpdb->prefix . 'eorb_step_runs', $step_run_id ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Recipients of an event on a task, oldest first.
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
	 * Call a route as the current user.
	 *
	 * @param string               $method HTTP method.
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
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
