<?php
/**
 * The multi-step engine (M1-T41).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\MultiStepEngine;
use EditorialOrbit\Modules\Workflows\Builder\BuilderFeature;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Steps run top to bottom, any number of them, at least one approving.
 *
 * @covers \EditorialOrbit\Modules\Workflows\MultiStepEngine
 * @covers TC-WF-008
 * @covers TC-WF-008b
 * @covers TC-WF-012
 */
final class MultiStepEngineTest extends TestCase {

	public function test_validate_allows_many_steps_and_needs_an_approval(): void {
		$engine = new MultiStepEngine();

		$this->assertSame( 'multi', $engine->key() );
		$this->assertNull( $engine->validate( array( array( 'is_approval' => false ), array( 'is_approval' => false ), array( 'is_approval' => true ), array( 'is_approval' => true ) ) ) );
		$this->assertSame( 'eorb_workflow_needs_approval', $engine->validate( array( array( 'is_approval' => false ), array( 'is_approval' => false ), array( 'is_approval' => false ) ) ) );
		$this->assertSame( 'eorb_workflow_too_many_steps', $engine->validate( array() ) );
		$this->assertSame( 'eorb_workflow_too_many_steps', $engine->validate( array_fill( 0, MultiStepEngine::MAX_STEPS + 1, array( 'is_approval' => true ) ) ) );
	}

	public function test_next_step_follows_position_not_array_order(): void {
		$engine = new MultiStepEngine();
		$draft  = self::step( 1, 0, false );
		$edit   = self::step( 2, 1, false );
		$review = self::step( 3, 2, true );

		$steps = array( $review, $draft, $edit );
		$this->assertSame( $edit, $engine->next_step( $steps, $draft ) );
		$this->assertSame( $review, $engine->next_step( $steps, $edit ) );
		$this->assertNull( $engine->next_step( $steps, $review ) );
	}

	/**
	 * A skipped approval step counts as not approved: it doesn't hold the gate when another
	 * approval step is approved, and alone it never opens it (EO-WF-012).
	 *
	 * @covers TC-WF-012d
	 * @covers TC-WF-012e
	 */
	public function test_every_approval_step_must_be_approved_and_skipped_does_not_count(): void {
		$engine = new MultiStepEngine();
		$steps  = array( self::step( 1, 0, false ), self::step( 2, 1, true ), self::step( 3, 2, true ) );

		$this->assertFalse( $engine->is_approved( $steps, array( 2 => self::row( 2, StepRun::APPROVED ) ) ) );
		$this->assertTrue(
			$engine->is_approved(
				$steps,
				array(
					2 => self::row( 2, StepRun::APPROVED ),
					3 => self::row( 3, StepRun::SKIPPED ),
				)
			),
			'Skipped plus another approved approval step: the gate passes (TC-WF-012e).'
		);
		$this->assertFalse(
			$engine->is_approved(
				$steps,
				array(
					2 => self::row( 2, StepRun::SKIPPED ),
					3 => self::row( 3, StepRun::SKIPPED ),
				)
			),
			'Only skipped approval steps: the gate stays closed (TC-WF-012d).'
		);
		$this->assertFalse(
			$engine->is_approved(
				$steps,
				array(
					2 => self::row( 2, StepRun::SKIPPED ),
					3 => self::row( 3, StepRun::IN_PROGRESS ),
				)
			)
		);
		$this->assertTrue(
			$engine->is_approved(
				$steps,
				array(
					2 => self::row( 2, StepRun::APPROVED ),
					3 => self::row( 3, StepRun::APPROVED ),
				)
			)
		);
		$this->assertFalse( $engine->is_approved( array( self::step( 1, 0, false ) ), array() ) );
	}

	public function test_only_workflow_writes_are_checked(): void {
		$this->assertTrue( BuilderFeature::is_workflow_write( 'POST', '/editorialorbit/v1/workflows' ) );
		$this->assertTrue( BuilderFeature::is_workflow_write( 'put', '/editorialorbit/v1/workflows/(?P<id>\d+)' ) );
		$this->assertFalse( BuilderFeature::is_workflow_write( 'PATCH', '/editorialorbit/v1/workflows/(?P<id>\d+)' ) );
		$this->assertFalse( BuilderFeature::is_workflow_write( 'POST', '/editorialorbit/v1/workflows/(?P<id>\d+)/duplicate' ) );
		$this->assertFalse( BuilderFeature::is_workflow_write( 'GET', '/editorialorbit/v1/workflows' ) );
	}

	/**
	 * A step.
	 *
	 * @param int  $id          ID.
	 * @param int  $position    Position.
	 * @param bool $is_approval Approval step.
	 */
	private static function step( int $id, int $position, bool $is_approval ): Step {
		return new Step( $id, 1, $position, 'step_' . $id, 'Step ' . $id, '', array(), false, array(), array(), $is_approval, null, 'after_start', false );
	}

	/**
	 * A step run.
	 *
	 * @param int    $step_id Step.
	 * @param string $status  Status.
	 */
	private static function row( int $step_id, string $status ): StepRun {
		return new StepRun( $step_id * 10, 1, $step_id, 1, 1, $status, null, null, null, null, null, null, null, false, 'ui' );
	}
}
