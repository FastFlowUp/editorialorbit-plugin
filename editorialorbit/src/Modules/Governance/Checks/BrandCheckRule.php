<?php
/**
 * Checklist rule "Brand check run with no blocking issues" (EO-AI-004, EO-AI-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Checks;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\BaseRule;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the latest brand-voice check of the task: it fails when no check has run (TC-AI-004f),
 * when the last one didn't run, or when it found a `high` issue (TC-AI-004e). Only workflows
 * that add this rule are affected; the automatic check alone never blocks.
 */
final class BrandCheckRule extends BaseRule {

	public const KEY = 'brand_check';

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
		return __( 'Brand check run with no blocking issues', 'editorialorbit' );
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
		if ( null === $subject->task ) {
			return ChecklistOutcome::skipped();
		}
		$latest = null;
		foreach ( array_reverse( ( new CheckResultsRepository() )->all_for_task( $subject->task->id ) ) as $row ) {
			if ( 'brand_voice' === $row['check'] && in_array( $row['status'], array( 'ok', 'issues', 'failed' ), true ) ) {
				$latest = $row;
				break;
			}
		}
		if ( null === $latest ) {
			return ChecklistOutcome::fail( __( 'Run the brand check in the editor\'s AI panel.', 'editorialorbit' ) );
		}
		if ( 'failed' === $latest['status'] ) {
			return ChecklistOutcome::fail( __( 'The last brand check didn\'t run. Run it again.', 'editorialorbit' ) );
		}
		$blocking = array_filter(
			(array) ( $latest['result']['issues'] ?? array() ),
			static fn( $issue ): bool => is_array( $issue ) && 'high' === ( $issue['severity'] ?? '' )
		);

		return array() === $blocking
			? ChecklistOutcome::pass()
			: ChecklistOutcome::fail(
				sprintf(
					/* translators: %d: number of blocking issues. */
					_n( 'Fix %d blocking brand issue and run the check again.', 'Fix %d blocking brand issues and run the check again.', count( $blocking ), 'editorialorbit' ),
					count( $blocking )
				)
			);
	}
}
