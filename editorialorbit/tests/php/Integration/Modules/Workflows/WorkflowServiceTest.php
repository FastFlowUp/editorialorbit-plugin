<?php
/**
 * Workflow engine, templates and runs (M1-T31).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Teams\TeamService;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;

/**
 * EO-WF-001, EO-WF-002, EO-WF-003, EO-WF-009 (versions), R79.
 */
final class WorkflowServiceTest extends WorkflowsTestCase {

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
	 * The built-in "Review and approve": Draft (task author) → Approval (Approver role), default, gates Posts.
	 *
	 * @covers TC-WF-001
	 */
	public function test_default_workflow_is_installed(): void {
		$id       = $this->workflows()->default_workflow_id();
		$repo     = Plugin::instance()->container()->get( WorkflowRepository::class );
		$workflow = $repo->find( $id );

		$this->assertNotNull( $workflow );
		$this->assertSame( 'Review and approve', $workflow->name );
		$this->assertTrue( $workflow->is_builtin );
		$this->assertTrue( $workflow->is_active );
		$this->assertSame( $id, $this->workflows()->default_workflow_id(), 'Installing twice keeps one workflow.' );

		$steps = $repo->steps( (int) $workflow->current_version_id );
		$this->assertSame( array( 'draft', 'approval' ), array_map( static fn( $step ): string => $step->step_key, $steps ) );
		$this->assertTrue( $steps[0]->to_author() );
		$this->assertFalse( $steps[0]->is_approval );
		$this->assertSame( 'eorb_approver', $steps[1]->assignee_of( 'role' ) );
		$this->assertTrue( $steps[1]->is_approval );

		$settings = get_option( 'eorb_settings_workflows' );
		$this->assertSame( $id, $settings['default_workflow_id'] );
		$this->assertTrue( Plugin::instance()->container()->get( \EditorialOrbit\Modules\Plan\Tasks\PostLinker::class )->is_gated( 'post' ) );
	}

	/**
	 * A new task of a gated type starts a run with Draft in progress, logged; the Task shape carries it.
	 *
	 * @covers TC-WF-001e
	 */
	public function test_task_creation_starts_a_run(): void {
		$this->sign_in( 'author' );
		$response = $this->call( 'POST', '/tasks', array( 'title' => 'Q4 pricing explainer' ) );
		$this->assertSame( 201, $response->get_status() );
		$id = (int) $response->get_data()['id'];

		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::ACTIVE, $run->status );
		$this->assertSame( Run::GATE_PENDING, $run->gate_state );
		$this->assertSame( $run->id, $this->task( $id )->current_run_id );
		$this->assertSame(
			array(
				'draft'    => 'in_progress#1',
				'approval' => 'not_started#1',
			),
			$this->step_states( $id )
		);

		$actions = $this->actions( $id );
		$this->assertContains( 'run.started', $actions );
		$this->assertContains( 'step.started', $actions );

