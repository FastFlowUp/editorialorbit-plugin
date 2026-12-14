<?php
/**
 * A task's run of a workflow version (`eorb_workflow_runs`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

defined( 'ABSPATH' ) || exit;

/**
 * Pinned to one version (a snapshot, EO-WF-009); carries the publish gate state.
 */
final class Run {

	public const ACTIVE    = 'active';
	public const COMPLETED = 'completed';
	public const CLOSED    = 'closed';

	public const GATE_PENDING         = 'pending';
	public const GATE_PASSED          = 'passed';
	public const GATE_PASSED_IMPORTED = 'passed_imported';
	public const GATE_OVERRIDDEN      = 'overridden';
	public const GATE_RESET           = 'reset';

	/**
	 * Build the run.
	 *
	 * @param int         $id                    ID.
	 * @param int         $task_id               Task.
	 * @param int         $workflow_id           Workflow.
	 * @param int         $workflow_version_id   Pinned version.
	 * @param string      $status                `active`, `completed`, `closed`.
	 * @param int|null    $current_step_id       Current step (`eorb_steps.id`).
	 * @param string      $gate_state            Gate state.
	 * @param string|null $approved_content_hash Hash at approval (R18).
	 * @param string|null $approved_at           Approved (UTC).
	 * @param string|null $override_token        One-time override pass (R19).
	 * @param string|null $override_expires_at   Pass expiry (UTC).
	 * @param int|null    $override_by           Who set the pass.
	 * @param string|null $override_reason       Why.
	 * @param string      $started_at            Started (UTC).
	 * @param string|null $completed_at          Completed (UTC).
	 * @param string|null $closed_at             Closed (UTC).
	 * @param string|null $closed_reason         Why it closed.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $task_id,
		public readonly int $workflow_id,
		public readonly int $workflow_version_id,
		public readonly string $status,
		public readonly ?int $current_step_id,
		public readonly string $gate_state,
		public readonly ?string $approved_content_hash,
		public readonly ?string $approved_at,
		public readonly ?string $override_token,
		public readonly ?string $override_expires_at,
		public readonly ?int $override_by,
		public readonly ?string $override_reason,
		public readonly string $started_at,
		public readonly ?string $completed_at,
		public readonly ?string $closed_at,
		public readonly ?string $closed_reason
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
			(int) $row['task_id'],
			(int) $row['workflow_id'],
			(int) $row['workflow_version_id'],
			(string) $row['status'],
			$int( $row['current_step_id'] ),
			(string) $row['gate_state'],
			$str( $row['approved_content_hash'] ),
			$str( $row['approved_at'] ),
			$str( $row['override_token'] ),
			$str( $row['override_expires_at'] ),
			$int( $row['override_by'] ),
			$str( $row['override_reason'] ),
			(string) $row['started_at'],
			$str( $row['completed_at'] ),
			$str( $row['closed_at'] ),
			$str( $row['closed_reason'] )
		);
	}

	/**
	 * Whether a one-time override pass is set and not expired (R19).
	 *
	 * @param string $now Now (UTC, database format).
	 */
	public function has_valid_override( string $now ): bool {
		return null !== $this->override_token && '' !== $this->override_token
			&& null !== $this->override_expires_at && $this->override_expires_at > $now;
	}
}
