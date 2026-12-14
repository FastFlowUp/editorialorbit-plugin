<?php
/**
 * Checklist rule "Every image has alt text" (EO-WF-015).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;

defined( 'ABSPATH' ) || exit;

/**
 * Every image in the text has a description (TC-WF-015c: reason `checklist:alt_text`).
 */
final class ImageAltRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'alt_text';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Every image has alt text', 'editorialorbit' );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		$missing = count( array_filter( $subject->images(), static fn( array $image ): bool => '' === trim( $image['alt'] ) ) );
		if ( 0 === $missing ) {
			return ChecklistOutcome::pass();
		}

		/* translators: %d: number of images without a description. */
		return ChecklistOutcome::fail( sprintf( _n( '%d image has no description. People using screen readers can’t see it.', '%d images have no description. People using screen readers can’t see them.', $missing, 'editorialorbit' ), $missing ) );
	}
}
