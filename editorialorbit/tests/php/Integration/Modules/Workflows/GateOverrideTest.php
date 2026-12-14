<?php
/**
 * Publish without approval: `POST /tasks/{id}/gate/override` (M1-T39).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Core\SiteHealth\SiteHealthRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Dates;
use WP_REST_Response;

/**
 * EO-WF-019 (R19).
 */
final class GateOverrideTest extends WorkflowsTestCase {

	/**
	 * The approver the default approval step names (role `eorb_approver`).
	 *
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * The writer who created the task.
	 *
	 * @var int
	 */
	private int $author = 0;

	/**
	 * The administrator who overrides.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->approver = self::factory()->user->create(
			array(
				'role'         => 'eorb_approver',
				'display_name' => 'Priya Raman',
			)
		);
		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * A task written by an Editor ("Daniel") and submitted for review, then the admin signed in.
	 */
	private function task_in_review(): int {
		$this->author = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Daniel Okafor',
			)
		);
		wp_set_current_user( $this->author );
		$id = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );
		wp_set_current_user( $this->admin );

		return $id;
	}

	/**
	 * POST the override.
	 *
	 * @param int   $task_id Task.
	 * @param mixed $reason  Reason.
	 */
	private function override( int $task_id, $reason ): WP_REST_Response {
		return $this->call( 'POST', '/tasks/' . $task_id . '/gate/override', null === $reason ? array() : array( 'reason' => $reason ) );
	}

	/**
	 * Assert a response status, showing the body on failure.
	 *
	 * @param int              $status   Expected status.
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_status( int $status, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * `gate_overridden` notifications of a task: user ID => email status.
	 *
	 * @param int $task_id Task.
	 * @return array<int, string>
	 */
	private function notified( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, email_status FROM %i WHERE event_type = %s AND task_id = %d ORDER BY user_id', $wpdb->prefix . 'eorb_notifications', 'gate_overridden', $task_id ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['user_id'] ] = (string) $row['email_status'];
		}

		return $out;
	}

	/**
	 * The task's open run, which must exist.
	 *
	 * @param int $task_id Task.
	 */
	private function open_run( int $task_id ): Run {
		$run = $this->run_of( $task_id );
		$this->assertNotNull( $run );

		return $run;
	}

	/**
	 * A missing, short or too long reason is refused.
	 *
	 * @covers TC-WF-004ah
	 */
	public function test_a_reason_under_ten_characters_or_none_is_refused_and_no_pass_is_set(): void {
		$id = $this->task_in_review();

		foreach ( array( null, '', '   ', 'Too short', '<b>12345</b>' ) as $reason ) {
			$response = $this->override( $id, $reason );
			$this->assert_status( 400, $response );
			$this->assertSame( 'eorb_reason_required', $response->get_data()['code'] );
		}
		$long = $this->override( $id, str_repeat( 'a', 5001 ) );
		$this->assert_status( 400, $long );

		$run = $this->open_run( $id );
		$this->assertNull( $run->override_token );
		$this->assertNull( $run->override_expires_at );
		$this->assertNotContains( 'gate.overridden', $this->actions( $id ) );
	}

	/**
	 * Only `eorb_override_gate` (administrators) may override; others get 403 and no link.
	 *
	 * @covers TC-WF-004ai
	 */
	public function test_editor_with_publish_and_approver_get_403_and_no_override_action(): void {
		$id = $this->task_in_review();

		foreach ( array( 'editor', 'eorb_approver' ) as $role ) {
			$this->sign_in( $role );
			$this->assert_status( 403, $this->override( $id, 'Embargo lifted early by partner' ) );

			$task = $this->call( 'GET', '/tasks/' . $id, array( 'include' => array( 'run' ) ) )->get_data();
			$this->assertNotContains( 'override', $task['run']['available_actions'], $role );
			$this->assertNull( $task['run']['override'], $role );
		}
		$this->assertNull( $this->open_run( $id )->override_token );

		// The administrator sees the action and who will be told.
		wp_set_current_user( $this->admin );
		$task = $this->call( 'GET', '/tasks/' . $id, array( 'include' => array( 'run' ) ) )->get_data();
		$this->assertContains( 'override', $task['run']['available_actions'] );
		$names = array_column( $task['run']['override']['notifies'], 'role', 'name' );
		$this->assertSame( 'approver', $names['Priya Raman'] ?? null );
		$this->assertSame( 'author', $names['Daniel Okafor'] ?? null );
	}

	/**
	 * Taking `eorb_override_gate` from the Administrator role doesn't lock administrators out:
	 * the lock-out guard gives everyone with `manage_options` every `eorb_*` capability
	 * (capabilities.md §2), so the override still works. Without `manage_options` and the
	 * capability, the route answers 403.
	 *
	 * @covers TC-WF-004al
	 */
	public function test_the_lock_out_guard_keeps_the_override_for_administrators(): void {
		$id = $this->task_in_review();

		$role = get_role( 'administrator' );
		$this->assertNotNull( $role );
		$role->remove_cap( 'eorb_override_gate' );
		try {
			$this->assertTrue( user_can( $this->admin, 'eorb_override_gate' ) );
			$this->assert_status( 200, $this->override( $id, 'Embargo lifted early by partner' ) );
		} finally {
			$role->add_cap( 'eorb_override_gate' );
		}

		$editor = $this->sign_in( 'editor' );
		$this->assertFalse( user_can( $editor, 'eorb_override_gate' ) );
		$this->assert_status( 403, $this->override( $id, 'Embargo lifted early by partner' ) );
	}

	/**
	 * The pass is set on the run, logged with the reason, the hook fires, and the approvers
	 * and the author get `gate_overridden` with email even when they turned it off.
	 *
	 * @covers TC-WF-019c
	 * @covers TC-WF-004ag
	 */
	public function test_override_sets_the_pass_logs_the_reason_and_notifies_with_email_forced_on(): void {
		$id  = $this->task_in_review();
		$off = array(
			'gate_overridden' => array(
				'in_app' => true,
				'email'  => false,
			),
		);
		update_user_meta( $this->approver, UserPreferences::NOTIFICATIONS_KEY, (string) wp_json_encode( $off ) );

		$fired = array();
		add_action(
			'eorb_gate_overridden',
			static function ( $task, $user_id, $reason ) use ( &$fired ): void {
				$fired[] = array( $task instanceof Task ? $task->id : 0, $user_id, $reason );
			},
			10,
			3
		);

		$before   = time();
		$response = $this->override( $id, '  Embargo lifted early by partner; legal approved by phone  ' );
		$this->assert_status( 200, $response );
		$data = $response->get_data();

		$run = $this->open_run( $id );
		$this->assertNotNull( $run->override_token );
		$this->assertSame( 32, strlen( (string) $run->override_token ) );
		$this->assertSame( $this->admin, $run->override_by );
		$this->assertSame( 'Embargo lifted early by partner; legal approved by phone', $run->override_reason );
		$expires = strtotime( $run->override_expires_at . ' UTC' );
		$this->assertGreaterThanOrEqual( $before + 899, $expires );
		$this->assertLessThanOrEqual( time() + 901, $expires );
		$this->assertSame( Dates::to_iso( $run->override_expires_at ), $data['override_expires_at'] );
		$this->assertTrue( $data['run']['gate']['passed'], 'The pass opens the check.' );
		$this->assertNotContains( 'override', $data['run']['available_actions'] );

		$entries = $this->gate_entries( 'gate.overridden' );
		$entry   = end( $entries );
		$this->assertIsArray( $entry );
		$this->assertSame( 'Embargo lifted early by partner; legal approved by phone', $entry['reason'] );
		$this->assertSame( $this->admin, $entry['actor_id'] );
		$this->assertContains( 'gate.overridden', $this->actions( $id ) );

		$this->assertSame( array( array( $id, $this->admin, 'Embargo lifted early by partner; legal approved by phone' ) ), $fired );

		$notified = $this->notified( $id );
		$this->assertArrayHasKey( $this->approver, $notified );
		$this->assertArrayHasKey( $this->author, $notified );
		$this->assertArrayNotHasKey( $this->admin, $notified, 'The actor is never notified.' );
		$this->assertSame( 'queued', $notified[ $this->approver ], 'Email can’t be turned off.' );

		// Publishing consumes the pass: gate state overridden, logged as a pass with the override.
		$published = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assert_status( 200, $published );
		$this->assertSame( 'published', $published->get_data()['status'] );
		$this->assertSame( 'publish', get_post_status( (int) $this->task( $id )->post_id ) );

		$run = Plugin::instance()->container()->get( RunRepository::class )->find( $run->id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::GATE_OVERRIDDEN, $run->gate_state );
		$this->assertNull( $run->override_token );
		$this->assertSame( $this->admin, $run->override_by, 'Who overrode stays on the run.' );

		$passes = $this->gate_entries( 'gate.passed' );
		$this->assertTrue( (bool) ( end( $passes )['override'] ?? false ) );

		$shape = $this->call( 'GET', '/tasks/' . $id )->get_data();
		$this->assertSame( 'overridden', $shape['run']['gate_state'], 'The badge reads this (TC-WF-019).' );
	}

	/**
	 * The pass lasts 15 minutes and is used once.
	 *
	 * @covers TC-WF-004aj
	 */
	public function test_the_pass_expires_after_fifteen_minutes_and_is_used_once(): void {
		$id   = $this->task_in_review();
		$runs = Plugin::instance()->container()->get( RunRepository::class );

		$this->assert_status( 200, $this->override( $id, 'Embargo lifted early by partner' ) );
		$run = $this->open_run( $id );
		$runs->update( $run->id, array( 'override_expires_at' => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ) );

		$late = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assert_status( 403, $late );
		$this->assertSame( 'eorb_publish_gate', $late->get_data()['code'] );
		$this->assertNotSame( 'publish', get_post_status( (int) $this->task( $id )->post_id ) );

		// A fresh pass works once.
		$this->assert_status( 200, $this->override( $id, 'Embargo lifted early by partner' ) );
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) ) );
		$post_id = (int) $this->task( $id )->post_id;
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		// Unpublish, then publish again: the pass is gone.
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$again = wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		$this->assertGreaterThan( 0, $again );
		$this->assertNotSame( 'publish', get_post_status( $post_id ), 'Second publish refused: the pass was used.' );
	}

	/**
	 * Nothing to override: an approved task, or one already live.
	 */
	public function test_nothing_to_override_answers_409(): void {
		$id = $this->task_in_review();
		$this->assert_status( 200, $this->override( $id, 'Embargo lifted early by partner' ) );
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) ) );

		$again = $this->override( $id, 'Embargo lifted early by partner' );
		$this->assert_status( 409, $again );
		$this->assertSame( 'eorb_transition_invalid', $again->get_data()['code'] );
	}

	/**
	 * A post published with an override isn't reported by Site Health (R108).
	 *
	 * @covers TC-CORE-013
	 */
	public function test_site_health_does_not_list_an_overridden_post(): void {
		$id = $this->task_in_review();
		$this->assert_status( 200, $this->override( $id, 'Embargo lifted early by partner' ) );
		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) ) );

		$post_id = (int) $this->task( $id )->post_id;
		$listed  = ( new SiteHealthRepository() )->published_without_approval( array( (string) get_post_type( $post_id ) ), 500 );
		$this->assertNotContains( $post_id, array_column( $listed, 'post_id' ) );

		// A raw status change on another task still shows up.
		$other    = $this->task_in_review();
		$other_id = (int) $this->task( $other )->post_id;
		GateGuard::allow(
			$other_id,
			static fn() => wp_update_post(
				array(
					'ID'          => $other_id,
					'post_status' => 'publish',
				)
			)
		);
		$listed = ( new SiteHealthRepository() )->published_without_approval( array( (string) get_post_type( $other_id ) ), 500 );
		$this->assertContains( $other_id, array_column( $listed, 'post_id' ) );
	}
}
