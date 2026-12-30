<?php
/**
 * Runs and status transitions: the one way a task moves through its workflow (EO-WF-001…004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\PostContentLock;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskStatusSync;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistService;
use EditorialOrbit\Modules\Workflows\Engine\WorkflowEngine;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\Workflow;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Starts runs when tasks are created, moves step runs (submit, withdraw, approve, approval
 * reset), and is the single entry point for task status changes (`transition()`, used by
 * `PATCH /tasks/{id}` and the Plan views). Publishing and scheduling go through the publish
 * gate here and run inside GateGuard::allow() so the core-hook enforcement lets them through.
 * Workflow versions are immutable: publish_version() writes a new one (EO-WF-009, R79).
 */
class WorkflowService {

	/**
	 * Seconds an approval can be undone (R51e, `--eo-motion-delay-undo`).
	 */
	public const UNDO_SECONDS = 8;

	/**
	 * Job that closes an approval's Undo window (jobs.md).
	 */
	public const FINALIZE_JOB = 'eorb_approval_finalize';

	/**
	 * Templates.
	 *
	 * @var WorkflowRepository
	 */
	private WorkflowRepository $workflows;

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
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Status sync.
	 *
	 * @var TaskStatusSync
	 */
	private TaskStatusSync $sync;

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Gated post types.
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Publish gate.
	 *
	 * @var PublishGate
	 */
	private PublishGate $gate;

	/**
	 * Engine.
	 *
	 * @var WorkflowEngine
	 */
	private WorkflowEngine $engine;

	/**
	 * Built-in workflow.
	 *
	 * @var DefaultWorkflowInstaller
	 */
	private DefaultWorkflowInstaller $installer;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Notifications.
	 *
	 * @var Notifier|null
	 */
	private ?Notifier $notifier;

	/**
	 * Teams (for team assignees).
	 *
	 * @var TeamRepository|null
	 */
	private ?TeamRepository $teams;

	/**
	 * Checklist rules checked before approval (EO-WF-015, M1-T45).
	 *
	 * @var ChecklistService|null
	 */
	private ?ChecklistService $checklist;

	/**
	 * Team names read in this request, by team ID (null: deleted).
	 *
	 * @var array<int, string|null>
	 */
	private array $team_names = array();

	/**
	 * Whether this service is writing a task status (so the status-change listener skips it).
	 *
	 * @var bool
	 */
	private bool $writing = false;

	/**
	 * Build the service.
	 *
	 * @param WorkflowRepository       $workflows Templates.
	 * @param RunRepository            $runs      Runs.
	 * @param StepRunRepository        $step_runs Step runs.
	 * @param TaskRepository           $tasks     Tasks.
	 * @param TaskStatusSync           $sync      Status sync.
	 * @param StatusRegistry           $statuses  Status list.
	 * @param PostLinker               $linker    Gated post types.
	 * @param PublishGate              $gate      Publish gate.
	 * @param WorkflowEngine           $engine    Engine.
	 * @param DefaultWorkflowInstaller $installer Built-in workflow.
	 * @param ActivityLogger           $activity  Activity log.
	 * @param Notifier|null            $notifier  Notifications.
	 * @param TeamRepository|null      $teams     Teams.
	 * @param ChecklistService|null    $checklist Checklist rules (EO-WF-015).
	 */
	public function __construct(
		WorkflowRepository $workflows,
		RunRepository $runs,
		StepRunRepository $step_runs,
		TaskRepository $tasks,
		TaskStatusSync $sync,
		StatusRegistry $statuses,
		PostLinker $linker,
		PublishGate $gate,
		WorkflowEngine $engine,
		DefaultWorkflowInstaller $installer,
		ActivityLogger $activity,
		?Notifier $notifier = null,
		?TeamRepository $teams = null,
		?ChecklistService $checklist = null
	) {
		$this->workflows = $workflows;
		$this->runs      = $runs;
		$this->step_runs = $step_runs;
		$this->tasks     = $tasks;
		$this->sync      = $sync;
		$this->statuses  = $statuses;
		$this->linker    = $linker;
		$this->gate      = $gate;
		$this->engine    = $engine;
		$this->installer = $installer;
		$this->activity  = $activity;
		$this->notifier  = $notifier;
		$this->teams     = $teams;
		$this->checklist = $checklist;
	}

	/**
	 * The engine in use.
	 */
	public function engine(): WorkflowEngine {
		return $this->engine;
	}

	// Runs.

	/**
	 * The default workflow (`eorb_settings_workflows.default_workflow_id`), installing the
	 * built-in one when needed (EO-WF-001).
	 */
	public function default_workflow_id(): int {
		$settings = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );
		$id       = is_array( $settings ) && isset( $settings['default_workflow_id'] ) ? (int) $settings['default_workflow_id'] : 0;
		$workflow = $this->workflows->find( $id );

		if ( null !== $workflow && $workflow->is_active && null !== $workflow->current_version_id ) {
			return $workflow->id;
		}

		$default = $this->workflows->find_default();
		if ( null !== $default && null !== $default->current_version_id ) {
			// The stored setting pointed at a workflow that's gone (e.g. after a restore): repair it.
			$settings                        = is_array( $settings ) ? $settings : array();
			$settings['default_workflow_id'] = $default->id;
			update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, $settings );

