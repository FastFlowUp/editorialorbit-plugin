<?php
/**
 * "Apply to in-flight tasks": move running tasks to a workflow's current version (EO-WF-009).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Engine\WorkflowEngine;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Runs are snapshots: a run keeps the version it started with until someone chooses "Apply to
 * in-flight tasks". Then each active run moves to the current version:
 *
 * - It lands on the step with the same `step_key` as its current step, else the same name, else
 *   the first step (EO-WF-009).
 * - Steps above that point keep what happened on the matching old step (completed, approved,
 *   skipped). A work step that is new above it counts as skipped ("added later").
 * - Fail closed: an approval step above it that isn't approved in the old run (a new approval
 *   step, or one that wasn't approved) becomes the current step instead, so a move never lets a
 *   task past an approval it didn't get (proposed R row).
 * - History is kept: old step runs stay, an old step that was in progress is marked `reset`, and
 *   new step runs are written for the new version's steps. Each move logs `run.migrated`.
 *
 * The first MAX_INLINE runs move during the save; the rest go to the `eorb_run_migrate` job in
 * batches of BATCH (jobs.md).
 */
class RunMigrator {

	public const HOOK   = 'eorb_run_migrate';
	public const MODULE = 'workflows';

	/**
	 * Runs moved per job batch (jobs.md).
	 */
	public const BATCH = 100;

	/**
	 * Runs moved during the save itself.
	 */
	public const MAX_INLINE = 100;

	/**
	 * Step-run states that mean "done" and carry over to the new version.
	 *
	 * @var list<string>
	 */
	private const DONE = array( StepRun::COMPLETED, StepRun::APPROVED, StepRun::SKIPPED );

	/**
	 * Build the migrator.
	 *
	 * @param WorkflowRepository $workflows Workflows and versions.
	 * @param RunRepository      $runs      Runs.
	 * @param StepRunRepository  $step_runs Step runs.
	 * @param TaskRepository     $tasks     Tasks.
	 * @param WorkflowEngine     $engine    Engine (whether the gate still passes).
	 * @param ActivityLogger     $activity  Activity log.
	 * @param JobScheduler|null  $scheduler Job queue; null runs every batch inline.
	 */
	public function __construct(
		private WorkflowRepository $workflows,
		private RunRepository $runs,
		private StepRunRepository $step_runs,
		private TaskRepository $tasks,
		private WorkflowEngine $engine,
		private ActivityLogger $activity,
		private ?JobScheduler $scheduler = null
	) {
	}

	/**
	 * Active runs of a workflow that aren't on its current version, oldest first.
	 *
	 * @param int $workflow_id Workflow.
	 * @param int $after       Only runs with a higher ID (job cursor).
	 * @return list<Run>
	 */
	public function pending( int $workflow_id, int $after = 0 ): array {
		$workflow = $this->workflows->find( $workflow_id );
		if ( null === $workflow || null === $workflow->current_version_id ) {
			return array();
		}
		$to = $workflow->current_version_id;

		return array_values(
			array_filter(
				$this->runs->active_for_workflow( $workflow_id ),
				static fn( Run $run ): bool => $run->id > $after && $run->workflow_version_id !== $to
			)
		);
	}

	/**
	 * Move every in-flight run to the current version: MAX_INLINE now, the rest in the job.
	 *
	 * @param int $workflow_id Workflow.
	 * @return int How many runs move (now and queued).
	 */
	public function apply( int $workflow_id ): int {
		$pending = $this->pending( $workflow_id );
		$total   = count( $pending );
		if ( 0 === $total ) {
			return 0;
		}

		$workflow = $this->workflows->find( $workflow_id );
		$to       = null === $workflow ? 0 : $workflow->current_version;
		$from     = min( array_map( fn( Run $run ): int => (int) ( $this->workflows->version( $run->workflow_version_id )['version'] ?? 0 ), $pending ) );
		$queue    = null !== $this->scheduler && $total > self::MAX_INLINE;
		$now      = $queue ? array_slice( $pending, 0, self::MAX_INLINE ) : $pending;

		$cursor = 0;
		foreach ( $now as $run ) {
			$this->migrate( $run );
			$cursor = $run->id;
		}

		if ( $queue && null !== $this->scheduler ) {
			$this->scheduler->enqueue_async(
				self::HOOK,
				array(
					'workflow_id'  => $workflow_id,
					'from_version' => $from,
					'to_version'   => $to,
					'cursor'       => $cursor,
				),
				self::MODULE
			);
		}

		return $total;
	}

