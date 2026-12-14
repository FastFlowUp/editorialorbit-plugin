<?php
/**
 * Checklist rule "Featured image set" (EO-WF-015, R66).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;

defined( 'ABSPATH' ) || exit;

/**
 * Passes when the task (or the post) has a featured image.
 */
final class FeaturedImageRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'featured_image';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Featured image set', 'editorialorbit' );
	}

	/**
	 * Fixed on the Details tab (Featured image section, R66).
	 */
	public function fix(): string {
		return 'details';
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		return null !== $subject->featured_image_id && $subject->featured_image_id > 0
			? ChecklistOutcome::pass()
			: ChecklistOutcome::fail( __( 'Add a featured image.', 'editorialorbit' ) );
	}
}
