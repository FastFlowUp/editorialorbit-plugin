<?php
/**
 * The Calendar's dates through the tasks routes (M1-T26, M1-T27, M1-T67): range and
 * Scheduled-mode queries, the tray, and moving dates with `PATCH /tasks/{id}`.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Workflows\Gate\GateGuard;

/**
 * EO-PLAN-001, EO-PLAN-003, EO-PLAN-009, EO-PLAN-040.
 */
final class CalendarDatesTest extends PlanTestCase {

	/**
	 * Put a task in Scheduled with its post scheduled for the planned date.
	 *
	 * @param int    $task_id Task ID.
	 * @param string $gmt     UTC date `Y-m-d H:i:s`.
	 */
	private function schedule( int $task_id, string $gmt ): int {
		$task    = $this->repository()->get( $task_id );
		$post_id = (int) $task?->post_id;
		$this->repository()->update(
			$task_id,
			array(
				'status'          => 'scheduled',
				'planned_at'      => $gmt,
				'planned_all_day' => 0,
			)
		);
		GateGuard::allow(
			$post_id,
			static fn() => wp_update_post(
				array(
					'ID'            => $post_id,
					'post_status'   => 'future',
					'post_date'     => get_date_from_gmt( $gmt ),
					'post_date_gmt' => $gmt,
					'edit_date'     => true,
				)
			)
		);
		$this->repository()->forget();

		return $post_id;
	}

	/**
	 * Mark a task Published on a date.
	 *
	 * @param int    $task_id Task ID.
	 * @param string $gmt     UTC publish date.
	 */
	private function publish( int $task_id, string $gmt ): void {
		$this->repository()->update(
			$task_id,
			array(
				'status'       => 'published',
				'published_at' => $gmt,
			)
		);
		$this->repository()->forget();
	}

