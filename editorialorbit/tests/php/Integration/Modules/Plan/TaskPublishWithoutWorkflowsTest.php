<?php
/**
 * Schedule and Publish with the Workflows module off (SCR-WF-03, SCR-WF-10 "Module off").
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Workflows\Gate\GateGuard;

/**
 * Without the workflow's transition there is no approval check: anyone who can publish
 * schedules or publishes the linked post straight from the task.
 *
 * @covers \EditorialOrbit\Modules\Plan\Tasks\TaskService
 */
final class TaskPublishWithoutWorkflowsTest extends PlanTestCase {

	/**
	 * The gate guards whose hooks this test took off.
	 *
	 * @var list<GateGuard>
	 */
	private array $guards = array();

	public function set_up(): void {
		parent::set_up();
		// Workflows off: no transition, no reschedule check, no gate on the post.
		$this->service()->set_transitioner( null );
		$this->service()->set_reschedule_check( null );

		// Every GateGuard hooked so far (providers re-registered by other tests leave older ones).
		global $wp_filter;
		foreach ( array( 'wp_insert_post_data', 'transition_post_status' ) as $hook ) {
			foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$target = is_array( $callback['function'] ) ? $callback['function'][0] : null;
					if ( $target instanceof GateGuard && ! in_array( $target, $this->guards, true ) ) {
						$this->guards[] = $target;
					}
				}
			}
		}
		foreach ( $this->guards as $guard ) {
			$guard->unregister_hooks();
		}
	}

	public function tear_down(): void {
		foreach ( $this->guards as $guard ) {
			$guard->register_hooks();
		}
		$this->guards = array();
		parent::tear_down();
	}

	/**
	 * Publish from Draft: the post goes live and the task is Published.
	 *
	 * @covers TC-WF-005h (integration part: Schedule and Publish with Workflows off)
	 */
	public function test_publish_goes_straight_to_the_post(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task();

		$response = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'published' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$task = $this->repository()->get( $task_id );
		$this->assertSame( 'published', $task?->status );
		$this->assertNotNull( $task?->published_at );
		$this->assertSame( 'publish', get_post_status( (int) $task?->post_id ) );
	}

	/**
	 * Schedule with a future publish date: the post is `future` at that time.
	 *
	 * @covers TC-WF-005h (integration part: Schedule and Publish with Workflows off)
	 */
	public function test_schedule_sets_the_post_date(): void {
		$user    = $this->sign_in( 'editor' );
		$task_id = $this->make_task( array( 'planned_at' => '2031-03-02T09:30:00Z' ) );

		$response = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'scheduled' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$task = $this->repository()->get( $task_id );
		$this->assertSame( 'scheduled', $task?->status );
		$post = get_post( (int) $task?->post_id );
		$this->assertSame( 'future', $post?->post_status );
		$this->assertSame( '2031-03-02 09:30:00', $post?->post_date_gmt );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$by = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT scheduled_by FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_tasks', $task_id ) );
		$this->assertSame( $user, $by );

		// Unschedule back to Draft: the post leaves `future`.
		$back = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'draft' ) );
		$this->assertSame( 200, $back->get_status(), (string) wp_json_encode( $back->get_data() ) );
		$this->assertSame( 'draft', get_post_status( (int) $task?->post_id ) );
	}

	/**
	 * Scheduling needs a future publish date; nothing changes without one.
	 *
	 * @covers TC-WF-005h (integration part: Schedule and Publish with Workflows off)
	 */
	public function test_schedule_needs_a_future_date(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task();

		$response = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'scheduled' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_transition_invalid', $response->get_data()['code'] );
		$this->assertSame( 'planned_at', $response->get_data()['data']['missing'][0]['key'] );
		$this->assertSame( 'draft', $this->repository()->get( $task_id )?->status );
	}

	/**
	 * Someone without the publish right can't publish, even with no approval check.
	 *
	 * @covers TC-WF-005h (integration part: Schedule and Publish with Workflows off)
	 */
	public function test_publishing_still_needs_the_publish_right(): void {
		$this->sign_in( 'author' );
		$task_id = $this->make_task();

		$response = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'published' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_no_publish_cap', $response->get_data()['code'] );
		$this->assertSame( 'draft', $this->repository()->get( $task_id )?->status );
	}
}
