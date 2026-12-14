<?php
/**
 * Ask for changes to any earlier step (send back) and skip a step (EO-WF-011, EO-WF-012; M1-T43).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * The run moves Pro adds on top of the free WorkflowService (which owns runs, statuses and the
 * gate). Rules (workflows.md business rules 3, 5, 7):
 *
 * - Send back: from the current step to an earlier one, with a required comment. The current
 *   step run closes as `sent_back`, every step after the chosen one resets (approvals too), the
 *   chosen step starts again, and the task shows Needs changes (Draft) on a work step or In
 *   review on an approval step. The chosen step's assignees get `sent_back`.
 * - Skip: the current step run becomes `skipped` with its reason and the next step starts. A
 *   step with "require comment to skip" needs one; an approval step needs `eorb_approve` and
 *   counts as not approved (MultiStepEngine::is_approved()). The task author gets `skipped`.
 *
 * On an approval step only an approver may act (`eorb_approve`); asking for changes also follows
 * the approver rules of Approve (`eorb_approve_task`, self-approval).
 */
final class StepActions {

	/**
	 * Workflow service.
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $workflows;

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
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param WorkflowService   $workflows Workflow service.
	 * @param StepRunRepository $step_runs Step runs.
	 * @param TaskRepository    $tasks     Tasks.
	 * @param ActivityLogger    $activity  Activity log.
	 */
	public function __construct( WorkflowService $workflows, StepRunRepository $step_runs, TaskRepository $tasks, ActivityLogger $activity ) {
		$this->workflows = $workflows;
		$this->step_runs = $step_runs;
		$this->tasks     = $tasks;
		$this->activity  = $activity;
	}

	/**
	 * The steps the current step can be sent back to: those above it, top first.
	 *
	 * @param Run  $run     Run.
	 * @param Step $current Current step.
	 * @return list<Step>
	 */
	public function earlier_steps( Run $run, Step $current ): array {
		return array_values( array_filter( $this->workflows->steps( $run ), static fn( Step $step ): bool => $step->position < $current->position ) );
	}

	/**
	 * Ask for changes with a chosen step (EO-WF-011; route `send-back`).
	 *
	 * @param Task            $task         Task.
	 * @param int             $to_step_id   The earlier step to restart.
	 * @param callable(): int $post_comment Posts the `request_changes` comment once every check passed; returns its ID.
	 * @param string          $excerpt      Plain text of the comment for the notification.
	 * @param string          $source       Where the change came from.
	 * @return array{0: Task, 1: int} The task and the comment ID.
	 * @throws RestError `409 eorb_transition_invalid`; `400 eorb_step_not_earlier`; the approver refusals of Approve.
	 */
	public function send_back( Task $task, int $to_step_id, callable $post_comment, string $excerpt, string $source = '' ): array {
		list( $run, $step, $row ) = $this->workflows->open_step( $task, __( 'There\'s no step in progress to ask for changes on.', 'editorialorbit' ) );

		$target = null;
		foreach ( $this->earlier_steps( $run, $step ) as $candidate ) {
			if ( $candidate->id === $to_step_id ) {
				$target = $candidate;
			}
		}
		if ( null === $target ) {
			throw new RestError( 'eorb_step_not_earlier', __( 'Pick a step that comes before this one.', 'editorialorbit' ), 400, array( 'params' => array( 'to_step_id' => __( 'Pick a step that comes before this one.', 'editorialorbit' ) ) ) );
		}
		if ( $step->is_approval ) {
			$this->workflows->check_approver( $task, $step );
		}

		$user_id    = get_current_user_id();
		$source     = '' === $source ? ActivityLogger::detect_source() : $source;
		$comment_id = $post_comment();

		$this->step_runs->update(
			$row->id,
			array(
				'status'               => StepRun::SENT_BACK,
				'completed_at'         => Dates::now_utc(),
				'completed_by'         => $user_id,
				'comment_id'           => $comment_id,
				'sent_back_to_step_id' => $target->id,
			)
		);
		$restarted = $this->workflows->restart_from( $run, $target, $task, $source );

		$this->activity->log(
			'step.sent_back',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'before'      => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
				'after'       => array(
					'step'     => $target->name,
					'step_key' => $target->step_key,
				),
				'meta'        => array( 'comment_id' => $comment_id ),
			)
		);

		/**
		 * Fires after a task is sent back to an earlier step (EO-WF-011).
		 *
		 * @param StepRun $from       The step run that asked, now `sent_back`.
		 * @param StepRun $to         The restarted step run.
		 * @param Run     $run        The run.
		 * @param int     $user_id    Who asked.
		 * @param int     $comment_id The `request_changes` comment.
		 */
		do_action( 'eorb_step_sent_back', $this->step_runs->find( $row->id ) ?? $row, $restarted, $run, $user_id, $comment_id );