			return $default->id;
		}

		return $this->installer->install();
	}

	/**
	 * Start a run of the task's workflow with its first step in progress. Does nothing for a
	 * post type that isn't gated, or when the task already has an open run.
	 *
	 * @param Task     $task        Task.
	 * @param string   $source      Where the change came from.
	 * @param int|null $workflow_id The workflow to run (Switch workflow, EO-WF-023); the task's own when null.
	 */
	public function start_run( Task $task, string $source = '', ?int $workflow_id = null ): ?Run {
		if ( ! $this->linker->is_gated( $task->post_type ) ) {
			return null;
		}

		$open = $this->runs->open_for_task( $task->id );
		if ( null !== $open ) {
			return $open;
		}

		$workflow_id = $workflow_id ?? $this->workflow_for_task( $task );
		$workflow    = $this->workflows->find( $workflow_id );
		if ( null === $workflow || null === $workflow->current_version_id ) {
			$workflow = $this->workflows->find( $this->default_workflow_id() );
		}
		if ( null === $workflow || null === $workflow->current_version_id ) {
			return null;
		}

		$steps = $this->workflows->steps( $workflow->current_version_id );
		if ( array() === $steps ) {
			return null;
		}

		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$now    = Dates::now_utc();
		$run_id = $this->runs->insert(
			array(
				'task_id'             => $task->id,
				'workflow_id'         => $workflow->id,
				'workflow_version_id' => $workflow->current_version_id,
				'status'              => Run::ACTIVE,
				'current_step_id'     => $steps[0]->id,
				'gate_state'          => Run::GATE_PENDING,
				'started_at'          => $now,
			)
		);

		foreach ( $steps as $step ) {
			$this->step_runs->insert(
				array(
					'run_id'  => $run_id,
					'step_id' => $step->id,
					'task_id' => $task->id,
					'attempt' => 1,
					'status'  => StepRun::NOT_STARTED,
					'origin'  => $this->origin( $source ),
				) + $this->assignee_columns( $step, $task )
			);
		}

		$this->tasks->update( $task->id, array( 'current_run_id' => $run_id ) );
		$task = $this->tasks->get( $task->id ) ?? $task;
		$run  = $this->require_run( $run_id );

		$this->activity->log(
			'run.started',
			'task',
			$task->id,
			array(
				'workflow_id' => $workflow->id,
				'source'      => $source,
				'after'       => array(
					'run_id'   => $run_id,
					'workflow' => $workflow->name,
					'version'  => $workflow->current_version,
				),
			)
		);

		/**
		 * Fires after a run starts.
		 *
		 * @param Run  $run  The run.
		 * @param Task $task The task.
		 */
		do_action( 'eorb_run_started', $run, $task );

		$this->start_step( $run, $steps[0], $task, $source );

		// A post first saved with "Submit for Review" has a task that is already In review.
		if ( StatusRegistry::IN_REVIEW === $task->status && ! $steps[0]->is_approval ) {
			$this->advance( $run, $steps[0], $task, $source );
			$this->submitted( $task, $source );
		}

		return $this->require_run( $run_id );
	}

	/**
	 * A task made before its type had review steps gets them when it is opened (R1002). A task
	 * that was already Approved without them goes back to In review; Scheduled, Published and
	 * archived tasks are left alone.
	 *
	 * @param Task $task Task.
	 * @return Task The task as it is now.
	 */
	public function start_missing( Task $task ): Task {
		if ( $task->is_archived() || in_array( $task->status, array( StatusRegistry::SCHEDULED, StatusRegistry::PUBLISHED ), true )
			|| ! $this->linker->is_gated( $task->post_type ) || null !== $task->current_run_id || null !== $this->runs->open_for_task( $task->id ) ) {
			return $task;
		}

		if ( StatusRegistry::APPROVED === $task->status ) {
			$task = $this->write( $task, StatusRegistry::IN_REVIEW, ActivityLogger::detect_source() );
		}
		$this->start_run( $task );

		return $this->tasks->get( $task->id ) ?? $task;
	}

	/**
	 * The workflow a new run of the task would follow now: the default, or the post type's
	 * (`eorb_workflow_for_task`, EO-WF-014).
	 *
	 * @param Task $task Task.
	 */
	public function workflow_for_task( Task $task ): int {
		/**
		 * Filters which workflow a new task runs (per post type, EO-WF-014).
		 *
		 * @param int  $workflow_id Workflow ID.
		 * @param Task $task        The task.
		 */
		return (int) apply_filters( 'eorb_workflow_for_task', $this->default_workflow_id(), $task );
	}

	/**
	 * The task's open run.
	 *
	 * @param Task $task Task.
	 */
	public function run_for_task( Task $task ): ?Run {
		return $this->runs->open_for_task( $task->id );
	}

	/**
	 * The steps of a run's pinned version.
	 *
	 * @param Run $run Run.
	 * @return list<Step>
	 */
	public function steps( Run $run ): array {
		return $this->workflows->steps( $run->workflow_version_id );
	}

	/**
	 * The latest attempt of each step of a run, by step ID.
	 *
	 * @param Run $run Run.
	 * @return array<int, StepRun>
	 */
	public function latest_step_runs( Run $run ): array {
		return $this->step_runs->latest_for_run( $run->id );
	}

	/**
	 * The run's current step.
	 *
	 * @param Run $run Run.
	 */
	public function current_step( Run $run ): ?Step {
		foreach ( $this->steps( $run ) as $step ) {
			if ( $step->id === $run->current_step_id ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * The `run` summary of the Task shape (rest-api.md §1.4), or null without a run.
	 *
	 * @param Task $task Task.
	 * @return array<string, mixed>|null
	 */
	public function run_summary( Task $task ): ?array {
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) {
			return null;
		}

		$workflow = $this->workflows->find( $run->workflow_id );
		$steps    = $this->steps( $run );
		$latest   = $this->latest_step_runs( $run );
		$done     = 0;
		$current  = null;
		$handoff  = null;
		foreach ( $steps as $step ) {
			$row = $latest[ $step->id ] ?? null;
			if ( null !== $row && in_array( $row->status, array( StepRun::COMPLETED, StepRun::APPROVED, StepRun::SKIPPED ), true ) ) {
				++$done;
			}
			if ( $step->id === $run->current_step_id ) {
				$current = array(
					'id'           => $step->id,
					'name'         => $step->name,
					'is_approval'  => $step->is_approval,
					'due_at'       => Dates::to_iso( $row?->due_at ),
					'started_at'   => Dates::to_iso( $row?->started_at ),
					'assignees'    => $this->named_assignees( $step, $task, $row ),
					'submitted_by' => $step->is_approval && null !== $handoff ? self::person( $handoff->completed_by ) : null,
				);
			} elseif ( null === $current && null !== $row && StepRun::COMPLETED === $row->status && ( null === $handoff || (string) $row->completed_at >= (string) $handoff->completed_at ) ) {
				// The latest step completed before the current one: who sent it on (submitted it).
				$handoff = $row;
			}
		}

		return array(
			'id'            => $run->id,
			'workflow_id'   => $run->workflow_id,
			'workflow_name' => null === $workflow ? '' : $workflow->name,
			'status'        => $run->status,
			'current_step'  => $current,
			'progress'      => array(
				'done'  => $done,
				'total' => count( $steps ),
			),
			'gate_state'    => $run->gate_state,
		);
	}

	/**
	 * Who asked for changes on a task that was sent back (`changes_requested_by` in the Task
	 * shape): who asked in the latest `changes_requested` or `sent_back` step run of its open run.
	 *
	 * @param Task $task Task.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	public function changes_requested_by( Task $task ): ?array {
		$run = $task->is_sent_back ? $this->runs->open_for_task( $task->id ) : null;
		if ( null === $run ) {
			return null;
		}

		$asked = null;
		foreach ( $this->latest_step_runs( $run ) as $row ) {
			if ( in_array( $row->status, array( StepRun::CHANGES_REQUESTED, StepRun::SENT_BACK ), true ) && ( null === $asked || (string) $row->completed_at >= (string) $asked->completed_at ) ) {
				$asked = $row;
			}
		}

		return null === $asked ? null : self::person( $asked->completed_by );
	}

	/**
	 * A step's assignees with a display `name` each: the person, the team, the role's
	 * translated name, or the task author's name for `author`. A step run that was reassigned
	 * (EO-WF-016) names who it is with now.
	 *
	 * @param Step         $step Step.
	 * @param Task         $task Task.
	 * @param StepRun|null $row  The step's latest run.
	 * @return list<array<string, mixed>>
	 */
	public function named_assignees( Step $step, Task $task, ?StepRun $row = null ): array {
		$named     = array();
		$assignees = null !== $row && $this->is_reassigned( $row, $step, $task ) ? self::row_assignees( $row ) : $step->assignees;
		foreach ( $assignees as $assignee ) {
			$type  = $assignee['type'] ?? '';
			$value = $assignee['value'] ?? null;
			$name  = null;
			if ( 'author' === $type ) {
				$name = self::person( $task->created_by )['name'] ?? null;
			} elseif ( 'user' === $type && is_numeric( $value ) ) {
				$name = self::person( (int) $value )['name'] ?? null;
			} elseif ( 'team' === $type && is_numeric( $value ) && null !== $this->teams ) {
				if ( ! array_key_exists( (int) $value, $this->team_names ) ) {
					$this->team_names[ (int) $value ] = $this->teams->find( (int) $value )?->name;
				}
				$name = $this->team_names[ (int) $value ];
			} elseif ( 'role' === $type && is_string( $value ) ) {
				$roles = wp_roles()->role_names;
				$name  = isset( $roles[ $value ] ) ? translate_user_role( $roles[ $value ] ) : null;
			}
			$named[] = array_merge( $assignee, array( 'name' => $name ) );
		}

		return $named;
	}

	/**
	 * `{id, name, avatar}` of a user, or null.
	 *
	 * @param int|null $user_id User.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	private static function person( ?int $user_id ): ?array {
		$user = null === $user_id || $user_id <= 0 ? false : get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}

	/**
	 * Users a step is assigned to: the person, the team's members, the role's holders, or the
	 * task author. For approval steps, only people with `eorb_approve`.
	 *
	 * @param Step         $step Step.
	 * @param Task         $task Task.
	 * @param StepRun|null $row  The step's run: when it was reassigned (EO-WF-016), its people.
	 * @return list<int>
	 */
	public function assignee_user_ids( Step $step, Task $task, ?StepRun $row = null ): array {
		$ids       = array();
		$assignees = null !== $row && $this->is_reassigned( $row, $step, $task ) ? self::row_assignees( $row ) : $step->assignees;
		foreach ( $assignees as $assignee ) {
			$type  = $assignee['type'] ?? '';
			$value = $assignee['value'] ?? null;
			if ( 'user' === $type && is_numeric( $value ) ) {
				$ids[] = (int) $value;
			} elseif ( 'author' === $type ) {
				$ids[] = $task->created_by;
			} elseif ( 'team' === $type && is_numeric( $value ) && null !== $this->teams ) {
				$ids = array_merge( $ids, $this->teams->member_ids( (int) $value ) );
			} elseif ( 'role' === $type && is_string( $value ) ) {
				$ids = array_merge(
					$ids,
					array_map(
						'intval',
						get_users(
							array(
								'role'   => $value,
								'fields' => 'ID',
							)
						)
					)
				);
			}
		}

		$ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		if ( $step->is_approval ) {
			$ids = array_values( array_filter( $ids, static fn( int $id ): bool => user_can( $id, 'eorb_approve' ) ) );
		}

		return $ids;
	}

	// Step actions.

	/**
	 * Submit for review: the Draft step completes, the approval step starts, the task goes to
	 * In review and the approvers are notified (EO-WF-002).
	 *
	 * @param Task   $task   Task.
	 * @param string $source Where the change came from.
	 * @throws RestError `409 eorb_transition_invalid` with `data.missing[]`.
	 */
	public function submit( Task $task, string $source = '' ): Task {
		list( $run, $step ) = $this->submittable( $task );

		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$this->advance( $run, $step, $task, $source );

		// R136: the task is In review only while an approval step is current.
		$run  = $this->require_run( $run->id );
		$next = $this->current_step( $run );
		if ( null === $next || $next->id === $step->id ) {
			// The last step was a work step (such as Publish after the last approval).
			$this->complete_run( $run, $task );
			$task = $this->tasks->get( $task->id ) ?? $task;

			return $this->engine->is_approved( $this->steps( $run ), $this->latest_step_runs( $run ) ) && StatusRegistry::APPROVED !== $task->status
				? $this->write( $task, StatusRegistry::APPROVED, $source )
				: $task;
		}
		if ( ! $next->is_approval ) {
			// Another work step: Draft stays Draft (Approved stays Approved after the last approval);
			// a sent-back task loses its Needs changes badge now that its step is done.
			$task = $this->tasks->get( $task->id ) ?? $task;

			return $task->is_sent_back ? $this->write( $task, $task->status, $source ) : $task;
		}

		$task = $this->write( $task, StatusRegistry::IN_REVIEW, $source );
		$this->submitted( $task, $source );

		return $task;
	}

	/**
	 * Check that a task can be submitted for review now: it has a run on a step before
	 * approval and nothing is missing.
	 *
	 * @param Task $task Task.
	 * @return array{0: Run, 1: Step} The run and its current step.
	 * @throws RestError `409 eorb_transition_invalid`, with `missing` when something is.
	 */
	public function submittable( Task $task ): array {
		$run  = $this->ensure_run( $task );
		$step = null === $run ? null : $this->current_step( $run );

		if ( null === $run || null === $step || $step->is_approval ) {
			self::fail_transition( __( 'This task is already waiting for approval.', 'editorialorbit' ) );
		}

		$missing = $this->missing_for( $step, $task );
		if ( array() !== $missing ) {
			self::fail_transition( __( 'Fill in what\'s missing before you submit.', 'editorialorbit' ), $missing );
		}

		return array( $run, $step );
	}

	/**
	 * Log and announce a submission.
	 *
	 * @param Task   $task   Task, now In review.
	 * @param string $source Where the change came from.
	 */
	private function submitted( Task $task, string $source ): void {
		$this->activity->log( 'task.submitted', 'task', $task->id, array( 'source' => $source ) );

		/**
		 * Fires after a task is submitted for review.
		 *
		 * @param Task $task    The task.
		 * @param int  $user_id Who submitted it.
		 */
		do_action( 'eorb_task_submitted', $task, get_current_user_id() );
	}

	/**
	 * Withdraw from review: the approval step resets, Draft starts again, the task goes back
	 * to Draft and the approvers are notified (EO-WF-002).
	 *
	 * @param Task   $task   Task.
	 * @param string $source Where the change came from.
	 * @throws RestError `409 eorb_transition_invalid` when the task isn't in review.
	 */
	public function withdraw( Task $task, string $source = '' ): Task {
		$run  = $this->runs->open_for_task( $task->id );
		$step = null === $run ? null : $this->current_step( $run );

		if ( null === $run || null === $step || ! $step->is_approval || StatusRegistry::IN_REVIEW !== $task->status ) {
			self::fail_transition( __( 'Only a task in review can be withdrawn.', 'editorialorbit' ) );
		}

		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$this->back_to_first_step( $run, $task, $source );
		$task = $this->write( $task, StatusRegistry::DRAFT, $source );

		$this->activity->log( 'task.withdrawn', 'task', $task->id, array( 'source' => $source ) );
		$this->notify( 'withdrawn', $this->assignee_user_ids( $step, $task, $this->latest_step_runs( $run )[ $step->id ] ?? null ), $task, array( 'step' => $step->name ), $source );

		/**
		 * Fires after a task is withdrawn from review.
		 *
		 * @param Task $task    The task.
		 * @param int  $user_id Who withdrew it.
		 */
		do_action( 'eorb_task_withdrawn', $task, get_current_user_id() );

		return $task;
	}

	/**
	 * Approve the current approval step as the current user (EO-WF-003, EO-WF-010). When it
	 * was the last step the run completes; the gate passes once every approval step is approved.
	 *
	 * With `$with_undo` (the run routes, R51e) the approval is saved at once but stays undoable
	 * for UNDO_SECONDS: the gate and the `approved` notification wait for finalize_approval().
	 *
	 * A step with several reviewers (EO-WF-036) completes only when its rule is met: until
	 * then `eorb_approval_completes_step` records the reviewer's approval and the step stays open.
	 *
	 * @param Task        $task         Task.
	 * @param string      $source       Where the change came from.
	 * @param bool        $with_undo    Whether the 8-second Undo window applies.
	 * @param string|null $reviewer_key The reviewer row approved (several reviewers, EO-WF-036).
	 * @throws RestError `409 eorb_transition_invalid`; `403 rest_forbidden`; `403 eorb_self_approval`; `403 eorb_not_approver`; `409 eorb_step_incomplete` with `data.missing[]`; `409 eorb_checklist_blocking`.
	 */
	public function approve( Task $task, string $source = '', bool $with_undo = false, ?string $reviewer_key = null ): Task {
		list( $run, $step, $row ) = $this->open_approval( $task, __( 'Submit the task for review before approving it.', 'editorialorbit' ) );

		$user_id = get_current_user_id();
		$own     = $this->check_approver( $task, $step );

		// Labels and fields required at this step (EO-WF-020, R159 shape).
		$missing = $this->missing_for( $step, $task );
		if ( array() !== $missing ) {
			throw new RestError( 'eorb_step_incomplete', __( 'Fill in what\'s missing before you approve.', 'editorialorbit' ), 409, array( 'missing' => $missing ) );
		}

		// Blocking "before approval" checklist rules refuse (409 eorb_checklist_blocking, EO-WF-015).
		$advisory = null === $this->checklist ? array() : $this->checklist->guard_approval( $task );

		$source = '' === $source ? ActivityLogger::detect_source() : $source;

		/**
		 * Filters whether this approval completes the approval step. The module's several reviewers
		 * (EO-WF-036) record the reviewer row's approval here and answer false while the step's
		 * rule ("Everyone listed", "Any one of them", two different people) isn't met yet; it
		 * may refuse with a RestError (`400 eorb_reviewer_key_required`, `409`).
		 *
		 * @param bool        $completes    Whether the step completes (true).
		 * @param StepRun     $row          The approval step run, in progress.
		 * @param Step        $step         The approval step.
		 * @param Task        $task         The task.
		 * @param int         $user_id      Approver.
		 * @param bool        $own          Whether it is their own work (self-approval).
		 * @param string|null $reviewer_key The reviewer row asked for, if any.
		 * @param string      $source       Where the change came from.
		 */
		if ( ! apply_filters( 'eorb_approval_completes_step', true, $row, $step, $task, $user_id, $own, $reviewer_key, $source ) ) {
			$this->tasks->forget( $task->id );

			return $this->tasks->get( $task->id ) ?? $task;
		}

		$now     = Dates::now_utc();
		$claimed = $this->step_runs->claim(
			$row->id,
			array(
				'status'        => StepRun::APPROVED,
				'completed_at'  => $now,
				'completed_by'  => $user_id,
				'self_approved' => $own ? 1 : 0,
			)
		);
		if ( ! $claimed ) {
			// Approved or decided by another request a moment ago (a double click).
			self::fail_transition( self::decided_message() );
		}

		$this->activity->log(
			$own ? 'step.self_approved' : 'step.approved',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
			)
		);

		$approved_row = $this->step_runs->find( $row->id ) ?? $row;
		$this->checklist?->log_advisory( $task, $advisory, 'approve' );

		/**
		 * Fires after an approval step is approved.
		 *
		 * @param StepRun $step_run      The step run.
		 * @param Run     $run           The run.
		 * @param int     $user_id       Approver.
		 * @param bool    $self_approved Whether the author approved it.
		 */
		do_action( 'eorb_step_approved', $approved_row, $run, $user_id, $own );

		$next = $this->engine->next_step( $this->steps( $run ), $step, $task );
		if ( null !== $next ) {
			$this->start_step( $run, $next, $task, $source );
		}

		$run = $this->require_run( $run->id );
		if ( $this->engine->is_approved( $this->steps( $run ), $this->latest_step_runs( $run ) ) ) {
			// The hash is taken now (R18 compares edits with what was approved); during the Undo
			// window the gate state stays as it was, so nothing can be scheduled yet (R51e).
			$this->runs->update(
				$run->id,
				$with_undo ? array( 'approved_content_hash' => $this->content_hash( $task ) ) : array(
					'gate_state'            => Run::GATE_PASSED,
					'approved_at'           => $now,
					'approved_content_hash' => $this->content_hash( $task ),
				)
			);
		}

		$all_approved = $this->engine->is_approved( $this->steps( $run ), $this->latest_step_runs( $run ) );
		if ( null === $next || $all_approved ) {
			// R136: after the last approval step the task is Approved, even with a work step
			// (such as Publish) still open.
			if ( null === $next ) {
				$this->complete_run( $run, $task );
			}
			$task = $this->tasks->get( $task->id ) ?? $task;
			$task = $this->write( $task, StatusRegistry::APPROVED, $source );

			if ( ! $with_undo ) {
				$this->notify_approved( $task, $user_id, $source );
				$task = $this->schedule_on_approval( $task, $user_id, $source );
			}
		} elseif ( ! $next->is_approval ) {
			// R136: a work step comes before the next approval step, so the task is Draft again.
			$task = $this->write( $this->tasks->get( $task->id ) ?? $task, StatusRegistry::DRAFT, $source );
		}

		return $task;
	}

	/**
	 * The approval of a task that its approver can still undo: the latest approved approval
	 * step run of the open run, approved by `$user_id`, inside the Undo window (R51e).
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id Approver.
	 */
	public function undoable_approval( Task $task, int $user_id ): ?StepRun {
		$row = $this->latest_approval( $task );

		return null !== $row && $row->completed_by === $user_id && ! $this->undo_expired( $row ) ? $row : null;
	}

	/**
	 * The Undo token of an approval: tied to the step run, its approver and its time.
	 *
	 * @param StepRun $row Approved step run.
	 */
	public function undo_token( StepRun $row ): string {
		return substr( wp_hash( 'eorb_undo_approve|' . $row->id . '|' . (int) $row->completed_by ), 0, 32 );
	}

	/**
	 * When an approval's Undo window closes, as a Unix timestamp.
	 *
	 * @param StepRun $row Approved step run.
	 */
	public function undo_expires_at( StepRun $row ): int {
		return (int) strtotime( (string) $row->completed_at . ' UTC' ) + self::UNDO_SECONDS;
	}

	/**
	 * Undo an approval inside its window (R51e): the step reopens, the run is active again,
	 * the task goes back to In review, `step.approval_undone` is logged and no `approved`
	 * notification is sent.
	 *
	 * @param Task   $task   Task.
	 * @param string $token  The token approve returned.
	 * @param string $source Where the change came from.
	 * @throws RestError `409 eorb_transition_invalid` when the token doesn't match; `410 eorb_undo_expired`.
	 */
	public function undo_approval( Task $task, string $token, string $source = '' ): Task {
		$run = $this->runs->open_for_task( $task->id );
		$row = $this->latest_approval( $task );

		if ( null === $run || null === $row || $row->run_id !== $run->id || get_current_user_id() !== $row->completed_by || ! hash_equals( $this->undo_token( $row ), $token ) ) {
			self::fail_transition( __( 'There\'s no approval of yours to undo here.', 'editorialorbit' ) );
		}
		if ( $this->undo_expired( $row ) ) {
			$this->finalize_approval( $row->id );
			throw new RestError( 'eorb_undo_expired', __( 'It\'s too late to undo this approval.', 'editorialorbit' ), 410 );
		}

		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$steps  = $this->steps( $run );
		$step   = null;
		foreach ( $steps as $candidate ) {
			if ( $candidate->id === $row->step_id ) {
				$step = $candidate;
			}
		}
		if ( null === $step ) {
			self::fail_transition( __( 'There\'s no approval of yours to undo here.', 'editorialorbit' ) );
		}

		// A later step that started on this approval is reset.
		foreach ( $this->latest_step_runs( $run ) as $later ) {
			if ( $later->id !== $row->id && StepRun::IN_PROGRESS === $later->status ) {
				$this->step_runs->update( $later->id, array( 'status' => StepRun::RESET ) );
			}
		}

		$this->step_runs->update(
			$row->id,
			array(
				'status'        => StepRun::IN_PROGRESS,
				'completed_at'  => null,
				'completed_by'  => null,
				'self_approved' => 0,
			)
		);
		$this->runs->update(
			$run->id,
			array(
				'status'                => Run::ACTIVE,
				'current_step_id'       => $step->id,
				'completed_at'          => null,
				'approved_at'           => null,
				'approved_content_hash' => null,
			)
		);
		$this->tasks->update( $task->id, array( 'completed_at' => null ) );

		$this->activity->log(
			'step.approval_undone',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
			)
		);

		/**
		 * Fires after an approval is undone inside its Undo window (R51e). The module's several
		 * reviewers (EO-WF-036) put the reviewer rows that approval closed back to Waiting.
		 *
		 * @param StepRun $step_run The step run as it was approved.
		 * @param Run     $run      The run.
		 * @param int     $user_id  Who undid it (the approver).
		 */
		do_action( 'eorb_approval_undone', $row, $run, get_current_user_id() );

		$task = $this->tasks->get( $task->id ) ?? $task;
		if ( StatusRegistry::IN_REVIEW === $task->status ) {
			return $task;
		}

		return $this->write( $task, StatusRegistry::IN_REVIEW, $source );
	}

	/**
	 * Close an approval's Undo window (job `eorb_approval_finalize`, R51e): the gate passes
	 * once every approval step is approved, and when the run is complete the author and
	 * publishers get the `approved` notification. Does nothing when the step run is no longer
	 * approved (undone, reset) or the approval is already final.
	 *
	 * @param int $step_run_id Approved step run.
	 * @return bool Whether this call finalized the approval.
	 */
	public function finalize_approval( int $step_run_id ): bool {
		$row = $this->step_runs->find( $step_run_id );
		$run = null === $row ? null : $this->runs->find( $row->run_id );
		if ( null === $row || null === $run || StepRun::APPROVED !== $row->status || Run::CLOSED === $run->status || Run::GATE_PASSED === $run->gate_state ) {
			return false;
		}
		if ( ! $this->engine->is_approved( $this->steps( $run ), $this->latest_step_runs( $run ) ) ) {
			return false; // A later approval step is still open.
		}

		$this->runs->update(
			$run->id,
			array(
				'gate_state'  => Run::GATE_PASSED,
				'approved_at' => Dates::now_utc(),
			)
		);

		// Every approval step is approved here, so the task is Approved (R136), even with a work
		// step such as Publish still open.
		$task = $this->tasks->get( $row->task_id );
		if ( null !== $task ) {
			$this->notify_approved( $task, (int) $row->completed_by, $row->origin );
			// R170: a future publish time set before approval schedules the task now.
			$this->schedule_on_approval( $task, (int) $row->completed_by, $row->origin );
		}

		return true;
	}

	/**
	 * Finalize the task's approval when its Undo window has closed but the job hasn't run yet
	 * (a slow WP-Cron), so scheduling right after the window works.
	 *
	 * @param Task $task Task.
	 */
	public function finalize_due( Task $task ): void {
		$row = $this->latest_approval( $task );
		if ( null !== $row && $this->undo_expired( $row ) ) {
			$this->finalize_approval( $row->id );
		}
	}

	/**
	 * Ask for changes (R17, R48; `request-changes` in code): the approval step run becomes
	 * `changes_requested` with the comment, the Draft step restarts as a new attempt, the task
	 * goes back to Draft and shows "Needs changes", and the author and Draft assignee are notified.
	 *
	 * @param Task            $task         Task.
	 * @param callable(): int $post_comment Posts the `request_changes` comment once every check passed; returns its ID.
	 * @param string          $excerpt      Plain text of the comment for the notification.
	 * @param string          $source       Where the change came from.
	 * @param string|null     $reviewer_key The reviewer row that asks (several reviewers, EO-WF-036).
	 * @return array{0: Task, 1: int} The task and the comment ID.
	 * @throws RestError `409 eorb_transition_invalid`; `403 rest_forbidden`; `403 eorb_self_approval`; `403 eorb_not_approver`; the comment's own `400`.
	 */
	public function request_changes( Task $task, callable $post_comment, string $excerpt, string $source = '', ?string $reviewer_key = null ): array {
		list( $run, $step, $row ) = $this->open_approval( $task, __( 'Only a task waiting for approval can be sent back for changes.', 'editorialorbit' ) );

		$user_id = get_current_user_id();
		$this->check_approver( $task, $step );

		/**
		 * Fires before an Ask for changes is saved, once the approver checks passed and before
		 * the comment is posted. The module's several reviewers (EO-WF-036) pick the reviewer row that
		 * asks and may refuse with a RestError.
		 *
		 * @param StepRun     $step_run     The approval step run, in progress.
		 * @param Step        $step         The approval step.
		 * @param Task        $task         The task.
		 * @param int         $user_id      Who asks.
		 * @param string|null $reviewer_key The reviewer row asked for, if any.
		 */
		do_action( 'eorb_before_changes_requested', $row, $step, $task, $user_id, $reviewer_key );

		$source  = '' === $source ? ActivityLogger::detect_source() : $source;
		$claimed = $this->step_runs->claim(
			$row->id,
			array(
				'status'       => StepRun::CHANGES_REQUESTED,
				'completed_at' => Dates::now_utc(),
				'completed_by' => $user_id,
			)
		);
		if ( ! $claimed ) {
			self::fail_transition( self::decided_message() );
		}
		$comment_id = $post_comment();
		$this->step_runs->update( $row->id, array( 'comment_id' => $comment_id ) );

		$this->activity->log(
			'step.changes_requested',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
				'meta'        => array( 'comment_id' => $comment_id ),
			)
		);

		/**
		 * Fires after an approver asks for changes (R17).
		 *
		 * @param StepRun $step_run   The approval step run, now `changes_requested`.
		 * @param Run     $run        The run.
		 * @param int     $user_id    Who asked.
		 * @param int     $comment_id The `request_changes` comment.
		 */
		do_action( 'eorb_changes_requested', $this->step_runs->find( $row->id ) ?? $row, $run, $user_id, $comment_id );

		$this->back_to_first_step( $run, $task, $source, false );
		$task = $this->write( $task, StatusRegistry::DRAFT, $source );
		$this->tasks->update( $task->id, array( 'is_sent_back' => 1 ) );
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;

		$first      = $this->steps( $run )[0] ?? null;
		$recipients = array_merge( array( $task->created_by ), null === $first ? array() : $this->assignee_user_ids( $first, $task ) );
		$this->notify(
			'changes_requested',
			$recipients,
			$task,
			array(
				'step'    => $step->name,
				'comment' => $excerpt,
			),
			$source
		);

		return array( $task, $comment_id );
	}

	/**
	 * The open run, its current approval step and that step's in-progress run, or `409`.
	 *
	 * @param Task   $task    Task.
	 * @param string $message Refusal message.
	 * @return array{0: Run, 1: Step, 2: StepRun}
	 * @throws RestError `409 eorb_transition_invalid`.
	 */
	private function open_approval( Task $task, string $message ): array {
		list( $run, $step, $row ) = $this->open_step( $task, $message );
		if ( ! $step->is_approval ) {
			self::fail_transition( $message );
		}

		return array( $run, $step, $row );
	}

	/**
	 * The open run, its current step and that step's in-progress run, or `409` (also for a
	 * Published task that wasn't reopened, EO-WF-022). The module's send back and skip (EO-WF-011,
	 * EO-WF-012) start from here too.
	 *
	 * @param Task   $task    Task.
	 * @param string $message Refusal message.
	 * @return array{0: Run, 1: Step, 2: StepRun}
	 * @throws RestError `409 eorb_transition_invalid`.
	 */
	public function open_step( Task $task, string $message ): array {
		if ( $this->is_settled_published( $task ) ) {
			self::fail_transition( __( 'This task is published. Reopen it to work on its steps again.', 'editorialorbit' ) );
		}
		$run  = $this->runs->open_for_task( $task->id );
		$step = null === $run || Run::ACTIVE !== $run->status ? null : $this->current_step( $run );
		$row  = null === $run || null === $step ? null : ( $this->latest_step_runs( $run )[ $step->id ] ?? null );

		if ( null === $run || null === $step || null === $row || StepRun::IN_PROGRESS !== $row->status ) {
			self::fail_transition( $message );
		}

		return array( $run, $step, $row );
	}

	/**
	 * Complete the current work step (EO-WF-010): it is completed with the user's name and
	 * time, the next step starts and its assignees are notified; after the last step the run
	 * completes. An approval step is completed by approving it (the run routes do that).
	 *
	 * @param Task   $task   Task.
	 * @param string $source Where the change came from.
	 * @throws RestError `409 eorb_transition_invalid`; `409 eorb_step_incomplete` with `data.missing[]`.
	 */
	public function complete( Task $task, string $source = '' ): Task {
		list( $run, $step, $row ) = $this->open_step( $task, __( 'There\'s no step in progress to complete.', 'editorialorbit' ) );
		if ( $step->is_approval ) {
			self::fail_transition( __( 'Approve this step to complete it.', 'editorialorbit' ) );
		}

		$missing = $this->missing_for( $step, $task );
		if ( array() !== $missing ) {
			throw new RestError( 'eorb_step_incomplete', __( 'Fill in what\'s missing before you complete this step.', 'editorialorbit' ), 409, array( 'missing' => $missing ) );
		}

		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$this->complete_row( $run, $step, $row, $task, $source );

		return $this->settle( $run, $step, $task, $source );
	}

	/**
	 * After the current step finished (completed or skipped): start the next step, complete the
	 * run after the last one, pass the gate when every approval step that counts is approved,
	 * and set the task's status by the type of the step it is on now (R136). A sent-back task
	 * loses its Needs changes badge here (EO-WF-011).
	 *
	 * @param Run    $run    Run.
	 * @param Step   $done   The step that just finished.
	 * @param Task   $task   Task.
	 * @param string $source Where the change came from.
	 */
	public function settle( Run $run, Step $done, Task $task, string $source ): Task {
		$next = $this->engine->next_step( $this->steps( $run ), $done, $task );
		if ( null !== $next ) {
			$this->start_step( $run, $next, $task, $source );
		}

		$run      = $this->require_run( $run->id );
		$approved = $this->engine->is_approved( $this->steps( $run ), $this->latest_step_runs( $run ) );
		$pending  = $this->latest_approval( $task );
		$passed   = false;
		if ( $approved && Run::GATE_PASSED !== $run->gate_state && ( null === $pending || $this->undo_expired( $pending ) ) ) {
			// An approval still inside its Undo window passes the gate when it closes (R51e).
			$this->runs->update(
				$run->id,
				array(
					'gate_state'            => Run::GATE_PASSED,
					'approved_at'           => Dates::now_utc(),
					'approved_content_hash' => $this->content_hash( $task ),
				)
			);
			$passed = true;
		}
		if ( null === $next ) {
			$this->complete_run( $this->require_run( $run->id ), $task );
		}

		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		$back = in_array( $task->status, array( StatusRegistry::IN_REVIEW, StatusRegistry::APPROVED ), true ) ? StatusRegistry::DRAFT : $task->status;
		if ( null !== $next && $next->is_approval ) {
			$to = StatusRegistry::IN_REVIEW;
		} else {
			$to = $approved ? StatusRegistry::APPROVED : $back;
		}
		if ( StatusRegistry::SCHEDULED === $task->status && StatusRegistry::APPROVED === $to ) {
			$to = $task->status; // Finishing a work step never unschedules.
		}

		$was = $task->status;
		if ( $to !== $was || $task->is_sent_back ) {
			$task = $this->write( $task, $to, $source );
		}
		if ( StatusRegistry::IN_REVIEW === $to && StatusRegistry::IN_REVIEW !== $was ) {
			$this->submitted( $task, $source );
		}
		if ( $passed ) {
			$this->notify_approved( $task, get_current_user_id(), $source );
			$task = $this->schedule_on_approval( $task, get_current_user_id(), $source );
		}

		return $task;
	}

	/**
	 * Restart a run from an earlier step (Ask for changes with a chosen step, EO-WF-011): every
	 * step after it that had started is reset (approvals too), the gate closes when an approval
	 * was reset, and the chosen step starts again as a new attempt. The caller closes the
	 * current step run first and sets the task's status.
	 *
	 * @param Run    $run    Run.
	 * @param Step   $target The step to restart.
	 * @param Task   $task   Task.
	 * @param string $source Where the change came from.
	 * @return StepRun The restarted step run.
	 */
	public function restart_from( Run $run, Step $target, Task $task, string $source ): StepRun {
		$latest = $this->latest_step_runs( $run );
		$reset  = false;
		foreach ( $this->steps( $run ) as $step ) {
			$row = $latest[ $step->id ] ?? null;
			if ( $step->position <= $target->position || null === $row ) {
				continue;
			}
			if ( in_array( $row->status, array( StepRun::IN_PROGRESS, StepRun::COMPLETED, StepRun::APPROVED, StepRun::SKIPPED ), true ) ) {
				$reset = $reset || ( $step->is_approval && StepRun::APPROVED === $row->status );
				$this->step_runs->update( $row->id, array( 'status' => StepRun::RESET ) );
			}
		}

		$changes = array( 'completed_at' => null );
		if ( $reset || Run::GATE_PASSED === $run->gate_state ) {
			$changes += array(
				'gate_state'            => Run::GATE_RESET,
				'approved_at'           => null,
				'approved_content_hash' => null,
			);
		}
		$this->runs->update( $run->id, $changes );
		$this->tasks->update( $task->id, array( 'completed_at' => null ) );

		$restarted = $this->start_step( $this->require_run( $run->id ), $target, $task, $source, false );

		if ( $reset ) {
			$this->activity->log(
				'approval.reset',
				'task',
				$task->id,
				array(
					'workflow_id' => $run->workflow_id,
					'source'      => $source,
					'meta'        => array( 'reason' => 'sent_back' ),
				)
			);

			/** This action is documented in WorkflowService::reopen_approval(). */
			do_action( 'eorb_approval_reset', $this->require_run( $run->id ), $task, 'sent_back' );
		}

		return $restarted;
	}

	/**
	 * Write a task status as the run moves (the module's step actions use it): the linked post
	 * follows, and the status-change listener leaves it alone.
	 *
	 * @param Task   $task   Task.
	 * @param string $to     Status.
	 * @param string $source Where the change came from.
	 */
	public function write_status( Task $task, string $to, string $source ): Task {
		return $this->write( $task, $to, $source );
	}

	/**
	 * Whether the current user may act as approver of the step (EO-WF-003, WF rule 6, R90).
	 * Administrators may approve their own task while `self_approval_admins` is on.
	 *
	 * @param Task $task Task.
	 * @param Step $step Current approval step.
	 * @return bool Whether it is the user's own work (self-approval).
	 * @throws RestError `403 rest_forbidden`; `403 eorb_self_approval`; `403 eorb_not_approver`.
	 */
	public function check_approver( Task $task, Step $step ): bool {
		$user_id = get_current_user_id();
		$own     = $this->is_own_work( $user_id, $task );
		if ( ! current_user_can( 'eorb_approve' ) ) {
			throw new RestError( 'rest_forbidden', __( 'Only approvers can approve a task.', 'editorialorbit' ), 403 );
		}
		if ( ! current_user_can( 'eorb_approve_task', $task->id ) ) {
			if ( $own && in_array( $user_id, $this->assignee_user_ids( $step, $task ), true ) ) {
				throw new RestError( 'eorb_self_approval', __( 'You can\'t approve your own task.', 'editorialorbit' ), 403 );
			}
			throw new RestError( 'eorb_not_approver', __( 'You aren\'t an approver of this step.', 'editorialorbit' ), 403 );
		}
		if ( $own && ! self::self_approval_allowed() ) {
			throw new RestError( 'eorb_self_approval', __( 'You can\'t approve your own task.', 'editorialorbit' ), 403 );
		}

		return $own;
	}

	/**
	 * `eorb_settings_workflows.self_approval_admins` (default on, settings-schema.md §3).
	 */
	public static function self_approval_allowed(): bool {
		$settings = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );

		return ! is_array( $settings ) || ! array_key_exists( 'self_approval_admins', $settings ) || (bool) $settings['self_approval_admins'];
	}

	/**
	 * The latest approved approval step run of the task's open run.
	 *
	 * @param Task $task Task.
	 */
	private function latest_approval( Task $task ): ?StepRun {
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) {
			return null;
		}

		$latest = $this->latest_step_runs( $run );
		$found  = null;
		foreach ( $this->steps( $run ) as $step ) {
			$row = $latest[ $step->id ] ?? null;
			if ( $step->is_approval && null !== $row && StepRun::APPROVED === $row->status && ( null === $found || (string) $row->completed_at >= (string) $found->completed_at ) ) {
				$found = $row;
			}
		}

		return $found;
	}

	/**
	 * Whether an approval's Undo window has closed.
	 *
	 * @param StepRun $row Approved step run.
	 */
	private function undo_expired( StepRun $row ): bool {
		return time() >= $this->undo_expires_at( $row );
	}

	/**
	 * Who schedules a task automatically when its approval passes (R170), or null when it
	 * won't be: the task must be Approved with a linked, unpublished and unscheduled post and
	 * a future publish time, and the approver (else the task's creator) must be able to
	 * publish the post, because the publish job checks the scheduler's right (EO-WF-006).
	 *
	 * @param Task $task        Task.
	 * @param int  $approver_id Who gave the last approval.
	 */
	public function scheduler_on_approval( Task $task, int $approver_id ): ?int {
		if ( StatusRegistry::APPROVED !== $task->status || null === $task->planned_at || $task->planned_at <= Dates::now_utc() ) {
			return null;
		}
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post || in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			return null;
		}
		foreach ( array_unique( array( $approver_id, $task->created_by ) ) as $user_id ) {
			if ( $user_id > 0 && user_can( $user_id, 'eorb_publish' ) && user_can( $user_id, 'publish_post', $post->ID ) ) {
				return $user_id;
			}
		}

		return null;
	}

	/**
	 * Schedule on approval (R170): once the approval check has passed, a task with a future
	 * publish time is scheduled for it, with scheduler_on_approval() as `scheduled_by`.
	 * Otherwise it stays Approved.
	 *
	 * @param Task   $task        Task.
	 * @param int    $approver_id Who gave the last approval.
	 * @param string $source      Where the change came from.
	 */
	private function schedule_on_approval( Task $task, int $approver_id, string $source ): Task {
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		$run  = $this->runs->open_for_task( $task->id );
		$by   = $this->scheduler_on_approval( $task, $approver_id );
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( null === $by || null === $run || Run::GATE_PASSED !== $run->gate_state || ! $post instanceof WP_Post ) {
			return $task;
		}

		$planned = (string) $task->planned_at;
		$updated = GateGuard::allow(
			$post->ID,
			function () use ( $task, $post, $planned, $by, $source ): Task {
				PostContentLock::update(
					array(
						'ID'            => $post->ID,
						'post_date'     => get_date_from_gmt( $planned ),
						'post_date_gmt' => $planned,
						'edit_date'     => true,
					)
				);
				$this->tasks->update( $task->id, array( 'scheduled_by' => $by ) );

				return $this->write( $this->tasks->get( $task->id ) ?? $task, StatusRegistry::SCHEDULED, $source );
			}
		);
		$this->record_pass( $post, $by, PublishGate::detect_path(), null, $task->id );

		return $updated;
	}

	/**
	 * Notify the author and publishers that the task is approved.
	 *
	 * @param Task   $task     Task.
	 * @param int    $actor_id Approver.
	 * @param string $source   Source.
	 */
	private function notify_approved( Task $task, int $actor_id, string $source ): void {
		$recipients = array_merge( array( $task->created_by ), null === $this->notifier ? array() : $this->notifier->users_with_capability( 'eorb_publish' ) );
		$this->notify( 'approved', $recipients, $task, array(), $source, $actor_id );
	}

	/**
	 * Reset an approval (R18 and moving an approved task back to review): the approval
	 * steps get a new attempt, the gate state becomes `reset`, the task goes to In review and the
	 * approvers are notified. Used by ApprovalResetWatcher and ContentService (M1-T34, M1-T78).
	 *
	 * @param Task   $task   Task.
	 * @param string $reason `content_changed`, `withdrawn`, `sent_back` or `workflow_changed`.
	 * @param string $source Where the change came from.
	 */
	public function reset_approval( Task $task, string $reason, string $source = '' ): Task {
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) {
			return $task;
		}

		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$this->reopen_approval( $run, $task, $reason, $source );

		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( $post instanceof WP_Post && 'future' === $post->post_status ) {
			GateGuard::allow( $post->ID, fn() => $this->write( $task, StatusRegistry::IN_REVIEW, $source ) );
			return $this->tasks->get( $task->id ) ?? $task;
		}

		return $this->write( $task, StatusRegistry::IN_REVIEW, $source );
	}

	// Reassign, reopen and switch (EO-WF-016, EO-WF-022, EO-WF-023).

	/**
	 * Reassign the current step to a person (EO-WF-016): the step run's assignee becomes them,
	 * the new assignee gets `assigned`, whoever had it gets `reassigned_away`, `step.reassigned`
	 * is logged and `eorb_step_reassigned` fires. Later attempts of the step stay with them.
	 * Callers have checked `eorb_act_on_step`.
	 *
	 * @param Task   $task    Task.
	 * @param int    $user_id New assignee.
	 * @param string $source  Where the change came from.
	 * @throws RestError `409 eorb_transition_invalid`; `403 eorb_assignee_locked`; `400 eorb_assignee_lacks_cap`.
	 */
	public function reassign( Task $task, int $user_id, string $source = '' ): Task {
		list( $run, $step, $row ) = $this->open_step( $task, __( 'There\'s no step in progress to reassign.', 'editorialorbit' ) );

		if ( $step->assignee_locked && ! current_user_can( 'eorb_manage_workflows' ) ) {
			throw new RestError( 'eorb_assignee_locked', __( 'Only people who manage workflows can reassign this step.', 'editorialorbit' ), 403 );
		}
		if ( ! $this->can_take_step( $user_id, $step, $task ) ) {
			$message = $step->is_approval
				? __( 'Choose someone who can approve this task.', 'editorialorbit' )
				: __( 'Choose someone who can edit this task.', 'editorialorbit' );
			throw new RestError( 'eorb_assignee_lacks_cap', $message, 400, array( 'params' => array( 'user_id' => $message ) ) );
		}
		if ( $row->assignee_id === $user_id && null === $row->assignee_team_id && null === $row->assignee_role ) {
			return $task; // Already theirs.
		}

		$source   = '' === $source ? ActivityLogger::detect_source() : $source;
		$previous = $this->assignee_user_ids( $step, $task, $row );
		$before   = implode( ', ', array_filter( array_column( $this->named_assignees( $step, $task, $row ), 'name' ) ) );
		$name     = (string) ( self::person( $user_id )['name'] ?? '' );

		$this->step_runs->update(
			$row->id,
			array(
				'assignee_id'      => $user_id,
				'assignee_role'    => null,
				'assignee_team_id' => null,
			)
		);

		$this->activity->log(
			'step.reassigned',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'before'      => array(
					'step'     => $step->name,
					'assignee' => $before,
				),
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
					'assignee' => $name,
				),
				'meta'        => array(
					'from_user_ids' => $previous,
					'to_user_id'    => $user_id,
				),
			)
		);

		$updated = $this->step_runs->find( $row->id ) ?? $row;

		/**
		 * Fires after a step is reassigned (EO-WF-016).
		 *
		 * @param StepRun $step_run  The step run, now with its new assignee.
		 * @param int     $from_user Who had it (0 for a team, a role or several people).
		 * @param int     $to_user   Who has it now.
		 * @param int     $by_user   Who reassigned it.
		 */
		$from = 1 === count( $previous ) ? $previous[0] : 0;
		do_action( 'eorb_step_reassigned', $updated, $from, $user_id, get_current_user_id() );

		$this->notify(
			'assigned',
			array( $user_id ),
			$task,
			array(
				'step' => $step->name,
				'due'  => null === $row->due_at ? '' : (string) Dates::to_iso( $row->due_at ),
			),
			$source
		);
		$this->notify(
			'reassigned_away',
			array_values( array_diff( $previous, array( $user_id ) ) ),
			$task,
			array(
				'step'         => $step->name,
				'new_assignee' => $name,
			),
			$source
		);

		$this->tasks->forget( $task->id );

		return $this->tasks->get( $task->id ) ?? $task;
	}

	/**
	 * Whether a person may take a step (EO-WF-016): someone who can edit the task, or for an
	 * approval step someone who can approve it (`eorb_approve`, and not their own work unless
	 * they are an administrator, WF rule 6). The picker (`GET /users?can=`) offers the same.
	 *
	 * @param int  $user_id Person.
	 * @param Step $step    Step.
	 * @param Task $task    Task.
	 */
	public function can_take_step( int $user_id, Step $step, Task $task ): bool {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof WP_User || ! user_can( $user, 'eorb_view_plan' ) ) {
			return false;
		}
		if ( ! $step->is_approval ) {
			return user_can( $user, 'eorb_edit_task', $task->id );
		}

		return user_can( $user, 'eorb_approve' ) && ( ! $this->is_own_work( $user_id, $task ) || user_can( $user, 'manage_options' ) );
	}

	/**
	 * Whether the task is Published and nothing was reopened since: its steps offer no actions
	 * then, apart from Reopen (EO-WF-022) and Switch workflow for administrators (EO-WF-023).
	 *
	 * @param Task $task Task.
	 */
	public function is_settled_published( Task $task ): bool {
		if ( StatusRegistry::PUBLISHED !== $task->status ) {
			return false;
		}

		return null === $task->reopened_at || ( null !== $task->published_at && $task->reopened_at < $task->published_at );
	}

	/**
	 * Reopen a finished task (EO-WF-022). The last step returns to In progress as a new attempt
	 * and, when it was an approved approval step, its approval resets and the approval check
	 * closes; the task's status follows the step (R136). A Published task stays published: its
	 * run reopens at the last step, an approval there stands until the content changes (R18), and
	 * a task published without approval keeps its open step. `reopened_at` is set, `run.reopened`
	 * logged, `eorb_run_reopened` fires and the step's assignee is notified.
	 * Callers have checked `eorb_reopen_run`.
	 *
	 * @param Task   $task      Task.
	 * @param string $reason    Why (optional, up to 5,000 characters).
	 * @param bool   $confirmed Whether the user confirmed that a published post stays published.
	 * @param string $source    Where the change came from.
	 * @throws RestError `409 eorb_run_not_complete`; `409 eorb_confirm_required`.
	 */
	public function reopen( Task $task, string $reason = '', bool $confirmed = false, string $source = '' ): Task {
		$run       = $this->runs->open_for_task( $task->id );
		$published = StatusRegistry::PUBLISHED === $task->status;
		if ( null === $run || ( Run::COMPLETED !== $run->status && ! $this->is_settled_published( $task ) ) ) {
			throw new RestError( 'eorb_run_not_complete', __( 'This task\'s steps aren\'t finished, so there\'s nothing to reopen.', 'editorialorbit' ), 409 );
		}
		if ( $published && ! $confirmed ) {
			throw new RestError( 'eorb_confirm_required', __( 'The post stays published. Confirm to reopen the task.', 'editorialorbit' ), 409, array( 'field' => 'confirm_published' ) );
		}

		$steps = $this->steps( $run );
		$last  = end( $steps );
		if ( ! $last instanceof Step ) {
			throw new RestError( 'eorb_run_not_complete', __( 'This task has no steps to reopen.', 'editorialorbit' ), 409 );
		}

		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$row    = $this->latest_step_runs( $run )[ $last->id ] ?? null;
		$reset  = false;
		if ( Run::COMPLETED === $run->status ) {
			if ( $published && $last->is_approval ) {
				// The approval stands while the post is live; an edit resets it (R18).
				$this->runs->update(
					$run->id,
					array(
						'status'          => Run::ACTIVE,
						'current_step_id' => $last->id,
						'completed_at'    => null,
					)
				);
				$this->notify( 'assigned', null === $row ? array() : $this->assignee_user_ids( $last, $task, $row ), $task, array( 'step' => $last->name ), $source );
			} else {
				if ( ! $published && $last->is_approval && null !== $row && StepRun::APPROVED === $row->status ) {
					$this->step_runs->update( $row->id, array( 'status' => StepRun::RESET ) );
					$this->runs->update(
						$run->id,
						array(
							'gate_state'            => Run::GATE_RESET,
							'approved_at'           => null,
							'approved_content_hash' => null,
						)
					);
					$reset = true;
				}
				$this->start_step( $this->require_run( $run->id ), $last, $task, $source );
			}
		}

		$this->tasks->update(
			$task->id,
			array(
				'completed_at' => null,
				'reopened_at'  => Dates::now_utc(),
			)
		);
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		$run  = $this->require_run( $run->id );

		if ( $reset ) {
			$this->activity->log(
				'approval.reset',
				'task',
				$task->id,
				array(
					'workflow_id' => $run->workflow_id,
					'source'      => $source,
					'meta'        => array( 'reason' => 'reopened' ),
				)
			);

			/** This action is documented in WorkflowService::reopen_approval(). */
			do_action( 'eorb_approval_reset', $run, $task, 'reopened' );
		}

		$this->activity->log(
			'run.reopened',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'after'       => array(
					'step'     => $last->name,
					'step_key' => $last->step_key,
				),
				'meta'        => array_filter(
					array(
						'reason'          => $reason,
						'still_published' => $published,
						'approval_reset'  => $reset,
					)
				),
			)
		);

		/**
		 * Fires after a finished task is reopened (EO-WF-022).
		 *
		 * @param Run    $run     The run, active again.
		 * @param Task   $task    The task.
		 * @param int    $user_id Who reopened it.
		 * @param string $reason  Why ('' when no reason was given).
		 */
		do_action( 'eorb_run_reopened', $run, $task, get_current_user_id(), $reason );

		if ( $published ) {
			return $task;
		}

		// R136: the status follows the step: In review on an approval step; after the last
		// approval Approved (Scheduled stays Scheduled), else Draft.
		if ( $last->is_approval ) {
			$to = StatusRegistry::IN_REVIEW;
		} elseif ( $this->engine->is_approved( $steps, $this->latest_step_runs( $run ) ) ) {
			$to = StatusRegistry::SCHEDULED === $task->status ? StatusRegistry::SCHEDULED : StatusRegistry::APPROVED;
		} else {
			$to = StatusRegistry::DRAFT;
		}

		return $to === $task->status ? $task : $this->write( $task, $to, $source );
	}

	/**
	 * Switch the task to another workflow (EO-WF-023, EO-WF-009): the open run closes with reason
	 * `switched`, a run of the chosen workflow's current version starts at step 1 (approvals are
	 * not carried over) and its first assignee is notified; `run.switched` is logged and
	 * `eorb_run_switched` fires. A Published task stays published. A module exposes it
	 * (`POST /tasks/{id}/run/switch`); callers have checked who may.
	 *
	 * @param Task   $task        Task.
	 * @param int    $workflow_id Workflow to switch to.
	 * @param string $source      Where the change came from.
	 * @throws RestError `409 eorb_unschedule_first`; `409 eorb_transition_invalid`; `400 rest_invalid_param`.
	 */
	public function switch_workflow( Task $task, int $workflow_id, string $source = '' ): Task {
		if ( StatusRegistry::SCHEDULED === $task->status ) {
			throw new RestError( 'eorb_unschedule_first', __( 'Unschedule the task before you change its steps.', 'editorialorbit' ), 409 );
		}
		$old = $this->runs->open_for_task( $task->id );
		if ( null === $old ) {
			self::fail_transition( __( 'This task has no steps to change.', 'editorialorbit' ) );
		}
		$workflow = $this->workflows->find( $workflow_id );
		if ( null === $workflow || ! $workflow->is_active || null === $workflow->current_version_id ) {
			$message = __( 'Choose a set of steps that is turned on.', 'editorialorbit' );
			throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'workflow_id' => $message ) ) );
		}
		if ( $workflow->id === $old->workflow_id ) {
			$message = __( 'This task already follows these steps.', 'editorialorbit' );
			throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'workflow_id' => $message ) ) );
		}
		if ( ! $this->linker->is_gated( $task->post_type ) || array() === $this->workflows->steps( $workflow->current_version_id ) ) {
			self::fail_transition( __( 'These steps can\'t start for this task.', 'editorialorbit' ) );
		}

		$source    = '' === $source ? ActivityLogger::detect_source() : $source;
		$published = StatusRegistry::PUBLISHED === $task->status;
		$before    = $this->workflows->find( $old->workflow_id );
		$version   = $this->workflows->version( $old->workflow_version_id );

		// Close the old run; its open step runs stop waiting (Home, notifications).
		foreach ( $this->latest_step_runs( $old ) as $row ) {
			if ( in_array( $row->status, array( StepRun::IN_PROGRESS, StepRun::NOT_STARTED ), true ) ) {
				$this->step_runs->update( $row->id, array( 'status' => StepRun::RESET ) );
			}
		}
		$this->runs->update(
			$old->id,
			array(
				'status'        => Run::CLOSED,
				'closed_at'     => Dates::now_utc(),
				'closed_reason' => 'switched',
			)
		);
		$this->tasks->update(
			$task->id,
			array(
				'current_run_id' => null,
				'completed_at'   => null,
			)
		);
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		if ( ! $published && ( StatusRegistry::DRAFT !== $task->status || $task->is_sent_back ) ) {
			$task = $this->write( $task, StatusRegistry::DRAFT, $source );
		}

		$new = $this->start_run( $task, $source, $workflow->id );
		if ( null === $new ) {
			self::fail_transition( __( 'These steps can\'t start for this task.', 'editorialorbit' ) );
		}
		$first = $this->current_step( $new );
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		if ( ! $published && null !== $first && $first->is_approval ) {
			$task = $this->write( $task, StatusRegistry::IN_REVIEW, $source );
			$this->submitted( $task, $source );
		}

		$closed = $this->require_run( $old->id );
		$this->activity->log(
			'run.switched',
			'task',
			$task->id,
			array(
				'workflow_id' => $workflow->id,
				'source'      => $source,
				'before'      => array(
					'run_id'   => $old->id,
					'workflow' => null === $before ? '' : $before->name,
					'version'  => null === $version ? 0 : (int) $version['version'],
				),
				'after'       => array(
					'run_id'   => $new->id,
					'workflow' => $workflow->name,
					'version'  => $workflow->current_version,
				),
				'meta'        => array( 'closed_reason' => 'switched' ),
			)
		);

		/**
		 * Fires after a task switches to another workflow (EO-WF-023).
		 *
		 * @param Run $old     The closed run (`closed_reason` `switched`).
		 * @param Run $new     The new run, at step 1.
		 * @param int $user_id Who switched it.
		 */
		do_action( 'eorb_run_switched', $closed, $new, get_current_user_id() );

		return $task;
	}

	/**
	 * Whether a step run no longer has the assignee its step gives it (reassigned, EO-WF-016,
	 * or a deleted team's replacement, R79).
	 *
	 * @param StepRun $row  Step run.
	 * @param Step    $step Step.
	 * @param Task    $task Task.
	 */
	private function is_reassigned( StepRun $row, Step $step, Task $task ): bool {
		return array(
			'assignee_id'      => $row->assignee_id,
			'assignee_role'    => $row->assignee_role,
			'assignee_team_id' => $row->assignee_team_id,
		) !== $this->assignee_columns( $step, $task );
	}

	/**
	 * A step run's assignee in the `eorb_steps.assignees` shape.
	 *
	 * @param StepRun $row Step run.
	 * @return list<array{type: string, value?: int|string}>
	 */
	private static function row_assignees( StepRun $row ): array {
		if ( null !== $row->assignee_id ) {
			return array(
				array(
					'type'  => 'user',
					'value' => $row->assignee_id,
				),
			);
		}
		if ( null !== $row->assignee_team_id ) {
			return array(
				array(
					'type'  => 'team',
					'value' => $row->assignee_team_id,
				),
			);
		}
		if ( null !== $row->assignee_role ) {
			return array(
				array(
					'type'  => 'role',
					'value' => $row->assignee_role,
				),
			);
		}

		return array( array( 'type' => 'author' ) );
	}

	// Status transitions.

	/**
	 * Move a task to a status through its workflow (rest-api.md `PATCH /tasks/{id}` `status`).
	 *
	 * Draft → In review submits; In review → Approved approves; Approved → In review resets the
	 * approval; back to Draft (or a custom status before review) withdraws; Scheduled and
	 * Published pass the publish gate (EO-WF-004). Callers have already checked edit rights.
	 *
	 * @param Task   $task   Task.
	 * @param string $to     New status.
	 * @param string $source Where the change came from.
	 * @throws RestError Refusals of the step actions and the gate.
	 */
	public function transition( Task $task, string $to, string $source = '' ): Task {
		$source = '' === $source ? ActivityLogger::detect_source() : $source;
		$from   = $task->status;

		if ( $to === $from && ! $task->is_sent_back ) {
			return $task;
		}

		if ( in_array( $to, array( StatusRegistry::SCHEDULED, StatusRegistry::PUBLISHED ), true ) ) {
			return $this->publish( $task, $to, $source );
		}

		$run = $this->ensure_run( $task );
		if ( null === $run ) {
			return $this->write( $task, $to, $source );
		}

		$step     = $this->current_step( $run );
		$approved = in_array( $from, array( StatusRegistry::APPROVED, StatusRegistry::SCHEDULED ), true );

		if ( StatusRegistry::SCHEDULED === $from && StatusRegistry::APPROVED === $to ) {
			// Unschedule: the approval stands; unpublishing is not gated (WF rule 8).
			return $this->write( $task, $to, $source );
		}

		if ( StatusRegistry::APPROVED === $to ) {
			return $this->approve( $task, $source );
		}

		if ( StatusRegistry::IN_REVIEW === $to ) {
			if ( $approved ) {
				return $this->reset_approval( $task, 'workflow_changed', $source );
			}
			if ( null !== $step && ! $step->is_approval ) {
				return $this->submit( $task, $source );
			}

			return $this->write( $task, $to, $source );
		}

		// Draft, or another status: before review it means back to the first step.
		if ( $this->statuses->is_before_review( $to ) ) {
			if ( $approved ) {
				$this->reopen_approval( $run, $task, 'withdrawn', $source );
				$run = $this->require_run( $run->id );
			}
			$step = $this->current_step( $run );
			if ( null !== $step && $step->is_approval ) {
				$this->back_to_first_step( $run, $task, $source );
				if ( StatusRegistry::IN_REVIEW === $from ) {
					$this->activity->log( 'task.withdrawn', 'task', $task->id, array( 'source' => $source ) );
					/** This action is documented in WorkflowService::withdraw(). */
					do_action( 'eorb_task_withdrawn', $task, get_current_user_id() );
				}
			}
		}

		return $this->write( $task, $to, $source );
	}

	/**
	 * Schedule or publish the linked post through the gate (EO-WF-004, EO-WF-006).
	 *
	 * @param Task   $task   Task.
	 * @param string $to     `scheduled` or `published`.
	 * @param string $source Where the change came from.
	 * @throws RestError `409 eorb_transition_invalid`; `403 eorb_publish_gate`; `403 eorb_no_publish_cap`; `403 rest_forbidden`.
	 */
	private function publish( Task $task, string $to, string $source ): Task {
		$this->finalize_due( $task );
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		if ( $to === $task->status ) {
			return $task; // Closing the Undo window just scheduled it (R170).
		}
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			self::fail_transition(
				__( 'Link or create a post before scheduling or publishing.', 'editorialorbit' ),
				array(
					array(
						'type'  => 'post',
						'key'   => 'post',
						'label' => __( 'Linked post', 'editorialorbit' ),
					),
				)
			);
		}

		$scheduled = StatusRegistry::SCHEDULED === $to;
		if ( $scheduled && ( null === $task->planned_at || $task->planned_at <= Dates::now_utc() ) ) {
			self::fail_transition(
				__( 'Set a publish date in the future to schedule this task.', 'editorialorbit' ),
				array(
					array(
						'type'  => 'field',
						'key'   => 'planned_at',
						'label' => __( 'Publish date', 'editorialorbit' ),
					),
				)
			);
		}

		$user_id = get_current_user_id();
		$path    = PublishGate::detect_path();
		$result  = $this->gate->evaluate( $post, $user_id, $path, (string) $post->post_status );

		if ( ! $result->passed() ) {
			$this->record_refusal( $post, $user_id, $result, $path, $task->id );
			throw $result->to_rest_error();
		}

		if ( ! current_user_can( 'publish_post', $post->ID ) ) {
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}

		if ( null !== $result->override && null !== $result->run_id ) {
			$this->runs->consume_override( $result->run_id, $result->override );
		}

		$updated = GateGuard::allow(
			$post->ID,
			function () use ( $task, $to, $post, $scheduled, $source ): Task {
				$gmt = $scheduled ? (string) $task->planned_at : ( '0000-00-00 00:00:00' !== $post->post_date_gmt && $post->post_date_gmt <= Dates::now_utc() ? $post->post_date_gmt : Dates::now_utc() );
				PostContentLock::update(
					array(
						'ID'            => $post->ID,
						'post_date'     => get_date_from_gmt( $gmt ),
						'post_date_gmt' => $gmt,
						'edit_date'     => true,
					)
				);
				if ( $scheduled ) {
					$this->tasks->update( $task->id, array( 'scheduled_by' => get_current_user_id() ) );
				}

				return $this->write( $this->tasks->get( $task->id ) ?? $task, $to, $source );
			}
		);

		if ( $result->applies ) {
			$this->record_pass( $post, $user_id, $path, $result, $task->id );
		}

		return $updated;
	}

	/**
	 * Log `gate.refused` and fire `eorb_gate_refused` (EO-WF-004).
	 *
	 * @param WP_Post    $post    Post.
	 * @param int        $user_id User.
	 * @param GateResult $result  Result.
	 * @param string     $path    Path.
	 * @param int|null   $task_id Task.
	 * @param bool       $reverted Whether the safety net reverted a write.
	 */
	public function record_refusal( WP_Post $post, int $user_id, GateResult $result, string $path, ?int $task_id = null, bool $reverted = false ): void {
		$meta = array(
			'path'    => $path,
			'reasons' => $result->reasons(),
			'post_id' => $post->ID,
		);
		if ( $reverted ) {
			$meta['reverted'] = true;
		}
		if ( 'cron' === $path && null !== $task_id ) {
			$meta['scheduled_by'] = $this->runs->scheduled_by( $task_id );
		}

		$this->activity->log(
			'gate.refused',
			null === $task_id ? 'post' : 'task',
			null === $task_id ? $post->ID : $task_id,
			array(
				'task_id'  => $task_id,
				'actor_id' => 'cron' === $path ? 0 : $user_id,
				'source'   => $path,
				'meta'     => $meta,
			)
		);

		/**
		 * Fires when the publish gate refuses a publish or schedule.
		 *
		 * @param WP_Post    $post    The post.
		 * @param int        $user_id User.
		 * @param GateResult $result  Why.
		 * @param string     $path    `ui`, `rest`, `cli`, `xmlrpc` or `cron`.
		 */
		do_action( 'eorb_gate_refused', $post, $user_id, $result, $path );
	}

	/**
	 * Log `gate.passed` and fire `eorb_gate_passed` (EO-WF-004).
	 *
	 * @param WP_Post         $post    Post.
	 * @param int             $user_id User.
	 * @param string          $path    Path.
	 * @param GateResult|null $result  Result (to note an override pass).
	 * @param int|null        $task_id Task.
	 */
	public function record_pass( WP_Post $post, int $user_id, string $path, ?GateResult $result = null, ?int $task_id = null ): void {
		$task_id = $task_id ?? $this->tasks->find_by_post( $post->ID )?->id;
		$meta    = array(
			'path'    => $path,
			'post_id' => $post->ID,
			'status'  => (string) get_post_status( $post->ID ),
		);
		if ( null !== $result && null !== $result->override ) {
			$meta['override'] = true;
		}
		$date = get_post_field( 'post_date_gmt', $post->ID );
		if ( 'future' === $meta['status'] && is_string( $date ) ) {
			$meta['date'] = Dates::to_iso( $date );
		}

		$this->activity->log(
			'gate.passed',
			null === $task_id ? 'post' : 'task',
			null === $task_id ? $post->ID : $task_id,
			array(
				'task_id' => $task_id,
				'source'  => in_array( $path, ActivityLogger::SOURCES, true ) ? $path : 'ui',
				'meta'    => $meta,
			)
		);

		/**
		 * Fires when the gate lets a publish or schedule through.
		 *
		 * @param WP_Post $post    The post.
		 * @param int     $user_id User.
		 * @param string  $path    Path.
		 */
		do_action( 'eorb_gate_passed', $post, $user_id, $path );
	}

	/**
	 * `eorb_task_status_changed` (TaskStatusSync hookup): a status change that didn't come from
	 * this service (e.g. the post's status set in WordPress) moves the run to match: into review
	 * submits the run, back before review returns it to the first step.
	 *
	 * @param Task   $task   The task after the change.
	 * @param string $from   Status before.
	 * @param string $to     Status after.
	 */
	public function on_task_status_changed( Task $task, string $from, string $to ): void {
		if ( $this->writing ) {
			return;
		}

		$run  = $this->runs->open_for_task( $task->id );
		$step = null === $run ? null : $this->current_step( $run );
		if ( null === $run || null === $step ) {
			return;
		}

		$source = ActivityLogger::detect_source();
		if ( StatusRegistry::IN_REVIEW === $to && ! $step->is_approval ) {
			// Core "Submit for Review" (`pending`, converted to In review): a submission (R92).
			$this->advance( $run, $step, $task, $source );
			$this->submitted( $task, $source );
		} elseif ( $this->statuses->is_before_review( $to ) && $step->is_approval ) {
			if ( in_array( $from, array( StatusRegistry::APPROVED, StatusRegistry::SCHEDULED ), true ) ) {
				$this->reopen_approval( $run, $task, 'withdrawn', $source );
				$run = $this->require_run( $run->id );
			}
			$this->back_to_first_step( $run, $task, $source );
		}
	}

	// Versions (EO-WF-009, R79).

	/**
	 * Publish a new version of a workflow. Runs already started keep their version.
	 *
	 * @param int                        $workflow_id Workflow.
	 * @param list<array<string, mixed>> $steps       Step definitions (Step::to_definition() shape).
	 * @param string|null                $name        New name; the current one when null.
	 * @param array<string, mixed>|null  $settings    Version settings; the current ones when null.
	 * @param bool                       $validate    Whether the engine must accept the steps.
	 * @param bool                       $apply       Whether running tasks move to it ("Apply to in-flight tasks"; the multi-step engine moves them, EO-WF-009).
	 * @return int The new version number.
	 * @throws RestError `404 eorb_not_found`; `400 eorb_free_single_step` / `eorb_workflow_needs_approval`.
	 */
	public function publish_version( int $workflow_id, array $steps, ?string $name = null, ?array $settings = null, bool $validate = true, bool $apply = false ): int {
		$workflow = $this->workflows->find( $workflow_id );
		if ( null === $workflow ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		if ( $validate ) {
			$code = $this->engine->validate( $steps );
			if ( null !== $code ) {
				switch ( $code ) {
					case 'eorb_workflow_needs_approval':
						$message = __( 'A workflow needs at least one approval step', 'editorialorbit' );
						break;
					case 'eorb_workflow_too_many_steps':
						$message = __( 'A set of steps needs between 1 and 20 steps.', 'editorialorbit' );
						break;
					default:
						$message = __( 'This set of steps can have only one approval step.', 'editorialorbit' );
				}
				throw new RestError( $code, $message, 400 );
			}
		}

		$current     = null === $workflow->current_version_id ? null : $this->workflows->version( $workflow->current_version_id );
		$settings    = $settings ?? ( null === $workflow->current_version_id ? DefaultWorkflowInstaller::default_settings() : $this->workflows->version_settings( $workflow->current_version_id ) );
		$name        = $name ?? $workflow->name;
		$description = null === $current ? '' : $current['description'];

		$this->workflows->add_version( $workflow->id, $name, $description, $settings, $steps, get_current_user_id() );
		$saved = $this->workflows->find( $workflow->id ) ?? $workflow;

		$this->activity->log(
			'workflow.saved',
			'workflow',
			$saved->id,
			array(
				'before' => array( 'version' => $workflow->current_version ),
				'after'  => array(
					'version' => $saved->current_version,
					'name'    => $saved->name,
				),
			)
		);

		/**
		 * Fires after a workflow is saved as a new version.
		 *
		 * @param Workflow $wf                   The workflow.
		 * @param int      $version              The new version number.
		 * @param bool     $applied_to_in_flight Whether running tasks moved to it.
		 */
		do_action( 'eorb_workflow_saved', $saved, $saved->current_version, $apply );

		return $saved->current_version;
	}

	/**
	 * R79: a deleted team's place in workflow steps goes to a replacement by publishing a new
	 * version of each affected workflow. Open step runs are not touched here (the team service
	 * reassigns those).
	 *
	 * @param int                                  $team_id     Deleted team.
	 * @param array{type: string, value: int}|null $replacement `{type: user|team, value}`; null removes the team.
	 * @return int Workflows that got a new version.
	 */
	public function replace_team( int $team_id, ?array $replacement ): int {
		$count = 0;
		foreach ( $this->workflows->ids_using_team( $team_id ) as $workflow_id ) {
			$workflow = $this->workflows->find( $workflow_id );
			if ( null === $workflow || null === $workflow->current_version_id ) {
				continue;
			}

			$steps   = array();
			$changed = false;
			foreach ( $this->workflows->steps( $workflow->current_version_id ) as $step ) {
				$definition = $step->to_definition();
				$swapped    = TeamRepository::replace_team(
					array(
						'id'            => $step->id,
						'name'          => $step->name,
						'workflow_id'   => $workflow->id,
						'workflow_name' => $workflow->name,
						'assignees'     => $step->assignees,
						'reviewers'     => $step->reviewers,
						'escalate_to'   => $step->escalate_to,
					),
					$team_id,
					$replacement
				);
				if ( $swapped['assignees'] !== $step->assignees || $swapped['reviewers'] !== $step->reviewers || $swapped['escalate_to'] !== $step->escalate_to ) {
					$changed = true;
				}
				$definition['assignees']   = $swapped['assignees'] ?? array();
				$definition['reviewers']   = $swapped['reviewers'];
				$definition['escalate_to'] = $swapped['escalate_to'] ?? array();
				$steps[]                   = $definition;
			}

			if ( $changed ) {
				$this->publish_version( $workflow->id, $steps, null, null, false );
				++$count;
			}
		}

		return $count;
	}

	// Internals.

	/**
	 * The task's open run, starting one for a gated task that has none yet.
	 *
	 * @param Task $task Task.
	 */
	private function ensure_run( Task $task ): ?Run {
		return $this->runs->open_for_task( $task->id ) ?? $this->start_run( $task );
	}

	/**
	 * Complete the current step and start the next (submit's run part).
	 *
	 * @param Run    $run    Run.
	 * @param Step   $step   Current step.
	 * @param Task   $task   Task.
	 * @param string $source Source.
	 */
	private function advance( Run $run, Step $step, Task $task, string $source ): void {
		$row = $this->latest_step_runs( $run )[ $step->id ] ?? null;
		if ( null !== $row ) {
			$this->complete_row( $run, $step, $row, $task, $source );
		}

		$next = $this->engine->next_step( $this->steps( $run ), $step, $task );
		if ( null !== $next ) {
			$this->start_step( $run, $next, $task, $source );
		}
	}

	/**
	 * Mark a step run completed by the current user, log `step.completed` and announce it.
	 *
	 * @param Run     $run    Run.
	 * @param Step    $step   Step.
	 * @param StepRun $row    Its in-progress run.
	 * @param Task    $task   Task.
	 * @param string  $source Source.
	 */
	private function complete_row( Run $run, Step $step, StepRun $row, Task $task, string $source ): void {
		$claimed = $this->step_runs->claim(
			$row->id,
			array(
				'status'       => StepRun::COMPLETED,
				'completed_at' => Dates::now_utc(),
				'completed_by' => get_current_user_id(),
			)
		);
		if ( ! $claimed ) {
			self::fail_transition( self::decided_message() );
		}

		$this->activity->log(
			'step.completed',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
			)
		);

		/**
		 * Fires after a step is completed.
		 *
		 * @param StepRun $step_run The step run.
		 * @param Run     $run      The run.
		 * @param int     $user_id  Who completed it.
		 */
		do_action( 'eorb_step_completed', $this->step_runs->find( $row->id ) ?? $row, $run, get_current_user_id() );
	}

	/**
	 * Put a step in progress: reuse its `not_started` row or open a new attempt; log, announce
	 * and notify its assignees (`assigned`, or `submitted_for_review` for approval steps).
	 *
	 * @param Run    $run    Run.
	 * @param Step   $step   Step.
	 * @param Task   $task   Task.
	 * @param string $source Source.
	 * @param bool   $notify Whether to notify the assignees (Ask for changes sends its own).
	 * @throws RestError `404` when the new row can't be read back.
	 */
	public function start_step( Run $run, Step $step, Task $task, string $source, bool $notify = true ): StepRun {
		$now    = Dates::now_utc();
		$row    = $this->latest_step_runs( $run )[ $step->id ] ?? null;
		$due_at = null === $step->due_offset_days ? null : gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * $step->due_offset_days );

		/**
		 * Filters a step's due date (UTC, `Y-m-d H:i:s`, or null for none) as it starts. Free
		 * counts calendar days from the start; the module's SlaCalculator applies the due mode,
		 * business days and the site's timezone (EO-WF-013).
		 *
		 * @param string|null $due_at     Due date.
		 * @param Step        $step       The step.
		 * @param Task        $task       The task.
		 * @param string      $started_at When it starts (UTC).
		 */
		$filtered = apply_filters( 'eorb_step_due_at', $due_at, $step, $task, $now );
		$due_at   = is_string( $filtered ) && '' !== $filtered ? $filtered : null;

		if ( null !== $row && StepRun::NOT_STARTED === $row->status ) {
			$this->step_runs->update(
				$row->id,
				array(
					'status'     => StepRun::IN_PROGRESS,
					'started_at' => $now,
					'due_at'     => $due_at,
				)
			);
			$id = $row->id;
		} else {
			$id = $this->step_runs->insert(
				array(
					'run_id'     => $run->id,
					'step_id'    => $step->id,
					'task_id'    => $task->id,
					'attempt'    => null === $row ? 1 : $row->attempt + 1,
					'status'     => StepRun::IN_PROGRESS,
					'started_at' => $now,
					'due_at'     => $due_at,
					'origin'     => $this->origin( $source ),
				) + ( null === $row ? $this->assignee_columns( $step, $task ) : array(
					'assignee_id'      => $row->assignee_id,
					'assignee_role'    => $row->assignee_role,
					'assignee_team_id' => $row->assignee_team_id,
				) )
			);
		}

		$this->runs->update(
			$run->id,
			array(
				'current_step_id' => $step->id,
				'status'          => Run::ACTIVE,
				'completed_at'    => null,
			)
		);

		$this->activity->log(
			'step.started',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
			)
		);

		$step_run = $this->step_runs->find( $id );
		if ( null === $step_run ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		/**
		 * Fires after a step starts.
		 *
		 * @param StepRun $step_run The step run.
		 * @param Run     $run      The run.
		 */
		do_action( 'eorb_step_started', $step_run, $this->require_run( $run->id ) );

		$vars = array(
			'step'         => $step->name,
			'due'          => null === $due_at ? '' : (string) Dates::to_iso( $due_at ),
			'planned_date' => null === $task->planned_at ? '' : (string) Dates::to_iso( $task->planned_at ),
		);
		if ( $notify ) {
			$this->notify( $step->is_approval ? 'submitted_for_review' : 'assigned', $this->assignee_user_ids( $step, $task, $step_run ), $task, $vars, $source );
		}

		return $step_run;
	}

	/**
	 * Reset the approvals (R18): every approved approval step is reset, but only the first of
	 * them restarts (new attempt waiting for its approver); every started step after it resets
	 * and waits, as after Ask for changes (R161). Sets the gate state to `reset`, reopens the
	 * run, logs `approval.reset` and notifies the approvers whose approval was reset.
	 *
	 * @param Run    $run    Run.
	 * @param Task   $task   Task.
	 * @param string $reason Reason.
	 * @param string $source Source.
	 */
	private function reopen_approval( Run $run, Task $task, string $reason, string $source ): void {
		$latest    = $this->latest_step_runs( $run );
		$approvals = array();
		foreach ( $this->steps( $run ) as $step ) {
			$row = $latest[ $step->id ] ?? null;
			if ( null === $row ) {
				continue;
			}
			if ( $step->is_approval && StepRun::APPROVED === $row->status ) {
				$this->step_runs->update( $row->id, array( 'status' => StepRun::RESET ) );
				$approvals[] = $step;
			} elseif ( array() !== $approvals && in_array( $row->status, array( StepRun::IN_PROGRESS, StepRun::COMPLETED, StepRun::SKIPPED ), true ) ) {
				// A step after the first reset approval (a work step such as Publish, R136, or a
				// skipped approval) waits for it again.
				$this->step_runs->update( $row->id, array( 'status' => StepRun::RESET ) );
			}
		}

		$this->runs->update(
			$run->id,
			array(
				'gate_state'            => Run::GATE_RESET,
				'approved_content_hash' => null,
				'approved_at'           => null,
			)
		);
		$this->tasks->update( $task->id, array( 'completed_at' => null ) );

		if ( array() === $approvals ) {
			return;
		}

		// Only the first approval restarts; later approval steps wait their turn.
		$this->start_step( $this->require_run( $run->id ), $approvals[0], $task, $source );

		$this->activity->log(
			'approval.reset',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'meta'        => array( 'reason' => $reason ),
			)
		);

		/**
		 * Fires after an approval is reset.
		 *
		 * @param Run    $run    The run.
		 * @param Task   $task   The task.
		 * @param string $reason `content_changed`, `withdrawn`, `sent_back` or `workflow_changed`.
		 */
		do_action( 'eorb_approval_reset', $this->require_run( $run->id ), $task, $reason );

		$recipients = array();
		foreach ( $approvals as $step ) {
			$recipients = array_merge( $recipients, $this->assignee_user_ids( $step, $task ) );
		}
		$recipients[] = $task->created_by;
		if ( StatusRegistry::SCHEDULED === $task->status ) {
			$recipients[] = (int) $this->runs->scheduled_by( $task->id ); // And the scheduler (notifications.md `approval_reset`, M1-T34).
		}
		$this->notify( 'approval_reset', array_filter( $recipients ), $task, array(), $source );
	}

	/**
	 * Close the open approval attempt and start the first step again.
	 *
	 * @param Run    $run    Run.
	 * @param Task   $task   Task.
	 * @param string $source Source.
	 * @param bool   $notify Whether to notify the first step's assignees.
	 */
	private function back_to_first_step( Run $run, Task $task, string $source, bool $notify = true ): void {
		$steps  = $this->steps( $run );
		$latest = $this->latest_step_runs( $run );

		foreach ( $steps as $step ) {
			$row = $latest[ $step->id ] ?? null;
			if ( null !== $row && StepRun::IN_PROGRESS === $row->status && $step->position > $steps[0]->position ) {
				$this->step_runs->update( $row->id, array( 'status' => StepRun::RESET ) );
			}
		}

		$this->start_step( $run, $steps[0], $task, $source, $notify );
	}

	/**
	 * Mark the run complete (EO-WF-010) and announce it.
	 *
	 * @param Run  $run  Run.
	 * @param Task $task Task.
	 */
	private function complete_run( Run $run, Task $task ): void {
		$now = Dates::now_utc();
		$this->runs->update(
			$run->id,
			array(
				'status'       => Run::COMPLETED,
				'completed_at' => $now,
			)
		);
		$this->tasks->update( $task->id, array( 'completed_at' => $now ) );

		/**
		 * Fires after a run's last step completes.
		 *
		 * @param Run  $run  The run.
		 * @param Task $task The task.
		 */
		do_action( 'eorb_run_completed', $this->require_run( $run->id ), $this->tasks->get( $task->id ) ?? $task );
	}

	/**
	 * Write a status through TaskStatusSync without the listener reacting to it.
	 *
	 * @param Task   $task   Task.
	 * @param string $to     Status.
	 * @param string $source Source.
	 */
	private function write( Task $task, string $to, string $source ): Task {
		$this->writing = true;
		try {
			$this->tasks->forget( $task->id );
			$fresh = $this->tasks->get( $task->id ) ?? $task;
			if ( StatusRegistry::PUBLISHED === $fresh->status && StatusRegistry::PUBLISHED !== $to ) {
				// A live post stays live: a reopened or switched task moves through its steps while
				// it stays Published (EO-WF-022, EO-WF-023). Unpublishing isn't a step move.
				return $fresh;
			}
			// The linked post follows; In review and Approved are ours to set (R92).
			return GateGuard::allow( (int) $fresh->post_id, fn(): Task => $this->sync->write_status( $fresh, $to, $source ) );
		} finally {
			$this->writing = false;
		}
	}

	/**
	 * What the task still needs before its step can be submitted, completed or approved
	 * (EO-WF-020): the Run shape's `missing[]`, so screens can name it before anyone clicks.
	 *
	 * @param Step $step Step (the run's current one).
	 * @param Task $task Task.
	 * @return list<array{type: string, key: string, label: string}>
	 */
	public function step_missing( Step $step, Task $task ): array {
		return $this->missing_for( $step, $task );
	}

	/**
	 * What a step needs before it can be completed: a linked post (Plan rule 5) and the
	 * step's required labels and fields (`eorb_step_required_fields`, a module fills them).
	 * Approving needs only the step's labels and fields (EO-WF-020): the linked post and the
	 * brief (EO-BRF-005) are asked for before the task reaches review.
	 *
	 * @param Step $step Step.
	 * @param Task $task Task.
	 * @return list<array{type: string, key: string, label: string}>
	 */
	private function missing_for( Step $step, Task $task ): array {
		$missing = array();
		if ( null === $task->post_id && ! $step->is_approval ) {
			$missing[] = array(
				'type'  => 'post',
				'key'   => 'post',
				'label' => __( 'Linked post', 'editorialorbit' ),
			);
		}

		/**
		 * Filters what a step requires (EO-WF-020). A module fills in its labels and fields.
		 *
		 * @param array $required `labels[]`, `fields[]`.
		 * @param Step  $step     The step.
		 * @param Task  $task     The task.
		 */
		$required = apply_filters( 'eorb_step_required_fields', $step->required_fields, $step, $task );
		if ( is_array( $required ) && isset( $required['missing'] ) && is_array( $required['missing'] ) ) {
			foreach ( $required['missing'] as $item ) {
				if ( $step->is_approval && is_array( $item ) && 'brief' === ( $item['type'] ?? '' ) ) {
					continue;
				}
				if ( is_array( $item ) && isset( $item['type'], $item['key'] ) ) {
					$missing[] = array(
						'type'  => (string) $item['type'],
						'key'   => (string) $item['key'],
						'label' => (string) ( $item['label'] ?? $item['key'] ),
					);
				}
			}
		}

		return $missing;
	}

	/**
	 * The step run's assignee columns for a step.
	 *
	 * @param Step $step Step.
	 * @param Task $task Task.
	 * @return array{assignee_id: int|null, assignee_role: string|null, assignee_team_id: int|null}
	 */
	private function assignee_columns( Step $step, Task $task ): array {
		$user = $step->assignee_of( 'user' );
		$team = $step->assignee_of( 'team' );
		$role = $step->assignee_of( 'role' );

		return array(
			'assignee_id'      => is_int( $user ) ? $user : ( $step->to_author() ? $task->created_by : null ),
			'assignee_role'    => is_string( $role ) ? $role : null,
			'assignee_team_id' => is_int( $team ) ? $team : null,
		);
	}

	/**
	 * Whether the user created the task or wrote its post (WF rule 6).
	 *
	 * @param int  $user_id User.
	 * @param Task $task    Task.
	 */
	private function is_own_work( int $user_id, Task $task ): bool {
		if ( $task->created_by === $user_id ) {
			return true;
		}
		$post = null === $task->post_id ? null : get_post( $task->post_id );

		return $post instanceof WP_Post && (int) $post->post_author === $user_id;
	}

	/**
	 * `sha256( post_title \0 post_content \0 post_excerpt )` of the linked post (R18).
	 *
	 * @param Task $task Task.
	 */
	private function content_hash( Task $task ): ?string {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		return hash( 'sha256', $post->post_title . "\0" . $post->post_content . "\0" . $post->post_excerpt );
	}

	/**
	 * Send a notification about a task (nothing for imports, Notifier rule).
	 *
	 * @param string               $event      Event key.
	 * @param array<int, int>      $recipients User IDs.
	 * @param Task                 $task       Task.
	 * @param array<string, mixed> $vars       Placeholder values.
	 * @param string               $source     Source.
	 * @param int|null             $actor_id   Who did it; the current user when null.
	 */
	public function notify( string $event, array $recipients, Task $task, array $vars, string $source, ?int $actor_id = null ): void {
		if ( null === $this->notifier || array() === $recipients ) {
			return;
		}

		$this->notifier->notify(
			$event,
			array_values( array_unique( $recipients ) ),
			array(
				'task_id' => $task->id,
				'source'  => $source,
				'vars'    => $vars + array( 'task' => $task->title ),
			) + ( null === $actor_id ? array() : array( 'actor_id' => $actor_id ) )
		);
	}

	/**
	 * `eorb_step_runs.origin` from an activity source (varchar 10).
	 *
	 * @param string $source Source.
	 */
	private function origin( string $source ): string {
		return substr( '' === $source ? 'ui' : $source, 0, 10 );
	}

	/**
	 * A run that must exist.
	 *
	 * @param int $id Run ID.
	 * @throws RestError `404 eorb_not_found`.
	 */
	private function require_run( int $id ): Run {
		$run = $this->runs->find( $id );
		if ( null === $run ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $run;
	}

	/**
	 * The refusal when another request decided the step first.
	 */
	private static function decided_message(): string {
		return __( 'Someone else just moved this task on. Reload to see where it is.', 'editorialorbit' );
	}

	/**
	 * `409 eorb_transition_invalid`.
	 *
	 * @param string                           $message Message.
	 * @param array<int, array<string, mixed>> $missing What is missing.
	 * @throws RestError Always.
	 */
	private static function fail_transition( string $message, array $missing = array() ): never {
		throw new RestError( 'eorb_transition_invalid', $message, 409, array( 'missing' => $missing ) );
	}
}