	/**
	 * Job `eorb_run_migrate` (`{workflow_id, from_version, to_version, cursor}`): one batch,
	 * then the next is queued. Stops when the workflow got a newer version meanwhile (a later
	 * "Apply" queues its own job) and skips runs already on `to_version`.
	 *
	 * @param array<string, mixed> $payload Job payload.
	 * @return int Runs moved in this batch.
	 */
	public function run_batch( array $payload ): int {
		$workflow_id = (int) ( $payload['workflow_id'] ?? 0 );
		$to          = (int) ( $payload['to_version'] ?? 0 );
		$cursor      = (int) ( $payload['cursor'] ?? 0 );
		$workflow    = $this->workflows->find( $workflow_id );
		if ( null === $workflow || $workflow->current_version !== $to ) {
			return 0;
		}

		$batch = array_slice( $this->pending( $workflow_id, $cursor ), 0, self::BATCH );
		foreach ( $batch as $run ) {
			$this->migrate( $run );
			$cursor = $run->id;
		}

		if ( count( $batch ) === self::BATCH && null !== $this->scheduler && array() !== $this->pending( $workflow_id, $cursor ) ) {
			$this->scheduler->enqueue_async( self::HOOK, array( 'cursor' => $cursor ) + $payload, self::MODULE );
		}

		return count( $batch );
	}

	/**
	 * Move one run to its workflow's current version.
	 *
	 * @param Run $run Active run.
	 * @return bool Whether it moved.
	 */
	public function migrate( Run $run ): bool {
		$workflow = $this->workflows->find( $run->workflow_id );
		$task     = $this->tasks->get( $run->task_id );
		if ( null === $workflow || null === $workflow->current_version_id || null === $task || Run::ACTIVE !== $run->status || $run->workflow_version_id === $workflow->current_version_id ) {
			return false;
		}

		$old_steps = $this->workflows->steps( $run->workflow_version_id );
		$new_steps = array_values( $this->workflows->steps( $workflow->current_version_id ) );
		if ( array() === $new_steps ) {
			return false;
		}

		$latest  = $this->step_runs->latest_for_run( $run->id );
		$current = null;
		foreach ( $old_steps as $step ) {
			if ( $step->id === $run->current_step_id ) {
				$current = $step;
			}
		}

		// Old step matching each new step: same key, else same name.
		$matches = array();
		foreach ( $new_steps as $index => $step ) {
			$matches[ $index ] = self::match( $step, $old_steps );
		}

		$target = 0;
		if ( null !== $current ) {
			foreach ( $new_steps as $index => $step ) {
				if ( self::same( $step, $current ) ) {
					$target = $index;
					break;
				}
			}
		}

		// Fail closed: never pass an approval step the old run didn't approve.
		for ( $index = 0; $index < $target; $index++ ) {
			$old = $matches[ $index ];
			$row = null === $old ? null : ( $latest[ $old->id ] ?? null );
			if ( $new_steps[ $index ]->is_approval && ( null === $row || StepRun::APPROVED !== $row->status ) ) {
				$target = $index;
				break;
			}
		}

		$now     = Dates::now_utc();
		$origin  = 'system';
		$carried = array();
		foreach ( $new_steps as $index => $step ) {
			$old = $matches[ $index ];
			$row = null === $old ? null : ( $latest[ $old->id ] ?? null );

			$data = array(
				'run_id'  => $run->id,
				'step_id' => $step->id,
				'task_id' => $task->id,
				'attempt' => 1,
				'origin'  => $origin,
			) + ( null === $row ? self::assignee_columns( $step, $task ) : array(
				'assignee_id'      => $row->assignee_id,
				'assignee_role'    => $row->assignee_role,
				'assignee_team_id' => $row->assignee_team_id,
			) );

			if ( $index < $target ) {
				if ( null !== $row && in_array( $row->status, self::DONE, true ) ) {
					$data += array(
						'status'        => $row->status,
						'started_at'    => $row->started_at,
						'completed_at'  => $row->completed_at,
						'completed_by'  => $row->completed_by,
						'self_approved' => $row->self_approved ? 1 : 0,
					);
				} else {
					$data += array(
						'status'         => StepRun::SKIPPED,
						'completed_at'   => $now,
						/* translators: %d: version number of the set of steps. */
						'skipped_reason' => sprintf( __( 'Added in version %d, after this task passed this point.', 'editorialorbit' ), $workflow->current_version ),
					);
				}
			} elseif ( $index === $target ) {
				$keep  = null !== $row && StepRun::IN_PROGRESS === $row->status;
				$data += array(
					'status'     => StepRun::IN_PROGRESS,
					'started_at' => $keep ? $row->started_at : $now,
					'due_at'     => $keep ? $row->due_at : self::due_at( $step, $task, $now ),
				);
			} else {
				$data += array( 'status' => StepRun::NOT_STARTED );
			}

			$id                   = $this->step_runs->insert( $data );
			$carried[ $step->id ] = $this->step_runs->find( $id );
		}

		// The old version's open step is closed; its history stays.
		foreach ( $latest as $row ) {
			if ( StepRun::IN_PROGRESS === $row->status ) {
				$this->step_runs->update(
					$row->id,
					array(
						'status'       => StepRun::RESET,
						'completed_at' => $now,
					)
				);
			}
		}

		$by_id    = array();
		$new_rows = array();
		foreach ( $new_steps as $step ) {
			$by_id[ $step->id ] = $step;
			if ( $carried[ $step->id ] instanceof StepRun ) {
				$new_rows[ $step->id ] = $carried[ $step->id ];
			}
		}
		$passed  = in_array( $run->gate_state, array( Run::GATE_PASSED, Run::GATE_OVERRIDDEN ), true ) && $this->engine->is_approved( $by_id, $new_rows );
		$changes = array(
			'workflow_version_id' => $workflow->current_version_id,
			'current_step_id'     => $new_steps[ $target ]->id,
		);
		if ( ! $passed && Run::GATE_PENDING !== $run->gate_state ) {
			$changes['gate_state'] = Run::GATE_PENDING;
		}
		$this->runs->update( $run->id, $changes );

		$from = $this->workflows->version( $run->workflow_version_id );
		$this->activity->log(
			'run.migrated',
			'task',
			$task->id,
			array(
				'workflow_id' => $workflow->id,
				'source'      => ActivityLogger::detect_source(),
				'before'      => array(
					'run_id'  => $run->id,
					'version' => null === $from ? 0 : $from['version'],
					'step'    => null === $current ? '' : $current->name,
				),
				'after'       => array(
					'run_id'  => $run->id,
					'version' => $workflow->current_version,
					'step'    => $new_steps[ $target ]->name,
				),
			)
		);

		return true;
	}