		// R136: a work step shows Draft, here as Needs changes; an approval step shows In review.
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		$task = $this->workflows->write_status( $task, $target->is_approval ? StatusRegistry::IN_REVIEW : StatusRegistry::DRAFT, $source );
		if ( ! $target->is_approval ) {
			$this->tasks->update( $task->id, array( 'is_sent_back' => 1 ) );
			$this->tasks->forget( $task->id );
			$task = $this->tasks->get( $task->id ) ?? $task;
		}

		$this->workflows->notify(
			'sent_back',
			$this->workflows->assignee_user_ids( $target, $task ),
			$task,
			array(
				'step'    => $target->name,
				'comment' => $excerpt,
			),
			$source
		);

		return array( $task, $comment_id );
	}

	/**
	 * Skip the current step (EO-WF-012).
	 *
	 * @param Task   $task    Task.
	 * @param string $comment Why (plain text, may be empty unless the step needs one).
	 * @param string $source  Where the change came from.
	 * @throws RestError `409 eorb_transition_invalid`; `400 eorb_comment_required`; `403 eorb_not_approver`.
	 */
	public function skip( Task $task, string $comment, string $source = '' ): Task {
		list( $run, $step, $row ) = $this->workflows->open_step( $task, __( 'There\'s no step in progress to skip.', 'editorialorbit' ) );

		$comment = trim( $comment );
		if ( $step->require_skip_comment && '' === $comment ) {
			throw new RestError( 'eorb_comment_required', __( 'Say why you\'re skipping this step.', 'editorialorbit' ), 400, array( 'params' => array( 'comment' => __( 'Say why you\'re skipping this step.', 'editorialorbit' ) ) ) );
		}
		if ( $step->is_approval && ! current_user_can( 'eorb_approve' ) ) {
			throw new RestError( 'eorb_not_approver', __( 'Only approvers can skip an approval step.', 'editorialorbit' ), 403 );
		}

		$user_id = get_current_user_id();
		$source  = '' === $source ? ActivityLogger::detect_source() : $source;
		$this->step_runs->update(
			$row->id,
			array(
				'status'         => StepRun::SKIPPED,
				'completed_at'   => Dates::now_utc(),
				'completed_by'   => $user_id,
				'skipped_reason' => '' === $comment ? null : $comment,
			)
		);

		$this->activity->log(
			'step.skipped',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
				'meta'        => '' === $comment ? array() : array( 'comment' => $comment ),
			)
		);

		/**
		 * Fires after a step is skipped (EO-WF-012).
		 *
		 * @param StepRun $step_run The step run, now `skipped`.
		 * @param Run     $run      The run.
		 * @param int     $user_id  Who skipped it.
		 * @param string  $comment  Why ('' when no reason was given).
		 */
		do_action( 'eorb_step_skipped', $this->step_runs->find( $row->id ) ?? $row, $run, $user_id, $comment );

		$this->workflows->notify(
			'skipped',
			array( $task->created_by ),
			$task,
			array(
				'step'    => $step->name,
				'comment' => $comment,
			),
			$source
		);

		return $this->workflows->settle( $run, $step, $task, $source );
	}

	/**
	 * What Pro adds to `available_actions` for the current user (`eorb_run_actions`):
	 * `send_back` when there is an earlier step and the user may ask for changes here, `skip`
	 * when the user may act on the step (approval steps: approvers only).
	 *
	 * @param array        $actions Free's actions.
	 * @param Task         $task    Task.
	 * @param Run          $run     Run.
	 * @param Step|null    $current Current step.
	 * @param StepRun|null $row     Its latest run.
	 * @phpstan-param list<string> $actions
	 * @return list<string>
	 */
	public function available( array $actions, Task $task, Run $run, ?Step $current, ?StepRun $row ): array {
		if ( null === $current || null === $row || StepRun::IN_PROGRESS !== $row->status || Run::ACTIVE !== $run->status || ! current_user_can( 'eorb_act_on_step', $task->id ) ) {
			return $actions;
		}

		if ( $current->is_approval ) {
			if ( ! current_user_can( 'eorb_approve' ) ) {
				return $actions;
			}
			// Asking for changes on an approval step follows Approve's rules (Free lists request_changes then).
			if ( in_array( 'request_changes', $actions, true ) && array() !== $this->earlier_steps( $run, $current ) ) {
				$actions[] = 'send_back';
			}
		} elseif ( array() !== $this->earlier_steps( $run, $current ) ) {
			$actions[] = 'send_back';
		}
		$actions[] = 'skip';

		return $actions;
	}
}
