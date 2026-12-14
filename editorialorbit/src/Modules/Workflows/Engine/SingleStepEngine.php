<?php
/**
 * The Free engine: one linear workflow with exactly one approval step (R7).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Engine;

use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Templates\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Steps run in order. Free can't add steps: a workflow is a Draft step and one approval step.
 */
class SingleStepEngine implements WorkflowEngine {

	/**
	 * The engine's key.
	 */
	public function key(): string {
		return 'single';
	}

	/**
	 * Free: at most two steps, exactly one of them an approval step (EO-WF-001, WF rule 4).
	 *
	 * @param list<array<string, mixed>> $steps Step definitions.
	 */
	public function validate( array $steps ): ?string {
		$approvals = count( array_filter( $steps, static fn( array $step ): bool => ! empty( $step['is_approval'] ) ) );

		if ( 0 === $approvals ) {
			return 'eorb_workflow_needs_approval';
		}

		return count( $steps ) > 2 || $approvals > 1 ? 'eorb_free_single_step' : null;
	}

	/**
	 * The next step by position.
	 *
	 * @param array<int, Step> $steps   Steps in order.
	 * @param Step             $current Current step.
	 * @param Task|null        $task    The task (Free has no rules on steps).
	 */
	public function next_step( array $steps, Step $current, ?Task $task = null ): ?Step {
		foreach ( $steps as $step ) {
			if ( $step->position > $current->position ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * Every approval step's latest attempt is `approved`.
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
			$any = true;
			if ( ! isset( $latest[ $step->id ] ) || StepRun::APPROVED !== $latest[ $step->id ]->status ) {
				return false;
			}
		}

		return $any;
	}
}
