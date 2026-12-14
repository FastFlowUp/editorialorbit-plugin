<?php
/**
 * When an approval step with several reviewers counts as approved (EO-WF-036, R54c).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Reviewers;

use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Templates\Step;

defined( 'ABSPATH' ) || exit;

/**
 * The rule of data-model.md §3.43: `review_mode = all` → every row that counts (its own rule didn't skip
 * it) is approved; `any` → at least one is; in both cases the approvals come from at least
 * `min_distinct_approvers` different people. The publish gate asks the same question through
 * MultiStepEngine::step_approved().
 */
class ReviewerEvaluator {

	/**
	 * Build the evaluator.
	 *
	 * @param StepReviewRepository|null $reviews Reviewer rows (null in unit tests: rule_met() only).
	 */
	public function __construct( private ?StepReviewRepository $reviews = null ) {}

	/**
	 * Whether the rule is met by these rows.
	 *
	 * @param string                 $mode         `all` or `any`.
	 * @param int                    $min_distinct 1 or 2.
	 * @param array<int, StepReview> $rows         The attempt's reviewer rows.
	 */
	public static function rule_met( string $mode, int $min_distinct, array $rows ): bool {
		$counting = array_values( array_filter( $rows, static fn( StepReview $row ): bool => $row->counts() ) );
		if ( array() === $counting ) {
			return false;
		}

		$approved = array_filter( $counting, static fn( StepReview $row ): bool => StepReview::APPROVED === $row->status );
		$met      = 'any' === $mode ? array() !== $approved : count( $approved ) === count( $counting );

		return $met && self::distinct_approvers( $rows ) >= max( 1, $min_distinct );
	}

	/**
	 * How many different people approved rows of the attempt.
	 *
	 * @param array<int, StepReview> $rows Rows.
	 */
	public static function distinct_approvers( array $rows ): int {
		$people = array();
		foreach ( $rows as $row ) {
			if ( StepReview::APPROVED === $row->status && null !== $row->decided_by ) {
				$people[ $row->decided_by ] = true;
			}
		}

		return count( $people );
	}

	/**
	 * Whether only a second person is missing: the rows alone would pass, but "Two different
	 * people must approve" isn't met yet ("Needs a second person", TC-WF-036e).
	 *
	 * @param string                 $mode         `all` or `any`.
	 * @param int                    $min_distinct 1 or 2.
	 * @param array<int, StepReview> $rows         Rows.
	 */
	public static function needs_second_person( string $mode, int $min_distinct, array $rows ): bool {
		return $min_distinct > 1 && self::rule_met( $mode, 1, $rows ) && ! self::rule_met( $mode, $min_distinct, $rows );
	}

	/**
	 * Whether an approval step's attempt counts as approved. A step without several reviewers
	 * goes by its step run; so does an attempt with no reviewer rows at all (approved before
	 * the rows existed, such as a run moved onto the step by "Apply to in-flight tasks").
	 *
	 * @param Step         $step Approval step.
	 * @param StepRun|null $row  Its latest attempt.
	 */
	public function is_step_approved( Step $step, ?StepRun $row ): bool {
		if ( null === $row || StepRun::APPROVED !== $row->status ) {
			return false;
		}
		if ( ! $step->has_reviewers() || null === $this->reviews ) {
			return true;
		}

		$rows = $this->reviews->for_step_run( $row->id );

		return array() === $rows || self::rule_met( $step->review_mode, $step->min_distinct_approvers, $rows );
	}
}
