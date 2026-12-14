<?php
/**
 * Several reviewers on one approval step: the runner part (EO-WF-036, R54c; M1-T114).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Reviewers;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * One reviewer row per reviewer of a running step (`eorb_step_reviews`), created when the step
 * starts; the free WorkflowService notifies every reviewer at once (the step's `assignees` are
 * all its reviewers, WorkflowValidator). A reviewer's Approve fills their row and completes the
 * step only when ReviewerEvaluator says the rule is met; Ask for changes from any reviewer
 * sends the whole step back and puts every approval of it back to Waiting.
 *
 * Who may act on a row (capabilities.md `eorb_act_on_review`): someone with `eorb_approve`
 * who matches its assignee (the person, a member of the team, a holder of the role), or an
 * Administrator (R90). The self-approval rule of `eorb_approve_task` applies to every row.
 */
class ReviewService {

	/**
	 * Rows by step run read in this request.
	 *
	 * @var array<int, list<StepReview>>
	 */
	private array $cache = array();

	/**
	 * Reviewer rows chosen for an Ask for changes, by step run ID, until it is saved.
	 *
	 * @var array<int, int>
	 */
	private array $asking = array();

	/**
	 * Build the service.
	 *
	 * @param StepReviewRepository $reviews   Reviewer rows.
	 * @param RunRepository        $runs      Runs.
	 * @param StepRunRepository    $step_runs Step runs.
	 * @param WorkflowRepository   $workflows Templates.
	 * @param TaskRepository       $tasks     Tasks.
	 * @param ActivityLogger       $activity  Activity log.
	 * @param TeamRepository|null  $teams     Teams.
	 */
	public function __construct(
		private StepReviewRepository $reviews,
		private RunRepository $runs,
		private StepRunRepository $step_runs,
		private WorkflowRepository $workflows,
		private TaskRepository $tasks,
		private ActivityLogger $activity,
		private ?TeamRepository $teams = null
	) {}

	// Rows.

	/**
	 * The reviewer rows of a step's attempt. A running attempt gets any row it's missing (a
	 * run moved onto a new version, or a reviewer added by a rule, EO-WF-037).
	 *
	 * @param Step    $step Approval step with reviewers.
	 * @param StepRun $row  Its attempt.
	 * @param Task    $task The task.
	 * @return list<StepReview>
	 */
	public function rows( Step $step, StepRun $row, Task $task ): array {
		if ( isset( $this->cache[ $row->id ] ) ) {
			return $this->cache[ $row->id ];
		}

		$rows = $this->reviews->for_step_run( $row->id );
		if ( StepRun::IN_PROGRESS === $row->status && $step->has_reviewers() ) {
			$have  = array_map( static fn( StepReview $review ): string => $review->reviewer_key, $rows );
			$added = false;
			foreach ( (array) $step->reviewers as $reviewer ) {
				$key = (string) ( $reviewer['key'] ?? '' );
				if ( '' === $key || in_array( $key, $have, true ) ) {
					continue;
				}

				/**
				 * Filters whether a reviewer row applies to the task as its step starts:
				 * `applies`, `skipped` (shown as Not needed) or `unknown` (a condition names
				 * something deleted, so it applies: fail closed). Rules on reviewers
				 * (EO-WF-037, M1-T116) answer here; without them every row applies.
				 *
				 * @param string               $result   `applies`.
				 * @param array<string, mixed> $reviewer The reviewer row `{key, name, assignee, condition}`.
				 * @param Step                 $step     The step.
				 * @param Task                 $task     The task.
				 */
				$result = apply_filters( 'eorb_reviewer_rule_result', StepReview::RULE_APPLIES, $reviewer, $step, $task );
				$result = in_array( $result, array( StepReview::RULE_SKIPPED, StepReview::RULE_UNKNOWN ), true ) ? $result : StepReview::RULE_APPLIES;

				$this->reviews->add( $row->id, $key, (string) ( $reviewer['name'] ?? '' ), is_array( $reviewer['assignee'] ?? null ) ? $reviewer['assignee'] : array(), $result );
				$added = true;
			}
			if ( $added ) {
				$rows = $this->reviews->for_step_run( $row->id );
			}
		}

		$this->cache[ $row->id ] = $rows;

		return $rows;
	}