		$summary = $response->get_data()['run'];
		$this->assertSame( 'Review and approve', $summary['workflow_name'] );
		$this->assertSame( 'Draft', $summary['current_step']['name'] );
		$this->assertSame(
			array(
				'done'  => 0,
				'total' => 2,
			),
			$summary['progress']
		);
		$this->assertSame( 'pending', $summary['gate_state'] );
	}

	/**
	 * A post type that isn't gated gets no run.
	 *
	 * @covers TC-WF-001f
	 */
	public function test_ungated_type_has_no_run(): void {
		$this->sign_in( 'editor' );
		$id = $this->repository()->insert(
			array(
				'post_type'  => 'page',
				'title'      => 'About us',
				'status'     => 'draft',
				'created_by' => get_current_user_id(),
			)
		);

		$this->assertNull( $this->workflows()->start_run( $this->task( $id ) ) );
		$this->assertNull( $this->run_of( $id ) );
		$this->assertNull( $this->workflows()->run_summary( $this->task( $id ) ) );
	}

	/**
	 * Submit: Draft completes, Approval starts, In review, approvers notified; submitting again is refused.
	 *
	 * @covers TC-WF-002g
	 */
	public function test_submit_moves_the_run_and_notifies_approvers(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$author   = $this->sign_in( 'author' );
		$id       = $this->make_task();

		$response = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'in-review' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'in-review', $response->get_data()['status'] );
		$this->assertSame( 'eorb-in-review', get_post_status( (int) $this->task( $id )->post_id ) );
		$this->assertSame(
			array(
				'draft'    => 'completed#1',
				'approval' => 'in_progress#1',
			),
			$this->step_states( $id )
		);
		$this->assertContains( 'task.submitted', $this->actions( $id ) );
		$this->assertContains( 'step.completed', $this->actions( $id ) );
		$this->assertSame( array( $approver ), $this->notified( 'submitted_for_review', $id ) );

		// The approver can now act on the step; the author no longer can.
		$this->assertFalse( current_user_can( 'eorb_act_on_step', $id ) );
		wp_set_current_user( $approver );
		$this->assertTrue( current_user_can( 'eorb_act_on_step', $id ) );
		$this->assertTrue( current_user_can( 'eorb_approve_task', $id ) );
		wp_set_current_user( $author );

		try {
			$this->workflows()->submit( $this->task( $id ) );
			$this->fail( 'Submitting twice must be refused.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_transition_invalid', $error->error_code() );
		}
		$this->assertSame( array( $approver ), $this->notified( 'submitted_for_review', $id ), 'No duplicate notification.' );
	}

	/**
	 * Without a linked post, submit lists what's missing.
	 *
	 * @covers TC-WF-002b
	 */
	public function test_submit_lists_missing(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task( array( 'create_post' => false ) );

		try {
			$this->workflows()->submit( $this->task( $id ) );
			$this->fail( 'Submit without a post must be refused.' );
		} catch ( RestError $error ) {
			$this->assertSame( 409, $error->status() );
			$this->assertSame( 'post', $error->to_wp_error()->get_error_data()['missing'][0]['type'] );
		}
		$this->assertSame( 'draft', $this->task( $id )->status );
	}

	/**
	 * Withdraw: back to Draft, the approval step resets, a new Draft attempt, logged, approvers told.
	 *
	 * @covers TC-WF-002d
	 */
	public function test_withdraw(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->sign_in( 'author' );
		$id = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );

		$task = $this->workflows()->withdraw( $this->task( $id ) );

		$this->assertSame( 'draft', $task->status );
		$this->assertSame( 'draft', get_post_status( (int) $task->post_id ) );
		$this->assertSame(
			array(
				'draft'    => 'in_progress#2',
				'approval' => 'reset#1',
			),
			$this->step_states( $id )
		);
		$this->assertContains( 'task.withdrawn', $this->actions( $id ) );
		$this->assertSame( array( $approver ), $this->notified( 'withdrawn', $id ) );

		// Submitting again opens a second approval attempt.
		$this->workflows()->submit( $this->task( $id ) );
		$this->assertSame( 'in_progress#2', $this->step_states( $id )['approval'] );
	}

	/**
	 * Approve: step approved with name and time, run complete, gate passed, task Approved, author and publishers notified.
	 *
	 * @covers TC-WF-003
	 */
	public function test_approve_completes_the_run(): void {
		$publisher = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author    = $this->sign_in( 'author' );
		$id        = $this->make_task();
		$approver  = $this->approve( $id );

		$task = $this->task( $id );
		$run  = $this->workflows()->run_for_task( $task );
		$this->assertSame( 'approved', $task->status );
		$this->assertNotNull( $task->completed_at );
		$this->assertNotNull( $run );
		$this->assertSame( Run::COMPLETED, $run->status );
		$this->assertSame( Run::GATE_PASSED, $run->gate_state );
		$this->assertSame( 64, strlen( (string) $run->approved_content_hash ) );
		$this->assertSame( 'approved#1', $this->step_states( $id )['approval'] );

		$row = $this->workflows()->latest_step_runs( $run )[ (int) $run->current_step_id ];
		$this->assertSame( $approver, $row->completed_by );
		$this->assertNotNull( $row->completed_at );

		$this->assertContains( 'step.approved', $this->actions( $id ) );
		$notified = $this->notified( 'approved', $id );
		$this->assertContains( $author, $notified );
		$this->assertContains( $publisher, $notified );
	}

	/**
	 * Approval refusals: in Draft (409), not an approver (403), not assigned (`eorb_not_approver`), own task (`eorb_self_approval`).
	 *
	 * @covers TC-WF-003b
	 * @covers TC-WF-003c
	 * @covers TC-WF-003d
	 * @covers TC-WF-003i
	 */
	public function test_approval_refusals(): void {
		$approver = $this->sign_in( 'eorb_approver' );
		$own      = $this->make_task();
		$this->sign_in( 'author' );
		$id = $this->make_task();

		$expect = function ( int $task_id, string $code ): void {
			try {
				$this->workflows()->approve( $this->task( $task_id ) );
				$this->fail( 'Expected ' . $code );
			} catch ( RestError $error ) {
				$this->assertSame( $code, $error->error_code() );
			}
		};

		wp_set_current_user( $approver );
		$expect( $id, 'eorb_transition_invalid' ); // Still in Draft.

		$this->workflows()->submit( $this->task( $id ) );
		$this->workflows()->submit( $this->task( $own ) );

		$this->sign_in( 'editor' ); // No eorb_approve.
		$expect( $id, 'rest_forbidden' );

		$this->sign_in( 'author' ); // Given eorb_approve, but not in the Approver role.
		wp_get_current_user()->add_cap( 'eorb_approve' );
		$expect( $id, 'eorb_not_approver' );

		wp_set_current_user( $approver );
		$expect( $own, 'eorb_self_approval' );

		$this->assertSame( 'in-review', $this->task( $id )->status );
	}

	/**
	 * R90: an Administrator approves any approval step without being assigned to it.
	 *
	 * @covers TC-WF-003
	 */
	public function test_administrator_approves_any_step(): void {
		$author = $this->sign_in( 'author' );
		$id     = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );

		$admin = $this->sign_in( 'administrator' );
		$this->assertTrue( current_user_can( 'eorb_approve_task', $id ) );
		$task = $this->workflows()->approve( $this->task( $id ) );

		$this->assertSame( 'approved', $task->status );
		$this->assertContains( 'step.approved', $this->actions( $id ) );
		$this->assertNotContains( 'step.self_approved', $this->actions( $id ) );
		$run = $this->run_of( $id ) ?? $this->workflows()->run_for_task( $task );
		$this->assertNotNull( $run );
		$this->assertSame( $admin, $this->workflows()->latest_step_runs( $run )[ (int) $run->current_step_id ]->completed_by );

		wp_set_current_user( $author );
		$this->assertFalse( current_user_can( 'eorb_approve_task', $id ) );
	}

	/**
	 * An Administrator's own task: the self-approval rule (WF rule 6) allows it and logs it.
	 *
	 * @covers TC-WF-003e
	 */
	public function test_administrator_own_task_is_self_approved(): void {
		$this->sign_in( 'administrator' );
		$id = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );

		$this->assertSame( 'approved', $this->workflows()->approve( $this->task( $id ) )->status );
		$this->assertContains( 'step.self_approved', $this->actions( $id ) );
	}

	/**
	 * Moving an approved task back to review resets the approval (gate `reset`, new attempt).
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_back_to_review_resets_approval(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->approve( $id );

		$task = $this->workflows()->transition( $this->task( $id ), 'in-review' );

		$this->assertSame( 'in-review', $task->status );
		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::GATE_RESET, $run->gate_state );
		$this->assertSame( Run::ACTIVE, $run->status );
		$this->assertSame( 'in_progress#2', $this->step_states( $id )['approval'] );
		$this->assertContains( 'approval.reset', $this->actions( $id ) );
		$this->assertNull( $this->task( $id )->completed_at );
	}

	/**
	 * Saving publishes a new version; a run keeps the version it started on; Free can't add steps.
	 *
	 * @covers TC-WF-001c
	 */
	public function test_versions_are_snapshots(): void {
		$this->sign_in( 'administrator' );
		$id          = $this->make_task();
		$workflow_id = $this->workflows()->default_workflow_id();
		$repo        = Plugin::instance()->container()->get( WorkflowRepository::class );
		$before      = $repo->find( $workflow_id );
		$this->assertNotNull( $before );

		$steps            = array_map( static fn( $step ): array => $step->to_definition(), $repo->steps( (int) $before->current_version_id ) );
		$steps[1]['name'] = 'Editor sign-off';
		$version          = $this->workflows()->publish_version( $workflow_id, $steps, 'Review' );

		$after = $repo->find( $workflow_id );
		$this->assertNotNull( $after );
		$this->assertSame( $before->current_version + 1, $version );
		$this->assertSame( 'Review', $after->name );
		$this->assertNotSame( $before->current_version_id, $after->current_version_id );

		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( $before->current_version_id, $run->workflow_version_id );
		$this->assertSame( 'Approval', $repo->steps( $run->workflow_version_id )[1]->name );

		$no_approval = array_values( array_filter( $steps, static fn( array $step ): bool => empty( $step['is_approval'] ) ) );
		try {
			$this->workflows()->publish_version( $workflow_id, $no_approval );
			$this->fail( 'A set without an approval step must be refused.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_workflow_needs_approval', $error->error_code() );
		}
		$this->assertSame( $after->current_version_id, $repo->find( $workflow_id )?->current_version_id );
	}

	/**
	 * R79: deleting a team used by a step publishes a new workflow version with the replacement.
	 */
	public function test_replace_team_publishes_a_new_version(): void {
		$this->sign_in( 'administrator' );
		$container   = Plugin::instance()->container();
		$team        = $container->get( TeamService::class )->create( 'Legal', '', array() );
		$workflow_id = $this->workflows()->default_workflow_id();
		$repo        = $container->get( WorkflowRepository::class );
		$workflow    = $repo->find( $workflow_id );
		$this->assertNotNull( $workflow );

		$steps                   = array_map( static fn( $step ): array => $step->to_definition(), $repo->steps( (int) $workflow->current_version_id ) );
		$steps[1]['assignees'][] = array(
			'type'  => 'team',
			'value' => $team->id,
		);
		$this->workflows()->publish_version( $workflow_id, $steps );
		$with_team = $repo->find( $workflow_id );
		$this->assertNotNull( $with_team );

		$user = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->assertSame(
			1,
			$this->workflows()->replace_team(
				$team->id,
				array(
					'type'  => 'user',
					'value' => $user,
				)
			)
		);

		$replaced = $repo->find( $workflow_id );
		$this->assertNotNull( $replaced );
		$this->assertSame( $with_team->current_version + 1, $replaced->current_version );
		$step = $repo->steps( (int) $replaced->current_version_id )[1];
		$this->assertNull( $step->assignee_of( 'team' ) );
		$this->assertSame( $user, $step->assignee_of( 'user' ) );
		// The earlier version is unchanged.
		$this->assertSame( $team->id, $repo->steps( (int) $with_team->current_version_id )[1]->assignee_of( 'team' ) );
		$this->assertSame( 0, $this->workflows()->replace_team( $team->id, null ), 'Nothing left to replace.' );
	}
}
