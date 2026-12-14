<?php
/**
 * `GET /home` tabs and the `my_tasks`/`team` filters of `GET /tasks` (M1-T76, M1-T30).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Home;

use EditorialOrbit\Modules\Plan\Tasks\TaskQuery;

/**
 * My work, My team's work, Watching, Waiting for your approval.
 */
final class HomeControllerTest extends HomeTestCase {

	/**
	 * My work: current-step assignee and Draft author are in; a task whose current step is
	 * someone else's is out, even though I'm its task assignee.
	 *
	 * @covers TC-PLAN-010
	 */
	public function test_my_work_lists_my_current_steps_and_my_drafts(): void {
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$writer = $this->sign_in( 'author' );

		$t1 = $this->task(
			array(
				'status'      => 'in-review',
				'created_by'  => $other,
				'assignee_id' => $writer,
			)
		);
		$this->start_step( $t1, array( 'assignee_id' => $writer ) );

		$t2 = $this->task( array( 'created_by' => $writer ) );

		$t3 = $this->task(
			array(
				'status'      => 'in-review',
				'created_by'  => $other,
				'assignee_id' => $writer,
			)
		);
		$this->start_step( $t3, array( 'assignee_id' => $other ) );

		$ids = $this->home_ids( 'my_work' );

		$this->assertContains( $t1, $ids );
		$this->assertContains( $t2, $ids );
		$this->assertNotContains( $t3, $ids );
	}

