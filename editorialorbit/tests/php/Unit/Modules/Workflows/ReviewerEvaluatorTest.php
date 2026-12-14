<?php
/**
 * When a step with several reviewers counts as approved (M1-T114).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Reviewers\ReviewerEvaluator;
use EditorialOrbit\Tests\Unit\TestCase;
use EditorialOrbit\Modules\Workflows\Reviewers\StepReview;

/**
 * "Everyone listed", "Any one of them" and "Two different people must approve" (EO-WF-036).
 *
 * @covers \EditorialOrbit\Modules\Workflows\Reviewers\ReviewerEvaluator
 * @covers TC-WF-036c
 * @covers TC-WF-036d
 * @covers TC-WF-036e
 */
final class ReviewerEvaluatorTest extends TestCase {

	public function test_everyone_listed_needs_every_row_that_applies(): void {
		$this->assertFalse( ReviewerEvaluator::rule_met( 'all', 1, array( self::row( 'legal', 'approved', 3 ), self::row( 'brand', 'pending' ) ) ) );
		$this->assertTrue( ReviewerEvaluator::rule_met( 'all', 1, array( self::row( 'legal', 'approved', 3 ), self::row( 'brand', 'approved', 4 ) ) ) );
		// A row whose own rule didn't match doesn't count (EO-WF-037).
		$this->assertTrue( ReviewerEvaluator::rule_met( 'all', 1, array( self::row( 'legal', 'approved', 3 ), self::row( 'brand', 'not_needed', null, 'skipped' ) ) ) );
		// An unknown rule applies (fail closed).
		$this->assertFalse( ReviewerEvaluator::rule_met( 'all', 1, array( self::row( 'legal', 'approved', 3 ), self::row( 'brand', 'pending', null, 'unknown' ) ) ) );
		$this->assertFalse( ReviewerEvaluator::rule_met( 'all', 1, array() ) );
	}

	public function test_any_one_of_them_needs_one_approval(): void {
		$this->assertFalse( ReviewerEvaluator::rule_met( 'any', 1, array( self::row( 'legal', 'pending' ), self::row( 'brand', 'pending' ) ) ) );
		$this->assertTrue( ReviewerEvaluator::rule_met( 'any', 1, array( self::row( 'legal', 'pending' ), self::row( 'brand', 'approved', 4 ) ) ) );
	}

	public function test_two_different_people(): void {
		$same = array( self::row( 'legal', 'approved', 3 ), self::row( 'brand', 'approved', 3 ) );
		$this->assertFalse( ReviewerEvaluator::rule_met( 'all', 2, $same ) );
		$this->assertTrue( ReviewerEvaluator::needs_second_person( 'all', 2, $same ) );
		$this->assertSame( 1, ReviewerEvaluator::distinct_approvers( $same ) );

		$two = array( self::row( 'legal', 'approved', 3 ), self::row( 'brand', 'approved', 4 ) );
		$this->assertTrue( ReviewerEvaluator::rule_met( 'all', 2, $two ) );
		$this->assertFalse( ReviewerEvaluator::needs_second_person( 'all', 2, $two ) );

		// "Any one of them" with two people waits for a second approval.
		$one = array( self::row( 'legal', 'approved', 3 ), self::row( 'brand', 'pending' ) );
		$this->assertFalse( ReviewerEvaluator::rule_met( 'any', 2, $one ) );
		$this->assertTrue( ReviewerEvaluator::needs_second_person( 'any', 2, $one ) );
	}

	public function test_without_rows_the_step_run_decides(): void {
		$evaluator = new ReviewerEvaluator();
		$step      = new Step( 2, 1, 1, 'review', 'Review', '', array(), false, array(), array(), true, null, 'after_start', false, array(), array( array( 'key' => 'legal' ) ) );

		$this->assertTrue( $step->has_reviewers() );
		$this->assertFalse( $evaluator->is_step_approved( $step, null ) );
		$this->assertFalse( $evaluator->is_step_approved( $step, self::step_run( 'in_progress' ) ) );
		$this->assertTrue( $evaluator->is_step_approved( $step, self::step_run( 'approved' ) ) );
	}

	/**
	 * A reviewer row.
	 *
	 * @param string   $key    Reviewer key.
	 * @param string   $status Status.
	 * @param int|null $by     Who decided.
	 * @param string   $rule   Rule result.
	 */
	private static function row( string $key, string $status, ?int $by = null, string $rule = 'applies' ): StepReview {
		return new StepReview( 1, 9, $key, ucfirst( $key ), array(), $status, $by, null === $by ? null : '2026-12-04 10:00:00', null, null, $rule );
	}

	/**
	 * A step run.
	 *
	 * @param string $status Status.
	 */
	private static function step_run( string $status ): StepRun {
		return new StepRun( 9, 1, 2, 5, 1, $status, null, null, null, null, null, null, null, false, 'ui' );
	}
}
