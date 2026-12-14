<?php
/**
 * Several reviewers on one approval step: data, runner and gate (M1-T114, EO-WF-036).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Workflows\Reviewers\StepReviewRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Fixture "Regulated article" (wf.md): Draft → Review (Legal = team Legal with `nadia`,
 * Brand = `priya`) → Publish.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Reviewers\ReviewService
 * @covers \EditorialOrbit\Modules\Workflows\Reviewers\ReviewersFeature
 * @covers \EditorialOrbit\Modules\Workflows\Reviewers\ReviewerEvaluator
 * @covers \EditorialOrbit\Modules\Workflows\Reviewers\ReviewsController
 */
final class SeveralReviewersTest extends WP_UnitTestCase {

	/**
	 * Administrator who writes the tasks.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Approver in team Legal.
	 *
	 * @var int
	 */
	private int $nadia = 0;

	/**
	 * Approver, the Brand reviewer.
	 *
	 * @var int
	 */
	private int $priya = 0;

	/**
	 * Team Legal.
	 *
	 * @var int
	 */
	private int $legal = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->nadia = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->priya = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->legal = $this->team( 'Legal', array( $this->nadia ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The builder saves reviewer rows, Who must approve and two different people; the step's
	 * assignees become every reviewer; up to 6 rows.
	 *
	 * @covers TC-WF-036
	 */
	public function test_builder_saves_reviewers(): void {
		$response = $this->call( 'POST', '/workflows', $this->body( 'any', 2 ) );
		$this->assert_status( 201, $response );
		$review = $response->get_data()['steps'][1];
		$this->assertSame( array( 'legal', 'brand' ), array_column( $review['reviewers'], 'key' ) );
		$this->assertSame( 'Legal', $review['reviewers'][0]['assignee']['name'] );
		$this->assertSame( 'any', $review['review_mode'] );
		$this->assertSame( 2, $review['min_distinct_approvers'] );
		$this->assertEqualsCanonicalizing( array( 'team:' . $this->legal, 'user:' . $this->priya ), array_map( static fn( array $a ): string => $a['type'] . ':' . $a['value'], $review['assignees'] ) );
		$this->assertNull( $response->get_data()['steps'][0]['reviewers'] );

		// "Everyone listed" is the default.
		$body = $this->body();
		unset( $body['steps'][1]['review_mode'] );
		$this->assertSame( 'all', $this->call( 'POST', '/workflows', $body )->get_data()['steps'][1]['review_mode'] );

		// A 7th reviewer is refused.
		$body = $this->body();
		for ( $i = 3; $i <= 7; $i++ ) {
			$body['steps'][1]['reviewers'][] = array(
				'name'     => 'Reviewer ' . $i,
				'assignee' => array(
					'type'  => 'user',
					'value' => $this->priya,
				),
			);
		}
		$refused = $this->call( 'POST', '/workflows', $body );
		$this->assert_status( 400, $refused );
		$this->assertSame( 'eorb_reviewer_limit', $refused->get_data()['code'] );

		// Six is fine.
		array_pop( $body['steps'][1]['reviewers'] );
		$this->assert_status( 201, $this->call( 'POST', '/workflows', $body ) );

		// Reviewers only on approval steps; two people need two reviewers.
		$body                          = $this->body();
		$body['steps'][0]['reviewers'] = $body['steps'][1]['reviewers'];
		$this->assertArrayHasKey( 'reviewers', ( (array) $this->call( 'POST', '/workflows', $body )->get_data()['data']['steps'] )[0] );
		$body = $this->body( 'all', 2 );
		array_pop( $body['steps'][1]['reviewers'] );
		$this->assertArrayHasKey( 'min_distinct_approvers', ( (array) $this->call( 'POST', '/workflows', $body )->get_data()['data']['steps'] )[1] );
	}

	/**
	 * "Everyone listed": every reviewer is told at once; after the first approval the step
	 * waits and the gate stays closed; the second completes it.
	 *
	 * @covers TC-WF-036b
	 * @covers TC-WF-036c
	 */
	public function test_everyone_listed_waits_for_every_reviewer(): void {
		$id = $this->submitted_task( $this->body() );
		$this->assertEqualsCanonicalizing( array( $this->nadia, $this->priya ), $this->notified( 'submitted_for_review', $id ) );

		wp_set_current_user( $this->priya );
		$reviews = $this->call( 'GET', '/tasks/' . $id . '/reviews' )->get_data();
		$this->assertSame( array( 'pending', 'pending' ), array_column( $reviews['reviewers'], 'status' ) );
		$this->assertSame( array( false, true ), array_column( $reviews['reviewers'], 'can_approve' ) );

		$first = $this->call( 'POST', '/tasks/' . $id . '/run/approve', array( 'reviewer_key' => 'brand' ) );
		$this->assert_status( 200, $first );
		$this->assertSame( 'in-review', $first->get_data()['task']['status'] );
		$this->assertNull( $first->get_data()['undo_token'] );
		$run = $first->get_data()['run'];
		$this->assertFalse( $run['gate']['passed'] );
		$this->assertSame( 'in_progress', $run['steps'][1]['run']['status'] );
		$this->assertSame( array( 'pending', 'approved' ), array_column( $run['reviews']['reviewers'], 'status' ) );
		$this->assertSame( $this->priya, $run['reviews']['reviewers'][1]['decided_by']['id'] );
		$this->assertNotNull( $run['reviews']['reviewers'][1]['decided_at'] );
		$this->assertSame( $run['reviews'], $run['steps'][1]['reviews'] );
		$this->assertNotContains( 'approve', $run['available_actions'], 'Priya has answered.' );
		$this->assertFalse( $this->gate( $id )->passed() );
		$this->assertContains( 'step.review_approved', $this->logged( $id ) );

		wp_set_current_user( $this->nadia );
		$this->assertContains( 'approve', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );
		$this->service()->approve( $this->task( $id ) ); // No key: Legal is Nadia's only row.
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertSame( Run::GATE_PASSED, $this->run_of( $id )->gate_state );
		$this->assertTrue( $this->gate( $id )->passed() );
		$this->assertSame( array( 'approved', 'approved' ), $this->statuses( $id ) );
	}

	/**
	 * "Any one of them": the first approval completes the step; the other row isn't needed.
	 *
	 * @covers TC-WF-036d
	 */
	public function test_any_one_of_them_completes_on_the_first_approval(): void {
		$id = $this->submitted_task( $this->body( 'any' ) );

		wp_set_current_user( $this->nadia );
		$this->service()->approve( $this->task( $id ) );
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertSame( array( 'approved', 'not_needed' ), $this->statuses( $id ) );
		$this->assertContains( 'step.review_not_needed', $this->logged( $id ) );

		wp_set_current_user( $this->priya );
		$late = $this->call( 'POST', '/tasks/' . $id . '/run/approve', array( 'reviewer_key' => 'brand' ) );
		$this->assert_status( 409, $late );
	}

	/**
	 * "Two different people must approve": one person in both rows approves both and the
	 * step still waits ("Needs a second person"); a second person completes it.
	 *
	 * @covers TC-WF-036e
	 */
	public function test_two_different_people_must_approve(): void {
		$brand = $this->team( 'Brand', array( $this->nadia, $this->priya ) );
		$body  = $this->body( 'all', 2 );

		$body['steps'][1]['reviewers'][1]['assignee'] = array(
			'type'  => 'team',
			'value' => $brand,
		);
		$id = $this->submitted_task( $body );

		wp_set_current_user( $this->nadia );
		$ask = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 400, $ask );
		$this->assertSame( 'eorb_reviewer_key_required', $ask->get_data()['code'] );
		$this->assertSame( array( 'legal', 'brand' ), $ask->get_data()['data']['reviewer_keys'] );

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve', array( 'reviewer_key' => 'legal' ) ) );
		$second = $this->call( 'POST', '/tasks/' . $id . '/run/approve', array( 'reviewer_key' => 'brand' ) );
		$this->assert_status( 200, $second );
		$this->assertSame( 'in-review', $second->get_data()['task']['status'] );
		$this->assertTrue( $second->get_data()['run']['reviews']['needs_second_person'] );
		$this->assertSame( 1, $second->get_data()['run']['reviews']['distinct_approvers'] );
		$this->assertFalse( $this->gate( $id )->passed() );

		wp_set_current_user( $this->priya );
		$third = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 200, $third );
		$this->assertSame( 'approved', $third->get_data()['task']['status'] );
		$this->assertSame( 2, $third->get_data()['run']['steps'][1]['reviews']['distinct_approvers'] );
	}

