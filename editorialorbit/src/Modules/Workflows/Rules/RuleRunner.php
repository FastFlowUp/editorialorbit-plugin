<?php
/**
 * What rules on steps and reviewers do to a running task (EO-WF-037, M1-T116).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Modules\Workflows\Reviewers\ReviewService;
use EditorialOrbit\Modules\Workflows\Reviewers\StepReview;
use EditorialOrbit\Modules\Workflows\Reviewers\StepReviewRepository;

defined( 'ABSPATH' ) || exit;

/**
 * - **Steps:** as a step finishes (completed, approved or skipped), every later step whose
 *   rule doesn't match the task, up to the next one that applies, is recorded as skipped
 *   (`eorb_step_runs.status = skipped`, `origin = rule`, `skipped_reason` "Rule didn't
 *   match: …") and logged as `step.skipped_by_rule`; MultiStepEngine::next_step() then passes
 *   over the same steps. A started step is never dropped. The first step always runs.
 * - **Reviewers:** a row whose rule doesn't match starts as "Not needed" (`rule_result =
 *   skipped`, logged as `step.skipped_by_rule`); its people aren't told the step started. When
 *   the task changes so that rule matches before the step completes, the row is added
 *   (Waiting), logged as `step.reviewer_added_by_rule`, and its people are told. A row that
 *   applied stays when the rule stops matching.
 *
 * WorkflowService and ReviewService are resolved when used (the engine needs StepRules while
 * WorkflowService is being built).
 */
class RuleRunner {

	/**
	 * `eorb_step_runs.origin` of a step skipped by its rule.
	 */
	public const ORIGIN = 'rule';

	/**
	 * Build the runner.
	 *
	 * @param StepRules            $rules     Rules.
	 * @param WorkflowRepository   $workflows Templates.
	 * @param RunRepository        $runs      Runs.
	 * @param StepRunRepository    $step_runs Step runs.
	 * @param StepReviewRepository $reviews   Reviewer rows.
	 * @param TaskRepository       $tasks     Tasks.
	 * @param ActivityLogger       $activity  Activity log.
	 * @param Container            $container The plugin container.
	 */
	public function __construct(
		private StepRules $rules,
		private WorkflowRepository $workflows,
		private RunRepository $runs,
		private StepRunRepository $step_runs,
		private StepReviewRepository $reviews,
		private TaskRepository $tasks,
		private ActivityLogger $activity,
		private Container $container
	) {}

	// Steps.

	/**
	 * Record the steps after a finished one that its run will pass over: from the next step
	 * on, each whose rule doesn't match, up to the first that applies.
	 *
	 * @param StepRun $finished The step run that just finished.
	 * @param Run     $run      Its run.
	 * @return int How many steps were skipped.
	 */
	public function skip_ahead( StepRun $finished, Run $run ): int {
		$task = $this->tasks->get( $run->task_id );
		if ( null === $task ) {
			return 0;
		}

		$steps = $this->workflows->steps( $run->workflow_version_id );
		usort( $steps, static fn( Step $a, Step $b ): int => $a->position <=> $b->position );
		$done = null;
		foreach ( $steps as $step ) {
			if ( $step->id === $finished->step_id ) {
				$done = $step;
			}
		}
		if ( null === $done ) {
			return 0;
		}

		$latest  = $this->step_runs->latest_for_run( $run->id );
		$skipped = 0;
		foreach ( $steps as $step ) {
			if ( $step->position <= $done->position ) {
				continue;
			}

			$outcome = $this->rules->step_outcome( $step, $task );
			$row     = $latest[ $step->id ] ?? null;
			if ( $outcome->applies_to_task() || ( null !== $row && StepRun::IN_PROGRESS === $row->status ) ) {
				break;
			}
			if ( null !== $row && StepRun::SKIPPED === $row->status ) {
				continue; // Already recorded.
			}

			$this->skip( $run, $step, $row, $task, $outcome->reason );
			++$skipped;
		}

		return $skipped;
	}

	/**
	 * Mark one step skipped by its rule: its waiting row, or a new attempt after an older one.
	 *
	 * @param Run          $run    Run.
	 * @param Step         $step   Step.
	 * @param StepRun|null $row    Its latest attempt.
	 * @param Task         $task   Task.
	 * @param string       $reason Why.
	 */
	private function skip( Run $run, Step $step, ?StepRun $row, Task $task, string $reason ): void {
		$now     = Dates::now_utc();
		$changes = array(
			'status'         => StepRun::SKIPPED,
			'completed_at'   => $now,
			'skipped_reason' => $reason,
			'origin'         => self::ORIGIN,
		);

		if ( null !== $row && StepRun::NOT_STARTED === $row->status ) {
			$this->step_runs->update( $row->id, $changes );
		} else {
			$this->step_runs->insert(
				$changes + array(
					'run_id'           => $run->id,
					'step_id'          => $step->id,
					'task_id'          => $task->id,
					'attempt'          => null === $row ? 1 : $row->attempt + 1,
					'assignee_id'      => $row?->assignee_id,
					'assignee_role'    => $row?->assignee_role,
					'assignee_team_id' => $row?->assignee_team_id,
				)
			);
		}

		$this->activity->log(
			'step.skipped_by_rule',
			'task',
			$task->id,
			array(
				'workflow_id' => $run->workflow_id,
				'source'      => ActivityLogger::detect_source(),
				'after'       => array(
					'step'     => $step->name,
					'step_key' => $step->step_key,
				),
				'meta'        => array( 'reason' => $reason ),
			)
		);
	}

