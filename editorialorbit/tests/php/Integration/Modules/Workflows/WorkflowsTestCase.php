<?php
/**
 * Shared set-up for the Workflows tests: Plan plus a fresh Workflows module.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledPublishJob;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\WorkflowsServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;

/**
 * Base for the Workflows tests.
 */
abstract class WorkflowsTestCase extends PlanTestCase {

	/**
	 * Core hooks the module's guards use.
	 *
	 * @var list<string>
	 */
	private const GUARDED_HOOKS = array( 'wp_insert_post_data', 'transition_post_status', 'admin_notices', 'init', 'publish_future_post', 'pre_post_update', 'before_delete_post', 'wp_after_insert_post', 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' );

	/**
	 * Highest `eorb_activity` ID before this test ran: `gate_entries()` reads only newer rows.
	 *
	 * The tests share the tests-cli site's database, and `eorb_activity` keeps rows across runs:
	 * services commit their own transactions, and `wp` commands (such as the demo seed) write
	 * there too. Without this floor, older `gate.*` rows leak into the counts.
	 *
	 * @var int
	 */
	private int $activity_floor = 0;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->activity_floor = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( MAX( id ), 0 ) FROM %i', $wpdb->prefix . 'eorb_activity' ) );

		$container = Plugin::instance()->container();
		self::remove_guards();
		GateGuard::reset();

		$provider = new WorkflowsServiceProvider();
		$provider->register( $container ); // Fresh services on Plan's fresh repositories.
		$provider->wire();
	}

	public function tear_down(): void {
		GateGuard::reset();
		parent::tear_down();
	}

	/**
	 * Remove every GateGuard's hooks (and the approval-reset watcher's and the scheduled-post
	 * gate's): the test library restores the hooks of the module the plugin booted before each
	 * test, so those instances come back too.
	 */
	protected static function remove_guards(): void {
		global $wp_filter;

		foreach ( array_keys( $wp_filter ) as $hook ) {
			if ( ! is_string( $hook ) || ! ( in_array( $hook, self::GUARDED_HOOKS, true ) || str_starts_with( $hook, 'rest_pre_insert_' ) ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && ( $callback['function'][0] instanceof GateGuard || $callback['function'][0] instanceof ApprovalResetWatcher || $callback['function'][0] instanceof ScheduledPublishJob ) ) {
						remove_filter( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * The workflow service.
	 */
	protected function workflows(): WorkflowService {
		return Plugin::instance()->container()->get( WorkflowService::class );
	}

	/**
	 * The task's open run.
	 *
	 * @param int $task_id Task.
	 */
	protected function run_of( int $task_id ): ?Run {
		return Plugin::instance()->container()->get( RunRepository::class )->open_for_task( $task_id );
	}

	/**
	 * Step statuses of a task's run by step key, latest attempt.
	 *
	 * @param int $task_id Task.
	 * @return array<string, string>
	 */
	protected function step_states( int $task_id ): array {
		$run = $this->run_of( $task_id );
		if ( null === $run ) {
			return array();
		}

		$latest = $this->workflows()->latest_step_runs( $run );
		$states = array();
		foreach ( $this->workflows()->steps( $run ) as $step ) {
			$row                       = $latest[ $step->id ] ?? null;
			$states[ $step->step_key ] = null === $row ? 'none' : $row->status . '#' . $row->attempt;
		}

		return $states;
	}

	/**
	 * A fresh copy of a task.
	 *
	 * @param int $task_id Task.
	 */
	protected function task( int $task_id ): Task {
		$this->repository()->forget();
		$task = $this->repository()->get( $task_id );
		$this->assertNotNull( $task );

		return $task;
	}

	/**
	 * Take a task through submit and approval as an approver; returns the approver's ID.
	 *
	 * @param int $task_id Task.
	 */
	protected function approve( int $task_id ): int {
		$previous = get_current_user_id();
		$this->workflows()->submit( $this->task( $task_id ) );

		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		wp_set_current_user( $approver );
		$this->workflows()->approve( $this->task( $task_id ) );
		wp_set_current_user( $previous );

		return $approver;
	}

	/**
	 * Gate activity entries of a task (or a post without a task) written during this test.
	 *
	 * @param string $action Action.
	 * @return list<array<string, mixed>>
	 */
	protected function gate_entries( string $action ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta, actor_id, source FROM %i WHERE action = %s AND id > %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $action, $this->activity_floor ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$meta             = json_decode( (string) $row['meta'], true );
			$meta             = is_array( $meta ) ? $meta : array();
			$meta['actor_id'] = (int) $row['actor_id'];
			$meta['source']   = (string) $row['source'];
			$out[]            = $meta;
		}

		return $out;
	}
}
