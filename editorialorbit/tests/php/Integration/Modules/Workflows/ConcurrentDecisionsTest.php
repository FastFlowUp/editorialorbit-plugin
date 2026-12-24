<?php
/**
 * Racing writes: a double-clicked approve and two edits from the same version (M1-T58).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Plugin;

/**
 * Another request writes between this request's check and its write: the late write gets a
 * 409 and nothing is logged or queued twice (strategy §6 "Concurrency").
 */
final class ConcurrentDecisionsTest extends WorkflowsTestCase {

	public function tear_down(): void {
		remove_all_filters( 'eorb_approval_completes_step' );
		parent::tear_down();
	}

	/**
	 * Step-run statuses of a task's approval steps.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function approved_rows( int $task_id ): array {
		return array_values( array_filter( $this->step_states( $task_id ), static fn( string $state ): bool => str_starts_with( $state, StepRun::APPROVED . '#' ) ) );
	}

	/**
	 * The approval step is decided by another request after this one read it: this approve
	 * answers 409 and logs no second `step.approved`.
	 *
	 * @covers TC-WF-003m
	 */
	public function test_a_second_approve_of_the_same_step_is_refused(): void {
		$this->sign_in( 'administrator' );
		$task_id = $this->make_task();
		$this->workflows()->submit( $this->task( $task_id ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'eorb_approver' ) ) );

		// The other request: approves the same step run just before this one writes.
		add_filter(
			'eorb_approval_completes_step',
			static function ( $completes, StepRun $row ) {
				Plugin::instance()->container()->get( StepRunRepository::class )->update( $row->id, array( 'status' => StepRun::APPROVED ) );
				return $completes;
			},
			10,
			2
		);

		try {
			$this->workflows()->approve( $this->task( $task_id ) );
			$this->fail( 'The late approve must be refused.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_transition_invalid', $error->error_code() );
			$this->assertSame( 409, $error->status() );
		}

		$this->assertNotContains( 'step.approved', $this->actions( $task_id ) );
		$this->assertCount( 1, $this->approved_rows( $task_id ) );
	}

	/**
	 * Two edits made from the same `updated_at`: the second, whose check passed before the
	 * first wrote, is refused with `409 eorb_conflict` instead of overwriting it.
	 *
	 * @covers TC-PLAN-003l
	 */
	public function test_two_edits_from_one_version_dont_overwrite_each_other(): void {
		$this->sign_in( 'administrator' );
		$task_id    = $this->make_task( array( 'create_post' => false ) );
		$repository = Plugin::instance()->container()->get( TaskRepository::class );
		$stale      = $this->task( $task_id );
		// Future dates: a past `planned_at` asks for confirmation first (eorb_confirm_required).
		$first  = gmdate( 'Y-m-d 10:00:00', time() + 30 * DAY_IN_SECONDS );
		$second = gmdate( 'Y-m-d\T10:00:00\Z', time() + 29 * DAY_IN_SECONDS );

		// The first edit lands (a second later, so `updated_at` moves on).
		$repository->update(
			$task_id,
			array(
				'planned_at' => $first,
				'updated_at' => gmdate( 'Y-m-d H:i:s', strtotime( $stale->updated_at . ' UTC' ) + 1 ),
			)
		);

		// The second edit still holds the task as it was when its check ran.
		try {
			$this->service()->update(
				$stale,
				array(
					'planned_at'          => $second,
					'expected_updated_at' => $stale->updated_at,
				)
			);
			$this->fail( 'The second edit must be refused.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_conflict', $error->error_code() );
			$this->assertSame( 409, $error->status() );
		}

		$repository->forget();
		$this->assertSame( $first, $repository->get( $task_id )?->planned_at );
	}
}
