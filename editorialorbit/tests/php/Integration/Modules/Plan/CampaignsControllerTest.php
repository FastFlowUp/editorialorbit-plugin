<?php
/**
 * Campaign routes: create, list, change, complete, delete, nesting and progress.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;

/**
 * EO-PLAN-011, EO-PLAN-012, EO-PLAN-013 through `/campaigns`.
 */
final class CampaignsControllerTest extends CampaignsTestCase {

	/**
	 * An editor creates a campaign; it shows in the list and in the task filters.
	 *
	 * @covers TC-PLAN-011
	 */
	public function test_editor_creates_a_campaign_that_shows_in_the_list_and_filters(): void {
		$editor = $this->sign_in( 'editor' );

		$response = $this->call(
			'POST',
			'/campaigns',
			array(
				'title'       => 'Q4 Launch',
				'description' => '<p>Holiday push</p>',
				'color'       => '#D63638',
				'start_date'  => '2026-10-01',
				'end_date'    => '2026-12-31',
				'owner_id'    => $editor,
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'CPN-' . $data['id'], $data['ref'] );
		$this->assertSame( '#d63638', $data['color'] );
		$this->assertSame( '2026-10-01', $data['start_date'] );
		$this->assertSame( $editor, $data['owner']['id'] );
		$this->assertSame( 0, $data['depth'] );
		$this->assertSame( array(), $data['warnings'] );
		$this->assertSame( 0, $data['progress']['total'] );

		$list = $this->call( 'GET', '/campaigns' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertContains( $data['id'], array_column( $list->get_data(), 'id' ) );

		$filters = $this->call( 'GET', '/tasks/filters' );
		$this->assertContains( $data['id'], array_column( $filters->get_data()['campaigns'], 'id' ) );
	}

	/**
	 * No title, or a colour that isn't `#rrggbb`: `400 rest_invalid_param`.
	 *
	 * @covers TC-PLAN-011b
	 */
	public function test_missing_title_and_bad_colour_are_refused(): void {
		$this->sign_in( 'editor' );

		$no_title = $this->call( 'POST', '/campaigns', array( 'color' => '#3858e9' ) );
		$this->assertSame( 400, $no_title->get_status() );
		$this->assertSame( 'rest_invalid_param', $no_title->get_data()['code'] );
		$this->assertArrayHasKey( 'title', $no_title->get_data()['data']['params'] );

		$red = $this->call(
			'POST',
			'/campaigns',
			array(
				'title' => 'Q4',
				'color' => 'red',
			)
		);
		$this->assertSame( 400, $red->get_status() );
		$this->assertSame( 'rest_invalid_param', $red->get_data()['code'] );
		$this->assertArrayHasKey( 'color', $red->get_data()['data']['params'] );
	}

	/**
	 * End before start: `400 eorb_dates_invalid`, on create and on change.
	 *
	 * @covers TC-PLAN-011c
	 */
	public function test_end_before_start_is_refused(): void {
		$this->sign_in( 'editor' );

		$response = $this->call(
			'POST',
			'/campaigns',
			array(
				'title'      => 'Q4',
				'start_date' => '2026-10-01',
				'end_date'   => '2026-09-30',
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_dates_invalid', $response->get_data()['code'] );

		$id    = $this->make_campaign( array( 'start_date' => '2026-10-01' ) );
		$patch = $this->call( 'PATCH', '/campaigns/' . $id, array( 'end_date' => '2026-09-01' ) );
		$this->assertSame( 400, $patch->get_status() );
		$this->assertSame( 'eorb_dates_invalid', $patch->get_data()['code'] );
	}

	/**
	 * Deleting a campaign with 4 tasks soft-deletes it and only unlinks the tasks.
	 *
	 * @covers TC-PLAN-011d
	 */
	public function test_delete_soft_deletes_and_unlinks_tasks(): void {
		$this->sign_in( 'editor' );
		$id    = $this->make_campaign();
		$other = $this->make_campaign( array( 'title' => 'Pricing' ) );

		$tasks = array(
			$this->make_task( array( 'campaign_id' => $id ) ),
			$this->make_task( array( 'campaign_id' => $id ) ),
			$this->make_task( array( 'campaign_id' => $id ) ),
			$this->make_task( array( 'campaign_id' => $other ) ),
		);
		$this->link( $tasks[3], array( $id ) );

		$response = $this->call( 'DELETE', '/campaigns/' . $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), $response->get_data()['deleted'] );
		$this->assertSame( 4, $response->get_data()['tasks_unlinked'] );

		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$this->assertNull( $campaigns->get( $id ) );
		$this->assertNotNull( $campaigns->get( $id, true )?->deleted_at );

		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		foreach ( array_slice( $tasks, 0, 3 ) as $task_id ) {
			$task = $repository->get( $task_id );
			$this->assertNotNull( $task );
			$this->assertNull( $task->campaign_id );
			$this->assertSame( 'Pricing explainer', $task->title );
		}
		$this->assertSame( $other, $repository->get( $tasks[3] )?->campaign_id );
		$this->assertSame( array(), $campaigns->linked_ids( array( $tasks[3] ) ) );

		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $id )->get_status() );
	}

	/**
	 * Mark Completed: `completed_at` stored, hidden by default, shown with the Completed filter.
	 *
	 * @covers TC-PLAN-011e
	 */
	public function test_completed_campaigns_leave_the_default_list(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_campaign();

		$response = $this->call( 'PATCH', '/campaigns/' . $id, array( 'status' => 'completed' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'completed', $response->get_data()['status'] );
		$this->assertNotNull( $response->get_data()['completed_at'] );

		$this->assertNotContains( $id, array_column( $this->call( 'GET', '/campaigns' )->get_data(), 'id' ) );
		$this->assertContains( $id, array_column( $this->call( 'GET', '/campaigns', array( 'status' => 'completed' ) )->get_data(), 'id' ) );
		$this->assertContains( 'campaign.completed', $this->actions( $id ) );

		$reopened = $this->call( 'PATCH', '/campaigns/' . $id, array( 'status' => 'active' ) );
		$this->assertNull( $reopened->get_data()['completed_at'] );
	}

	/**
	 * An author can read but not create, change or delete; signed out gets 401.
	 *
	 * @covers TC-PLAN-011f
	 */
	public function test_author_cannot_manage_campaigns(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_campaign();

		$this->sign_in( 'author' );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $id )->get_status() );
		foreach ( array( array( 'POST', '/campaigns' ), array( 'PATCH', '/campaigns/' . $id ), array( 'DELETE', '/campaigns/' . $id ) ) as $call ) {
			$response = $this->call( $call[0], $call[1], array( 'title' => 'Mine' ) );
			$this->assertSame( 403, $response->get_status(), $call[0] );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		}
		$this->assertFalse( $this->call( 'GET', '/campaigns/' . $id )->get_data()['can']['edit'] );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/campaigns' )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', '/campaigns' )->get_status() );
	}

	/**
	 * PATCH ignores `parent_id`: moves have their own route.
	 *
	 * @covers TC-PLAN-012b
	 */
	public function test_patch_ignores_parent_id(): void {
		$this->sign_in( 'editor' );
		$a = $this->make_campaign( array( 'title' => 'A' ) );
		$b = $this->make_campaign(
			array(
				'title'     => 'B',
				'parent_id' => $a,
			)
		);

		$response = $this->call( 'PATCH', '/campaigns/' . $a, array( 'parent_id' => $b ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['parent_id'] );
		$this->assertSame( 0, $response->get_data()['depth'] );
	}

	/**
	 * Filtering tasks by a parent includes its sub-campaigns' tasks unless switched off.
	 *
	 * @covers TC-PLAN-012c
	 * @covers TC-PLAN-025
	 */
	public function test_task_filter_includes_sub_campaigns_by_default(): void {
		$this->sign_in( 'editor' );
		$p = $this->make_campaign( array( 'title' => 'P' ) );
		$c = $this->make_campaign(
			array(
				'title'     => 'C',
				'parent_id' => $p,
			)
		);
		$g = $this->make_campaign(
			array(
				'title'     => 'G',
				'parent_id' => $c,
			)
		);

		$in_p      = $this->make_task( array( 'campaign_id' => $p ) );
		$in_c      = $this->make_task( array( 'campaign_id' => $c ) );
		$in_g      = $this->make_task();
		$elsewhere = $this->make_task();
		$this->link( $in_g, array( $g ) );

		$ids = array_column( $this->call( 'GET', '/tasks', array( 'campaign' => array( $p ) ) )->get_data(), 'id' );
		sort( $ids );
		$this->assertSame( array( $in_p, $in_c, $in_g ), $ids );
		$this->assertNotContains( $elsewhere, $ids );

		$direct = array_column(
			$this->call(
				'GET',
				'/tasks',
				array(
					'campaign'              => array( $p ),
					'include_sub_campaigns' => false,
				)
			)->get_data(),
			'id'
		);
		$this->assertSame( array( $in_p ), $direct );

		$task = $this->call( 'GET', '/tasks/' . $in_g )->get_data();
		$this->assertNull( $task['campaign'] );
		$this->assertSame( array( $g ), array_column( $task['linked_campaigns'], 'id' ) );
	}

	/**
	 * A 6th level is refused with `400 eorb_campaign_depth`.
	 *
	 * @covers TC-PLAN-012d
	 */
	public function test_sixth_level_is_refused(): void {
		$this->sign_in( 'editor' );
		$parent = 0;
		for ( $level = 1; $level <= 5; $level++ ) {
			$parent = $this->make_campaign(
				array(
					'title'     => 'Level ' . $level,
					'parent_id' => 0 === $parent ? null : $parent,
				)
			);
		}

		$this->assertSame( 4, $this->call( 'GET', '/campaigns/' . $parent )->get_data()['depth'] );

		$response = $this->call(
			'POST',
			'/campaigns',
			array(
				'title'     => 'Level 6',
				'parent_id' => $parent,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_campaign_depth', $response->get_data()['code'] );
	}

	/**
	 * A sub-campaign takes its parent's dates by default; its own dates outside warn only.
	 *
	 * @covers TC-PLAN-019b
	 * @covers TC-PLAN-021
	 */
	public function test_sub_campaign_dates_default_from_the_parent_and_outside_dates_warn(): void {
		$this->sign_in( 'editor' );
		$parent = $this->make_campaign(
			array(
				'start_date' => '2026-10-01',
				'end_date'   => '2026-12-31',
			)
		);

		$child = $this->call(
			'POST',
			'/campaigns',
			array(
				'title'     => 'EMEA push',
				'parent_id' => $parent,
			)
		)->get_data();
		$this->assertSame( '2026-10-01', $child['start_date'] );
		$this->assertSame( '2026-12-31', $child['end_date'] );
		$this->assertSame( 1, $child['depth'] );

		$late = $this->call(
			'POST',
			'/campaigns',
			array(
				'title'     => 'January follow-up',
				'parent_id' => $parent,
				'end_date'  => '2027-01-31',
			)
		);
		$this->assertSame( 201, $late->get_status() );
		$this->assertSame( array( 'outside_parent_dates' ), $late->get_data()['warnings'] );
		$this->assertTrue( $late->get_data()['outside_parent_dates'] );
	}

	/**
	 * 10 tasks, 4 published, 2 overdue: tasks with status, counts, 40% published, overdue 2.
	 *
	 * @covers TC-PLAN-013c
	 */
	public function test_campaign_page_counts_and_tasks(): void {
		$this->sign_in( 'editor' );
		$id   = $this->make_campaign();
		$past = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		for ( $i = 1; $i <= 10; $i++ ) {
			$columns = array( 'campaign_id' => $id );
			if ( $i <= 4 ) {
				$columns['status'] = 'published';
			} elseif ( $i <= 6 ) {
				$columns['due_at'] = $past;
			}
			$this->make_task( $columns );
		}

		$data = $this->call( 'GET', '/campaigns/' . $id, array( 'include' => array( 'tasks' ) ) )->get_data();

		$this->assertCount( 10, $data['tasks'] );
		$this->assertSame( 2, count( array_filter( array_column( $data['tasks'], 'is_overdue' ) ) ) );
		$this->assertSame( 4, $data['own']['by_status']['published'] );
		$this->assertSame( 6, $data['own']['by_status']['draft'] );
		$this->assertSame( 40, $data['rollup']['published_pct'] );
		$this->assertSame( 2, $data['rollup']['overdue'] );
		$this->assertSame(
			array(
				'done'  => 4,
				'late'  => 2,
				'other' => 4,
				'total' => 10,
			),
			$data['progress']
		);
	}

	/**
	 * Ended campaign with every task published: on track, progress 100%.
	 *
	 * @covers TC-PLAN-013e
	 */
	public function test_ended_campaign_all_published_is_on_track(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_campaign(
			array(
				'start_date' => '2026-01-01',
				'end_date'   => '2026-01-31',
			)
		);
		$this->make_task(
			array(
				'campaign_id' => $id,
				'status'      => 'published',
			)
		);
		$this->make_task(
			array(
				'campaign_id' => $id,
				'status'      => 'published',
			)
		);

		$data = $this->call( 'GET', '/campaigns/' . $id )->get_data();

		$this->assertSame( 'on_track', $data['health'] );
		$this->assertSame( 100, $data['rollup']['published_pct'] );
		$this->assertSame( $data['progress']['total'], $data['progress']['done'] );
	}

	/**
	 * Delete with sub-campaigns asks for a choice, then `move_up` re-parents them.
	 *
	 * @covers TC-PLAN-023b
	 */
	public function test_delete_with_children_needs_a_choice_and_moves_them_up(): void {
		$this->sign_in( 'editor' );
		$top    = $this->make_campaign( array( 'title' => 'Brand 2026' ) );
		$middle = $this->make_campaign(
			array(
				'title'     => 'Q4',
				'parent_id' => $top,
			)
		);
		$child  = $this->make_campaign(
			array(
				'title'     => 'EMEA',
				'parent_id' => $middle,
			)
		);
		$grand  = $this->make_campaign(
			array(
				'title'     => 'Webinars',
				'parent_id' => $child,
			)
		);
		$this->make_task( array( 'campaign_id' => $middle ) );
		$this->make_task( array( 'campaign_id' => $grand ) );

		$refused = $this->call( 'DELETE', '/campaigns/' . $middle );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'eorb_children_choice_required', $refused->get_data()['code'] );
		$this->assertSame(
			array(
				'campaigns' => 3,
				'tasks'     => 2,
			),
			$refused->get_data()['data']['counts']
		);

		$response = $this->call( 'DELETE', '/campaigns/' . $middle, array( 'children' => 'move_up' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $child ), $response->get_data()['moved_up'] );
		$this->assertSame( 1, $response->get_data()['tasks_unlinked'] );

		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$moved = $campaigns->get( $child );
		$this->assertSame( $top, $moved?->parent_id );
		$this->assertSame( 1, $moved?->depth );
		$this->assertSame( '/' . $top . '/' . $child . '/', $moved?->path );
		$this->assertSame( '/' . $top . '/' . $child . '/' . $grand . '/', $campaigns->get( $grand )?->path );
		$this->assertSame( 2, $campaigns->get( $grand )?->depth );
	}

	/**
	 * Campaign references resolve once Pro binds the campaign lookup.
	 *
	 * @covers TC-PLAN-032
	 */
	public function test_campaign_refs_resolve(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_campaign();

		$response = $this->call( 'GET', '/refs/CPN-' . $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'campaign', $response->get_data()['type'] );
	}

	/**
	 * A members-only campaign is hidden from others (404, not listed); a sub-campaign inherits
	 * its parent's members by default.
	 *
	 * @covers TC-PLAN-024
	 * @group security
	 */
	public function test_members_only_campaign_and_inheriting_child_are_hidden_from_others(): void {
		$this->sign_in( 'editor' );
		$member = self::factory()->user->create( array( 'role' => 'author' ) );
		$id     = $this->make_campaign(
			array(
				'members' => array(
					'users' => array( $member ),
					'roles' => array(),
				),
			)
		);
		$child  = $this->make_campaign(
			array(
				'title'     => 'EMEA',
				'parent_id' => $id,
			)
		);
		$this->assertTrue( $this->call( 'GET', '/campaigns/' . $child )->get_data()['inherit_from_parent'] );

		wp_set_current_user( $member );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $id )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $child )->get_status() );

		$this->sign_in( 'author' );
		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $id )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $child )->get_status() );
		$this->assertNotContains( $id, array_column( $this->call( 'GET', '/campaigns' )->get_data(), 'id' ) );
	}

	/**
	 * Activity actions for a campaign, oldest first.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return list<string>
	 */
	private function actions( int $campaign_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( "SELECT action FROM %i WHERE object_type = 'campaign' AND object_id = %d ORDER BY id", $wpdb->prefix . 'eorb_activity', $campaign_id ) );

		return array_values( array_map( 'strval', $actions ) );
	}
}
