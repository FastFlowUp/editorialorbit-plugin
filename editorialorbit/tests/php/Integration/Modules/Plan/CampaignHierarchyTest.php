<?php
/**
 * Sub-campaigns: create, move, delete, roll-up and the dates warning (M1-T100, M1-T101).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;

/**
 * EO-PLAN-012, EO-PLAN-019…023 and EO-PLAN-025 through `/campaigns`.
 */
final class CampaignHierarchyTest extends CampaignsTestCase {

	/**
	 * Adding a sub-campaign writes an activity entry on the child and on the parent.
	 *
	 * @covers TC-PLAN-019b
	 */
	public function test_new_sub_campaign_is_logged_on_both_campaigns(): void {
		$this->sign_in( 'editor' );
		$parent = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$child  = $this->make_campaign(
			array(
				'title'     => 'EMEA push',
				'parent_id' => $parent,
			)
		);

		$this->assertSame( array( 'campaign.created' ), $this->activity( $child ) );
		$this->assertSame( array( 'campaign.created', 'campaign.updated' ), $this->activity( $parent ) );

		$kids = $this->call( 'GET', '/campaigns', array( 'parent' => $parent ) )->get_data();
		$this->assertSame( array( $child ), array_column( $kids, 'id' ) );
		$this->assertSame( 1, $this->call( 'GET', '/campaigns/' . $parent )->get_data()['child_count'] );
	}

	/**
	 * A move takes the whole subtree; paths and depths update; one `campaign.moved` entry;
	 * `eorb_campaign_moved` fires; moving back to the top level works too.
	 *
	 * @covers TC-PLAN-012
	 * @covers TC-PLAN-022
	 */
	public function test_move_takes_the_whole_subtree(): void {
		$this->sign_in( 'editor' );
		$brand    = $this->make_campaign( array( 'title' => 'Brand 2026' ) );
		$q4       = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$emea     = $this->make_campaign(
			array(
				'title'     => 'EMEA push',
				'parent_id' => $q4,
			)
		);
		$webinars = $this->make_campaign(
			array(
				'title'     => 'Webinars',
				'parent_id' => $emea,
			)
		);

		$fired = array();
		$watch = static function ( Campaign $campaign, ?int $old_parent, ?int $new_parent ) use ( &$fired ): void {
			$fired[] = array( $campaign->id, $old_parent, $new_parent );
		};
		add_action( 'eorb_campaign_moved', $watch, 10, 3 );

		$response = $this->call( 'POST', '/campaigns/' . $emea . '/move', array( 'parent_id' => $brand ) );

		remove_action( 'eorb_campaign_moved', $watch, 10 );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( $brand, $data['parent_id'] );
		$this->assertSame( 1, $data['depth'] );
		$this->assertSame( 1, $data['moved_descendants'] );
		$this->assertSame( array( array( $emea, $q4, $brand ) ), $fired );

		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$this->assertSame( '/' . $brand . '/' . $emea . '/', $campaigns->get( $emea )?->path );
		$this->assertSame( '/' . $brand . '/' . $emea . '/' . $webinars . '/', $campaigns->get( $webinars )?->path );
		$this->assertSame( 2, $campaigns->get( $webinars )?->depth );
		$this->assertSame( $emea, $campaigns->get( $webinars )?->parent_id );

		$moved = $this->entries( $emea, 'campaign.moved' );
		$this->assertCount( 1, $moved );
		$this->assertSame( array( 'parent_id' => $q4 ), json_decode( (string) $moved[0]['before_value'], true ) );
		$this->assertSame( array( 'parent_id' => $brand ), json_decode( (string) $moved[0]['after_value'], true ) );

		// The old parent no longer counts the moved tasks; the new one does.
		$task = $this->make_task( array( 'campaign_id' => $webinars ) );
		$this->assertSame( 0, $this->call( 'GET', '/campaigns/' . $q4 )->get_data()['rollup']['tasks_total'] );
		$this->assertSame( 1, $this->call( 'GET', '/campaigns/' . $brand )->get_data()['rollup']['tasks_total'] );
		$this->assertGreaterThan( 0, $task );

		// To the top level.
		$top = $this->call( 'POST', '/campaigns/' . $emea . '/move', array( 'parent_id' => 0 ) )->get_data();
		$this->assertNull( $top['parent_id'] );
		$this->assertSame( 0, $top['depth'] );
		$campaigns->forget();
		$this->assertSame( '/' . $emea . '/' . $webinars . '/', $campaigns->get( $webinars )?->path );
		$this->assertSame( 1, $campaigns->get( $webinars )?->depth );

		// Moving to where it already is changes nothing and logs nothing.
		$this->call( 'POST', '/campaigns/' . $emea . '/move', array( 'parent_id' => 0 ) );
		$this->assertCount( 2, $this->entries( $emea, 'campaign.moved' ) );
	}

