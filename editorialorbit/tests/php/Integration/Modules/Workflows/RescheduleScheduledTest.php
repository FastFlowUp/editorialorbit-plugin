<?php
/**
 * Moving a Scheduled task re-runs the approval check (EO-PLAN-003 AC2, EO-WF-006).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

/**
 * TC-PLAN-003c, TC-PLAN-003d, TC-PLAN-003e.
 */
final class RescheduleScheduledTest extends WorkflowsTestCase {

	/**
	 * An approved task scheduled by an editor: [task ID, post ID, editor ID, owner ID].
	 *
	 * @param string $owner_role Role of the person who creates (and can edit) the task.
	 * @return array{0: int, 1: int, 2: int, 3: int}
	 */
	private function scheduled_task( string $owner_role ): array {
		$owner = $this->sign_in( $owner_role );
		$id    = $this->make_task( array( 'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + WEEK_IN_SECONDS ) ) );
		$this->approve( $id );

		$editor = $this->sign_in( 'editor' );
		$done   = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'scheduled' ) );
		$this->assertSame( 200, $done->get_status(), (string) wp_json_encode( $done->get_data() ) );
		$post_id = (int) $this->task( $id )->post_id;
		$this->assertSame( 'future', get_post_status( $post_id ) );

		return array( $id, $post_id, $editor, $owner );
	}

	/**
	 * Two weeks from now, as the PATCH body and as the stored UTC value.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function new_date(): array {
		$time = strtotime( gmdate( 'Y-m-d 09:00:00', time() + 2 * WEEK_IN_SECONDS ) . ' UTC' );

		return array( gmdate( 'Y-m-d\TH:i:s\Z', $time ), gmdate( 'Y-m-d H:i:s', $time ) );
	}

	/**
	 * Editor with `eorb_publish`, approval still good: the post moves, the task stays Scheduled.
	 *
	 * @covers TC-PLAN-003c
	 */
	public function test_a_publisher_moves_a_scheduled_task_and_it_stays_scheduled(): void {
		list( $id, $post_id, $editor ) = $this->scheduled_task( 'editor' );
		wp_set_current_user( $editor );
		list( $iso, $gmt ) = self::new_date();

		$moved = $this->call( 'PATCH', '/tasks/' . $id, array( 'planned_at' => $iso ) );

		$this->assertSame( 200, $moved->get_status(), (string) wp_json_encode( $moved->get_data() ) );
		$this->assertSame( 'scheduled', $moved->get_data()['status'] );
		$this->assertArrayNotHasKey( 'gate_refused', $moved->get_data() );
		$this->assertSame( 'future', get_post_status( $post_id ) );
		$this->assertSame( $gmt, get_post( $post_id )?->post_date_gmt );
	}

	/**
	 * Author without `eorb_publish`: the date and the post's date move, the task leaves
	 * Scheduled (its approval stands, so Approved) and the response reports the refusal.
	 *
	 * @covers TC-PLAN-003d
	 */
	public function test_someone_who_cannot_publish_moves_it_out_of_scheduled(): void {
		list( $id, $post_id, , $author ) = $this->scheduled_task( 'author' );
		wp_set_current_user( $author );
		$this->assertFalse( current_user_can( 'eorb_publish' ) );
		$this->assertTrue( current_user_can( 'eorb_edit_task', $id ) );
		list( $iso, $gmt ) = self::new_date();

		$moved = $this->call( 'PATCH', '/tasks/' . $id, array( 'planned_at' => $iso ) );

		$this->assertSame( 200, $moved->get_status(), (string) wp_json_encode( $moved->get_data() ) );
		$data = $moved->get_data();
		$this->assertSame( 'approved', $data['status'] );
		$this->assertSame( 'eorb_publish_gate', $data['gate_refused']['code'] );
		$this->assertSame( array( 'no_publish_cap' ), $data['gate_refused']['reasons'] );
		$this->assertSame( 'Needs approval before publishing', $data['gate_refused']['message'] );
		$this->assertSame( $gmt, $this->task( $id )->planned_at );
		$this->assertNotSame( 'future', get_post_status( $post_id ) );
		$this->assertSame( $gmt, get_post( $post_id )?->post_date_gmt );

		$refused = $this->gate_entries( 'gate.refused' );
		$this->assertNotEmpty( $refused );
		$this->assertContains( 'no_publish_cap', (array) end( $refused )['reasons'] );
	}

	/**
	 * Approval reset after scheduling: even a publisher's move is refused with the reasons,
	 * and nothing changes.
	 *
	 * @covers TC-PLAN-003e
	 */
	public function test_a_move_after_the_approval_was_reset_is_refused(): void {
		list( $id, $post_id, $editor ) = $this->scheduled_task( 'editor' );
		wp_set_current_user( $editor );
		$before = $this->task( $id )->planned_at;
		$run    = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->workflows()->reset_approval( $this->task( $id ), 'content_edited' );
		// The reset itself may take the post out of Scheduled; put it back as the case describes.
		$this->repository()->update( $id, array( 'status' => 'scheduled' ) );
		$this->repository()->forget();
		list( $iso ) = self::new_date();

		$refused = $this->call( 'PATCH', '/tasks/' . $id, array( 'planned_at' => $iso ) );

		$this->assertSame( 403, $refused->get_status(), (string) wp_json_encode( $refused->get_data() ) );
		$this->assertSame( 'eorb_publish_gate', $refused->get_data()['code'] );
		$this->assertContains( 'approval_pending', (array) ( $refused->get_data()['data']['reasons'] ?? array() ) );
		$this->repository()->forget();
		$this->assertSame( $before, $this->task( $id )->planned_at );
	}
}
