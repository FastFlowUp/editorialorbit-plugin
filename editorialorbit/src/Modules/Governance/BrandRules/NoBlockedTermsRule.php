<?php
/**
 * Checklist rule "No blocked terms" (EO-SET-015, EO-WF-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules;

use EditorialOrbit\Modules\Governance\Disclosures\DocText;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\BaseRule;

defined( 'ABSPATH' ) || exit;

/**
 * Fails while the title, body, excerpt or search description has a blocked term. Blocked
 * terms only warn unless a workflow sets this rule to blocking (TC-SET-015e).
 */
final class NoBlockedTermsRule extends BaseRule {

	public const KEY = 'no_blocked_terms';

	/**
	 * Key.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'No blocked terms', 'editorialorbit' );
	}

	/**
	 * Fix in the Write tab.
	 */
	public function fix(): string {
		return 'write';
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		$terms = ( new BrandTermsRepository() )->all( BrandTermsRepository::BLOCKED );
		if ( array() === $terms ) {
			return ChecklistOutcome::pass();
		}
		$fields = array(
			'title'           => $subject->title,
			'body'            => is_array( $subject->doc ) ? DocText::of( $subject->doc ) : wp_strip_all_tags( (string) $subject->html ),
			'excerpt'         => $subject->excerpt,
			'seo_description' => $subject->description,
		);
		$lines  = TermMatcher::summarise( TermMatcher::find( $fields, $terms ) );
		if ( array() === $lines ) {
			return ChecklistOutcome::pass();
		}

		return ChecklistOutcome::fail(
			sprintf(
				/* translators: %s: comma-separated blocked words. */
				_n( 'Remove the blocked term: %s.', 'Remove the blocked terms: %s.', count( $lines ), 'editorialorbit' ),
				implode( ', ', array_map( static fn( array $line ): string => '"' . $line['quote'] . '"', $lines ) )
			)
		);
	}
}
