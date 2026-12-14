<?php
/**
 * Connected-site bugs found by the five-site QA run (M7-T11).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use WP_REST_Request;

/**
 * WordPress runs a route's permission callbacks again for the same request to build the `Allow`
 * header. A signed request must not be refused as its own replay then (no false
 * `hub.request_refused` in the site's log), while a real replay still is.
 *
 * @covers TC-HUB-SIG-02
 */
final class FiveSiteQaSigningTest extends IntegrationTestCase {

	public function test_the_allow_header_check_is_not_logged_as_a_replay(): void {
		$this->pair();
		delete_option( 'eorb_hub_log' );
		$route   = '/editorialorbit/v1/connector/publications/pt_1';
		$raw     = (string) wp_json_encode( $this->payload( array( 'remote_id' => 'pt_1' ) ) );
		$headers = $this->master->sign( 'PUT', $route, array(), $raw );

		$request = new WP_REST_Request( 'PUT', $route );
		$request->set_body( $raw );
		$request->set_header( 'content-type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status() );

		// What WP_REST_Server::serve_request() does next with the same request object.
		$response = rest_send_allow_header( $response, rest_get_server(), $request );
		$this->assertStringContainsString( 'PUT', (string) ( $response->get_headers()['Allow'] ?? '' ) );
		$this->assertSame( array(), $this->refusals(), 'No refusal logged for the request that was let in.' );

		$replay = $this->dispatch( 'PUT', $route, array(), $raw, $headers );
		$this->assertSame( 401, $replay->get_status() );
		$this->assertSame( array( 'eorb_connector_replay' ), $this->refusals() );
		wp_set_current_user( 0 );
	}

	/**
	 * "This is a copy" on a connected site forgets the main site there (the Sites module, whose
	 * listener does it on a main site, isn't loaded on a connected site). "This is the new home"
	 * keeps the pairing. A signed request to the copy is then refused.
	 *
	 * @covers TC-CORE-019b
	 */
	public function test_a_copy_of_a_connected_site_forgets_the_main_site(): void {
		$this->pair();
		\EditorialOrbit\Modules\ConnectedSite\SiteMode::set( \EditorialOrbit\Modules\ConnectedSite\SiteMode::CONNECTED );
		( new \EditorialOrbit\Modules\ConnectedSite\ConnectedSiteServiceProvider() )->boot();
		$this->assertNotFalse( has_action( 'eorb_instance_marked', array( \EditorialOrbit\Modules\ConnectedSite\ConnectedSiteServiceProvider::class, 'on_instance_marked' ) ) );

		do_action( 'eorb_instance_marked', 'moved', array(), array() );
		$this->assertTrue( $this->connector->settings->is_paired(), 'A move keeps the pairing.' );

		do_action( 'eorb_instance_marked', 'copy', array(), array() );
		$this->assertFalse( $this->connector->settings->is_paired(), 'A copy forgets it.' );
		$this->assertSame( 401, $this->signed( 'GET', '/connector/health' )->get_status() );
		delete_option( \EditorialOrbit\Modules\ConnectedSite\SiteMode::OPTION );
	}

	/**
	 * "Switch main site?" warns that a staging main site can't publish here only when this site
	 * is a production site.
	 *
	 * @covers TC-HUB-020
	 */
	public function test_the_switch_screen_warns_about_staging_only_on_a_production_site(): void {
		$this->pair();
		$labs = new \EditorialOrbit\ConnectorCore\Tests\Mocks\Master\MockMaster( 'labs', 'https://labs.lumen.test' );
		$this->add( 'pre_http_request', $labs->install(), 10 );
		wp_set_current_user( $this->admin );
		$this->assertIsArray( $this->connector->pairing->pair( $labs->issue_code( 1 ), $this->bot ) );
		$warning = "It's a staging site, so it can't publish to this production site unless you allow it.";

		$this->add( 'eorb_instance_environment', static fn(): string => 'local', 99 );
		$this->assertStringNotContainsString( esc_html( $warning ), $this->screen() );

		$this->add( 'eorb_instance_environment', static fn(): string => 'production', 100 );
		$this->assertStringContainsString( esc_html( $warning ), $this->screen() );
		wp_set_current_user( 0 );
	}

	/**
	 * The Main site screen's HTML.
	 */
	private function screen(): string {
		ob_start();
		( new \EditorialOrbit\Modules\ConnectedSite\MainSiteScreen() )->render();

		return (string) ob_get_clean();
	}

	/**
	 * Codes of the refusals in the site's log.
	 *
	 * @return list<string>
	 */
	private function refusals(): array {
		$codes = array();
		foreach ( (array) get_option( 'eorb_hub_log', array() ) as $entry ) {
			if ( is_array( $entry ) && 'hub.request_refused' === ( $entry['action'] ?? '' ) ) {
				$codes[] = (string) ( $entry['meta']['code'] ?? '' );
			}
		}

		return $codes;
	}
}