	/**
	 * `eorb_step_started`: a step with several reviewers gets its rows at once.
	 *
	 * @param StepRun $step_run The started attempt.
	 * @param Run     $run      The run.
	 */
	public function step_started( StepRun $step_run, Run $run ): void {
		$step = $this->step_of( $run, $step_run->step_id );
		$task = null === $step || ! $step->has_reviewers() ? null : $this->tasks->get( $step_run->task_id );
		if ( null !== $step && null !== $task ) {
			$this->rows( $step, $step_run, $task );
		}
	}

	// Approve.

	/**
	 * `eorb_approval_completes_step`: record a reviewer's approval; true when the step's rule
	 * is met now (the free service then approves the step), false while it waits.
	 *
	 * @param StepRun     $row          The attempt, in progress.
	 * @param Step        $step         The approval step.
	 * @param Task        $task         The task.
	 * @param int         $user_id      Approver.
	 * @param bool        $own          Whether it's their own work (self-approval).
	 * @param string|null $reviewer_key The row asked for.
	 * @param string      $source       Where the change came from.
	 * @throws RestError `400 eorb_reviewer_key_required`; `400 rest_invalid_param`; `403 eorb_not_approver`; `409 eorb_transition_invalid`.
	 */
	public function approve( StepRun $row, Step $step, Task $task, int $user_id, bool $own, ?string $reviewer_key, string $source ): bool {
		$rows = $this->rows( $step, $row, $task );
		$rows = $this->drop_stale( $rows, $task );
		$pick = $this->pick( $step, $rows, $user_id, $task, $reviewer_key, 'approve' );
		$now  = Dates::now_utc();

		$this->reviews->update(
			$pick->id,
			array(
				'status'       => StepReview::APPROVED,
				'decided_by'   => $user_id,
				'decided_at'   => $now,
				'comment_id'   => null,
				'content_hash' => $this->content_hash( $task ),
			)
		);
		$this->forget( $row->id );
		$this->activity->log(
			'step.review_approved',
			'task',
			$task->id,
			array(
				'source' => $source,
				'after'  => array(
					'step'         => $step->name,
					'step_key'     => $step->step_key,
					'reviewer'     => $pick->name,
					'reviewer_key' => $pick->reviewer_key,
				),
				'meta'   => array( 'self_approved' => $own ),
			)
		);

		$rows = $this->rows( $step, $row, $task );
		$met  = ReviewerEvaluator::rule_met( $step->review_mode, $step->min_distinct_approvers, $rows );
		if ( $met ) {
			$this->mark_not_needed( $step, $row, $task, $rows, $source );
		}

		$this->decided( $this->find( $rows, $pick->reviewer_key ) ?? $pick, $row, $task, $user_id );

		return $met;
	}

	/**
	 * "Any one of them" is met: the rows still waiting aren't needed.
	 *
	 * @param Step                   $step   Step.
	 * @param StepRun                $row    Attempt.
	 * @param Task                   $task   Task.
	 * @param array<int, StepReview> $rows   Rows.
	 * @param string                 $source Source.
	 */
	private function mark_not_needed( Step $step, StepRun $row, Task $task, array $rows, string $source ): void {
		$keys = array();
		foreach ( $rows as $review ) {
			if ( StepReview::PENDING === $review->status ) {
				$this->reviews->update( $review->id, array( 'status' => StepReview::NOT_NEEDED ) );
				$keys[] = $review->reviewer_key;
			}
		}
		if ( array() === $keys ) {
			return;
		}

		$this->forget( $row->id );
		$this->activity->log(
			'step.review_not_needed',
			'task',
			$task->id,
			array(
				'source' => $source,
				'after'  => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
				'meta'   => array( 'reviewer_keys' => $keys ),
			)
		);
	}

