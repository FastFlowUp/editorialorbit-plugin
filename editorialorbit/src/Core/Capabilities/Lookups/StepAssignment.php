<?php
/**
 * Who a workflow step run is assigned to, as the capability checks need it.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors `eorb_step_runs.assignee_id`, `assignee_role` and `assignee_team_id`, plus the
 * step's "task author" assignee type and whether it's an approval step (data-model §3.7, §3.8).
 */
final class StepAssignment {

	/**
	 * Build the assignment.
	 *
	 * @param int|null    $user_id     Assigned user, when the step is assigned to a person.
	 * @param int|null    $team_id     Assigned team (`eorb_teams.id`, R47b).
	 * @param string|null $role       Assigned role (only `eorb_approver` for the default approval step).
	 * @param bool        $to_author   Whether the step is assigned to the task author.
	 * @param bool        $is_approval Whether the step is an approval step.
	 */
	public function __construct(
		public readonly ?int $user_id = null,
		public readonly ?int $team_id = null,
		public readonly ?string $role = null,
		public readonly bool $to_author = false,
		public readonly bool $is_approval = false
	) {
	}
}
