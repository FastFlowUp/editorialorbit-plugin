<?php
/**
 * Read-only requests read each task's run once (M1-T58 performance, ReadMemo).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Plugin;

/**
 * Runs, step runs and workflows are kept inside a read scope (a GET to our namespace) and
 * forgotten on any write; outside a scope every read is current.
 */
final class ReadMemoTest extends WorkflowsTestCase {

	/**
	 * The capabilities a task row checks.
	 *
	 * @var list<string>
	 */
	private const CAPS = array( 'eorb_view_task', 'eorb_edit_task', 'eorb_act_on_step', 'eorb_approve_task', 'eorb_delete_task' );

	/**
	 * Queries run by work.
	 *
	 * @param callable(): void $work Work.
	 */
	private static function queries( callable $work ): int {
		global $wpdb;

		$before = $wpdb->num_queries;
		$work();

		return $wpdb->num_queries - $before;
	}

	/**
	 * Inside a read scope, capability checks after the first read run no query.
	 *
	 * @covers \EditorialOrbit\Core\Database\ReadMemo::remember
	 */
	public function test_checks_in_a_read_scope_read_the_run_once(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task();

		ReadMemo::during(
			function () use ( $task_id ): void {
				current_user_can( 'eorb_view_task', $task_id );
				$count = self::queries(
					static function () use ( $task_id ): void {
						foreach ( self::CAPS as $cap ) {
							current_user_can( $cap, $task_id );
						}
						Plugin::instance()->container()->get( TaskLookup::class )->find( $task_id );
					}
				);
				$this->assertSame( 0, $count, 'No query after the first read' );
			}
		);

		// Outside a scope every check reads the run again.
		$count = self::queries(
			static function () use ( $task_id ): void {
				current_user_can( 'eorb_act_on_step', $task_id );
			}
		);
		$this->assertGreaterThan( 0, $count );
	}

	/**
	 * A write inside the scope (the task moves to its approval step) forgets what was kept.
	 *
	 * @covers \EditorialOrbit\Core\Database\ReadMemo::on_query
	 */
	public function test_a_write_forgets_what_was_kept(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task();
		$lookup  = Plugin::instance()->container()->get( TaskLookup::class );

		ReadMemo::during(
			function () use ( $task_id, $lookup ): void {
				$draft = $lookup->find( $task_id );
				$this->assertNotNull( $draft );
				$this->assertNotNull( $draft->current_step );
				$this->assertFalse( $draft->current_step->is_approval );

				$this->workflows()->submit( $this->task( $task_id ) );

				$review = $lookup->find( $task_id );
				$this->assertNotNull( $review );
				$this->assertNotNull( $review->current_step );
				$this->assertTrue( $review->current_step->is_approval, 'After submit the current step is the approval step' );
			}
		);
	}

	/**
	 * `GET /tasks` reads each run once: three more tasks add at most a few queries each.
	 *
	 * @covers \EditorialOrbit\Core\Database\ReadMemo::before_rest
	 */
	public function test_task_list_reads_each_run_once(): void {
		$this->sign_in( 'administrator' );
		$range   = array(
			'start'    => gmdate( 'Y-m-d\TH:i:s\Z', time() - DAY_IN_SECONDS ),
			'end'      => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS ),
			'per_page' => 100,
		);
		$planned = gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->make_task( array( 'planned_at' => $planned ) );
		}
		$few = self::queries(
			function () use ( $range ): void {
				$this->assertSame( 200, $this->call( 'GET', '/tasks', $range )->get_status() );
			}
		);
		for ( $i = 0; $i < 6; $i++ ) {
			$this->make_task( array( 'planned_at' => $planned ) );
		}
		$more = self::queries(
			function () use ( $range ): void {
				$this->assertSame( 200, $this->call( 'GET', '/tasks', $range )->get_status() );
			}
		);

		// Each task costs its run, its step runs and its due check at most; the workflow is
		// read once for all of them.
		$this->assertLessThanOrEqual( 6 * 3, $more - $few, sprintf( '%d queries for 3 tasks, %d for 9', $few, $more ) );
	}
}
