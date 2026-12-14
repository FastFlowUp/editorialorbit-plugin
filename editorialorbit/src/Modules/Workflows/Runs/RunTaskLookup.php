<?php
/**
 * Task facts with the current run's steps, for the meta capabilities (capabilities.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Capabilities\Lookups\StepAssignment;
use EditorialOrbit\Core\Capabilities\Lookups\TaskFacts;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the tasks repository (which answers TaskLookup without run data) and adds
 * `current_step`, `run_steps` and `last_step` from the task's open run, so
 * `eorb_act_on_step`, `eorb_approve_task`, `eorb_reopen_run` and the step-assignee rule of
 * `eorb_view_task` work. Bound as TaskLookup while the Workflows module is loaded.
 */
class RunTaskLookup implements TaskLookup {

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Step runs.
	 *
	 * @var StepRunRepository
	 */
	private StepRunRepository $step_runs;

	/**
	 * Templates.
	 *
	 * @var WorkflowRepository
	 */
	private WorkflowRepository $workflows;

	/**
	 * Build the lookup.
	 *
	 * @param TaskRepository     $tasks     Tasks.
	 * @param RunRepository      $runs      Runs.
	 * @param StepRunRepository  $step_runs Step runs.
	 * @param WorkflowRepository $workflows Templates.
	 */
	public function __construct( TaskRepository $tasks, RunRepository $runs, StepRunRepository $step_runs, WorkflowRepository $workflows ) {
		$this->tasks     = $tasks;
		$this->runs      = $runs;
		$this->step_runs = $step_runs;
		$this->workflows = $workflows;
	}

	/**
	 * The task's facts with its run steps.
	 *
	 * @param int $id Task ID.
	 */
	public function find( int $id ): ?TaskFacts {
		$facts = $this->tasks->find( $id );
		if ( null === $facts ) {
			return null;
		}

		$run = $this->runs->open_for_task( $id );
		if ( null === $run ) {
			return $facts;
		}

		$latest  = $this->step_runs->latest_for_run( $run->id );
		$current = null;
		$last    = null;
		$all     = array();

		foreach ( $this->workflows->steps( $run->workflow_version_id ) as $step ) {
			$row = $latest[ $step->id ] ?? null;
			// "Task author" counts while the step run has nobody else: once it is reassigned
			// (EO-WF-016) only the new assignee holds it.
			$unset      = null === $row || ( null === $row->assignee_id && null === $row->assignee_team_id && null === $row->assignee_role );
			$assignment = new StepAssignment(
				$row?->assignee_id,
				$row?->assignee_team_id,
				$row?->assignee_role,
				$step->to_author() && $unset,
				$step->is_approval
			);

			$all[] = $assignment;
			$last  = $assignment;
			if ( $step->id === $run->current_step_id && Run::ACTIVE === $run->status ) {
				$current = $assignment;
			}
		}

		return new TaskFacts( $facts->id, $facts->created_by, $facts->post_id, $facts->assignee_id, $current, $all, $last );
	}
}
