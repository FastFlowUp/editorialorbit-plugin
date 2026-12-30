<?php
/**
 * `eorb_due_check`: every hour, task due dates (jobs.md; EO-SET-004, EO-PLAN-010) and then
 * `eorb_due_check_run` for the module's step SLAs (EO-WF-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\DueRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;

defined( 'ABSPATH' ) || exit;

/**
 * One run:
 * 1. `eorb_tasks.is_overdue` follows each task's own due date (passed and not Published).
 * 2. "Due soon" once per due date for tasks due in the next 24 hours.
 * 3. "Overdue" for tasks past their due date, at most once a day.
 * 4. `eorb_due_check_run` with the same "now": the module's SlaCheckJob adds step due dates.
 *
 * Core has no step SLA logic (TC-WF-013d). Every warning is claimed in the database before it
 * is sent, so a run that overlaps another sends nothing twice.
 */
class DueCheckJob {

	public const HOOK     = 'eorb_due_check';
	public const INTERVAL = HOUR_IN_SECONDS;

	/**
	 * "Due soon" means due within this many seconds.
	 */
	public const SOON = DAY_IN_SECONDS;

	/**
	 * Build the job.
	 *
	 * @param DueRepository   $due       Due-date SQL.
	 * @param TaskRepository  $tasks     Tasks.
	 * @param WorkflowService $workflows Runs, step assignees and notifications.
	 */
	public function __construct(
		private DueRepository $due,
		private TaskRepository $tasks,
		private WorkflowService $workflows
	) {}

	/**
	 * Run the check.
	 *
	 * @param DateTimeImmutable|null $now Now (tests pass a time); the clock when null.
	 * @return array{flagged: int, due_soon: list<int>, overdue: list<int>} Task IDs warned.
	 */
	public function run( ?DateTimeImmutable $now = null ): array {
		$now     = ( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		$stamp   = $now->format( 'Y-m-d H:i:s' );
		$until   = gmdate( 'Y-m-d H:i:s', $now->getTimestamp() + self::SOON );
		$day_ago = gmdate( 'Y-m-d H:i:s', $now->getTimestamp() - DAY_IN_SECONDS );

		$done = array(
			'flagged'  => $this->due->refresh_task_flags( $stamp ),
			'due_soon' => array(),
			'overdue'  => array(),
		);
		$this->tasks->forget();

		foreach ( $this->due->tasks_due_soon( $stamp, $until ) as $task_id ) {
			$task = $this->tasks->get( $task_id );
			if ( null !== $task && null !== $task->due_at && $this->due->claim_task_due_soon( $task_id, $stamp ) ) {
				$this->tell( 'due_soon', $task, $now );
				$done['due_soon'][] = $task_id;
			}
		}

		foreach ( $this->due->tasks_overdue( $stamp, $day_ago ) as $task_id ) {
			$task = $this->tasks->get( $task_id );
			if ( null !== $task && null !== $task->due_at && $this->due->claim_task_overdue( $task_id, $stamp, $day_ago ) ) {
				$this->tell( 'overdue', $task, $now );
				$done['overdue'][] = $task_id;
			}
		}

		/**
		 * Fires after the hourly due check of task due dates (a module hooks its step SLAs here).
		 *
		 * @param DateTimeImmutable $now The check's "now", UTC.
		 */
		do_action( 'eorb_due_check_run', $now );

		$this->tasks->forget();

		return $done;
	}

	/**
	 * Set one task's `is_overdue` from its own due date now (after an edit), without waiting
	 * for the next hour.
	 *
	 * @param int $task_id Task.
	 */
	public function refresh_task( int $task_id ): void {
		if ( $this->due->refresh_task_flags( gmdate( 'Y-m-d H:i:s' ), $task_id ) > 0 ) {
			$this->tasks->forget( $task_id );
		}
	}

	/**
	 * A task's due warning: its assignee, else whoever has its current step, else its author.
	 *
	 * @param string            $event `due_soon` or `overdue`.
	 * @param Task              $task  The task.
	 * @param DateTimeImmutable $now   Now.
	 */
	private function tell( string $event, Task $task, DateTimeImmutable $now ): void {
		$recipients = null !== $task->assignee_id && $task->assignee_id > 0 ? array( $task->assignee_id ) : array();
		$step_name  = '';

		$run  = $this->workflows->run_for_task( $task );
		$step = null === $run ? null : $this->workflows->current_step( $run );
		if ( null !== $step && null !== $run ) {
			$step_name = $step->name;
			if ( array() === $recipients ) {
				$recipients = $this->workflows->assignee_user_ids( $step, $task, $this->workflows->latest_step_runs( $run )[ $step->id ] ?? null );
			}
		}
		if ( array() === $recipients ) {
			$recipients = array( $task->created_by );
		}

		$this->workflows->notify(
			$event,
			$recipients,
			$task,
			array(
				'step'     => $step_name,
				'due'      => self::day( (string) $task->due_at ),
				'relative' => self::relative( (string) $task->due_at, $now ),
			),
			'cron',
			0
		);
	}

	/**
	 * A due date for people: "Thu 12 Nov" in the site's timezone.
	 *
	 * @param string $utc UTC `Y-m-d H:i:s`.
	 */
	public static function day( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );

		return false === $time ? '' : (string) wp_date( 'D j M', $time );
	}

	/**
	 * "in 5 hours" from now.
	 *
	 * @param string            $utc UTC `Y-m-d H:i:s`.
	 * @param DateTimeImmutable $now Now.
	 */
	public static function relative( string $utc, DateTimeImmutable $now ): string {
		$time = strtotime( $utc . ' UTC' );
		if ( false === $time ) {
			return '';
		}

		/* translators: %s: how long until the due date, e.g. "5 hours". */
		return sprintf( __( 'in %s', 'editorialorbit' ), human_time_diff( $now->getTimestamp(), $time ) );
	}
}
