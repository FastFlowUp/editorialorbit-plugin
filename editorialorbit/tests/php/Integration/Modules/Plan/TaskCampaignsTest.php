<?php
/**
 * Campaigns on tasks: primary and linked campaigns through the tasks routes.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

/**
 * EO-PLAN-013: a task has one primary campaign and optional linked campaigns.
 */
final class TaskCampaignsTest extends CampaignsTestCase {

	/**
	 * Choosing a primary and 2 linked campaigns puts the task in all 3 campaigns.
	 *
	 * @covers TC-PLAN-013
	 * @covers TC-PLAN-013b
	 */
	public function test_primary_and_linked_campaigns_are_saved(): void {
		$this->sign_in( 'editor' );
		$primary = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$second  = $this->make_campaign( array( 'title' => 'Pricing' ) );
		$third   = $this->make_campaign( array( 'title' => 'EMEA' ) );
		$task    = $this->make_task();

		$response = $this->call(
			'PATCH',
			'/tasks/' . $task,
			array(
				'campaign_id'         => $primary,
				'linked_campaign_ids' => array( $second, $third, $primary ),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $primary, $response->get_data()['campaign']['id'] );
		$this->assertSame( 'CPN-' . $primary, $response->get_data()['campaign']['ref'] );
		$linked = array_column( $response->get_data()['linked_campaigns'], 'id' );
		sort( $linked );
		$this->assertSame( array( $second, $third ), $linked, 'The primary is never also linked.' );

		foreach ( array( $primary, $second, $third ) as $campaign ) {
			$tasks = $this->call( 'GET', '/campaigns/' . $campaign, array( 'include' => array( 'tasks' ) ) )->get_data()['tasks'];
			$this->assertSame( array( $task ), array_column( $tasks, 'id' ), (string) $campaign );
		}

		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$this->assertSame( $primary, $repository->get( $task )?->campaign_id );

		// Change the primary inline; the activity log records the task change.
		$changed = $this->call( 'PATCH', '/tasks/' . $task, array( 'campaign_id' => $second ) );
		$this->assertSame( $second, $changed->get_data()['campaign']['id'] );
		$this->assertSame( array( $third ), array_column( $changed->get_data()['linked_campaigns'], 'id' ) );
		$this->assertContains( 'task.updated', $this->task_actions( $task ) );
	}

	/**
	 * A campaign that doesn't exist refuses the whole change; the task stays as it was.
	 *
	 * @covers TC-PLAN-013
	 */
	public function test_unknown_campaign_refuses_the_change(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$response = $this->call(
			'PATCH',
			'/tasks/' . $task,
			array(
				'title'       => 'Renamed',
				'campaign_id' => 999999,
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$this->assertSame( 'Pricing explainer', $repository->get( $task )?->title );
	}

	/**
	 * `POST /tasks` with `campaign_id` creates the task in the campaign.
	 *
	 * @covers TC-PLAN-008
	 */
	public function test_new_task_gets_its_campaign(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();

		$response = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Launch post',
				'create_post' => false,
				'campaign_id' => $campaign,
			)
		);

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $campaign, $response->get_data()['campaign']['id'] );
	}

	/**
	 * Activity actions for a task.
	 *
	 * @param int $task_id Task ID.
	 * @return list<string>
	 */
	private function task_actions( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $task_id ) );

		return array_values( array_map( 'strval', $actions ) );
	}
}