	/**
	 * Approvals given on other content no longer count (R18): an approved row of a running
	 * attempt whose content hash differs from the content now is Waiting again.
	 *
	 * @param array<int, StepReview> $rows Rows.
	 * @param Task                   $task Task.
	 * @return list<StepReview>
	 */
	private function drop_stale( array $rows, Task $task ): array {
		$hash  = $this->content_hash( $task );
		$stale = false;
		foreach ( $rows as $review ) {
			if ( StepReview::APPROVED === $review->status && null !== $hash && null !== $review->content_hash && ! hash_equals( $review->content_hash, $hash ) ) {
				$this->reviews->update( $review->id, self::cleared() );
				$stale = true;
			}
		}
		if ( ! $stale || array() === $rows ) {
			return $rows;
		}

		$this->forget( $rows[0]->step_run_id );

		return $this->reviews->for_step_run( $rows[0]->step_run_id );
	}

	// Ask for changes.

	/**
	 * `eorb_before_changes_requested`: pick the row that asks (or refuse) before the comment is
	 * posted.
	 *
	 * @param StepRun     $row          The attempt, in progress.
	 * @param Step        $step         The approval step.
	 * @param Task        $task         The task.
	 * @param int         $user_id      Who asks.
	 * @param string|null $reviewer_key The row asked for.
	 * @throws RestError Like approve().
	 */
	public function before_changes( StepRun $row, Step $step, Task $task, int $user_id, ?string $reviewer_key ): void {
		if ( ! $step->has_reviewers() ) {
			return;
		}

		$pick                     = $this->pick( $step, $this->rows( $step, $row, $task ), $user_id, $task, $reviewer_key, 'changes' );
		$this->asking[ $row->id ] = $pick->id;
	}