	/**
	 * Ask for changes from one reviewer sends the whole step back with their comment and
	 * puts the other approval back to Waiting; on resubmit both are told again.
	 *
	 * @covers TC-WF-036f
	 */
	public function test_ask_for_changes_resets_every_reviewer(): void {
		$id = $this->submitted_task( $this->body() );

		wp_set_current_user( $this->nadia );
		$this->service()->approve( $this->task( $id ) );

		wp_set_current_user( $this->priya );
		$asked = $this->call(
			'POST',
			'/tasks/' . $id . '/run/request-changes',
			array(
				'reviewer_key' => 'brand',
				'comment'      => 'Add the disclosure line.',
			)
		);
		$this->assert_status( 200, $asked );
		$this->assertSame( 'draft', $asked->get_data()['task']['status'] );
		$this->assertTrue( $asked->get_data()['task']['is_sent_back'] );
		$this->assertSame( array( 'pending', 'changes_requested' ), $this->statuses( $id ) );
		$reviews = $asked->get_data()['run']['reviews'];
		$this->assertSame( $asked->get_data()['comment']['id'], $reviews['reviewers'][1]['comment_id'] );
		$this->assertNull( $reviews['reviewers'][0]['decided_by'] );
		$this->assertContains( 'step.review_changes_requested', $this->logged( $id ) );

		wp_set_current_user( $this->admin );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $id ) );
		$told = $this->notified( 'submitted_for_review', $id );
		$this->assertCount( 2, array_keys( $told, $this->nadia, true ) );
		$this->assertCount( 2, array_keys( $told, $this->priya, true ) );
	}

	/**
	 * Editing after approval resets every reviewer (R18) and the gate refuses.
	 *
	 * @covers TC-WF-036g
	 */
	public function test_editing_after_approval_resets_every_reviewer(): void {
		$id = $this->submitted_task( $this->body() );
		foreach ( array( $this->nadia, $this->priya ) as $user ) {
			wp_set_current_user( $user );
			$this->service()->approve( $this->task( $id ) );
		}
		$this->assertSame( 'approved', $this->task( $id )->status );
		$old = (int) $this->call( 'GET', '/tasks/' . $id . '/reviews' )->get_data()['step_run_id'];

		wp_set_current_user( $this->admin );
		wp_update_post(
			array(
				'ID'           => (int) $this->task( $id )->post_id,
				'post_content' => 'Edited after approval.',
			)
		);

		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertSame( array( 'pending', 'pending' ), array_map( static fn( $row ): string => $row->status, $this->container()->get( StepReviewRepository::class )->for_step_run( $old ) ) );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $id ), 'The new attempt waits for both.' );
		$this->assertFalse( $this->gate( $id )->passed() );
	}

	/**
	 * Self-approval applies per row: the author can't review their own task; an
	 * Administrator can (logged as self-approved).
	 *
	 * @covers TC-WF-036i
	 */
	public function test_authors_cannot_review_their_own_task(): void {
		$body = $this->body();

		$body['steps'][1]['reviewers'][0]['assignee'] = array(
			'type'  => 'role',
			'value' => 'eorb_approver',
		);

		$daniel = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$id     = $this->submitted_task( $body, $daniel );
		wp_set_current_user( $daniel );
		$refused = $this->call( 'POST', '/tasks/' . $id . '/run/approve', array( 'reviewer_key' => 'legal' ) );
		$this->assert_status( 403, $refused );
		$this->assertSame( 'eorb_self_approval', $refused->get_data()['code'] );

		$own = $this->submitted_task( $body );
		wp_set_current_user( $this->admin );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $own . '/run/approve', array( 'reviewer_key' => 'legal' ) ) );
		$this->assertSame( array( 'approved', 'pending' ), $this->statuses( $own ) );
		$this->assertTrue( $this->last_meta( $own, 'step.review_approved' )['self_approved'] ?? false );
	}

	/**
	 * Undo (R51e) of the approval that completed the step puts its row and the Not needed
	 * rows back to Waiting.
	 *
	 * @covers TC-WF-036d
	 */
	public function test_undo_puts_the_rows_back(): void {
		$id = $this->submitted_task( $this->body( 'any' ) );

		wp_set_current_user( $this->nadia );
		$approved = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 200, $approved );
		$this->assertSame( array( 'approved', 'not_needed' ), $this->statuses( $id ) );

		$undone = $this->call( 'POST', '/tasks/' . $id . '/run/undo-approve', array( 'undo_token' => $approved->get_data()['undo_token'] ) );
		$this->assert_status( 200, $undone );
		$this->assertSame( 'in-review', $undone->get_data()['task']['status'] );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $id ) );
	}

	/**
	 * Reviewers who aren't the step run's first assignee can view the task; others can't
	 * read its reviews (a task you can't see answers 404); a task without reviewers answers null.
	 *
	 * @covers TC-WF-036b
	 */
	public function test_reviews_route_permissions(): void {
		$second = $this->team( 'Brand', array( $this->priya ) );
		$body   = $this->body();

		$body['steps'][1]['reviewers'][1]['assignee'] = array(
			'type'  => 'team',
			'value' => $second,
		);
		$id = $this->submitted_task( $body );

		wp_set_current_user( $this->priya );
		$this->assertTrue( current_user_can( 'eorb_view_task', $id ) );
		$this->assertTrue( current_user_can( 'eorb_approve_task', $id ) );
		$this->assert_status( 200, $this->call( 'GET', '/tasks/' . $id . '/reviews' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertContains( $this->call( 'GET', '/tasks/' . $id . '/reviews' )->get_status(), array( 403, 404 ) );

		wp_set_current_user( $this->admin );
		$plain = $this->container()->get( TaskService::class )->create( array( 'title' => 'Plain' ) );
		$this->assert_status( 200, $this->call( 'GET', '/tasks/' . $plain->id . '/reviews' ) );
		$this->assertNull( $this->call( 'GET', '/tasks/' . $plain->id . '/reviews' )->get_data() );
	}

	// Helpers.

	/**
	 * A "Regulated article" body.
	 *
	 * @param string $mode Who must approve.
	 * @param int    $min  Different people.
	 * @return array<string, mixed>
	 */
	private function body( string $mode = 'all', int $min = 1 ): array {
		return array(
			'name'  => 'Regulated article ' . wp_generate_password( 4, false ),
			'steps' => array(
				array(
					'name'      => 'Draft',
					'assignees' => array( array( 'type' => 'author' ) ),
					'actions'   => array( 'writeEditContent' ),
				),
				array(
					'name'                   => 'Review',
					'is_approval'            => true,
					'assignees'              => array(),
					'actions'                => array( 'approve' ),
					'review_mode'            => $mode,
					'min_distinct_approvers' => $min,
					'reviewers'              => array(
						array(
							'key'      => 'legal',
							'name'     => 'Legal',
							'assignee' => array(
								'type'  => 'team',
								'value' => $this->legal,
							),
						),
						array(
							'key'      => 'brand',
							'name'     => 'Brand',
							'assignee' => array(
								'type'  => 'user',
								'value' => $this->priya,
							),
						),
					),
				),
				array(
					'name'      => 'Publish',
					'assignees' => array( array( 'type' => 'author' ) ),
					'actions'   => array( 'publish' ),
				),
			),
		);
	}

	/**
	 * A task on a new workflow, submitted into Review by its writer.
	 *
	 * @param array<string, mixed> $body   Workflow body.
	 * @param int|null             $writer Who writes it (the administrator by default).
	 */
	private function submitted_task( array $body, ?int $writer = null ): int {
		wp_set_current_user( $this->admin );
		$response = $this->call( 'POST', '/workflows', $body );
		$this->assert_status( 201, $response );

		$workflow = (int) $response->get_data()['id'];
		$pick     = static fn(): int => $workflow;
		wp_set_current_user( $writer ?? $this->admin );
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Regulated' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		$this->service()->submit( $this->task( $task->id ) );
		$this->assertSame( 'in-review', $this->task( $task->id )->status );
		wp_set_current_user( $this->admin );

		return $task->id;
	}

	/**
	 * A team with members.
	 *
	 * @param string          $name    Name.
	 * @param array<int, int> $members Members.
	 */
	private function team( string $name, array $members ): int {
		$teams = $this->container()->get( TeamRepository::class );
		$id    = $teams->insert( $name, sanitize_title( $name . '-' . wp_generate_password( 6, false ) ), '', $this->admin );
		$teams->add_members( $id, $members, $this->admin );

		return $id;
	}

	/**
	 * The reviewer statuses of the task's Review step's latest attempt, in order.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function statuses( int $task_id ): array {
		$run    = $this->run_of( $task_id );
		$latest = $this->service()->latest_step_runs( $run );
		foreach ( $this->service()->steps( $run ) as $step ) {
			if ( $step->has_reviewers() && isset( $latest[ $step->id ] ) ) {
				return array_map( static fn( $row ): string => $row->status, $this->container()->get( StepReviewRepository::class )->for_step_run( $latest[ $step->id ]->id ) );
			}
		}

		return array();
	}

	/**
	 * Call a route.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Body.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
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
	 * The publish gate's answer for the task's post.
	 *
	 * @param int $task_id Task.
	 */
	private function gate( int $task_id ): \EditorialOrbit\Modules\Workflows\Gate\GateResult {
		$post = get_post( (int) $this->task( $task_id )->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return $this->container()->get( PublishGate::class )->evaluate( $post, $this->admin, 'rest' );
	}

	/**
	 * Notifications of an event, as user IDs.
	 *
	 * @param string $event   Event key.
	 * @param int    $task_id Task.
	 * @return list<int>
	 */
	private function notified( string $event, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE event_type = %s AND task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_notifications', $event, $task_id ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Activity actions logged on the task.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function logged( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $task_id ) );

		return array_values( array_map( 'strval', $actions ) );
	}

	/**
	 * The `meta` of the task's latest entry of an action.
	 *
	 * @param int    $task_id Task.
	 * @param string $action  Action.
	 * @return array<string, mixed>
	 */
	private function last_meta( int $task_id, string $action ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$meta = $wpdb->get_var( $wpdb->prepare( 'SELECT meta FROM %i WHERE task_id = %d AND action = %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_activity', $task_id, $action ) );
		$data = is_string( $meta ) ? json_decode( $meta, true ) : null;

		return is_array( $data ) ? $data : array();
	}

	/**
	 * The task's run.
	 *
	 * @param int $task_id Task.
	 */
	private function run_of( int $task_id ): Run {
		$run = $this->container()->get( RunRepository::class )->find( (int) $this->task( $task_id )->current_run_id );
		$this->assertNotNull( $run );

		return $run;
	}

	/**
	 * A fresh task.
	 *
	 * @param int $task_id Task.
	 */
	private function task( int $task_id ): Task {
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$task = $repository->get( $task_id );
		$this->assertNotNull( $task );

		return $task;
	}

	/**
	 * The workflow service.
	 */
	private function service(): WorkflowService {
		return $this->container()->get( WorkflowService::class );
	}

	/**
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