	/**
	 * IDs returned by `GET /tasks`.
	 *
	 * @param array<string, mixed> $params Query.
	 * @return list<int>
	 */
	private function ids( array $params ): array {
		$response = $this->call( 'GET', '/tasks', $params + array( 'per_page' => 500 ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$ids = array_map( static fn( array $task ): int => (int) $task['id'], $response->get_data() );
		sort( $ids );

		return $ids;
	}

	/**
	 * Planning shows planned dates; Scheduled only Scheduled and Published tasks, on their
	 * publish date (the shape carries `published_at`); the tray is the undated tasks.
	 *
	 * @covers TC-PLAN-040
	 * @covers TC-PLAN-009
	 */
	public function test_planning_scheduled_and_tray_queries(): void {
		$this->sign_in( 'administrator' );
		$planned   = $this->make_task( array( 'planned_at' => '2031-01-10T09:00:00Z' ) );
		$scheduled = $this->make_task( array( 'planned_at' => '2031-01-12T09:00:00Z' ) );
		$this->schedule( $scheduled, '2031-01-12 09:00:00' );
		$published = $this->make_task( array( 'planned_at' => '2030-12-30T09:00:00Z' ) );
		$this->publish( $published, '2031-01-03 10:00:00' );
		$undated = $this->make_task( array( 'create_post' => false ) );

		$range = array(
			'start' => '2031-01-01T00:00:00Z',
			'end'   => '2031-01-31T23:59:59Z',
		);

		$this->assertSame( array( $planned, $scheduled ), $this->ids( $range ) );
		$this->assertSame( array( $scheduled, $published ), $this->ids( $range + array( 'scheduled_mode' => 1 ) ) );
		$this->assertContains( $undated, $this->ids( array( 'unscheduled' => 1 ) ) );
		$this->assertNotContains( $planned, $this->ids( array( 'unscheduled' => 1 ) ) );

		$shape = $this->call( 'GET', '/tasks/' . $published )->get_data();
		$this->assertSame( '2031-01-03T10:00:00+00:00', $shape['published_at'] );
		$this->assertNull( $this->call( 'GET', '/tasks/' . $planned )->get_data()['published_at'] );
	}

	/**
	 * A drop changes the planned date and logs one `task.rescheduled` with both dates.
	 *
	 * @covers TC-PLAN-003b
	 */
	public function test_reschedule_is_logged_with_both_dates(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task( array( 'planned_at' => '2031-01-10T14:00:00Z' ) );

		$response = $this->call( 'PATCH', '/tasks/' . $task, array( 'planned_at' => '2031-01-12T14:00:00Z' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( '2031-01-12T14:00:00+00:00', $response->get_data()['planned_at'] );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT before_value, after_value, source FROM %i WHERE task_id = %d AND action = %s', $wpdb->prefix . 'eorb_activity', $task, 'task.rescheduled' ), ARRAY_A );
		$this->assertCount( 1, $rows );
		$this->assertStringContainsString( '2031-01-10 14:00:00', (string) $rows[0]['before_value'] );
		$this->assertStringContainsString( '2031-01-12 14:00:00', (string) $rows[0]['after_value'] );
	}

	/**
	 * Moving a Scheduled task moves its post's publish date and keeps it Scheduled.
	 *
	 * @covers TC-PLAN-003c
	 * @covers TC-PLAN-040b
	 */
	public function test_moving_a_scheduled_task_moves_the_post(): void {
		$this->sign_in( 'administrator' );
		$task    = $this->make_task( array( 'planned_at' => '2031-01-10T09:00:00Z' ) );
		$post_id = $this->schedule( $task, '2031-01-10 09:00:00' );

		$response = $this->call( 'PATCH', '/tasks/' . $task, array( 'planned_at' => '2031-01-12T09:00:00Z' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 'scheduled', $data['status'] );
		$this->assertSame( '2031-01-12T09:00:00+00:00', $data['scheduled_at'] );
		$this->assertSame( 'future', get_post_status( $post_id ) );
		$this->assertSame( '2031-01-12 09:00:00', get_post( $post_id )?->post_date_gmt );
	}

	/**
	 * Published tasks keep their date; Scheduled ones can't go back to the tray; a past date
	 * needs confirming and stays unchanged until then.
	 *
	 * @covers TC-PLAN-003f
	 * @covers TC-PLAN-003h
	 * @covers TC-PLAN-009d
	 */
	public function test_locked_dates(): void {
		$this->sign_in( 'administrator' );

		$published = $this->make_task( array( 'planned_at' => '2031-01-10T09:00:00Z' ) );
		$this->publish( $published, '2031-01-10 09:00:00' );
		foreach ( array( '2031-01-12T09:00:00Z', null ) as $date ) {
			$refused = $this->call( 'PATCH', '/tasks/' . $published, array( 'planned_at' => $date ) );
			$this->assertSame( 409, $refused->get_status() );
			$this->assertSame( 'eorb_published_locked', $refused->get_data()['code'] );
		}

		$scheduled = $this->make_task( array( 'planned_at' => '2031-01-10T09:00:00Z' ) );
		$this->schedule( $scheduled, '2031-01-10 09:00:00' );
		$cleared = $this->call( 'PATCH', '/tasks/' . $scheduled, array( 'planned_at' => null ) );
		$this->assertSame( 409, $cleared->get_status() );
		$this->assertSame( 'eorb_transition_invalid', $cleared->get_data()['code'] );
		$this->repository()->forget();
		$this->assertSame( '2031-01-10 09:00:00', $this->repository()->get( $scheduled )?->planned_at );

		$draft = $this->make_task( array( 'planned_at' => '2031-01-10T09:00:00Z' ) );
		$past  = $this->call( 'PATCH', '/tasks/' . $draft, array( 'planned_at' => '2001-01-01T09:00:00Z' ) );
		$this->assertSame( 409, $past->get_status() );
		$this->assertSame( 'eorb_confirm_required', $past->get_data()['code'] );
		$this->repository()->forget();
		$this->assertSame( '2031-01-10 09:00:00', $this->repository()->get( $draft )?->planned_at );
	}
}
