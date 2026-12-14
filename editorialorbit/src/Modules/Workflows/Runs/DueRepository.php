<?php
/**
 * Due dates on tasks and step runs: the SQL behind the hourly due check (`eorb_due_check`,
 * EO-SET-004, EO-PLAN-010) and Pro's step SLAs (`eorb_sla_check`, EO-WF-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Core\Statuses\StatusRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Notifications are claimed with one conditional UPDATE each, so two overlapping runs never
 * send the same one twice. A stamp older than the current due date (or, for "due soon", older
 * than a day before it) counts as unsent: moving a due date later lets the warning go again.
 *
 * `eorb_tasks.is_overdue` is the one flag Home, the Board, the List and the filters read:
 * Free sets it from the task's own due date; Pro adds tasks whose current step is overdue.
 */
class DueRepository extends Repository {

	/**
	 * Most rows one check handles per kind; the rest wait for the next hour.
	 */
	public const BATCH = 200;

	/**
	 * Claimable step-run stamps and the condition that makes each one unsent.
	 *
	 * @var array<string, string>
	 */
	private const STEP_STAMPS = array(
		'due_soon_notified_at' => '(due_soon_notified_at IS NULL OR due_soon_notified_at < DATE_SUB(due_at, INTERVAL 1 DAY))',
		'overdue_notified_at'  => '(overdue_notified_at IS NULL OR overdue_notified_at < due_at)',
		'escalated_at'         => '(escalated_at IS NULL OR escalated_at < due_at)',
	);