	// Reviewers.

	/**
	 * `eorb_reviewer_rule_result`: a reviewer row's rule as the row is added to a running step.
	 * A row that isn't needed is logged with its reason.
	 *
	 * @param string               $result   Result so far.
	 * @param array<string, mixed> $reviewer `{key, name, assignee, condition}`.
	 * @param Step                 $step     The step.
	 * @param Task                 $task     The task.
	 */
	public function reviewer_result( string $result, array $reviewer, Step $step, Task $task ): string {
		$outcome = $this->rules->reviewer_outcome( $reviewer, $task );
		if ( RuleOutcome::APPLIES === $outcome->result ) {
			return $result;
		}

		if ( RuleOutcome::SKIPPED === $outcome->result ) {
			$this->activity->log(
				'step.skipped_by_rule',
				'task',
				$task->id,
				array(
					'source' => ActivityLogger::detect_source(),
					'after'  => array(
						'step'         => $step->name,
						'step_key'     => $step->step_key,
						'reviewer'     => (string) ( $reviewer['name'] ?? '' ),
						'reviewer_key' => (string) ( $reviewer['key'] ?? '' ),
					),
					'meta'   => array( 'reason' => $outcome->reason ),
				)
			);
		}

		return $outcome->result;
	}

	/**
	 * Why a reviewer row isn't needed, checked now: "Rule didn't match: …"; null when its rule
	 * matches now (the row is then added on the next change).
	 *
	 * @param array<string, mixed> $reviewer `{key, name, assignee, condition}`.
	 * @param Task                 $task     The task.
	 */
	public function reviewer_reason( array $reviewer, Task $task ): ?string {
		$outcome = $this->rules->reviewer_outcome( $reviewer, $task );

		return RuleOutcome::SKIPPED === $outcome->result ? $outcome->reason : null;
	}

	/**
	 * The task changed: a reviewer row of its open step that wasn't needed by its rule is
	 * added when the rule matches now; its people are told.
	 *
	 * @param Task   $task   Task.
	 * @param string $source Where the change came from.
	 * @return list<string> Reviewer keys added.
	 */
	public function recheck_reviewers( Task $task, string $source = '' ): array {
		$open = $this->open_step( $task );
		if ( null === $open ) {
			return array();
		}
		list( $run, $step, $row ) = $open;

		$definitions = array();
		foreach ( (array) $step->reviewers as $reviewer ) {
			if ( is_array( $reviewer ) ) {
				$definitions[ (string) ( $reviewer['key'] ?? '' ) ] = $reviewer;
			}
		}

		$added  = array();
		$notify = array();
		foreach ( $this->reviews->for_step_run( $row->id ) as $review ) {
			$reviewer = $definitions[ $review->reviewer_key ] ?? null;
			if ( null === $reviewer || StepReview::RULE_SKIPPED !== $review->rule_result || StepReview::NOT_NEEDED !== $review->status ) {
				continue;
			}

			$outcome = $this->rules->reviewer_outcome( $reviewer, $task );
			if ( ! $outcome->applies_to_task() ) {
				continue;
			}

			$this->reviews->update(
				$review->id,
				array(
					'status'      => StepReview::PENDING,
					'rule_result' => $outcome->result,
				)
			);
			$added[] = $review->reviewer_key;
			$notify  = array_merge( $notify, $this->people( $review->assignee, $task ) );

			$this->activity->log(
				'step.reviewer_added_by_rule',
				'task',
				$task->id,
				array(
					'workflow_id' => $run->workflow_id,
					'source'      => '' === $source ? ActivityLogger::detect_source() : $source,
					'after'       => array(
						'step'         => $step->name,
						'step_key'     => $step->step_key,
						'reviewer'     => $review->name,
						'reviewer_key' => $review->reviewer_key,
					),
				)
			);
		}

		if ( array() === $added ) {
			return $added;
		}

		$this->review_service()?->forget( $row->id );
		$workflows = $this->workflow_service();
		if ( null !== $workflows ) {
			$workflows->notify(
				'submitted_for_review',
				array_values( array_unique( $notify ) ),
				$task,
				array(
					'step'         => $step->name,
					'due'          => null === $row->due_at ? '' : (string) Dates::to_iso( $row->due_at ),
					'planned_date' => null === $task->planned_at ? '' : (string) Dates::to_iso( $task->planned_at ),
				),
				'' === $source ? ActivityLogger::detect_source() : $source
			);
		}

		return $added;
	}

