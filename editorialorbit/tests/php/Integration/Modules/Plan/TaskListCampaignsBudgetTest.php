<?php
/**
 * A task list reads its campaigns together, not once per task (M1-T58).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;

/**
 * `GET /tasks` with tasks spread over many campaigns (with parents and linked campaigns)
 * costs the same as with tasks in one campaign.
 */
final class TaskListCampaignsBudgetTest extends CampaignsTestCase {

	/**
	 * Title of this test's tasks (the list searches by it).
	 */
	private const TITLE = 'Campaign budget row';

	/**
	 * Queries of one `GET /tasks`, with the repositories' own caches emptied first.
	 *
	 * @return array{0: int, 1: list<array<string, mixed>>}
	 */
	private function list_queries(): array {
		global $wpdb;

		$this->container()->get( CampaignRepository::class )->forget();
		$this->container()->get( TaskRepository::class )->forget();
		$before   = $wpdb->num_queries;
		$response = $this->call(
			'GET',
			'/tasks',
			array(
				'per_page' => 50,
				'search'   => self::TITLE,
			)
		);
		$this->assertSame( 200, $response->get_status() );

		return array( $wpdb->num_queries - $before, $response->get_data() );
	}

	/**
	 * Twelve tasks in one campaign, then twelve more over six sub-campaigns with a linked
	 * campaign each: the list adds a handful of queries, not two or three per task.
	 *
	 * @covers TC-PLAN-013g
	 */
	public function test_campaigns_on_a_task_list_are_read_together(): void {
		$this->sign_in( 'administrator' );
		$parent = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->make_task(
				array(
					'campaign_id' => $parent,
					'title'       => self::TITLE,
				)
			);
		}
		[ $one ] = $this->list_queries();

		for ( $i = 0; $i < 6; $i++ ) {
			$child  = $this->make_campaign(
				array(
					'title'     => 'Region ' . $i,
					'parent_id' => $parent,
				)
			);
			$linked = $this->make_campaign( array( 'title' => 'Linked ' . $i ) );
			for ( $j = 0; $j < 2; $j++ ) {
				$task = $this->make_task(
					array(
						'campaign_id' => $child,
						'title'       => self::TITLE,
					)
				);
				$this->link( $task, array( $linked ) );
			}
		}
		[ $many, $data ] = $this->list_queries();

		$this->assertCount( 24, $data );
		$this->assertLessThanOrEqual( $one + 6, $many, sprintf( '%d queries with one campaign, %d with 13', $one, $many ) );

		$with_links = array_filter( $data, static fn( array $task ): bool => array() !== $task['linked_campaigns'] );
		$this->assertCount( 12, $with_links );
		foreach ( $with_links as $task ) {
			$this->assertStringStartsWith( 'Region ', $task['campaign']['title'] );
			$this->assertStringStartsWith( 'Linked ', $task['linked_campaigns'][0]['title'] );
		}
	}
}
