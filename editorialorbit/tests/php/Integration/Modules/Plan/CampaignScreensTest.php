<?php
/**
 * The Campaigns screens' loader and the data they read (M1-T50, SCR-PLAN-07, SCR-PLAN-08).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Admin\CampaignScreens;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignLabels;

/**
 * EO-PLAN-011, EO-PLAN-013.
 */
final class CampaignScreensTest extends CampaignsTestCase {

	/**
	 * `page=eorb-campaigns` loads the list; with `campaign={id}` the campaign page; other pages nothing.
	 *
	 * @covers TC-PLAN-011
	 * @covers TC-PLAN-013c
	 */
	public function test_entry_follows_the_url(): void {
		$this->assertSame( 'campaigns', CampaignScreens::entry_for( array( 'page' => 'eorb-campaigns' ) ) );
		$this->assertSame(
			'campaign-detail',
			CampaignScreens::entry_for(
				array(
					'page'     => 'eorb-campaigns',
					'campaign' => '3',
				)
			)
		);
		$this->assertSame(
			'campaigns',
			CampaignScreens::entry_for(
				array(
					'page'     => 'eorb-campaigns',
					'campaign' => 'x',
				)
			)
		);
		$this->assertSame( '', CampaignScreens::entry_for( array( 'page' => 'eorb-plan' ) ) );
		$this->assertSame( '', CampaignScreens::entry_for( array() ) );
	}

	/**
	 * The free Plan page gets the hierarchy bundle (the List's "Show campaign hierarchy");
	 * other pages don't.
	 *
	 * @covers TC-PLAN-026b
	 */
	public function test_plan_page_loads_the_hierarchy_bundle(): void {
		$this->assertSame( 'campaign-hierarchy', CampaignScreens::plan_entry_for( array( 'page' => 'eorb-plan' ) ) );
		$this->assertSame( '', CampaignScreens::plan_entry_for( array( 'page' => 'eorb-campaigns' ) ) );
		$this->assertSame( '', CampaignScreens::plan_entry_for( array() ) );
	}

	/**
	 * The form's label types are the ones that apply to campaigns.
	 *
	 * @covers TC-PLAN-011
	 */
	public function test_form_label_types_are_a_list(): void {
		$types = $this->container()->get( CampaignLabels::class )->form_types();

		$this->assertIsArray( $types );
		foreach ( $types as $type ) {
			$this->assertArrayHasKey( 'slug', $type );
			$this->assertArrayHasKey( 'single', $type );
			$this->assertIsArray( $type['terms'] );
		}
	}

	/**
	 * A sent-back task carries `is_sent_back` so the campaign page shows "Needs changes".
	 *
	 * @covers TC-PLAN-013c
	 */
	public function test_campaign_tasks_say_when_sent_back(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_campaign();
		$this->make_task(
			array(
				'campaign_id'  => $id,
				'is_sent_back' => 1,
			)
		);
		$this->make_task( array( 'campaign_id' => $id ) );

		$tasks = $this->call( 'GET', '/campaigns/' . $id, array( 'include' => array( 'tasks' ) ) )->get_data()['tasks'];

		$this->assertCount( 2, $tasks );
		$this->assertEqualsCanonicalizing( array( true, false ), array_column( $tasks, 'is_sent_back' ) );
	}
}
