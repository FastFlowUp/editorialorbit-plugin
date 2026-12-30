<?php
/**
 * The multi-step engine: any number of steps in order, at least one of them an approval step.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows;

use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Engine\WorkflowEngine;
use EditorialOrbit\Modules\Workflows\Reviewers\ReviewerEvaluator;
use EditorialOrbit\Modules\Workflows\Rules\StepRules;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Templates\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Swapped in for the fallback SingleStepEngine through `eorb_workflow_engine` (EO-WF-008, WF rule 4).
 *
 * Steps run top to bottom by position. Rules on steps (EO-WF-037, M1-T116) decide in
 * next_step(): a later step whose "Only when…" rule doesn't match the task is passed over
 * (RuleRunner has already recorded it as skipped by rule, so is_approved() reads it as
 * skipped); several reviewers (EO-WF-036, M1-T114) decide whether an approval step counts as
 * approved in step_approved().
 */
class MultiStepEngine implements WorkflowEngine {

	/**
	 * Most steps in one workflow.
	 */
	public const MAX_STEPS = 20;

	/**
	 * Build the engine.
	 *
	 * @param ReviewerEvaluator|null $reviewers Several reviewers (EO-WF-036); null: the step run alone decides.
	 * @param StepRules|null         $rules     Rules on steps (EO-WF-037); null: every step runs.
	 */
	public function __construct( private ?ReviewerEvaluator $reviewers = null, private ?StepRules $rules = null ) {}

	/**
	 * The engine's key.
	 */
	public function key(): string {
		return 'multi';
	}

	/**
	 * At least one step, at most MAX_STEPS, and at least one approval step.
	 *
	 * @param list<array<string, mixed>> $steps Step definitions.
	 */
	public function validate( array $steps ): ?string {
		if ( array() === $steps || count( $steps ) > self::MAX_STEPS ) {
			return 'eorb_workflow_too_many_steps';
		}

		foreach ( $steps as $step ) {
			if ( ! empty( $step['is_approval'] ) ) {
				return null;
			}
		}

		return 'eorb_workflow_needs_approval';
	}

	/**
	 * The next step by position whose rule applies to the task (a rule that can't be checked
	 * applies, fail closed). Without a task every step counts.
	 *
	 * @param array<int, Step> $steps   Steps in order.
	 * @param Step             $current Current step.
	 * @param Task|null        $task    The task.
	 */
	public function next_step( array $steps, Step $current, ?Task $task = null ): ?Step {
		$later = array_values( array_filter( $steps, static fn( Step $step ): bool => $step->position > $current->position ) );
		usort( $later, static fn( Step $a, Step $b ): int => $a->position <=> $b->position );

		foreach ( $later as $step ) {
			if ( null === $task || null === $this->rules || $this->rules->step_applies( $step, $task ) ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * Every approval step's latest attempt is approved or skipped, and at least one is
	 * approved. A skipped approval step counts as not approved (EO-WF-012): it doesn't hold
	 * the gate when another approval step passes, and alone it never opens it.
	 *
	 * @param array<int, Step>    $steps  Steps.
	 * @param array<int, StepRun> $latest Latest attempt by step ID.
	 */
	public function is_approved( array $steps, array $latest ): bool {
		$any = false;
		foreach ( $steps as $step ) {
			if ( ! $step->is_approval ) {
				continue;
			}
			$row = $latest[ $step->id ] ?? null;
			if ( null !== $row && StepRun::SKIPPED === $row->status ) {
				continue;
			}
			if ( ! $this->step_approved( $step, $row ) ) {
				return false;
			}
			$any = true;
		}

		return $any;
	}

	/**
	 * Whether one approval step counts as approved: its latest attempt is approved and, with
	 * several reviewers, their rule is met (ReviewerEvaluator, EO-WF-036), so the publish gate
	 * reads the reviewer rows too.
	 *
	 * @param Step         $step Approval step.
	 * @param StepRun|null $row  Its latest attempt.
	 */
	protected function step_approved( Step $step, ?StepRun $row ): bool {
		if ( null !== $this->reviewers ) {
			return $this->reviewers->is_step_approved( $step, $row );
		}

		return null !== $row && StepRun::APPROVED === $row->status;
	}
}
