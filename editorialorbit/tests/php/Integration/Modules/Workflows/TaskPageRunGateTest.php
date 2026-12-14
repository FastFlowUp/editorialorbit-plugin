<?php
/**
 * The task page's one load call reports the Approval check like `GET /tasks/{id}/run`
 * (M1-T95, R51e).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Plugin;

/**
 * EO-WF-005, EO-WF-006 (Publish tab, header Schedule).
 */
final class TaskPageRunGateTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * After the 8 s undo window `include[]=run` shows the gate open, so the header offers
	 * Schedule; inside the window and before approval it stays locked.
	 *
	 * @covers TC-WF-005b
	 * @covers TC-WF-006
	 */
	public function test_include_run_opens_the_gate_after_the_undo_window(): void {
		$this->sign_in( 'administrator' );
		$id = $this->make_task( array( 'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + WEEK_IN_SECONDS ) ) );

		$before = $this->call( 'GET', '/tasks/' . $id, array( 'include' => array( 'run' ) ) )->get_data();
		$this->assertFalse( $before['run']['gate']['passed'] );
		$this->assertSame( array( 'approval_pending' ), $before['run']['gate']['reasons'] );

		$admin = get_current_user_id();
		$this->workflows()->submit( $this->task( $id ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'eorb_approver' ) ) );
		$approved = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assertSame( 200, $approved->get_status(), (string) wp_json_encode( $approved->get_data() ) );
		wp_set_current_user( $admin );
		$inside = $this->call( 'GET', '/tasks/' . $id, array( 'include' => array( 'run' ) ) )->get_data();
		$this->assertSame( 'approved', $inside['status'] );
		$this->assertFalse( $inside['run']['gate']['passed'], 'Undo is still possible.' );

		// Nine seconds later.
		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		foreach ( $this->workflows()->latest_step_runs( $run ) as $row ) {
			if ( null !== $row->completed_at && 'approved' === $row->status ) {
				Plugin::instance()->container()->get( StepRunRepository::class )->update( $row->id, array( 'completed_at' => gmdate( 'Y-m-d H:i:s', strtotime( $row->completed_at . ' UTC' ) - 9 ) ) );
			}
		}

		$after = $this->call( 'GET', '/tasks/' . $id, array( 'include' => array( 'run' ) ) )->get_data();
		$this->assertTrue( $after['run']['gate']['passed'] );
		$this->assertSame( 'passed', $after['run']['gate_state'] );

		// Schedule, then unschedule (the header's Schedule and More › Unschedule).
		$scheduled = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'scheduled' ) );
		$this->assertSame( 200, $scheduled->get_status(), (string) wp_json_encode( $scheduled->get_data() ) );
		$this->assertSame( 'scheduled', $scheduled->get_data()['status'] );
		$this->assertSame( 'future', $scheduled->get_data()['post_status'] );

		$back = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'approved' ) );
		$this->assertSame( 200, $back->get_status(), (string) wp_json_encode( $back->get_data() ) );
		$this->assertSame( 'approved', $back->get_data()['status'] );
	}
}
