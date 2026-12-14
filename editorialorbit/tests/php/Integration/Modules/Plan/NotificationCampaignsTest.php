<?php
/**
 * The campaign tag on drawer rows (R883): `GET /notifications` items carry `campaign`.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Notifications\NotificationRepository;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;

/**
 * EO-CORE-009, SCR-CORE-02.
 */
final class NotificationCampaignsTest extends CampaignsTestCase {

	/**
	 * A task in a campaign, a campaign event and an event about neither: the task's
	 * campaign, the campaign itself and null.
	 *
	 * @covers TC-CORE-009p
	 */
	public function test_drawer_items_carry_their_campaign(): void {
		$user     = $this->sign_in( 'administrator' );
		$campaign = $this->make_campaign( array( 'title' => 'Launch week' ) );
		$task     = $this->make_task(
			array(
				'campaign_id' => $campaign,
				'title'       => 'Launch post',
			)
		);
		$loose    = $this->make_task( array( 'title' => 'No campaign' ) );

		$notifications = $this->container()->get( NotificationRepository::class );
		$notifications->insert(
			array(
				'user_id'     => $user,
				'event_type'  => 'campaign_health_changed',
				'object_type' => 'campaign',
				'object_id'   => $campaign,
				'data'        => array( 'campaign' => 'Launch week' ),
				'link'        => 'admin.php?page=eorb-campaigns&campaign=' . $campaign,
			)
		);
		$notifications->insert(
			array(
				'user_id'    => $user,
				'event_type' => 'approved',
				'task_id'    => $loose,
				'data'       => array( 'task' => 'No campaign' ),
				'link'       => 'admin.php?page=eorb-task&id=' . $loose,
			)
		);
		$notifications->insert(
			array(
				'user_id'    => $user,
				'event_type' => 'approved',
				'task_id'    => $task,
				'data'       => array( 'task' => 'Launch post' ),
				'link'       => 'admin.php?page=eorb-task&id=' . $task,
			)
		);

		$response = $this->call( 'GET', '/notifications' );
		$this->assertSame( 200, $response->get_status() );
		$items = $response->get_data();
		$this->assertIsArray( $items );
		$by_task = array();
		foreach ( $items as $item ) {
			$by_task[ (int) $item['task_id'] ] = $item['campaign'];
		}

		$this->assertSame( 'Launch week', $by_task[ $task ]['title'] ?? null );
		$this->assertSame( $campaign, $by_task[ $task ]['id'] ?? null );
		$this->assertArrayHasKey( 'color', $by_task[ $task ] );
		$this->assertNull( $by_task[ $loose ] );
		$this->assertSame( $campaign, $by_task[0]['id'] ?? null, 'A campaign event carries its campaign.' );
	}

	/**
	 * Campaigns the user can't see stay null; other keys are kept.
	 *
	 * @covers TC-CORE-009p
	 */
	public function test_hidden_campaigns_stay_null(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign( array( 'title' => 'Secret' ) );
		$task     = $this->make_task( array( 'campaign_id' => $campaign ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$items = $this->container()->get( TaskCampaigns::class )->notification_items(
			array(
				array(
					'id'      => 1,
					'task_id' => $task,
					'ref'     => 'TSK-' . $task,
				),
			)
		);

		$this->assertNull( $items[0]['campaign'] );
		$this->assertSame( 1, $items[0]['id'] );
	}
}