	/**
	 * The target can't be the campaign itself or one of its descendants.
	 *
	 * @covers TC-PLAN-012b
	 */
	public function test_move_into_itself_is_a_cycle(): void {
		$this->sign_in( 'editor' );
		$a = $this->make_campaign( array( 'title' => 'A' ) );
		$b = $this->make_campaign(
			array(
				'title'     => 'B',
				'parent_id' => $a,
			)
		);
		$c = $this->make_campaign(
			array(
				'title'     => 'C',
				'parent_id' => $b,
			)
		);

		foreach ( array( $a, $b, $c ) as $target ) {
			$response = $this->call( 'POST', '/campaigns/' . $a . '/move', array( 'parent_id' => $target ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'eorb_campaign_cycle', $response->get_data()['code'] );
			$this->assertSame( 'A campaign can\'t be inside itself.', $response->get_data()['message'] );
		}

		$this->container()->get( CampaignRepository::class )->forget();
		$this->assertNull( $this->container()->get( CampaignRepository::class )->get( $a )?->parent_id );
	}

	/**
	 * A move that would put any descendant on a 6th level is refused, naming the deepest one.
	 *
	 * @covers TC-PLAN-012d
	 * @covers TC-PLAN-022b
	 */
	public function test_move_too_deep_names_the_deepest_branch(): void {
		$this->sign_in( 'editor' );
		$chain = array();
		for ( $level = 1; $level <= 4; $level++ ) {
			$chain[ $level ] = $this->make_campaign(
				array(
					'title'     => 'Level ' . $level,
					'parent_id' => 1 === $level ? null : $chain[ $level - 1 ],
				)
			);
		}

		$x = $this->make_campaign( array( 'title' => 'Programme X' ) );
		$y = $this->make_campaign(
			array(
				'title'     => 'Webinars',
				'parent_id' => $x,
			)
		);

		// Under level 4, Webinars would be level 6.
		$refused = $this->call( 'POST', '/campaigns/' . $x . '/move', array( 'parent_id' => $chain[4] ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'eorb_campaign_depth', $refused->get_data()['code'] );
		$this->assertSame( $y, $refused->get_data()['data']['deepest']['id'] );
		$this->assertSame( 'Webinars', $refused->get_data()['data']['deepest']['title'] );
		$this->assertStringContainsString( 'Webinars', $refused->get_data()['message'] );

		// Under level 3 it fits exactly: Webinars lands on level 5.
		$ok = $this->call( 'POST', '/campaigns/' . $x . '/move', array( 'parent_id' => $chain[3] ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->container()->get( CampaignRepository::class )->forget();
		$this->assertSame( Campaign::MAX_DEPTH, $this->container()->get( CampaignRepository::class )->get( $y )?->depth );
	}

	/**
	 * The move route checks permission before its parameters; bad targets are refused.
	 *
	 * @covers TC-PLAN-011f
	 */
	public function test_move_needs_manage_campaigns_and_a_real_target(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/campaigns/' . $campaign . '/move', array( 'parent_id' => 'nonsense' ) )->get_status() );

		$this->sign_in( 'author' );
		$this->assertSame( 403, $this->call( 'POST', '/campaigns/' . $campaign . '/move', array( 'parent_id' => 0 ) )->get_status() );

		$this->sign_in( 'editor' );
		$this->assertSame( 400, $this->call( 'POST', '/campaigns/' . $campaign . '/move' )->get_status() );
		$missing = $this->call( 'POST', '/campaigns/' . $campaign . '/move', array( 'parent_id' => 999999 ) );
		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( 'rest_invalid_param', $missing->get_data()['code'] );
		$this->assertSame( 404, $this->call( 'POST', '/campaigns/999999/move', array( 'parent_id' => 0 ) )->get_status() );
	}

	/**
	 * Delete without a choice reports the counts; "delete" soft-deletes the subtree and unlinks
	 * its tasks without deleting them.
	 *
	 * @covers TC-PLAN-023
	 * @covers TC-PLAN-023c
	 */
	public function test_delete_all_sub_campaigns_unlinks_tasks(): void {
		$this->sign_in( 'editor' );
		$parent = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$one    = $this->make_campaign(
			array(
				'title'     => 'EMEA',
				'parent_id' => $parent,
			)
		);
		$two    = $this->make_campaign(
			array(
				'title'     => 'APAC',
				'parent_id' => $parent,
			)
		);

		$tasks = array();
		foreach ( array( $parent, $parent, $one, $one, $two, $two ) as $campaign_id ) {
			$tasks[] = $this->make_task( array( 'campaign_id' => $campaign_id ) );
		}

		$refused = $this->call( 'DELETE', '/campaigns/' . $parent );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame(
			array(
				'campaigns' => 3,
				'tasks'     => 6,
			),
			$refused->get_data()['data']['counts']
		);

		$response = $this->call( 'DELETE', '/campaigns/' . $parent, array( 'children' => 'delete' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $parent, $one, $two ), $response->get_data()['deleted'] );
		$this->assertSame( array(), $response->get_data()['moved_up'] );
		$this->assertSame( 6, $response->get_data()['tasks_unlinked'] );

		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $one )->get_status() );
		$repo = $this->container()->get( TaskRepository::class );
		$repo->forget();
		foreach ( $tasks as $task_id ) {
			$task = $repo->get( $task_id );
			$this->assertNotNull( $task, 'Tasks are never deleted.' );
			$this->assertNull( $task->campaign_id );
		}
		$this->assertSame( array( 'campaign.created', 'campaign.deleted' ), $this->activity( $one ) );
	}

	/**
	 * Move up from a top-level parent makes the children top level.
	 *
	 * @covers TC-PLAN-023b
	 */
	public function test_move_up_from_the_top_level(): void {
		$this->sign_in( 'editor' );
		$parent = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$child  = $this->make_campaign(
			array(
				'title'     => 'EMEA',
				'parent_id' => $parent,
			)
		);
		$grand  = $this->make_campaign(
			array(
				'title'     => 'Webinars',
				'parent_id' => $child,
			)
		);

		$response = $this->call( 'DELETE', '/campaigns/' . $parent, array( 'children' => 'move_up' ) );
		$this->assertSame( array( $parent ), $response->get_data()['deleted'] );
		$this->assertSame( array( $child ), $response->get_data()['moved_up'] );

		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$this->assertNull( $campaigns->get( $child )?->parent_id );
		$this->assertSame( '/' . $child . '/', $campaigns->get( $child )?->path );
		$this->assertSame( 0, $campaigns->get( $child )?->depth );
		$this->assertSame( 1, $campaigns->get( $grand )?->depth );
	}

	/**
	 * Roll-up: four distinct tasks (one linked at both levels counts once), the date range from
	 * the earliest start to the latest end, the on-time rate over all of them, and `own` for
	 * "This campaign only".
	 *
	 * @covers TC-PLAN-020
	 * @covers TC-PLAN-020b
	 */
	public function test_roll_up_counts_each_task_once(): void {
		update_option( 'timezone_string', 'UTC' );
		$this->sign_in( 'editor' );
		$parent = $this->make_campaign(
			array(
				'title'      => 'P',
				'start_date' => '2026-10-01',
				'end_date'   => '2026-12-31',
			)
		);
		$child  = $this->make_campaign(
			array(
				'title'      => 'C',
				'parent_id'  => $parent,
				'start_date' => '2026-09-15',
				'end_date'   => '2027-01-15',
			)
		);

		$this->make_task( array( 'campaign_id' => $parent ) );
		$shared = $this->make_task(
			array(
				'campaign_id'  => $parent,
				'status'       => 'published',
				'planned_at'   => '2026-11-10 09:00:00',
				'published_at' => '2026-11-10 08:00:00',
			)
		);
		$this->link( $shared, array( $child ) );
		$this->make_task(
			array(
				'campaign_id'  => $child,
				'status'       => 'published',
				'planned_at'   => '2026-11-01 09:00:00',
				'published_at' => '2026-11-04 09:00:00',
			)
		);
		$this->make_task( array( 'campaign_id' => $child ) );

		$data = $this->call( 'GET', '/campaigns/' . $parent, array( 'include' => array( 'tasks' ) ) )->get_data();

		$this->assertSame( 4, $data['rollup']['tasks_total'] );
		$this->assertSame( 2, $data['rollup']['published'] );
		$this->assertSame( 50, $data['rollup']['on_time_rate'] );
		$this->assertSame(
			array(
				'start' => '2026-09-15',
				'end'   => '2027-01-15',
			),
			$data['rollup']['date_range']
		);
		$this->assertSame( 4, $data['progress']['total'] );
		$this->assertCount( 4, $data['tasks'] );

		$this->assertSame( 2, $data['own']['tasks_total'] );
		$this->assertSame( 100, $data['own']['on_time_rate'] );

		$direct = $this->call(
			'GET',
			'/campaigns/' . $parent,
			array(
				'include'               => array( 'tasks' ),
				'include_sub_campaigns' => false,
			)
		)->get_data();
		$this->assertCount( 2, $direct['tasks'] );

		// The Campaigns list carries the same roll-up.
		$list = $this->call(
			'GET',
			'/campaigns',
			array(
				'tree'   => true,
				'status' => 'all',
			)
		)->get_data();
		$row  = array_values( array_filter( $list, static fn( array $item ): bool => $parent === $item['id'] ) )[0];
		$this->assertSame( 4, $row['rollup']['tasks_total'] );
		$this->assertTrue( $row['children'][0]['outside_parent_dates'] );
	}

	/**
	 * Narrowing the parent's dates flags the children outside them; no child dates change.
	 *
	 * @covers TC-PLAN-021b
	 */
	public function test_parent_date_change_flags_children(): void {
		$this->sign_in( 'editor' );
		$parent = $this->make_campaign(
			array(
				'title'      => 'Q4 Launch',
				'start_date' => '2026-10-01',
				'end_date'   => '2026-12-31',
			)
		);
		$inside = $this->make_campaign(
			array(
				'title'     => 'EMEA push',
				'parent_id' => $parent,
				'end_date'  => '2026-11-15',
			)
		);
		$late   = $this->make_campaign(
			array(
				'title'     => 'Holiday push',
				'parent_id' => $parent,
			)
		);

		$this->assertFalse( $this->call( 'GET', '/campaigns/' . $late )->get_data()['outside_parent_dates'] );

		$response = $this->call( 'PATCH', '/campaigns/' . $parent, array( 'end_date' => '2026-11-30' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'children_outside_dates' ), $response->get_data()['warnings'] );
		$this->assertSame( array( $late ), array_column( $response->get_data()['children_outside_dates'], 'id' ) );

		$child = $this->call( 'GET', '/campaigns/' . $late )->get_data();
		$this->assertTrue( $child['outside_parent_dates'] );
		$this->assertSame( '2026-12-31', $child['end_date'], 'No dates change automatically.' );
		$this->assertFalse( $this->call( 'GET', '/campaigns/' . $inside )->get_data()['outside_parent_dates'] );
	}

	/**
	 * Activity actions for a campaign, oldest first.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return list<string>
	 */
	private function activity( int $campaign_id ): array {
		return array_values( array_map( static fn( array $row ): string => (string) $row['action'], $this->entries( $campaign_id ) ) );
	}

	/**
	 * Activity rows for a campaign, oldest first.
	 *
	 * @param int         $campaign_id Campaign ID.
	 * @param string|null $action      Only this action.
	 * @return list<array<string, mixed>>
	 */
	private function entries( int $campaign_id, ?string $action = null ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE object_type = 'campaign' AND object_id = %d ORDER BY id", $wpdb->prefix . 'eorb_activity', $campaign_id ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		if ( null !== $action ) {
			$rows = array_filter( $rows, static fn( array $row ): bool => $action === $row['action'] );
		}

		return array_values( $rows );
	}
}
