<?php
/**
 * Checklist rule "Focus keyword set" (EO-WF-015; compatibility.md Yoast SEO, Rank Math).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;

defined( 'ABSPATH' ) || exit;

/**
 * "SEO plugin focus keyword set": only available while Yoast SEO or Rank Math is active;
 * otherwise it's shown as not available and never blocks (TC-WF-015f).
 */
final class FocusKeywordRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'focus_keyword';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Focus keyword set', 'editorialorbit' );
	}

	/**
	 * Yoast SEO or Rank Math is active (detected like SeoSync, Yoast first).
	 */
	public function available(): bool {
		return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		return '' !== trim( $subject->focus_keyword )
			? ChecklistOutcome::pass()
			: ChecklistOutcome::fail( __( 'Add a focus keyword in the SEO panel.', 'editorialorbit' ) );
	}
}