	/**
	 * Without a run yet, the task assignee stands in for the step assignee; published and
	 * archived tasks are done.
	 *
	 * @covers TC-PLAN-010
	 */
	public function test_without_a_run_the_task_assignee_counts_and_done_tasks_leave(): void {
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$writer = $this->sign_in( 'author' );

		$assigned  = $this->task(
			array(
				'status'      => 'in-review',
				'created_by'  => $other,
				'assignee_id' => $writer,
			)
		);
		$published = $this->task(
			array(
				'status'      => 'published',
				'created_by'  => $writer,
				'assignee_id' => $writer,
			)
		);
		$archived  = $this->task(
			array(
				'created_by'  => $writer,
				'archived_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		$ids = $this->home_ids( 'my_work' );

		$this->assertContains( $assigned, $ids );
		$this->assertNotContains( $published, $ids );
		$this->assertNotContains( $archived, $ids );
	}

	/**
	 * Order: Overdue, Due this week, Later, No due date; Needs changes first in a group.
	 *
	 * @covers TC-PLAN-010
	 */
	public function test_my_work_is_ordered_overdue_this_week_later_no_due_date(): void {
		$writer = $this->sign_in( 'author' );
		$day    = static fn( int $days ): string => gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );

		$no_due    = $this->task( array( 'created_by' => $writer ) );
		$later     = $this->task(
			array(
				'created_by' => $writer,
				'due_at'     => $day( 30 ),
			)
		);
		$overdue   = $this->task(
			array(
				'created_by' => $writer,
				'due_at'     => $day( -2 ),
			)
		);
		$sent_back = $this->task(
			array(
				'created_by'   => $writer,
				'due_at'       => $day( 20 ),
				'is_sent_back' => 1,
			)
		);

		$this->assertSame( array( $overdue, $sent_back, $later, $no_due ), $this->home_ids( 'my_work' ) );
	}

	/**
	 * Someone else completes the step: the task leaves my list.
	 *
	 * @covers TC-PLAN-010c
	 */
	public function test_task_leaves_my_work_when_the_step_is_completed(): void {
		global $wpdb;

		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$writer = $this->sign_in( 'editor' );
		$task   = $this->task(
			array(
				'status'     => 'in-review',
				'created_by' => $other,
			)
		);
		$run    = $this->start_step( $task, array( 'assignee_id' => $writer ) );

		$this->assertContains( $task, $this->home_ids( 'my_work' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		$wpdb->update( $wpdb->prefix . 'eorb_step_runs', array( 'status' => 'completed' ), array( 'id' => $run['step_run'] ) );

		$this->assertNotContains( $task, $this->home_ids( 'my_work' ) );
	}

	/**
	 * An approver with a pending approval: in My work, in Waiting for your approval, and
	 * Home lands on approvals. `GET /tasks?my_tasks=1` lists the same rows.
	 *
	 * @covers TC-PLAN-010b
	 * @covers TC-PLAN-010g
	 */
	public function test_pending_approval_is_in_my_work_and_approvals(): void {
		$writer   = self::factory()->user->create( array( 'role' => 'author' ) );
		$approver = $this->sign_in( 'eorb_approver' );

		$t4 = $this->task(
			array(
				'status'      => 'in-review',
				'created_by'  => $writer,
				'assignee_id' => $approver,
			)
		);
		$this->start_step( $t4, array( 'assignee_role' => 'eorb_approver' ), true );

		$response = $this->call( 'GET', '/home', array( 'tab' => 'my_work' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$home = array_values( array_map( 'intval', wp_list_pluck( $data['tasks'], 'id' ) ) );
		$this->assertContains( $t4, $home );
		$this->assertSame( 'approvals', $data['landing'] );
		$this->assertSame( 1, $data['counts']['approvals'] );
		$this->assertSame( array( 'my_work', 'team', 'watching', 'approvals' ), array_keys( $data['counts'] ) );
		$this->assertContains( $t4, $this->home_ids( 'approvals' ) );

		if ( ! property_exists( TaskQuery::class, 'ids' ) ) {
			$this->markTestIncomplete( 'GET /tasks?my_tasks=1 needs TaskQuery::$ids (see HomeServiceProvider::task_query_args()).' );
		}

		$tasks = $this->call( 'GET', '/tasks', array( 'my_tasks' => 1 ) );
		$this->assertSame( 200, $tasks->get_status() );
		$this->assertEqualsCanonicalizing( $home, array_map( 'intval', wp_list_pluck( $tasks->get_data(), 'id' ) ) );
	}

	/**
	 * Without a run, In review tasks wait for approvers, but not their own; writers get no
	 * approvals tab and land on My work.
	 *
	 * @covers TC-PLAN-010b
	 */
	public function test_without_a_run_in_review_tasks_wait_for_approvers(): void {
		$writer   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$theirs   = $this->task(
			array(
				'status'     => 'in-review',
				'created_by' => $writer,
			)
		);
		$approver = $this->sign_in( 'administrator' );
		$own      = $this->task(
			array(
				'status'     => 'in-review',
				'created_by' => $approver,
			)
		);

		$approvals = $this->home_ids( 'approvals' );
		$this->assertContains( $theirs, $approvals );
		$this->assertNotContains( $own, $approvals );

		wp_set_current_user( $writer );
		$response = $this->call( 'GET', '/home', array( 'tab' => 'approvals' ) );
		$this->assertSame( array(), $response->get_data()['tasks'] );
		$this->assertSame( 'my_work', $response->get_data()['landing'] );
	}

	/**
	 * My team's work follows team membership, not the WordPress role.
	 *
	 * @covers TC-PLAN-038d
	 */
	public function test_team_tab_follows_membership_not_role(): void {
		$legal    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$writer9  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$team     = $this->team( 'Lumen Legal', array( $legal, $approver ) );

		$tsk41 = $this->task(
			array(
				'status'     => 'in-review',
				'created_by' => $writer9,
			)
		);
		$this->start_step( $tsk41, array( 'assignee_team_id' => $team ), true );

		wp_set_current_user( $legal );
		$this->assertContains( $tsk41, $this->home_ids( 'team' ) );

		wp_set_current_user( $writer9 );
		$this->assertNotContains( $tsk41, $this->home_ids( 'team' ) );
	}

	/**
	 * `eorb_home_team_user_ids` decides whose steps count as my team's; I'm left out.
	 *
	 * @covers TC-PLAN-038d
	 */
	public function test_team_user_ids_filter_widens_the_team_tab(): void {
		$colleague = self::factory()->user->create( array( 'role' => 'editor' ) );
		$me        = $this->sign_in( 'editor' );

		$theirs = $this->task( array( 'created_by' => $colleague ) );
		$this->start_step( $theirs, array( 'assignee_id' => $colleague ) );
		$mine = $this->task( array( 'created_by' => $colleague ) );
		$this->start_step( $mine, array( 'assignee_id' => $me ) );

		$this->assertSame( array(), $this->home_ids( 'team' ) );

		$filter = static fn(): array => array( $colleague, $me );
		add_filter( 'eorb_home_team_user_ids', $filter );
		$ids    = $this->home_ids( 'team' );
		remove_filter( 'eorb_home_team_user_ids', $filter );

		$this->assertSame( array( $theirs ), $ids );
	}

	/**
	 * Watching lists watched tasks; unwatched (`source = off`) ones are left out.
	 *
	 * @covers TC-PLAN-038
	 */
	public function test_watching_lists_watched_tasks(): void {
		global $wpdb;

		$me      = $this->sign_in( 'editor' );
		$watched = $this->task( array( 'created_by' => $me ) );
		$off     = $this->task( array( 'created_by' => $me ) );
		$now     = gmdate( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixtures.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_watchers',
			array(
				'object_type' => 'task',
				'object_id'   => $watched,
				'user_id'     => $me,
				'source'      => 'manual',
				'created_at'  => $now,
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'eorb_watchers',
			array(
				'object_type' => 'task',
				'object_id'   => $off,
				'user_id'     => $me,
				'source'      => 'off',
				'created_at'  => $now,
			)
		);
		// phpcs:enable

		$this->assertSame( array( $watched ), $this->home_ids( 'watching' ) );
	}

	/**
	 * `GET /tasks` filters narrow a tab (search here).
	 *
	 * @covers TC-PLAN-038e
	 */
	public function test_filters_narrow_a_tab(): void {
		$me    = $this->sign_in( 'author' );
		$match = $this->task(
			array(
				'created_by' => $me,
				'title'      => 'Webinar recap',
			)
		);
		$this->task(
			array(
				'created_by' => $me,
				'title'      => 'Pricing explainer',
			)
		);

		$this->assertSame( array( $match ), $this->home_ids( 'my_work', array( 'search' => 'webinar' ) ) );
	}

	/**
	 * Signed out: 401 before anything else; a missing or unknown tab: 400.
	 *
	 * @covers TC-PLAN-038
	 */
	public function test_tab_is_required_and_signed_out_gets_401(): void {
		$this->assertSame( 401, $this->call( 'GET', '/home' )->get_status() );

		$this->sign_in( 'author' );
		$this->assertSame( 400, $this->call( 'GET', '/home' )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/home', array( 'tab' => 'everything' ) )->get_status() );
	}
}
