<?php
/**
 * The hierarchy drawer's data: `GET /campaigns/{id}?include[]=tree` (M1-T103, EO-PLAN-026).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

/**
 * EO-PLAN-026: the tree from the top-level ancestor down, with child counts and health.
 */
final class CampaignTreeTest extends CampaignsTestCase {

	/**
	 * Opened from a third-level campaign, the tree starts at the top ancestor and carries every
	 * level, with child counts, health and progress on each node; completed sub-campaigns stay.
	 *
	 * @covers TC-PLAN-026
	 * @covers TC-PLAN-027d
	 */
	public function test_tree_starts_at_the_top_ancestor(): void {
		$this->sign_in( 'editor' );
		$top     = $this->make_campaign( array( 'title' => 'Q4 Product Launch' ) );
		$week    = $this->make_campaign(
			array(
				'title'     => 'Launch week',
				'parent_id' => $top,
			)
		);
		$webinar = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $top,
			)
		);
		$emea    = $this->make_campaign(
			array(
				'title'     => 'EMEA webinar',
				'parent_id' => $webinar,
			)
		);
		$this->assertSame( 200, $this->call( 'PATCH', '/campaigns/' . $week, array( 'status' => 'completed' ) )->get_status() );
		$this->make_task( array( 'campaign_id' => $emea ) );

		$response = $this->call( 'GET', '/campaigns/' . $emea, array( 'include' => array( 'tree' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$tree = $response->get_data()['tree'];

		$this->assertSame( $top, $tree['id'] );
		$this->assertSame( 2, $tree['child_count'] );
		$this->assertSame( array( $week, $webinar ), array_column( $tree['children'], 'id' ) );
		$this->assertSame( 'completed', $tree['children'][0]['status'] );
		$this->assertSame( array(), $tree['children'][0]['children'] );
		$this->assertSame( array( $emea ), array_column( $tree['children'][1]['children'], 'id' ) );
		$this->assertSame( 1, $tree['children'][1]['child_count'] );

		foreach ( array( $tree, $tree['children'][1], $tree['children'][1]['children'][0] ) as $node ) {
			$this->assertArrayHasKey( 'health', $node );
			$this->assertSame( 1, $node['progress']['total'], (string) $node['title'] );
		}

		// A top-level campaign is its own root; without `include[]=tree` there's no tree.
		$this->assertSame( $top, $this->call( 'GET', '/campaigns/' . $top, array( 'include' => array( 'tree' ) ) )->get_data()['tree']['id'] );
		$this->assertArrayNotHasKey( 'tree', $this->call( 'GET', '/campaigns/' . $emea )->get_data() );
	}

	/**
	 * Sub-campaigns the user can't see are left out of the tree.
	 *
	 * @covers TC-PLAN-026
	 */
	public function test_tree_leaves_out_hidden_sub_campaigns(): void {
		$this->sign_in( 'editor' );
		$member = self::factory()->user->create( array( 'role' => 'author' ) );
		$top    = $this->make_campaign( array( 'title' => 'Brand 2026' ) );
		$open   = $this->make_campaign(
			array(
				'title'     => 'Open',
				'parent_id' => $top,
			)
		);
		$closed = $this->make_campaign(
			array(
				'title'               => 'Members only',
				'parent_id'           => $top,
				'inherit_from_parent' => false,
				'members'             => array(
					'users' => array( $member ),
					'roles' => array(),
				),
			)
		);

		$this->sign_in( 'author' );
		$tree = $this->call( 'GET', '/campaigns/' . $open, array( 'include' => array( 'tree' ) ) )->get_data()['tree'];
		$this->assertSame( $top, $tree['id'] );
		$this->assertSame( array( $open ), array_column( $tree['children'], 'id' ) );
		$this->assertNotContains( $closed, array_column( $tree['children'], 'id' ) );
	}
}
