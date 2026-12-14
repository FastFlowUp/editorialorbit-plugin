<?php
/**
 * GET|PATCH /me/preferences.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Rest;

use EditorialOrbit\Core\Rest\UserPreferences;

/**
 * Any signed-in user reads and changes their own preferences.
 */
final class MeControllerTest extends RestTestCase {

	public function test_get_returns_site_defaults_merged(): void {
		update_option( 'eorb_settings_general', array( 'notifications' => array( 'mentioned' => array( 'email' => false ) ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$response = $this->call( 'GET', '/me/preferences' );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertFalse( $data['notifications']['mentioned']['email'] );
		$this->assertTrue( $data['notifications']['assigned']['email'] );
		$this->assertSame( 'month', $data['plan']['timeline_zoom'] );
	}

	/**
	 * Preference part of TC-CORE-010b: `assigned` email off is saved; in-app stays on.
	 *
	 * @covers TC-CORE-010b
	 */
	public function test_patch_turns_an_email_off(): void {
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $user );

		$response = $this->call( 'PATCH', '/me/preferences', array( 'notifications' => array( 'assigned' => array( 'email' => false ) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['notifications']['assigned']['email'] );
		$this->assertTrue( $response->get_data()['notifications']['assigned']['in_app'] );
		$this->assertIsString( get_user_option( UserPreferences::NOTIFICATIONS_KEY, $user ) );
	}

	/**
	 * Preference part of TC-CORE-010f: the `gate_overridden` email can't be turned off.
	 *
	 * @covers TC-CORE-010f
	 */
	public function test_gate_overridden_email_stays_on(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'eorb_approver' ) ) );

		$response = $this->call( 'PATCH', '/me/preferences', array( 'notifications' => array( 'gate_overridden' => array( 'email' => false ) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['notifications']['gate_overridden']['email'] );
	}

	/**
	 * Plan preferences are per user (data part of TC-PLAN-005e).
	 *
	 * @covers TC-PLAN-005e
	 */
	public function test_plan_preferences_are_per_user(): void {
		$a = self::factory()->user->create( array( 'role' => 'editor' ) );
		$b = self::factory()->user->create( array( 'role' => 'editor' ) );

		wp_set_current_user( $a );
		$this->call( 'PATCH', '/me/preferences', array( 'plan' => array( 'list_columns' => array( 'title', 'ref', 'status' ) ) ) );
		$this->assertSame( array( 'title', 'ref', 'status' ), $this->call( 'GET', '/me/preferences' )->get_data()['plan']['list_columns'] );

		wp_set_current_user( $b );
		$this->assertSame( array(), $this->call( 'GET', '/me/preferences' )->get_data()['plan']['list_columns'] );
	}

	public function test_invalid_input_is_refused_per_field_and_saves_nothing(): void {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user );

		$response = $this->call(
			'PATCH',
			'/me/preferences',
			array(
				'notifications' => array( 'assigned' => array( 'email' => false ) ),
				'plan'          => array( 'timeline_zoom' => 'year' ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'plan.timeline_zoom', $response->get_data()['data']['params'] );
		$this->assertFalse( get_user_option( UserPreferences::NOTIFICATIONS_KEY, $user ) );
	}

	public function test_signed_out_is_refused(): void {
		$this->assertSame( 401, $this->call( 'GET', '/me/preferences' )->get_status() );
		$this->assertSame( 401, $this->call( 'PATCH', '/me/preferences', array( 'plan' => array() ) )->get_status() );
	}
}
