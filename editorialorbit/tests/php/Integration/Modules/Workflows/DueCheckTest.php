<?php
/**
 * The hourly due check in Free (M1-T44).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Jobs\DueCheckJob;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Plugin;

/**
 * `eorb_due_check`: task due dates warn once ("due soon") or daily ("overdue") and set the
 * Overdue flag; step SLAs are Pro's (TC-WF-013d).
 *
 * @covers \EditorialOrbit\Modules\Workflows\Jobs\DueCheckJob
 * @covers \EditorialOrbit\Modules\Workflows\Runs\DueRepository
 */
final class DueCheckTest extends WorkflowsTestCase {

	/**
	 * The task's assignee.
	 *
	 * @var int
	 */
	private int $writer = 0;

	public function set_up(): void {
		parent::set_up();
		$this->sign_in( 'administrator' );
		$this->writer = self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * The job is hooked and scheduled every hour.
	 */
	public function test_job_is_hooked(): void {
		$this->assertSame( 'eorb_due_check', DueCheckJob::HOOK );
		$this->assertSame( HOUR_IN_SECONDS, DueCheckJob::INTERVAL );
		$this->assertNotFalse( has_action( DueCheckJob::HOOK ) );
	}

	/**
	 * A task due in 23 hours warns its assignee once, however often the job runs.
	 */
	public function test_due_soon_once(): void {
		$id = $this->task_due( '+23 hours' );

		$first = $this->job()->run( $this->now() );
		$this->job()->run( $this->now() );

		$this->assertContains( $id, $first['due_soon'] );
		$this->assertSame( array( $this->writer ), $this->notified( 'due_soon', $id ) );
		$this->assertNotNull( $this->column( $id, 'due_soon_notified_at' ) );
		$this->assertFalse( $this->task( $id )->is_overdue );
	}

	/**
	 * Past its due date: Overdue on the task, "overdue" once a day, and the flag clears when
	 * the due date moves later.
	 */
	public function test_overdue_flag_and_daily_reminder(): void {
		$id = $this->task_due( '-2 hours' );

		$this->job()->run( $this->now() );
		$this->job()->run( $this->now() );
		$this->assertTrue( $this->task( $id )->is_overdue );
		$this->assertSame( array( $this->writer ), $this->notified( 'overdue', $id ) );

		$this->job()->run( $this->now( '+1 day +5 minutes' ) );
		$this->assertSame( array( $this->writer, $this->writer ), $this->notified( 'overdue', $id ) );

		Plugin::instance()->container()->get( TaskRepository::class )->update( $id, array( 'due_at' => gmdate( 'Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS ) ) );
		$this->job()->run( $this->now() );
		$this->assertFalse( $this->task( $id )->is_overdue );
	}

	/**
	 * A task with a due date, assigned to the writer.
	 *
	 * @param string $due Relative due time, e.g. `+23 hours`.
	 */
	private function task_due( string $due ): int {
		$id = $this->make_task( array( 'title' => 'Due ' . $due ) );
		Plugin::instance()->container()->get( TaskRepository::class )->update(
			$id,
			array(
				'due_at'      => gmdate( 'Y-m-d H:i:s', (int) strtotime( $due ) ),
				'assignee_id' => $this->writer,
			)
		);

		return $id;
	}

	/**
	 * Now, or now moved by a relative time.
	 *
	 * @param string $shift E.g. `+1 day`.
	 */
	private function now( string $shift = 'now' ): DateTimeImmutable {
		return new DateTimeImmutable( $shift, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The job.
	 */
	private function job(): DueCheckJob {
		return Plugin::instance()->container()->get( DueCheckJob::class );
	}

	/**
	 * One column of a row (a task by default).
	 *
	 * @param int    $task_id Row ID.
	 * @param string $column  Column.
	 * @param string $table   Table without the prefix.
	 */
	private function column( int $task_id, string $column, string $table = 'eorb_tasks' ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test read of a known column.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT $column FROM %i WHERE id = %d", $wpdb->prefix . $table, $task_id ) );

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
}
