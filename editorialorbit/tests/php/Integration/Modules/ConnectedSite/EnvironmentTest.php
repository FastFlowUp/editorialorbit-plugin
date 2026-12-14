<?php
/**
 * Staging and development never publish to production (EO-HUB-019, M2-T53): the site side.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Site\Health;

/**
 * The Verifier's step 6 in connector-core, the "Accept content from a staging main site" switch and
 * the health fields the main site's staging rule reads.
 */
final class EnvironmentTest extends IntegrationTestCase {

	/**
	 * This site's environment, forced (wp-env is `local`).
	 *
	 * @var string
	 */
	private string $environment = 'production';

	public function set_up(): void {
		parent::set_up();
		$this->add( 'eorb_instance_environment', fn() => $this->environment );
		$this->record_environment();
	}

	/**
	 * Record the forced environment as this site's own, as on a real site: otherwise the
	 * plugin's copy check sees the environment change and turns safe mode on (`423`).
	 */
	private function record_environment(): void {
		$instance = get_option( 'eorb_instance' );
		if ( is_array( $instance ) ) {
			$instance['environment']     = $this->environment;
			$instance['safe_mode']['on'] = false;
			update_option( 'eorb_instance', $instance );
		}
	}

	/**
	 * A production site refuses writes signed by a staging or development main site, logs it
	 * and writes nothing; reads still answer.
	 *
	 * @covers TC-HUB-019d
	 */
	public function test_production_refuses_a_staging_main_site(): void {
		$this->pair();
		$route = '/editorialorbit/v1/connector/publications/pt_01';
		$raw   = (string) wp_json_encode( $this->payload() );

		foreach ( array( 'staging', 'development' ) as $environment ) {
			$response = $this->dispatch( 'PUT', $route, array(), $raw, $this->master->sign( 'PUT', $route, array(), $raw, null, null, $environment ) );
			$this->assertSame( 403, $response->get_status(), $environment );
			$this->assertSame( 'eorb_staging_to_production', $response->get_data()['code'] );
		}
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_status' => 'any',
					'meta_key'    => '_eorb_hub_remote_id',
					'meta_value'  => 'pt_01',
				)
			)
		); // phpcs:ignore WordPress.DB.SlowDBQuery -- test read.

		$refused = array_values( array_filter( $this->connector->log->entries(), static fn( array $entry ): bool => 'hub.request_refused' === $entry['action'] && 'eorb_staging_to_production' === ( $entry['meta']['code'] ?? '' ) ) );
		$this->assertCount( 2, $refused );

		$health = '/editorialorbit/v1/connector/health';
		$this->assertSame( 200, $this->dispatch( 'GET', $health, array(), '', $this->master->sign( 'GET', $health, array(), '', null, null, 'staging' ) )->get_status() );

		// A staging site takes it.
		$this->environment = 'staging';
		$this->record_environment();
		$response = $this->dispatch( 'PUT', $route, array(), $raw, $this->master->sign( 'PUT', $route, array(), $raw, null, null, 'staging' ) );
		$this->assertContains( $response->get_status(), array( 200, 201 ), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * With the site's switch on, pushes are accepted and each is logged with
	 * `environment_override = 1`; the switch itself is logged.
	 *
	 * @covers TC-HUB-019e
	 * @covers TC-HUB-019g
	 */
	public function test_the_site_switch_accepts_and_logs_each_push(): void {
		$this->pair();
		$response = $this->as_user( $this->admin, 'PATCH', '/pairing', array( 'accept_staging_master' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['accept_staging_master'] );
		$changed = array_values( array_filter( $this->connector->log->entries(), static fn( array $entry ): bool => 'hub.settings_changed' === $entry['action'] ) );
		$this->assertTrue( end( $changed )['meta']['accept_staging_master'] );

		foreach ( array( 'pt_01', 'pt_02' ) as $id ) {
			$route = '/editorialorbit/v1/connector/publications/' . $id;
			$raw   = (string) wp_json_encode( $this->payload( array( 'remote_id' => $id ) ) );
			$this->assertContains( $this->dispatch( 'PUT', $route, array(), $raw, $this->master->sign( 'PUT', $route, array(), $raw, null, null, 'staging' ) )->get_status(), array( 200, 201 ) );
		}
		$overrides = array_values( array_filter( $this->connector->log->entries(), static fn( array $entry ): bool => 'hub.environment_override' === $entry['action'] ) );
		$this->assertCount( 2, $overrides );
		$this->assertSame( 1, $overrides[0]['meta']['environment_override'] );
	}

	/**
	 * Health reports the environment, the install ID, safe mode and the protocol features.
	 *
	 * @covers TC-HUB-019k
	 */
	public function test_health_reports_environment_and_features(): void {
		$pairing = $this->pair();
		$health  = $this->signed( 'GET', '/connector/health' )->get_data();

		$this->assertSame( array(), Schemas::validate( 'health', $health ) );
		$this->assertSame( 'production', $health['environment'] );
		// The plugin reports its own instance ID (Core's copy check), not the connection's UUID.
		$this->assertSame( get_option( 'eorb_instance' )['install_id'], $health['install_id'] );
		$this->assertFalse( $health['safe_mode'] );
		$this->assertSame( Health::FEATURES, $health['features'] );
		$this->assertContains( 'env', $health['features'] );
		$this->assertNotEmpty( $pairing );
	}
}