	/**
	 * The old step a new step continues: same `step_key`, else same name (case-insensitive).
	 *
	 * @param Step             $step      New step.
	 * @param array<int, Step> $old_steps Old version's steps.
	 */
	private static function match( Step $step, array $old_steps ): ?Step {
		foreach ( $old_steps as $old ) {
			if ( $old->step_key === $step->step_key ) {
				return $old;
			}
		}
		foreach ( $old_steps as $old ) {
			if ( self::same_name( $old, $step ) ) {
				return $old;
			}
		}

		return null;
	}

	/**
	 * Whether a new step is the old current step (key first, then name).
	 *
	 * @param Step $step    New step.
	 * @param Step $current Old current step.
	 */
	private static function same( Step $step, Step $current ): bool {
		return $step->step_key === $current->step_key || self::same_name( $step, $current );
	}

	/**
	 * Same name, ignoring case and outer spaces.
	 *
	 * @param Step $a One step.
	 * @param Step $b Other step.
	 */
	private static function same_name( Step $a, Step $b ): bool {
		return mb_strtolower( trim( $a->name ) ) === mb_strtolower( trim( $b->name ) );
	}

	/**
	 * Due date of the step a moved run lands on, as when a step starts (`eorb_step_due_at`,
	 * EO-WF-013).
	 *
	 * @param Step   $step The step.
	 * @param Task   $task The task.
	 * @param string $now  When it starts, UTC.
	 */
	private static function due_at( Step $step, Task $task, string $now ): ?string {
		$due_at = null === $step->due_offset_days ? null : gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * $step->due_offset_days );

		/** This filter is documented in editorialorbit/src/Modules/Workflows/Runs/WorkflowService.php */
		$filtered = apply_filters( 'eorb_step_due_at', $due_at, $step, $task, $now );

		return is_string( $filtered ) && '' !== $filtered ? $filtered : null;
	}

	/**
	 * A new step run's assignee columns (as WorkflowService does when a run starts).
	 *
	 * @param Step $step Step.
	 * @param Task $task Task.
	 * @return array{assignee_id: int|null, assignee_role: string|null, assignee_team_id: int|null}
	 */
	private static function assignee_columns( Step $step, Task $task ): array {
		$user = $step->assignee_of( 'user' );
		$team = $step->assignee_of( 'team' );
		$role = $step->assignee_of( 'role' );

		return array(
			'assignee_id'      => is_int( $user ) ? $user : ( $step->to_author() ? $task->created_by : null ),
			'assignee_role'    => is_string( $role ) ? $role : null,
			'assignee_team_id' => is_int( $team ) ? $team : null,
		);
	}
}