	/**
	 * Set `is_overdue` from each task's own due date (passed and not Published). Archived tasks
	 * are left alone. Only rows whose flag changes are written.
	 *
	 * @param string   $now     Now, UTC.
	 * @param int|null $task_id One task, or every task.
	 * @return int Rows changed.
	 */
	public function refresh_task_flags( string $now, ?int $task_id = null ): int {
		$late = "(due_at IS NOT NULL AND due_at < %s AND status <> '" . StatusRegistry::PUBLISHED . "')";
		$sql  = "UPDATE %i SET is_overdue = IF($late, 1, 0) WHERE archived_at IS NULL AND is_overdue <> IF($late, 1, 0)";
		$args = array( $this->table( 'tasks' ), $now, $now );
		if ( null !== $task_id ) {
			$sql   .= ' AND id = %d';
			$args[] = $task_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- every value is a placeholder.
		$result = $this->db->query( (string) $this->db->prepare( $sql, ...$args ) );

		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Pro: flag tasks whose current step is past its due date (EO-WF-013: the task shows Overdue).
	 *
	 * @param string   $now     Now, UTC.
	 * @param int|null $task_id One task, or every task.
	 * @return int Rows changed.
	 */
	public function flag_overdue_steps( string $now, ?int $task_id = null ): int {
		$sql  = 'UPDATE %i t SET t.is_overdue = 1 WHERE t.archived_at IS NULL AND t.is_overdue = 0
			AND EXISTS (SELECT 1 FROM %i sr INNER JOIN %i r ON r.id = sr.run_id
				WHERE r.id = t.current_run_id AND r.status = %s AND sr.status = %s AND sr.due_at IS NOT NULL AND sr.due_at < %s)';
		$args = array( $this->table( 'tasks' ), $this->table( 'step_runs' ), $this->table( 'workflow_runs' ), Run::ACTIVE, StepRun::IN_PROGRESS, $now );
		if ( null !== $task_id ) {
			$sql   .= ' AND t.id = %d';
			$args[] = $task_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- every value is a placeholder.
		$result = $this->db->query( (string) $this->db->prepare( $sql, ...$args ) );

		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Tasks due after `$now` and by `$until` whose "due soon" hasn't gone out, soonest first.
	 *
	 * @param string $now   Now, UTC.
	 * @param string $until End of the window, UTC.
	 * @return list<int> Task IDs.
	 */
	public function tasks_due_soon( string $now, string $until ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT id FROM %i WHERE archived_at IS NULL AND status <> %s AND due_at > %s AND due_at <= %s
				AND (due_soon_notified_at IS NULL OR due_soon_notified_at < DATE_SUB(due_at, INTERVAL 1 DAY))
				ORDER BY due_at ASC, id ASC LIMIT %d',
				$this->table( 'tasks' ),
				StatusRegistry::PUBLISHED,
				$now,
				$until,
				self::BATCH
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Overdue tasks to remind: never told about this due date, or last told a day ago or more.
	 *
	 * @param string $now     Now, UTC.
	 * @param string $day_ago Now minus a day, UTC.
	 * @return list<int> Task IDs.
	 */
	public function tasks_overdue( string $now, string $day_ago ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT id FROM %i WHERE archived_at IS NULL AND status <> %s AND due_at IS NOT NULL AND due_at <= %s
				AND (overdue_notified_at IS NULL OR overdue_notified_at < due_at OR overdue_notified_at <= %s)
				ORDER BY due_at ASC, id ASC LIMIT %d',
				$this->table( 'tasks' ),
				StatusRegistry::PUBLISHED,
				$now,
				$day_ago,
				self::BATCH
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Claim a task's "due soon": true when this call stamped it.
	 *
	 * @param int    $task_id Task.
	 * @param string $now     Now, UTC.
	 */
	public function claim_task_due_soon( int $task_id, string $now ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional single-row claim.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET due_soon_notified_at = %s WHERE id = %d AND (due_soon_notified_at IS NULL OR due_soon_notified_at < DATE_SUB(due_at, INTERVAL 1 DAY))',
				$this->table( 'tasks' ),
				$now,
				$task_id
			)
		);

		return 1 === $result;
	}

	/**
	 * Claim a task's daily "overdue": true when this call stamped it.
	 *
	 * @param int    $task_id Task.
	 * @param string $now     Now, UTC.
	 * @param string $day_ago Now minus a day, UTC.
	 */
	public function claim_task_overdue( int $task_id, string $now, string $day_ago ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional single-row claim.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET overdue_notified_at = %s WHERE id = %d AND (overdue_notified_at IS NULL OR overdue_notified_at < due_at OR overdue_notified_at <= %s)',
				$this->table( 'tasks' ),
				$now,
				$task_id,
				$day_ago
			)
		);

		return 1 === $result;
	}

	/**
	 * Pro: open step runs of active runs due by `$until` that still owe a warning: "due soon"
	 * (not yet due), "overdue", or an escalation whose calendar delay has passed (business days
	 * only make it later; the caller checks the exact time). Oldest due first.
	 *
	 * @param string $now   Now, UTC.
	 * @param string $until Now plus the "due soon" window, UTC.
	 * @return list<array{id: int, task_id: int, step_id: int, run_id: int, due_at: string, due_soon_notified_at: ?string, overdue_notified_at: ?string, escalated_at: ?string}>
	 */
	public function steps_to_warn( string $now, string $until ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT sr.id, sr.task_id, sr.step_id, sr.run_id, sr.due_at, sr.due_soon_notified_at, sr.overdue_notified_at, sr.escalated_at
				FROM %i sr
				INNER JOIN %i r ON r.id = sr.run_id
				INNER JOIN %i t ON t.id = sr.task_id AND t.current_run_id = r.id
				INNER JOIN %i s ON s.id = sr.step_id
				WHERE r.status = %s AND t.archived_at IS NULL AND sr.status = %s AND sr.due_at IS NOT NULL AND sr.due_at <= %s
				AND (
					(sr.due_at > %s AND (sr.due_soon_notified_at IS NULL OR sr.due_soon_notified_at < DATE_SUB(sr.due_at, INTERVAL 1 DAY)))
					OR (sr.due_at <= %s AND (sr.overdue_notified_at IS NULL OR sr.overdue_notified_at < sr.due_at))
					OR (s.escalate_to IS NOT NULL AND s.escalate_to NOT IN ('', '[]') AND sr.due_at <= DATE_SUB(%s, INTERVAL s.escalation_delay_days DAY)
						AND (sr.escalated_at IS NULL OR sr.escalated_at < sr.due_at))
				)
				ORDER BY sr.due_at ASC, sr.id ASC LIMIT %d",
				$this->table( 'step_runs' ),
				$this->table( 'workflow_runs' ),
				$this->table( 'tasks' ),
				$this->table( 'steps' ),
				Run::ACTIVE,
				StepRun::IN_PROGRESS,
				$until,
				$now,
				$now,
				$now,
				self::BATCH
			),
			ARRAY_A
		);

		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list[] = array(
				'id'                   => (int) $row['id'],
				'task_id'              => (int) $row['task_id'],
				'step_id'              => (int) $row['step_id'],
				'run_id'               => (int) $row['run_id'],
				'due_at'               => (string) $row['due_at'],
				'due_soon_notified_at' => null === $row['due_soon_notified_at'] ? null : (string) $row['due_soon_notified_at'],
				'overdue_notified_at'  => null === $row['overdue_notified_at'] ? null : (string) $row['overdue_notified_at'],
				'escalated_at'         => null === $row['escalated_at'] ? null : (string) $row['escalated_at'],
			);
		}

		return $list;
	}

	/**
	 * Pro: claim one of a step run's warnings (`due_soon_notified_at`, `overdue_notified_at` or
	 * `escalated_at`): true when this call stamped it.
	 *
	 * @param int    $step_run_id Step run.
	 * @param string $column      Stamp column.
	 * @param string $now         Now, UTC.
	 */
	public function claim_step( int $step_run_id, string $column, string $now ): bool {
		if ( ! isset( self::STEP_STAMPS[ $column ] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the column and its condition come from STEP_STAMPS.
		$result = $this->db->query( (string) $this->db->prepare( "UPDATE %i SET $column = %s WHERE id = %d AND status = %s AND " . self::STEP_STAMPS[ $column ], $this->table( 'step_runs' ), $now, $step_run_id, StepRun::IN_PROGRESS ) );

		return 1 === $result;
	}
}
