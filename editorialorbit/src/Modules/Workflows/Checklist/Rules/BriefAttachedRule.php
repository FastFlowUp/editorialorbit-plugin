<?php
/**
 * Checklist rule "Brief attached" (EO-WF-015, EO-BRF).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;

defined( 'ABSPATH' ) || exit;

/**
 * Passes when the task has a brief (`eorb_tasks.has_brief`).
 */
final class BriefAttachedRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'brief_attached';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Brief attached', 'editorialorbit' );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		return $subject->has_brief()
			? ChecklistOutcome::pass()
			: ChecklistOutcome::fail( __( 'Write a brief for this task.', 'editorialorbit' ) );
	}
}
