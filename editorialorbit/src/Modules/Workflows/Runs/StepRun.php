<?php
/**
 * One attempt at one step of a run (`eorb_step_runs`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

defined( 'ABSPATH' ) || exit;

/**
 * A send back or reset opens a new attempt; old attempts stay as the record (data-model §3.8).
 */
final class StepRun {

	public const NOT_STARTED       = 'not_started';
	public const IN_PROGRESS       = 'in_progress';
	public const COMPLETED         = 'completed';
	public const APPROVED          = 'approved';
	public const CHANGES_REQUESTED = 'changes_requested';
	public const SKIPPED           = 'skipped';
	public const SENT_BACK         = 'sent_back';
	public const RESET             = 'reset';

	/**
	 * Build the step run.
	 *
	 * @param int         $id               ID.
	 * @param int         $run_id           Run.
	 * @param int         $step_id          Step.
	 * @param int         $task_id          Task.
	 * @param int         $attempt          Attempt, from 1.
	 * @param string      $status           Status.
	 * @param int|null    $assignee_id      Assigned person.
	 * @param string|null $assignee_role    Assigned role.
	 * @param int|null    $assignee_team_id Assigned team.
	 * @param string|null $started_at       Started (UTC).
	 * @param string|null $due_at           Due (UTC).
	 * @param string|null $completed_at     Completed (UTC).
	 * @param int|null    $completed_by     Who completed it.
	 * @param bool        $self_approved    Whether the author approved it (WF rule 6).
	 * @param string      $origin           Where it came from.
	 * @param string|null $skipped_reason   Why it was skipped (EO-WF-012).
	 * @param int|null    $sent_back_to     The step it was sent back to (EO-WF-011).
	 * @param int|null    $comment_id       The Ask for changes comment.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $run_id,
		public readonly int $step_id,
		public readonly int $task_id,
		public readonly int $attempt,
		public readonly string $status,
		public readonly ?int $assignee_id,
		public readonly ?string $assignee_role,
		public readonly ?int $assignee_team_id,
		public readonly ?string $started_at,
		public readonly ?string $due_at,
		public readonly ?string $completed_at,
		public readonly ?int $completed_by,
		public readonly bool $self_approved,
		public readonly string $origin,
		public readonly ?string $skipped_reason = null,
		public readonly ?int $sent_back_to = null,
		public readonly ?int $comment_id = null
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$int = static fn( $value ): ?int => null === $value ? null : (int) $value;
		$str = static fn( $value ): ?string => null === $value ? null : (string) $value;

		return new self(
			(int) $row['id'],
			(int) $row['run_id'],
			(int) $row['step_id'],
			(int) $row['task_id'],
			(int) $row['attempt'],
			(string) $row['status'],
			$int( $row['assignee_id'] ),
			$str( $row['assignee_role'] ),
			$int( $row['assignee_team_id'] ),
			$str( $row['started_at'] ),
			$str( $row['due_at'] ),
			$str( $row['completed_at'] ),
			$int( $row['completed_by'] ),
			(bool) (int) $row['self_approved'],
			(string) $row['origin'],
			$str( $row['skipped_reason'] ?? null ),
			$int( $row['sent_back_to_step_id'] ?? null ),
			$int( $row['comment_id'] ?? null )
		);
	}
}
