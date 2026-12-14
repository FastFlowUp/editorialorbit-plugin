<?php
/**
 * The publish gate rule (M1-T33).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows\Gate;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Engine\SingleStepEngine;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Tests\Unit\TestCase;
use WP_Post;

/**
 * Every row of hooks.md §3.1.
 */
final class PublishGateTest extends TestCase {

	/**
	 * Gate state of the fake run, or null for no run.
	 *
	 * @var string|null
	 */
	private ?string $gate_state = Run::GATE_PASSED;

	/**
	 * Status of the approval step's latest attempt.
	 *
	 * @var string
	 */
	private string $approval = StepRun::APPROVED;

	/**
	 * Whether the user has `eorb_publish`.
	 *
	 * @var bool
	 */
	private bool $can_publish = true;

	protected function set_up(): void {
		parent::set_up();
		if ( ! class_exists( WP_Post::class ) ) {
			require_once dirname( __DIR__ ) . '/Fixtures/WpPost.php';
		}
		Functions\when( '__' )->returnArg();
		Functions\when( 'user_can' )->alias( fn( $user, string $cap ): bool => 'eorb_publish' === $cap && $this->can_publish );
		Functions\when( 'get_post_status' )->justReturn( 'draft' );
	}

	/**
	 * A gate whose collaborators describe one task with a two-step run.
	 */
	private function gate(): PublishGate {
		$linker = $this->createMock( PostLinker::class );
		$linker->method( 'is_gated' )->willReturnCallback( static fn( string $type ): bool => 'post' === $type );

		$tasks = $this->createMock( TaskRepository::class );
		$tasks->method( 'find_by_post' )->willReturn( $this->task() );

		$runs = $this->createMock( RunRepository::class );
		$runs->method( 'open_for_task' )->willReturn( null === $this->gate_state ? null : new Run( 9, 1, 1, 3, Run::ACTIVE, 2, $this->gate_state, null, null, null, null, null, null, '2026-12-01 00:00:00', null, null, null ) );

		$steps     = array(
			new Step( 1, 3, 0, 'draft', 'Draft', '', array( array( 'type' => 'author' ) ), false, array(), array(), false, null, 'after_start', false ),
			new Step( 2, 3, 1, 'approval', 'Approval', '', array(), false, array(), array(), true, null, 'after_start', false ),
		);
		$workflows = $this->createMock( WorkflowRepository::class );
		$workflows->method( 'steps' )->willReturn( $steps );

		$step_runs = $this->createMock( StepRunRepository::class );
		$step_runs->method( 'latest_for_run' )->willReturn(
			array(
				1 => new StepRun( 1, 9, 1, 1, 1, StepRun::COMPLETED, 3, null, null, null, null, null, 3, false, 'ui' ),
				2 => new StepRun( 2, 9, 2, 1, 1, $this->approval, null, 'eorb_approver', null, null, null, null, 4, false, 'ui' ),
			)
		);

		return new PublishGate( $linker, $tasks, $runs, $step_runs, $workflows, new SingleStepEngine() );
	}

	/**
	 * A task.
	 */
	private function task(): Task {
		return new Task( 1, 10, 'post', 'T', 'approved', null, null, 3, null, false, null, 9, false, false, false, 'ui', null, null, null, null, null, null, null, null, false, 0, 'auto', '2026-12-01 00:00:00', '2026-12-01 00:00:00' );
	}

	/**
	 * A post.
	 *
	 * @param string $type Post type.
	 */
	private static function post( string $type = 'post' ): WP_Post {
		return new WP_Post(
			(object) array(
				'ID'          => 10,
				'post_type'   => $type,
				'post_status' => 'draft',
				'post_author' => 3,
			)
		);
	}

	/**
	 * Every check row of hooks.md §3.1.
	 *
	 * @covers TC-WF-004
	 */
	public function test_each_check(): void {
		$result = $this->gate()->evaluate( self::post( 'page' ), 4, 'rest' );
		$this->assertTrue( $result->passed(), 'Not gated.' );
		$this->assertFalse( $result->applies );

		$this->assertTrue( $this->gate()->evaluate( self::post(), 4, 'rest', 'publish' )->passed(), 'Already published (WF rule 8).' );

		$this->assertTrue( $this->gate()->evaluate( self::post(), 4, 'rest' )->passed(), 'Approved, with eorb_publish.' );

		$this->gate_state = null;
		$this->assertSame( array( GateResult::APPROVAL_PENDING ), $this->gate()->evaluate( self::post(), 4, 'rest' )->reasons(), 'No run.' );

		$this->gate_state = Run::GATE_PENDING;
		$this->assertSame( array( GateResult::APPROVAL_PENDING ), $this->gate()->evaluate( self::post(), 4, 'rest' )->reasons(), 'Approval pending.' );

		$this->gate_state = Run::GATE_PASSED;
		$this->approval   = StepRun::SKIPPED;
		$this->assertSame( array( GateResult::APPROVAL_PENDING ), $this->gate()->evaluate( self::post(), 4, 'rest' )->reasons(), 'A skipped approval step doesn\'t count.' );

		$this->approval = StepRun::APPROVED;
		Filters\expectApplied( 'eorb_gate_check' )->andReturnUsing( static fn( GateResult $r ): GateResult => $r->with_reason( 'checklist:featured_image', 'Featured image set' ) );
		$blocked = $this->gate()->evaluate( self::post(), 4, 'rest' );
		$this->assertSame( array( 'checklist:featured_image' ), $blocked->reasons(), 'Blocking checklist rule.' );
		$this->assertSame( 'Featured image set', $blocked->message() );
	}

	/**
	 * Gate passed but no `eorb_publish`: `no_publish_cap`, its own message and error code.
	 *
	 * @covers TC-WF-004
	 */
	public function test_no_publish_capability(): void {
		$this->can_publish = false;
		$result            = $this->gate()->evaluate( self::post(), 4, 'ui' );

		$this->assertSame( array( GateResult::NO_PUBLISH_CAP ), $result->reasons() );
		$this->assertSame( 'eorb_no_publish_cap', $result->error_code() );
		$this->assertSame( 'You don\'t have permission to publish', $result->message() );

		$this->gate_state = Run::GATE_PENDING;
		$both             = $this->gate()->evaluate( self::post(), 4, 'ui' );
		$this->assertSame( 'eorb_publish_gate', $both->error_code() );
		$this->assertSame( 'Needs approval before publishing', $both->message() );
	}
}
