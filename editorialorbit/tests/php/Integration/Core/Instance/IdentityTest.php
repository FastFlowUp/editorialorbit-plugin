<?php
/**
 * Each instance knows who it is (EO-CORE-017, M2-T50).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use EditorialOrbit\Bootstrap\Activator;
use EditorialOrbit\Bootstrap\Deactivator;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Instance\InstanceServiceProvider;
use EditorialOrbit\Plugin;

/**
 * Option `eorb_instance`, Site Health › Info, `GET /instance`, and nothing editable from outside.
 */
final class IdentityTest extends InstanceTestCase {

	/**
	 * Activation writes the identity: a UUID v4, the address, the environment, the time.
	 *
	 * @covers TC-CORE-017
	 */
	public function test_activation_records_the_identity(): void {
		delete_option( InstanceService::OPTION );
		Activator::activate_site();

		$stored = $this->stored();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $stored['install_id'] );
		$this->assertSame( 'https://lumen.com', $stored['url'] );
		$this->assertSame( 'production', $stored['environment'] );
		$this->assertEqualsWithDelta( time(), (int) strtotime( $stored['recorded_at'] . ' UTC' ), 5 );
		$this->assertSame( 'original', $stored['role'] );
		$this->assertNull( $stored['copy_of'] );
		$this->assertFalse( $stored['safe_mode']['on'] );
		$this->assertCount( 1, $stored['history'] );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read of the autoload flag.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", InstanceService::OPTION ) );
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on' ) );
	}

	/**
	 * Deactivate and activate again at the same address: the identity is kept.
	 *
	 * @covers TC-CORE-017f
	 */
	public function test_reactivation_keeps_the_identity(): void {
		$before = $this->stored();

		Deactivator::deactivate();
		Activator::activate_site();

		$after = $this->stored();
		foreach ( array( 'install_id', 'url', 'environment', 'recorded_at', 'role' ) as $key ) {
			$this->assertSame( $before[ $key ], $after[ $key ], $key );
		}
		$this->assertFalse( $after['safe_mode']['on'] );
		$this->assertCount( 1, $after['history'] );
	}

	/**
	 * A copy set as staging keeps its recorded `staging` while the address stays, whatever
	 * WordPress reports.
	 *
	 * @covers TC-CORE-017d
	 */
	public function test_use_as_staging_wins_over_the_detected_environment(): void {
		$this->move_to( 'https://lumen-copy.com' );
		$this->guard()->check();
		$this->service()->mark_copy( true, 'cli' );

		$this->environment = null; // wp-env says `local`; the pinned `staging` wins at this address.
		$this->assertFalse( $this->guard()->check() );
		$this->assertSame( 'staging', $this->stored()['environment'] );
		$this->assertFalse( $this->service()->in_safe_mode() );
	}

	/**
	 * Site Health › Info shows the identity; the free plugin sends nothing.
	 *
	 * @covers TC-CORE-017e
	 */
	public function test_site_health_info_shows_the_identity_and_nothing_is_sent(): void {
		$stored = $this->stored();
		$info   = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's Site Health filter.

		$fields = $info['editorialorbit']['fields'];
		$this->assertSame( $stored['install_id'], $fields['install_id']['value'] );
		$this->assertSame( 'https://lumen.com', $fields['recorded_address']['value'] );
		$this->assertSame( 'https://lumen.com', $fields['current_address']['value'] );
		$this->assertSame( 'production / production', $fields['environment']['debug'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->admin_page();
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Settings routes and imports can't write the identity; exports never carry it.
	 *
	 * @covers TC-CORE-017g
	 */
	public function test_identity_is_not_editable_through_settings(): void {
		$before = $this->stored();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->call(
			'PUT',
			'/settings/general',
			array(
				'values' => array(
					InstanceService::OPTION => array( 'install_id' => 'x' ),
					'install_id'            => 'x',
				),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( InstanceService::OPTION, $response->get_data()['data']['params'] );
		$this->assertSame( $before, $this->stored() );

		$general = get_option( 'eorb_settings_general', array() );
		$this->assertIsArray( $general );
		$this->assertArrayNotHasKey( InstanceService::OPTION, $general );
		$this->assertArrayNotHasKey( 'install_id', $general );
	}

	/**
	 * `GET /instance`: everything for administrators, `{safe_mode, role}` for editors, 401
	 * without signing in.
	 *
	 * @covers TC-CORE-017h
	 */
	public function test_get_instance_by_role(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin = $this->call( 'GET', '/instance' );
		$this->assertSame( 200, $admin->get_status() );
		$data = $admin->get_data();
		foreach ( array( 'install_id', 'url', 'environment', 'role', 'copy_of', 'safe_mode', 'copy_settings', 'recorded_at' ) as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}
		foreach ( array( 'on', 'since', 'reason', 'seen_url', 'seen_environment', 'held' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['safe_mode'] );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$editor = $this->call( 'GET', '/instance' );
		$this->assertSame( 200, $editor->get_status() );
		$this->assertSame(
			array(
				'safe_mode' => array( 'on' => false ),
				'role'      => 'original',
			),
			$editor->get_data()
		);

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/instance' )->get_status() );
	}

	/**
	 * The Site Health test says clone protection is on.
	 *
	 * @covers TC-CORE-018n
	 */
	public function test_site_health_lists_the_clone_protection_test(): void {
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's Site Health filter.
		$this->assertArrayHasKey( InstanceServiceProvider::TEST_CHECK_OFF, $tests['direct'] );

		$result = call_user_func( $tests['direct'][ InstanceServiceProvider::TEST_CHECK_OFF ]['test'] );
		$this->assertSame( 'good', $result['status'] );
		$this->assertInstanceOf( InstanceService::class, Plugin::instance()->container()->get( InstanceService::class ) );
	}
}
