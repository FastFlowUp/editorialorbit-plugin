<?php
/**
 * The facts about a task that the meta capabilities read.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * A read-only snapshot built by a TaskLookup from `eorb_tasks` and the current run.
 */
final class TaskFacts {

	/**
	 * Build the facts.
	 *
	 * @param int                 $id             Task ID.
	 * @param int                 $created_by      Task creator (`eorb_tasks.created_by`), the task author.
	 * @param int|null            $post_id         Linked post, if any.
	 * @param int|null            $assignee_id     Task assignee.
	 * @param StepAssignment|null $current_step    The current step of the current run.
	 * @param StepAssignment[]    $run_steps       Every step run of the current run.
	 * @param StepAssignment|null $last_step       The last step of the current run (for reopening).
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $created_by,
		public readonly ?int $post_id = null,
		public readonly ?int $assignee_id = null,
		public readonly ?StepAssignment $current_step = null,
		public readonly array $run_steps = array(),
		public readonly ?StepAssignment $last_step = null
	) {
	}
}
