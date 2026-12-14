<?php
/**
 * Checklist rule "Required disclosures present" (EO-SET-018, EO-WF-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\BaseRule;

defined( 'ABSPATH' ) || exit;

/**
 * Passes when every "Check it's in the post" rule that applies to the task has its note in
 * the title, text or excerpt. "Add it for me" notes are added on publish, so they pass.
 * Advisory unless the workflow sets it to blocking.
 */
final class RequiredDisclosuresRule extends BaseRule {

	/**
	 * Build it.
	 *
	 * @param DisclosureRules $rules Rules.
	 */
	public function __construct( private DisclosureRules $rules ) {}

	/**
	 * Key.
	 */
	public function key(): string {
		return 'required_disclosures';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Required disclosures present', 'editorialorbit' );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		unset( $args );
		if ( null === $subject->task ) {
			return ChecklistOutcome::pass();
		}
		$text    = self::text( $subject );
		$missing = array();
		foreach ( $this->rules->status( $subject->task, $text ) as $status ) {
			if ( ! $status['present'] ) {
				$missing[] = $status['name'];
			}
		}
		if ( array() === $missing ) {
			return ChecklistOutcome::pass();
		}

		return ChecklistOutcome::fail(
			sprintf(
				/* translators: %s: comma-separated disclosure names, e.g. "Sponsored note". */
				_n( 'Add the %s.', 'Add these notes: %s.', count( $missing ), 'editorialorbit' ),
				implode( ', ', $missing )
			)
		);
	}

	/**
	 * The text a disclosure is looked for in.
	 *
	 * @param ChecklistSubject $subject Subject.
	 */
	public static function text( ChecklistSubject $subject ): string {
		$body = null !== $subject->doc ? DocText::of( $subject->doc ) : wp_strip_all_tags( (string) $subject->html );

		return $subject->title . "\n" . $body . "\n" . $subject->excerpt;
	}
}
