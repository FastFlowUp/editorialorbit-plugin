<?php
/**
 * Checklist rule "Excerpt or search description set" (EO-WF-015).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;

defined( 'ABSPATH' ) || exit;

/**
 * Passes when the excerpt or the search (meta) description has text.
 */
final class ExcerptRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'excerpt';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Excerpt or search description set', 'editorialorbit' );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		return '' !== trim( $subject->excerpt ) || '' !== trim( $subject->description )
			? ChecklistOutcome::pass()
			: ChecklistOutcome::fail( __( 'Add an excerpt or a search description.', 'editorialorbit' ) );
	}
}
