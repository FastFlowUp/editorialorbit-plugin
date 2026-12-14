<?php
/**
 * `EORB_SSO_DISABLE` in wp-config.php: the break-glass switch (M6-T12).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Admin\SsoAdmin;
use EditorialOrbit\Modules\Sso\Login\LoginModule;
use EditorialOrbit\Modules\Sso\Login\LoginScreen;
use EditorialOrbit\Modules\Sso\SsoSettings;
use WP_User;

/**
 * EO-SSO-008: with the constant set, wp-login.php is the plain WordPress form again, the
 * settings are read-only and the switch is logged once a day. A constant can't be undefined
 * between tests, so the test sets the state through SsoSettings::simulate_constant().
 */
final class DisabledByConstantTest extends SsoTestCase {

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		SsoSettings::simulate_constant( null );
		parent::tear_down();
	}

	/**
	 * Require SSO stays stored but isn't applied; no buttons, password back, settings
	 * read-only, `PUT /settings/sso` refused, `sso.disabled_by_constant` once a day.
	 *
	 * @covers TC-SSO-008e
	 */
	public function test_constant_turns_sso_off(): void {
		$this->module_on();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $admin ) );
		update_option( SsoSettings::OPTION, array( 'require_sso' => true ) );
		$this->connection();
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'editor1',
				'user_pass'  => 'editor-pass',
			)
		);
		$this->assertNotInstanceOf( WP_User::class, wp_authenticate( 'editor1', 'editor-pass' ), 'Require SSO applies before the constant.' );

		SsoSettings::simulate_constant( true );

		$settings = $this->container()->get( SsoSettings::class );
		$this->assertTrue( $settings->require_sso_stored() );
		$this->assertFalse( $settings->require_sso(), 'The constant wins over the stored switch.' );

		// 1. wp-login.php: no SSO button, the password form works for everyone.
		$screen = $this->container()->get( LoginScreen::class );
		ob_start();
		$screen->buttons();
		$this->assertSame( '', (string) ob_get_clean() );
		$this->assertFalse( $screen->password_hidden() );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'editor1', 'editor-pass' ), 'The password form is back.' );

		// 2. SCR-SSO-01 gets the wp-config lock.
		$this->sign_in( 'administrator' );
		$this->assertTrue( SsoAdmin::context()['disabledByConstant'] );

		// 3. Saving is refused.
		$response = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'require_sso' => false ) ) );
		$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'eorb_locked_by_constant', $response->get_data()['code'] );
		$this->assertTrue( $settings->require_sso_stored(), 'Nothing changed.' );

		// 4. Logged once a day.
		delete_transient( 'eorb_sso_disabled_logged' );
		LoginModule::log_disabled_by_constant();
		LoginModule::log_disabled_by_constant();
		global $wpdb;
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.disabled_by_constant'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( 1, $count );

		// Without the constant, Require SSO applies again.
		SsoSettings::simulate_constant( null );
		$this->assertNotInstanceOf( WP_User::class, wp_authenticate( 'editor1', 'editor-pass' ) );
	}
}
