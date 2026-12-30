<?php
/**
 * The contract for running workflow steps (overview.md §2: Free owns the contract).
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
 * SingleStepEngine is the fallback; MultiStepExtension swaps in MultiStepEngine through
 * `eorb_workflow_engine`.
 */
interface WorkflowEngine {

	/**
	 * The engine's key (`single` or `multi`).
	 */
	public function key(): string;

	/**
	 * Whether a set of step definitions may be saved with this engine.
	 *
	 * @param list<array<string, mixed>> $steps Step definitions.
	 * @return string|null Null when allowed, else the refusal code (`eorb_free_single_step`, `eorb_workflow_needs_approval`).
	 */
	public function validate( array $steps ): ?string;

	/**
	 * The step that follows one, or null after the last. With the task, a module passes over steps
	 * whose "Only when…" rule doesn't match it (EO-WF-037); the caller's listeners have already
	 * recorded them as skipped.
	 *
	 * @param array<int, Step> $steps   The version's steps, in order.
	 * @param Step             $current The step just finished.
	 * @param Task|null        $task    The task the run belongs to.
	 */
	public function next_step( array $steps, Step $current, ?Task $task = null ): ?Step;

	/**
	 * Whether every approval step of the run is approved in its latest attempt. A skipped
	 * approval step doesn't count as approved (EO-WF-012).
	 *
	 * @param array<int, Step>    $steps  The version's steps.
	 * @param array<int, StepRun> $latest Latest attempt by step ID.
	 */
	public function is_approved( array $steps, array $latest ): bool;
}
