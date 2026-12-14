<?php
/**
 * The Task shape fields Home needs (M1-T77, rest-api.md §1.4): who submitted and when, who
 * asked for changes, step assignee names and the scheduled date.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use WP_REST_Response;

/**
 * EO-PLAN-010, EO-PLAN-038, EO-WF-003 (SCR-CORE-05 rows).
 */
final class TaskShapeHomeFieldsTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		delete_option( DefaultWorkflowInstaller::SETTINGS_OPTION );
		parent::tear_down();
	}

	/**
	 * `GET /tasks/{id}` as the current user.
	 *
	 * @param int $task_id Task.
	 * @return array<string, mixed>
	 */
	private function shape( int $task_id ): array {
		$response = $this->call( 'GET', '/tasks/' . $task_id );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * An approval row says who submitted it and when; the role assignee has a display name.
	 *
	 * @covers TC-PLAN-038b
	 */
	public function test_waiting_approval_says_who_submitted_and_when(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$author   = $this->sign_in( 'author' );
		wp_update_user(
			array(
				'ID'           => $author,
				'display_name' => 'Daniel Okafor',
			)
		);
		$id = $this->make_task();

		$draft = $this->shape( $id )['run']['current_step'];
		$this->assertNull( $draft['submitted_by'], 'Only approval steps say who submitted.' );
		$this->assertSame( 'Daniel Okafor', $draft['assignees'][0]['name'] ?? null, 'Author steps are named after the author.' );

		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' )->get_status() );

		wp_set_current_user( $approver );
		$step = $this->shape( $id )['run']['current_step'];

		$this->assertTrue( $step['is_approval'] );
		$this->assertSame( $author, $step['submitted_by']['id'] );
		$this->assertSame( 'Daniel Okafor', $step['submitted_by']['name'] );
		$this->assertNotEmpty( $step['submitted_by']['avatar'] );
		$this->assertNotNull( $step['started_at'] );
		$this->assertLessThan( 60, abs( time() - (int) strtotime( (string) $step['started_at'] ) ) );

		$role = array_values( array_filter( $step['assignees'], static fn( array $a ): bool => 'role' === ( $a['type'] ?? '' ) ) );
		$this->assertNotEmpty( $role, 'The default approval step is assigned to the Approver role.' );
		$this->assertSame( 'eorb_approver', $role[0]['value'] );
		$this->assertSame( 'Approver', $role[0]['name'] );

		// Home's approval rows carry the same shape.
		$home = $this->call( 'GET', '/home', array( 'tab' => 'approvals' ) );
		$this->assertSame( 200, $home->get_status(), (string) wp_json_encode( $home->get_data() ) );
		$rows = array_values( array_filter( $home->get_data()['tasks'], static fn( array $t ): bool => $t['id'] === $id ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Daniel Okafor', $rows[0]['run']['current_step']['submitted_by']['name'] );
	}

	/**
	 * A sent-back task names the approver who asked for changes until it is submitted again.
	 *
	 * @covers TC-WF-003f
	 */
	public function test_sent_back_task_names_who_asked_for_changes(): void {
		$approver = self::factory()->user->create(
			array(
				'role'         => 'eorb_approver',
				'display_name' => 'Priya Shah',
			)
		);
		$author   = $this->sign_in( 'author' );
		$id       = $this->make_task();

		$this->assertNull( $this->shape( $id )['changes_requested_by'] );
		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );

		wp_set_current_user( $approver );
		$asked = $this->call( 'POST', '/tasks/' . $id . '/run/request-changes', array( 'comment' => 'Tighten the intro, please.' ) );
		$this->assertSame( 200, $asked->get_status(), (string) wp_json_encode( $asked->get_data() ) );
		$this->assertSame( 'Priya Shah', $asked->get_data()['task']['changes_requested_by']['name'] ?? null );

		wp_set_current_user( $author );
		$shape = $this->shape( $id );
		$this->assertTrue( $shape['is_sent_back'] );
		$this->assertSame( $approver, $shape['changes_requested_by']['id'] );
		$this->assertSame( 'Priya Shah', $shape['changes_requested_by']['name'] );

		$this->call( 'POST', '/tasks/' . $id . '/run/submit' );
		$this->assertNull( $this->shape( $id )['changes_requested_by'] );
	}

	/**
	 * `scheduled_at` is the post's publish date while it is scheduled, else null.
	 *
	 * @covers TC-PLAN-010
	 */
	public function test_scheduled_task_has_its_publish_date(): void {
		$this->sign_in( 'editor' );
		$when = time() + WEEK_IN_SECONDS;
		$id   = $this->make_task( array( 'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', $when ) ) );

		$this->assertNull( $this->shape( $id )['scheduled_at'] );

		$this->approve( $id );
		$this->sign_in( 'editor' );
		$response = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'scheduled' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$post_id = (int) $this->task( $id )->post_id;
		$this->assertSame( 'future', get_post_status( $post_id ) );

		$shape = $this->shape( $id );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s+00:00', $when ), $shape['scheduled_at'] );
		$this->assertSame( (string) get_post( $post_id )->post_date_gmt, gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $shape['scheduled_at'] ) ) );
	}
}
