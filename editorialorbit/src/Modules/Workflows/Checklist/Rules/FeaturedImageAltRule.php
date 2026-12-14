<?php
/**
 * Checklist rule "Featured image has alt text" (EO-WF-015, EO-WF-039, R66).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;

defined( 'ABSPATH' ) || exit;

/**
 * Passes when there is no featured image or it has alt text (data-model.md §3.5); combine it
 * with "Featured image set" to require both.
 */
final class FeaturedImageAltRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'featured_image_alt';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Featured image has alt text', 'editorialorbit' );
	}

	/**
	 * Fixed on the Details tab.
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
		if ( null === $subject->featured_image_id || $subject->featured_image_id <= 0 || '' !== trim( $subject->featured_image_alt ) ) {
			return ChecklistOutcome::pass();
		}

		return ChecklistOutcome::fail( __( 'Describe the featured image for people using screen readers.', 'editorialorbit' ) );
	}
}
