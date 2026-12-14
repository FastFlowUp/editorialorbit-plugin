<?php
/**
 * Whether a step or a reviewer row applies to a task (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Templates\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only, so MultiStepEngine can ask it without side effects (the Run route asks
 * next_step() too). The rule comes from the step of the run's own workflow version, so a
 * running task keeps the rules it started with (EO-WF-009).
 */
class StepRules {

	/**
	 * Build the service.
	 *
	 * @param ConditionEvaluator $evaluator The evaluator.
	 * @param TaskFactsReader    $facts     Reads the task.
	 */
	public function __construct( private ConditionEvaluator $evaluator, private TaskFactsReader $facts ) {}

	/**
	 * A step's own rule against the task now.
	 *
	 * @param Step $step Step.
	 * @param Task $task Task.
	 */
	public function step_outcome( Step $step, Task $task ): RuleOutcome {
		if ( null === $step->condition ) {
			return RuleOutcome::applies();
		}

		return $this->evaluator->evaluate( $step->condition, $this->facts->read( $task ) );
	}

	/**
	 * A reviewer row's rule against the task now.
	 *
	 * @param array<string, mixed> $reviewer `{key, name, assignee, condition}`.
	 * @param Task                 $task     Task.
	 */
	public function reviewer_outcome( array $reviewer, Task $task ): RuleOutcome {
		$condition = $reviewer['condition'] ?? null;
		if ( null === $condition || array() === $condition ) {
			return RuleOutcome::applies();
		}

		return $this->evaluator->evaluate( $condition, $this->facts->read( $task ) );
	}

	/**
	 * Whether the run takes the step (its rule matches, or can't be checked).
	 *
	 * @param Step $step Step.
	 * @param Task $task Task.
	 */
	public function step_applies( Step $step, Task $task ): bool {
		return $this->step_outcome( $step, $task )->applies_to_task();
	}

	/**
	 * The evaluator (for Settings warnings).
	 */
	public function evaluator(): ConditionEvaluator {
		return $this->evaluator;
	}
}