	/**
	 * `eorb_notification_recipients`: when a step with several reviewers is announced, people
	 * who are only in rows that aren't needed by their rule aren't told.
	 *
	 * @param int[]                $ids     Recipients.
	 * @param string               $event   Event key.
	 * @param array<string, mixed> $context Context (`task_id`).
	 * @return list<int>
	 */
	public function recipients( array $ids, string $event, array $context ): array {
		if ( 'submitted_for_review' !== $event || array() === $ids ) {
			return $ids;
		}

		$task = $this->tasks->get( (int) ( $context['task_id'] ?? 0 ) );
		$open = null === $task ? null : $this->open_step( $task );
		if ( null === $task || null === $open ) {
			return $ids;
		}

		$asked   = array();
		$skipped = array();
		foreach ( $this->reviews->for_step_run( $open[2]->id ) as $review ) {
			if ( StepReview::RULE_SKIPPED === $review->rule_result ) {
				$skipped[] = $review;
			} else {
				$asked[] = $review;
			}
		}
		if ( array() === $skipped ) {
			return $ids;
		}

		$service = $this->review_service();
		if ( null === $service ) {
			return $ids;
		}

		$out = array();
		foreach ( $ids as $user_id ) {
			$in_asked   = array() !== array_filter( $asked, static fn( StepReview $review ): bool => $service->matches( (int) $user_id, $review->assignee, $task ) );
			$in_skipped = array() !== array_filter( $skipped, static fn( StepReview $review ): bool => $service->matches( (int) $user_id, $review->assignee, $task ) );
			if ( $in_asked || ! $in_skipped ) {
				$out[] = (int) $user_id;
			}
		}

		return $out;
	}

	// Run shape.

	/**
	 * `eorb_run_shape`: each step's run says whether a rule skipped it (`skipped_by_rule`).
	 *
	 * @param array<string, mixed> $shape Run shape.
	 * @param Run                  $run   Run.
	 * @return array<string, mixed>
	 */
	public function run_shape( array $shape, Run $run ): array {
		$latest = $this->step_runs->latest_for_run( $run->id );
		foreach ( is_array( $shape['steps'] ?? null ) ? $shape['steps'] : array() as $index => $entry ) {
			if ( ! is_array( $entry ) || ! is_array( $entry['run'] ?? null ) ) {
				continue;
			}
			$row = $latest[ (int) ( $entry['id'] ?? 0 ) ] ?? null;

			$shape['steps'][ $index ]['run']['skipped_by_rule'] = null !== $row && StepRun::SKIPPED === $row->status && self::ORIGIN === $row->origin;
		}

		return $shape;
	}

	// Helpers.

	/**
	 * The task's open run, its current step with several reviewers and that step's running
	 * attempt; null otherwise.
	 *
	 * @param Task $task Task.
	 * @return array{0: Run, 1: Step, 2: StepRun}|null
	 */
	private function open_step( Task $task ): ?array {
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run || null === $run->current_step_id ) {
			return null;
		}

		foreach ( $this->workflows->steps( $run->workflow_version_id ) as $step ) {
			if ( $step->id !== $run->current_step_id ) {
				continue;
			}
			$row = $this->step_runs->latest_for_run( $run->id )[ $step->id ] ?? null;

			return $step->has_reviewers() && null !== $row && StepRun::IN_PROGRESS === $row->status ? array( $run, $step, $row ) : null;
		}

		return null;
	}

	/**
	 * The people of one reviewer row who can approve.
	 *
	 * @param array<string, mixed> $assignee `{type, value}`.
	 * @param Task                 $task     Task.
	 * @return list<int>
	 */
	private function people( array $assignee, Task $task ): array {
		$type  = (string) ( $assignee['type'] ?? '' );
		$value = $assignee['value'] ?? null;
		$ids   = array();

		if ( 'user' === $type && is_numeric( $value ) ) {
			$ids = array( (int) $value );
		} elseif ( 'author' === $type ) {
			$ids = array( $task->created_by );
		} elseif ( 'team' === $type && is_numeric( $value ) && $this->container->has( TeamRepository::class ) ) {
			$ids = $this->container->get( TeamRepository::class )->member_ids( (int) $value );
		} elseif ( 'role' === $type && is_string( $value ) ) {
			$ids = array_map(
				'intval',
				get_users(
					array(
						'role'   => $value,
						'fields' => 'ID',
					)
				)
			);
		}

		return array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 && user_can( $id, 'eorb_approve' ) ) );
	}

	/**
	 * The workflow service, when the Workflows module is on.
	 */
	private function workflow_service(): ?WorkflowService {
		return $this->container->has( WorkflowService::class ) ? $this->container->get( WorkflowService::class ) : null;
	}

	/**
	 * The reviewer service.
	 */
	private function review_service(): ?ReviewService {
		return $this->container->has( ReviewService::class ) ? $this->container->get( ReviewService::class ) : null;
	}
}