	/**
	 * `eorb_changes_requested`: the row that asked shows "Asked for changes" with the comment,
	 * and every approval on the step goes back to Waiting.
	 *
	 * @param StepRun $step_run   The attempt, now `changes_requested`.
	 * @param Run     $run        The run.
	 * @param int     $user_id    Who asked.
	 * @param int     $comment_id The comment.
	 */
	public function changes_requested( StepRun $step_run, Run $run, int $user_id, int $comment_id ): void {
		$review_id = $this->asking[ $step_run->id ] ?? null;
		unset( $this->asking[ $step_run->id ] );
		if ( null === $review_id ) {
			$this->reset_run( $run );
			return;
		}

		$this->reviews->update(
			$review_id,
			array(
				'status'       => StepReview::CHANGES_REQUESTED,
				'decided_by'   => $user_id,
				'decided_at'   => Dates::now_utc(),
				'comment_id'   => $comment_id,
				'content_hash' => null,
			)
		);
		$this->reset_run( $run );

		$step = $this->step_of( $run, $step_run->step_id );
		$task = $this->tasks->get( $step_run->task_id );
		$rows = $this->reviews->for_step_run( $step_run->id );
		$pick = null;
		foreach ( $rows as $review ) {
			$pick = $review->id === $review_id ? $review : $pick;
		}
		if ( null === $step || null === $task || null === $pick ) {
			return;
		}

		$this->activity->log(
			'step.review_changes_requested',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'after'       => array(
					'step'         => $step->name,
					'step_key'     => $step->step_key,
					'reviewer'     => $pick->name,
					'reviewer_key' => $pick->reviewer_key,
				),
				'meta'        => array( 'comment_id' => $comment_id ),
			)
		);
		$this->decided( $pick, $step_run, $task, $user_id );
	}

	/**
	 * `eorb_step_sent_back` (Ask for changes with a chosen step, EO-WF-011): every approval on
	 * the step goes back to Waiting; the asker's row shows "Asked for changes" when it's clear
	 * which row is theirs.
	 *
	 * @param StepRun $from       The attempt that asked, now `sent_back`.
	 * @param StepRun $to         The restarted attempt.
	 * @param Run     $run        The run.
	 * @param int     $user_id    Who asked.
	 * @param int     $comment_id The comment.
	 */
	public function sent_back( StepRun $from, StepRun $to, Run $run, int $user_id, int $comment_id ): void {
		unset( $to );
		$step = $this->step_of( $run, $from->step_id );
		$task = null === $step || ! $step->has_reviewers() ? null : $this->tasks->get( $from->task_id );
		if ( null !== $step && null !== $task ) {
			$mine = array_values(
				array_filter(
					$this->reviews->for_step_run( $from->id ),
					fn( StepReview $review ): bool => StepReview::PENDING === $review->status && $this->matches( $user_id, $review->assignee, $task )
				)
			);
			if ( 1 === count( $mine ) ) {
				$this->reviews->update(
					$mine[0]->id,
					array(
						'status'     => StepReview::CHANGES_REQUESTED,
						'decided_by' => $user_id,
						'decided_at' => Dates::now_utc(),
						'comment_id' => $comment_id,
					)
				);
			}
		}

		$this->reset_run( $run );
	}

	/**
	 * Put every decision of the run's closed attempts back to Waiting (withdraw, Ask for
	 * changes, approval resets: R18, `eorb_approval_reset`).
	 *
	 * @param Run $run The run.
	 */
	public function reset_run( Run $run ): void {
		$this->reviews->reset_run( $run->id );
		$this->cache = array();
	}

	/**
	 * `eorb_approval_undone` (R51e): the approval that completed the step is taken back, so its
	 * row is Waiting again, and so are the rows "Any one of them" had made Not needed.
	 *
	 * @param StepRun $step_run The attempt as it was approved.
	 * @param Run     $run      The run.
	 * @param int     $user_id  Who undid it.
	 */
	public function approval_undone( StepRun $step_run, Run $run, int $user_id ): void {
		$step = $this->step_of( $run, $step_run->step_id );
		if ( null === $step || ! $step->has_reviewers() ) {
			return;
		}

		$latest = null;
		foreach ( $this->reviews->for_step_run( $step_run->id ) as $review ) {
			if ( StepReview::APPROVED === $review->status && $review->decided_by === $user_id && ( null === $latest || (string) $review->decided_at >= (string) $latest->decided_at ) ) {
				$latest = $review;
			}
			if ( StepReview::NOT_NEEDED === $review->status && $review->counts() ) {
				$this->reviews->update( $review->id, self::cleared() );
			}
		}
		if ( null !== $latest ) {
			$this->reviews->update( $latest->id, self::cleared() );
		}
		$this->forget( $step_run->id );
	}

	// Who can act.

	/**
	 * Choose the row a reviewer acts on: the one named by `reviewer_key`, else their only open
	 * row (people who match it directly first, then Administrators, R90).
	 *
	 * @param Step                   $step    Step.
	 * @param array<int, StepReview> $rows    Rows.
	 * @param int                    $user_id User.
	 * @param Task                   $task    Task.
	 * @param string|null            $key     Row asked for.
	 * @param string                 $purpose `approve` or `changes`.
	 * @throws RestError `400 rest_invalid_param` (unknown `reviewer_key`), `400 eorb_reviewer_key_required`, `403 eorb_not_approver`, `409 eorb_transition_invalid`.
	 */
	private function pick( Step $step, array $rows, int $user_id, Task $task, ?string $key, string $purpose ): StepReview {
		if ( null !== $key ) {
			$row = $this->find( $rows, $key );
			if ( null === $row ) {
				$message = __( 'There\'s no reviewer with that key on this step.', 'editorialorbit' );
				throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'reviewer_key' => $message ) ) );
			}
			if ( ! $this->may_act( $user_id, $row, $task ) ) {
				throw new RestError( 'eorb_not_approver', __( 'You aren\'t this reviewer.', 'editorialorbit' ), 403 );
			}
			if ( ! $this->is_open( $step, $rows, $row, $user_id, $purpose ) ) {
				self::fail_closed( $row );
			}

			return $row;
		}

		$open = array_values( array_filter( $rows, fn( StepReview $row ): bool => $this->may_act( $user_id, $row, $task ) && $this->is_open( $step, $rows, $row, $user_id, $purpose ) ) );
		if ( count( $open ) > 1 ) {
			$direct = array_values( array_filter( $open, fn( StepReview $row ): bool => $this->matches( $user_id, $row->assignee, $task ) ) );
			$open   = array() === $direct ? $open : $direct;
		}
		if ( 1 === count( $open ) ) {
			return $open[0];
		}
		if ( count( $open ) > 1 ) {
			$keys = array_map( static fn( StepReview $row ): string => $row->reviewer_key, $open );
			throw new RestError(
				'eorb_reviewer_key_required',
				__( 'You\'re more than one reviewer on this step. Choose which one you\'re answering for.', 'editorialorbit' ),
				400,
				array(
					'reviewer_keys' => $keys,
					'params'        => array( 'reviewer_key' => __( 'Choose which reviewer you\'re answering for.', 'editorialorbit' ) ),
				)
			);
		}

		foreach ( $rows as $row ) {
			if ( $this->may_act( $user_id, $row, $task ) ) {
				self::fail_closed( $row );
			}
		}

		throw new RestError( 'eorb_not_approver', __( 'You aren\'t a reviewer on this step.', 'editorialorbit' ), 403 );
	}

	/**
	 * Whether a row can take this decision now. Approve: a Waiting row; or, while only "Two
	 * different people must approve" is missing, a row someone else approved, for a person who
	 * hasn't approved on this step yet (TC-WF-036e). Ask for changes: a Waiting or approved row.
	 *
	 * @param Step                   $step    Step.
	 * @param array<int, StepReview> $rows    All rows.
	 * @param StepReview             $row     The row.
	 * @param int                    $user_id User.
	 * @param string                 $purpose `approve` or `changes`.
	 */
	private function is_open( Step $step, array $rows, StepReview $row, int $user_id, string $purpose ): bool {
		if ( ! $row->counts() ) {
			return false;
		}
		if ( 'changes' === $purpose ) {
			return in_array( $row->status, array( StepReview::PENDING, StepReview::APPROVED ), true );
		}
		if ( StepReview::PENDING === $row->status ) {
			return true;
		}
		if ( StepReview::APPROVED !== $row->status || $row->decided_by === $user_id || ReviewerEvaluator::distinct_approvers( $rows ) >= $step->min_distinct_approvers ) {
			return false;
		}
		foreach ( $rows as $other ) {
			if ( StepReview::APPROVED === $other->status && $other->decided_by === $user_id ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the user may act on a row: `eorb_approve`, and the row's assignee or an
	 * Administrator (R90).
	 *
	 * @param int        $user_id User.
	 * @param StepReview $row     Row.
	 * @param Task       $task    Task.
	 */
	public function may_act( int $user_id, StepReview $row, Task $task ): bool {
		return $user_id > 0 && user_can( $user_id, 'eorb_approve' ) && ( $this->matches( $user_id, $row->assignee, $task ) || user_can( $user_id, 'manage_options' ) );
	}

	/**
	 * Whether the user is a reviewer row's assignee: the person, a member of the team or a
	 * holder of the role.
	 *
	 * @param int                  $user_id  User.
	 * @param array<string, mixed> $assignee `{type, value}`.
	 * @param Task                 $task     Task.
	 */
	public function matches( int $user_id, array $assignee, Task $task ): bool {
		$type  = $assignee['type'] ?? '';
		$value = $assignee['value'] ?? null;
		if ( 'user' === $type && is_numeric( $value ) ) {
			return (int) $value === $user_id;
		}
		if ( 'team' === $type && is_numeric( $value ) ) {
			return null !== $this->teams && $this->teams->is_member( $user_id, (int) $value );
		}
		if ( 'role' === $type && is_string( $value ) ) {
			$user = get_userdata( $user_id );

			return $user instanceof WP_User && in_array( $value, $user->roles, true );
		}
		if ( 'author' === $type ) {
			return $task->created_by === $user_id;
		}

		return false;
	}

	/**
	 * Whether the user is a reviewer on the task's current step (for `eorb_view_task` and
	 * `eorb_approve_task`).
	 *
	 * @param int  $user_id User.
	 * @param Task $task    Task.
	 */
	public function is_current_reviewer( int $user_id, Task $task ): bool {
		$current = $this->current( $task );
		if ( null === $current ) {
			return false;
		}

		foreach ( (array) $current[0]->reviewers as $reviewer ) {
			if ( is_array( $reviewer ) && is_array( $reviewer['assignee'] ?? null ) && $this->matches( $user_id, $reviewer['assignee'], $task ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The task's current step when it has several reviewers, with its latest attempt.
	 *
	 * @param Task $task Task.
	 * @return array{0: Step, 1: StepRun|null, 2: Run}|null
	 */
	public function current( Task $task ): ?array {
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run || Run::ACTIVE !== $run->status || null === $run->current_step_id ) {
			return null;
		}
		$step = $this->step_of( $run, $run->current_step_id );
		if ( null === $step || ! $step->has_reviewers() ) {
			return null;
		}

		return array( $step, $this->step_runs->latest_for_run( $run->id )[ $step->id ] ?? null, $run );
	}

	/**
	 * What the user can do on the task's current reviewer step: `approve` and `changes` when
	 * some row is open to them. Null when the current step has no reviewer rows.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 * @return array{approve: bool, changes: bool}|null
	 */
	public function can( Task $task, int $user_id ): ?array {
		$current = $this->current( $task );
		if ( null === $current || null === $current[1] || StepRun::IN_PROGRESS !== $current[1]->status ) {
			return null;
		}

		list( $step, $row ) = $current;
		$rows               = $this->rows( $step, $row, $task );
		$can                = array(
			'approve' => false,
			'changes' => false,
		);
		foreach ( $rows as $review ) {
			if ( $this->may_act( $user_id, $review, $task ) ) {
				$can['approve'] = $can['approve'] || $this->is_open( $step, $rows, $review, $user_id, 'approve' );
				$can['changes'] = $can['changes'] || $this->is_open( $step, $rows, $review, $user_id, 'changes' );
			}
		}

		return $can;
	}

	// Shapes.

	/**
	 * The `reviews` shape of a step with several reviewers (rest-api.md `GET /tasks/{id}/reviews`):
	 * its latest attempt's rows, or the step's reviewers as Waiting before it has started.
	 *
	 * @param Step         $step    Step with reviewers.
	 * @param StepRun|null $row     Its latest attempt.
	 * @param Task         $task    Task.
	 * @param int          $user_id Who's asking (for `can_approve` and `can_request_changes`).
	 * @return array<string, mixed>
	 */
	public function shape( Step $step, ?StepRun $row, Task $task, int $user_id ): array {
		$rows    = null === $row ? array() : $this->rows( $step, $row, $task );
		$running = null !== $row && StepRun::IN_PROGRESS === $row->status;
		$out     = array();

		if ( array() === $rows ) {
			foreach ( (array) $step->reviewers as $reviewer ) {
				$out[] = array(
					'reviewer_key'        => (string) ( $reviewer['key'] ?? '' ),
					'name'                => (string) ( $reviewer['name'] ?? '' ),
					'assignee'            => $this->named( is_array( $reviewer['assignee'] ?? null ) ? $reviewer['assignee'] : array() ),
					'status'              => StepReview::PENDING,
					'rule_result'         => StepReview::RULE_APPLIES,
					'rule_reason'         => null,
					'decided_by'          => null,
					'decided_at'          => null,
					'comment_id'          => null,
					'can_approve'         => false,
					'can_request_changes' => false,
				);
			}
		}
		foreach ( $rows as $review ) {
			$acts  = $running && $this->may_act( $user_id, $review, $task );
			$out[] = array(
				'reviewer_key'        => $review->reviewer_key,
				'name'                => $review->name,
				'assignee'            => $this->named( $review->assignee ),
				'status'              => $review->status,
				'rule_result'         => $review->rule_result,
				'rule_reason'         => StepReview::RULE_SKIPPED === $review->rule_result ? $this->rule_reason( $step, $review, $task ) : null,
				'decided_by'          => self::person( $review->decided_by ),
				'decided_at'          => Dates::to_iso( $review->decided_at ),
				'comment_id'          => $review->comment_id,
				'can_approve'         => $acts && $this->is_open( $step, $rows, $review, $user_id, 'approve' ),
				'can_request_changes' => $acts && $this->is_open( $step, $rows, $review, $user_id, 'changes' ),
			);
		}

		return array(
			'step_id'                => $step->id,
			'step_run_id'            => $row?->id,
			'review_mode'            => $step->review_mode,
			'min_distinct_approvers' => $step->min_distinct_approvers,
			'distinct_approvers'     => ReviewerEvaluator::distinct_approvers( $rows ),
			'needs_second_person'    => ReviewerEvaluator::needs_second_person( $step->review_mode, $step->min_distinct_approvers, $rows ),
			'reviewers'              => $out,
		);
	}

	/**
	 * The `reviews` of the task's current step, or of the latest step with several reviewers
	 * that has run (so "Asked for changes" shows after the task went back to Draft); null when
	 * neither exists.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id Who's asking.
	 * @return array<string, mixed>|null
	 */
	public function task_reviews( Task $task, int $user_id ): ?array {
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) {
			return null;
		}

		$latest = $this->step_runs->latest_for_run( $run->id );
		$found  = null;
		foreach ( $this->workflows->steps( $run->workflow_version_id ) as $step ) {
			if ( ! $step->has_reviewers() ) {
				continue;
			}
			$row = $latest[ $step->id ] ?? null;
			if ( $step->id === $run->current_step_id ) {
				return $this->shape( $step, $row, $task, $user_id );
			}
			if ( null !== $row && ( null === $found || (string) $row->started_at >= (string) $found[1]->started_at ) ) {
				$found = array( $step, $row );
			}
		}

		return null === $found ? null : $this->shape( $found[0], $found[1], $task, $user_id );
	}

	/**
	 * `eorb_run_shape`: `reviews` on each step with several reviewers, and at the top level.
	 *
	 * @param array<string, mixed> $shape   Run shape.
	 * @param Task                 $task    Task.
	 * @param Run                  $run     Run.
	 * @param int                  $user_id Who's asking.
	 * @return array<string, mixed>
	 */
	public function run_shape( array $shape, Task $task, Run $run, int $user_id ): array {
		$steps  = array();
		$latest = $this->step_runs->latest_for_run( $run->id );
		foreach ( $this->workflows->steps( $run->workflow_version_id ) as $step ) {
			$steps[ $step->id ] = $step;
		}

		foreach ( is_array( $shape['steps'] ?? null ) ? $shape['steps'] : array() as $index => $entry ) {
			$step = is_array( $entry ) ? ( $steps[ (int) ( $entry['id'] ?? 0 ) ] ?? null ) : null;

			$shape['steps'][ $index ]['reviews'] = null === $step || ! $step->has_reviewers() ? null : $this->shape( $step, $latest[ $step->id ] ?? null, $task, $user_id );
		}
		$shape['reviews'] = $this->task_reviews( $task, $user_id );

		return $shape;
	}

	// Helpers.

	/**
	 * Why a row isn't needed by its rule ("Rule didn't match: Content type isn't Product
	 * claims"), for the Steps panel; null when no rule answers.
	 *
	 * @param Step       $step   The step.
	 * @param StepReview $review The row.
	 * @param Task       $task   The task.
	 */
	private function rule_reason( Step $step, StepReview $review, Task $task ): ?string {
		$reviewer = array();
		foreach ( (array) $step->reviewers as $definition ) {
			if ( is_array( $definition ) && ( $definition['key'] ?? null ) === $review->reviewer_key ) {
				$reviewer = $definition;
			}
		}

		/**
		 * Filters why a reviewer row isn't needed by its rule (EO-WF-037), checked against the
		 * task now. Rules on reviewers (M1-T116) answer here.
		 *
		 * @param string|null          $reason   Null.
		 * @param array<string, mixed> $reviewer The reviewer row `{key, name, assignee, condition}`.
		 * @param Step                 $step     The step.
		 * @param Task                 $task     The task.
		 */
		$reason = apply_filters( 'eorb_reviewer_rule_reason', null, $reviewer, $step, $task );

		return is_string( $reason ) && '' !== $reason ? $reason : null;
	}

	/**
	 * Announce a reviewer's decision.
	 *
	 * @param StepReview $review  The row as decided.
	 * @param StepRun    $row     The attempt.
	 * @param Task       $task    The task.
	 * @param int        $user_id Who decided.
	 */
	private function decided( StepReview $review, StepRun $row, Task $task, int $user_id ): void {
		/**
		 * Fires after a reviewer approves or asks for changes on a step with several reviewers
		 * (EO-WF-036).
		 *
		 * @param StepReview $review   The reviewer row (`approved` or `changes_requested`).
		 * @param StepRun    $step_run The step's attempt.
		 * @param Task       $task     The task.
		 * @param int        $user_id  Who decided.
		 */
		do_action( 'eorb_review_decided', $review, $row, $task, $user_id );
	}

	/**
	 * A row by key.
	 *
	 * @param array<int, StepReview> $rows Rows.
	 * @param string                 $key  Reviewer key.
	 */
	private function find( array $rows, string $key ): ?StepReview {
		foreach ( $rows as $row ) {
			if ( $row->reviewer_key === $key ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * A step of the run's version.
	 *
	 * @param Run $run     Run.
	 * @param int $step_id Step.
	 */
	private function step_of( Run $run, int $step_id ): ?Step {
		foreach ( $this->workflows->steps( $run->workflow_version_id ) as $step ) {
			if ( $step->id === $step_id ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * Forget the cached rows of an attempt (also after a rule adds a row, EO-WF-037).
	 *
	 * @param int $step_run_id Step run.
	 */
	public function forget( int $step_run_id ): void {
		unset( $this->cache[ $step_run_id ] );
	}

	/**
	 * The changes that put a row back to Waiting.
	 *
	 * @return array<string, null|string>
	 */
	private static function cleared(): array {
		return array(
			'status'       => StepReview::PENDING,
			'decided_by'   => null,
			'decided_at'   => null,
			'content_hash' => null,
		);
	}

	/**
	 * Refuse a row that has answered already.
	 *
	 * @param StepReview $row Row.
	 * @throws RestError `409 eorb_transition_invalid`.
	 */
	private static function fail_closed( StepReview $row ): never {
		$message = StepReview::NOT_NEEDED === $row->status
			? __( 'This reviewer isn\'t needed any more.', 'editorialorbit' )
			: __( 'This reviewer has already answered.', 'editorialorbit' );

		throw new RestError( 'eorb_transition_invalid', $message, 409 );
	}

	/**
	 * The linked post's content hash (R18), or null without a post.
	 *
	 * @param Task $task Task.
	 */
	private function content_hash( Task $task ): ?string {
		$post = null === $task->post_id ? null : get_post( $task->post_id );

		return $post instanceof WP_Post ? ApprovalResetWatcher::post_hash( $post ) : null;
	}

	/**
	 * An assignee with its display `name`.
	 *
	 * @param array<string, mixed> $assignee `{type, value}`.
	 * @return array<string, mixed>
	 */
	private function named( array $assignee ): array {
		$type  = (string) ( $assignee['type'] ?? '' );
		$value = $assignee['value'] ?? null;
		$name  = null;
		if ( 'user' === $type && is_numeric( $value ) ) {
			$user = get_userdata( (int) $value );
			$name = $user instanceof WP_User ? $user->display_name : null;
		} elseif ( 'team' === $type && is_numeric( $value ) ) {
			$name = $this->teams?->find( (int) $value )?->name;
		} elseif ( 'role' === $type && is_string( $value ) ) {
			$roles = wp_roles()->role_names;
			$name  = isset( $roles[ $value ] ) ? translate_user_role( $roles[ $value ] ) : null;
		}

		return array_merge( $assignee, array( 'name' => $name ) );
	}

	/**
	 * `{id, name, avatar}` of a user, `{id}` when the account is gone, or null.
	 *
	 * @param int|null $user_id User.
	 * @return array<string, mixed>|null
	 */
	private static function person( ?int $user_id ): ?array {
		if ( null === $user_id || $user_id <= 0 ) {
			return null;
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return array( 'id' => $user_id );
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
