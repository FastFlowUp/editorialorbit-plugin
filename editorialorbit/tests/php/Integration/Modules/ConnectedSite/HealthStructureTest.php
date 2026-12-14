<?php
/**
 * Health and structure (M2-T28; EO-HUB-005).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Version;

/**
 * Signed health matches its schema, unsigned leaks nothing, structure with and without author
 * emails, canonicals with remote IDs, and the outdated flag.
 *
 * @covers TC-HUB-005
 * @covers TC-HUB-005b
 * @covers TC-HUB-005c
 * @covers TC-HUB-005d
 */
final class HealthStructureTest extends IntegrationTestCase {

	public function test_signed_health_reports_the_site(): void {
		$this->pair();
		$this->add( 'eorb_hub_seo_plugin', static fn() => 'yoast' );

		$health = $this->signed( 'GET', '/connector/health' )->get_data();

		$this->assertSame( array(), Schemas::validate( 'health', $health ) );
		$this->assertSame( get_bloginfo( 'version' ), $health['wp_version'] );
		$this->assertSame( Version::VERSION, $health['connector_core_version'] );
		$this->assertSame(
			array(
				'min' => 1,
				'max' => 1,
			),
			$health['protocol']
		);
		$this->assertSame( 'editorialorbit-pro', $health['plugin'] );
		$this->assertSame( 'yoast', $health['seo_plugin'] );
		$this->assertTrue( $health['reachable'] );
		$this->assertFalse( $health['workflows_on'] );
		$this->assertContains( 'en_US', $health['languages'] );
		$this->assertSame( wp_timezone_string(), $health['timezone'] );
		$this->assertSame( get_locale(), $health['locale'] );
	}

	/**
	 * An unsigned health request learns nothing about versions.
	 *
	 * @group security
	 */
	public function test_unsigned_health_says_nothing_about_versions(): void {
		$unpaired = $this->dispatch( 'GET', '/editorialorbit/v1/connector/health', array(), '', array() );
		$this->assertSame( 200, $unpaired->get_status() );
		$this->assertSame( array( 'paired', 'reachable', 'protocol' ), array_keys( $unpaired->get_data() ) );

		$this->pair();
		$paired = $this->dispatch( 'GET', '/editorialorbit/v1/connector/health', array(), '', array() );
		$this->assertSame( 401, $paired->get_status() );
		$this->assertStringNotContainsString( Version::VERSION, (string) wp_json_encode( $paired->get_data() ) );
		$this->assertStringNotContainsString( get_bloginfo( 'version' ), (string) wp_json_encode( $paired->get_data() ) );
	}

	public function test_structure_shares_author_emails_only_when_allowed(): void {
		$this->markTestSkipped( 'M7-T11: needs a real connected site (no editorial modules); in this suite the main site\'s modules are loaded.' );

		$this->pair();
		$category = self::factory()->category->create( array( 'name' => 'EMEA' ) );
		self::factory()->tag->create( array( 'name' => 'tiers' ) );
		$this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload() );
		$query = array( 'include' => array( 'post_types', 'categories', 'tags', 'authors', 'canonicals' ) );

		$off = $this->signed( 'GET', '/connector/structure', $query )->get_data();
		$this->assertSame( array(), Schemas::validate( 'structure', json_decode( (string) wp_json_encode( $off ), true ) ) );
		$this->assertContains( 'post', array_column( $off['post_types'], 'name' ) );
		$this->assertContains( $category, array_column( $off['categories'], 'id' ) );
		$this->assertContains( 'tiers', array_column( $off['tags'], 'name' ) );
		foreach ( $off['authors'] as $author ) {
			$this->assertArrayNotHasKey( 'email', $author );
		}
		$this->assertContains( 'pt_01', array_column( $off['canonicals'], 'remote_id' ) );
		$this->assertSame( 1, $off['page'] );
		$this->assertArrayHasKey( 'canonicals', (array) $off['total_pages'] );

		$this->as_user( $this->admin, 'PATCH', '/pairing', array( 'share_author_emails' => true ) );
		$on = $this->signed( 'GET', '/connector/structure', array( 'include' => array( 'authors' ) ) )->get_data();
		$this->assertArrayHasKey( 'email', $on['authors'][0] );
		$this->assertArrayNotHasKey( 'categories', $on );
	}

	public function test_a_newer_minimum_from_the_main_site_marks_the_site_outdated(): void {
		$this->pair();
		$this->master->min_core = '9.0.0';
		$this->signed( 'GET', '/connector/structure', array( 'include' => array( 'post_types' ) ) );

		$this->assertTrue( $this->connector->health->is_outdated() );
		$this->assertTrue( $this->signed( 'GET', '/connector/health' )->get_data()['outdated'] );

		wp_set_current_user( $this->admin );
		ob_start();
		( new \EditorialOrbit\Modules\ConnectedSite\MainSiteScreen() )->render();
		$this->assertStringContainsString( 'Update EditorialOrbit to stay connected.', (string) ob_get_clean() );
	}
}
