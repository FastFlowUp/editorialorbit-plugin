<?php
/**
 * `has_brief` on `GET /campaigns/{id}` (R565): the Brief tab knows a campaign has no brief
 * without asking `GET /campaigns/{id}/brief` for its 404.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefRepository;

/**
 * EO-BRF-008.
 *
 * @covers \EditorialOrbit\Modules\Plan\Rest\CampaignsController
 */
final class CampaignHasBriefTest extends CampaignsTestCase {

	public function set_up(): void {
		parent::set_up();

		if ( ! $this->container()->has( BriefTemplates::class ) ) {
			$this->markTestSkipped( 'The Briefs module is off in this environment.' );
		}
		$this->container()->get( CampaignBriefRepository::class )->forget();
		delete_option( BriefTemplates::OPTION );
	}

	/**
	 * Without a brief: `has_brief` false with the templates; with one: true, no templates; the
	 * brief route keeps its 404 contract.
	 *
	 * @covers TC-BRF-008
	 */
	public function test_campaign_says_whether_it_has_a_brief(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();

		$data = $this->call( 'GET', "/campaigns/$campaign" )->get_data();
		$this->assertFalse( $data['has_brief'] );
		$this->assertSame( array( 'standard' ), array_column( $data['brief_templates'], 'key' ) );
		$this->assertSame( 404, $this->call( 'GET', "/campaigns/$campaign/brief" )->get_status() );

		$saved = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'          => 'document',
				'document_html' => '<p>Why this campaign exists.</p>',
			)
		);
		$this->assertSame( 201, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->container()->get( CampaignBriefRepository::class )->forget();

		$data = $this->call( 'GET', "/campaigns/$campaign" )->get_data();
		$this->assertTrue( $data['has_brief'] );
		$this->assertArrayNotHasKey( 'brief_templates', $data );
	}
}
