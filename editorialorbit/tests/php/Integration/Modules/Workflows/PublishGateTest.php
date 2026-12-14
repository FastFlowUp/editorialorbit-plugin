<?php
/**
 * The publish gate on every path (M1-T33).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;

/**
 * EO-WF-004, EO-WF-006 (scheduling through the gate), WF rules 1, 2 and 8.
 */
final class PublishGateTest extends WorkflowsTestCase {

	/**
	 * Call a core `wp/v2` route.
	 *
	 * @param string               $path   Path under `/wp/v2`.
	 * @param array<string, mixed> $params Body.
	 */
	private function core( string $path, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A task with a linked draft post, created by the current user: [task ID, post ID].
	 *
	 * @param array<string, mixed> $input Task input.
	 * @return array{0: int, 1: int}
	 */
	private function task_with_post( array $input = array() ): array {
		$id = $this->make_task( $input );

		return array( $id, (int) $this->task( $id )->post_id );
	}

	/**
	 * Unapproved: a REST client can't schedule or publish (`403 eorb_publish_gate`), status kept, refusal logged.
	 *
	 * @covers TC-WF-004c
	 * @covers TC-WF-004v
	 */
	public function test_rest_refuses_unapproved(): void {
		$editor               = $this->sign_in( 'editor' );
		list( $id, $post_id ) = $this->task_with_post();

		$future = $this->core(
			'/posts/' . $post_id,
			array(
				'status' => 'future',
				'date'   => gmdate( 'Y-m-d\TH:i:s', time() + WEEK_IN_SECONDS ),
			)
		);
		$this->assertSame( 403, $future->get_status() );
		$this->assertSame( 'eorb_publish_gate', $future->get_data()['code'] );
		$this->assertSame( array( 'approval_pending' ), $future->get_data()['data']['reasons'] );
		$this->assertSame( 'Needs approval before publishing', $future->get_data()['message'] );

		$publish = $this->core( '/posts/' . $post_id, array( 'status' => 'publish' ) );
		$this->assertSame( 403, $publish->get_status() );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( 'draft', $this->task( $id )->status );

		$refused = $this->gate_entries( 'gate.refused' );
		$this->assertCount( 2, $refused );
		$this->assertSame( 'rest', $refused[0]['path'] );
		$this->assertSame( $editor, $refused[0]['actor_id'] );
		$this->assertContains( 'gate.refused', $this->actions( $id ) );
	}

	/**
	 * `wp_update_post` and `wp_insert_post` from other code: downgraded and logged.
	 *
	 * @covers TC-WF-004i
	 */
	public function test_insert_and_update_are_downgraded(): void {
		$this->sign_in( 'administrator' );
		list( , $post_id ) = $this->task_with_post();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 'draft', get_post_status( $post_id ) );

		$new = wp_insert_post(
			array(
				'post_title'  => 'Straight to live',
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$this->assertIsInt( $new );
		$this->assertSame( 'draft', get_post_status( $new ) );
		$this->assertCount( 2, $this->gate_entries( 'gate.refused' ) );
		$this->assertSame( 'ui', $this->gate_entries( 'gate.refused' )[1]['path'] );
	}

	/**
	 * `PATCH /tasks/{id}` to Published without approval: `403 eorb_publish_gate`, nothing written.
	 *
	 * @covers TC-WF-004k
	 */
	public function test_patch_published_is_refused(): void {
		$this->sign_in( 'editor' );
		list( $id, $post_id ) = $this->task_with_post();
		$before               = $this->actions( $id );

		$response = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_publish_gate', $response->get_data()['code'] );
		$this->assertSame( 'draft', $this->task( $id )->status );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( array_merge( $before, array( 'gate.refused' ) ), $this->actions( $id ) );
	}

	/**
	 * Approved, with `eorb_publish`: publish and schedule through the task; `gate.passed` logged.
	 *
	 * @covers TC-WF-004u
	 */
	public function test_approved_task_publishes_and_schedules(): void {
		$editor               = $this->sign_in( 'editor' );
		list( $id, $post_id ) = $this->task_with_post();
		$this->approve( $id );

		$published = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assertSame( 200, $published->get_status(), (string) wp_json_encode( $published->get_data() ) );
		$this->assertSame( 'published', $this->task( $id )->status );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		list( $later, $later_post ) = $this->task_with_post( array( 'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + WEEK_IN_SECONDS ) ) );
		$this->approve( $later );
		$scheduled = $this->call( 'PATCH', '/tasks/' . $later, array( 'status' => 'scheduled' ) );
		$this->assertSame( 200, $scheduled->get_status(), (string) wp_json_encode( $scheduled->get_data() ) );
		$this->assertSame( 'future', get_post_status( $later_post ) );
		$this->assertSame( $editor, Plugin::instance()->container()->get( RunRepository::class )->scheduled_by( $later ) );

		$passed = $this->gate_entries( 'gate.passed' );
		$this->assertCount( 2, $passed );
		$this->assertSame( 'publish', $passed[0]['status'] );
		$this->assertSame( 'future', $passed[1]['status'] );
		$this->assertArrayHasKey( 'date', $passed[1] );
		$this->assertSame( array(), $this->gate_entries( 'gate.refused' ) );
	}

	/**
	 * Approved, but no `eorb_publish`: "You don't have permission to publish" on REST and the task.
	 *
	 * @covers TC-WF-004r
	 * @covers TC-WF-004s
	 */
	public function test_publish_needs_eorb_publish(): void {
		$author               = $this->sign_in( 'author' ); // Core publish_posts, no eorb_publish.
		list( $id, $post_id ) = $this->task_with_post();
		$this->approve( $id );
		wp_set_current_user( $author );

		$task = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assertSame( 403, $task->get_status() );
		$this->assertSame( 'eorb_no_publish_cap', $task->get_data()['code'] );
		$this->assertSame( 'You don\'t have permission to publish', $task->get_data()['message'] );

		$rest = $this->core( '/posts/' . $post_id, array( 'status' => 'publish' ) );
		$this->assertSame( 403, $rest->get_status() );
		$this->assertSame( 'eorb_no_publish_cap', $rest->get_data()['code'] );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 'eorb-approved', get_post_status( $post_id ) );
	}

	/**
	 * `eorb_publish` without core `publish_posts`: core's check still refuses.
	 *
	 * @covers TC-WF-004t
	 */
	public function test_core_publish_capability_still_applies(): void {
		$this->sign_in( 'editor' );
		list( $id ) = $this->task_with_post();
		$this->approve( $id );

		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		get_userdata( $approver )->add_cap( 'eorb_publish' );
		wp_set_current_user( $approver );

		$response = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		$this->assertSame( 'approved', $this->task( $id )->status );
	}

	/**
	 * `wp_publish_post()` skips `wp_insert_post_data`: the safety net reverts it; inside
	 * GateGuard::allow() it goes through.
	 *
	 * @covers TC-WF-004n
	 * @covers TC-WF-004o
	 */
	public function test_safety_net_and_pass(): void {
		$this->sign_in( 'editor' );
		list( $id, $post_id ) = $this->task_with_post();

		wp_publish_post( $post_id );

		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( 'draft', $this->task( $id )->status );
		$refused = $this->gate_entries( 'gate.refused' );
		$this->assertCount( 1, $refused );
		$this->assertTrue( $refused[0]['reverted'] );

		GateGuard::allow( $post_id, static fn() => wp_publish_post( $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertCount( 1, $this->gate_entries( 'gate.refused' ) );
	}

	/**
	 * Updating a published post isn't gated; unpublishing is allowed; republishing needs approval.
	 *
	 * @covers TC-WF-004w
	 * @covers TC-WF-004x
	 */
	public function test_published_posts(): void {
		$this->sign_in( 'editor' );
		$post_id = GateGuard::allow( 0, static fn() => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		$update = $this->core( '/posts/' . $post_id, array( 'title' => 'Fixed a typo' ) );
		$this->assertSame( 200, $update->get_status() );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'New paragraph.',
			)
		);
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( array(), $this->gate_entries( 'gate.refused' ) );

		$this->assertSame( 200, $this->core( '/posts/' . $post_id, array( 'status' => 'draft' ) )->get_status() );
		$this->assertSame( 'draft', get_post_status( $post_id ) );

		$again = $this->core( '/posts/' . $post_id, array( 'status' => 'publish' ) );
		$this->assertSame( 403, $again->get_status() );
		$this->assertSame( 'eorb_publish_gate', $again->get_data()['code'] );
	}

	/**
	 * Workflows off (gate not registered) and post types that aren't gated: publishing is allowed.
	 *
	 * @covers TC-WF-004y
	 * @covers TC-WF-004z
	 */
	public function test_not_gated(): void {
		$this->sign_in( 'editor' );
		$page = wp_insert_post(
			array(
				'post_title'  => 'About',
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);
		$this->assertSame( 'publish', get_post_status( $page ) );

		self::remove_guards(); // As when the module isn't loaded.
		list( , $post_id ) = $this->task_with_post();
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( array(), $this->gate_entries( 'gate.refused' ) );
	}

	/**
	 * There is no public bypass filter: only `eorb_gate_check` touches the result, and it can only add reasons.
	 *
	 * @covers TC-WF-004q
	 */
	public function test_no_bypass_filter(): void {
		$source = '';
		foreach ( (array) glob( dirname( __DIR__, 5 ) . '/src/Modules/Workflows/Gate/*.php' ) as $file ) {
			$source .= (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own source.
		}
		preg_match_all( "/apply_filters\\(\\s*'([a-z_]+)'/", $source, $found );
		$filters = array_values( array_unique( $found[1] ) );
		sort( $filters );
		// `eorb_reset_approval_on_edit` (R18, Pro) only decides whether an edit resets an approval;
		// `eorb_gate_approved_elsewhere` (R334) only lets another main site's recorded approval
		// stand in for this site's, and can't drop any other reason (test below).
		$this->assertSame( array( 'eorb_gate_approved_elsewhere', 'eorb_gate_check', 'eorb_reset_approval_on_edit' ), $filters );

		$this->sign_in( 'editor' );
		list( $id ) = $this->task_with_post();
		add_filter( 'eorb_gate_check', static fn() => new \EditorialOrbit\Modules\Workflows\Gate\GateResult() );
		$response = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assertSame( 403, $response->get_status(), 'A filter returning a clean result can\'t remove reasons.' );
	}

	/**
	 * The main site's approval stands in for this site's on a site paired as a destination
	 * (EO-HUB-002, R334): `eorb_gate_approved_elsewhere` removes only `approval_pending`.
	 *
	 * @covers TC-HUB-002d
	 * @covers TC-HUB-002e
	 */
	public function test_approval_elsewhere_drops_only_approval_pending(): void {
		$this->sign_in( 'editor' );
		list( , $post_id ) = $this->task_with_post();
		$post              = get_post( $post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$gate = Plugin::instance()->container()->get( \EditorialOrbit\Modules\Workflows\Gate\PublishGate::class );

		$this->assertContains( 'approval_pending', $gate->evaluate( $post, get_current_user_id(), 'rest' )->reasons(), 'No approval anywhere: refused (TC-HUB-002e).' );

		$elsewhere = static fn(): bool => true;
		add_filter( 'eorb_gate_approved_elsewhere', $elsewhere );
		$extra     = static fn( $result ) => $result->with_reason( 'checklist:featured_image' );
		add_filter( 'eorb_gate_check', $extra );
		$reasons   = $gate->evaluate( $post, get_current_user_id(), 'rest' )->reasons();
		$this->assertNotContains( 'approval_pending', $reasons );
		$this->assertContains( 'checklist:featured_image', $reasons, 'Other reasons stay.' );

		remove_filter( 'eorb_gate_check', $extra );
		$this->assertNotContains( 'approval_pending', $gate->evaluate( $post, get_current_user_id(), 'rest' )->reasons(), 'Approved by the main site (TC-HUB-002d).' );
		remove_filter( 'eorb_gate_approved_elsewhere', $elsewhere );
	}

	/**
	 * A valid one-time override pass lets one publish through and is consumed; an expired one doesn't.
	 *
	 * @covers TC-WF-004aj
	 */
	public function test_override_pass(): void {
		$this->sign_in( 'administrator' );
		list( $id, $post_id ) = $this->task_with_post();
		$runs                 = Plugin::instance()->container()->get( RunRepository::class );
		$run                  = $this->run_of( $id );
		$this->assertNotNull( $run );

		$runs->update(
			$run->id,
			array(
				'override_token'      => 'expiredpass',
				'override_expires_at' => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			)
		);
		$this->assertSame( 403, $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) )->get_status() );

		$runs->update(
			$run->id,
			array(
				'override_token'      => 'validpass',
				'override_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 15 * MINUTE_IN_SECONDS ),
			)
		);
		$response = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		$after = $runs->find( $run->id );
		$this->assertNotNull( $after );
		$this->assertSame( Run::GATE_OVERRIDDEN, $after->gate_state );
		$this->assertNull( $after->override_token );
		$this->assertTrue( $this->gate_entries( 'gate.passed' )[0]['override'] );
	}

	/**
	 * R92: a gated post can't be set to In review or Approved directly; the task and run stay put.
	 */
	public function test_review_statuses_are_set_only_by_the_workflow(): void {
		$this->sign_in( 'administrator' );
		list( $id, $post_id ) = $this->task_with_post();

		foreach ( array( 'eorb-approved', 'eorb-in-review' ) as $status ) {
			$response = $this->core( '/posts/' . $post_id, array( 'status' => $status ) );
			$this->assertSame( 409, $response->get_status(), $status );
			$this->assertSame( 'eorb_transition_invalid', $response->get_data()['code'] );
		}

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'eorb-approved',
			)
		);
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( 'draft', $this->task( $id )->status );
		$this->assertSame(
			array(
				'draft'    => 'in_progress#1',
				'approval' => 'not_started#1',
			),
			$this->step_states( $id )
		);

		// Through the workflow it works, and an approved post can be set Approved again from Scheduled.
		$this->approve( $id );
		$this->assertSame( 'eorb-approved', get_post_status( $post_id ) );
	}

	/**
	 * R92: core "Submit for Review" (`pending`) is a submission through the workflow.
	 */
	public function test_pending_submits_through_the_workflow(): void {
		$this->sign_in( 'author' );
		list( $id, $post_id ) = $this->task_with_post();

		$response = $this->core( '/posts/' . $post_id, array( 'status' => 'pending' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'eorb-in-review', get_post_status( $post_id ) );
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertSame(
			array(
				'draft'    => 'completed#1',
				'approval' => 'in_progress#1',
			),
			$this->step_states( $id )
		);
		$this->assertContains( 'task.submitted', $this->actions( $id ) );

		// A new post saved straight to Submit for Review.
		$new = wp_insert_post(
			array(
				'post_title'  => 'Fresh',
				'post_status' => 'pending',
				'post_type'   => 'post',
			)
		);
		$this->assertIsInt( $new );
		$this->assertSame( 'eorb-in-review', get_post_status( $new ) );
		$task = $this->repository()->find_by_post( $new );
		$this->assertNotNull( $task );
		$this->assertSame( 'in-review', $task->status );
		$this->assertSame( 'in_progress#1', $this->step_states( $task->id )['approval'] );
	}
}
