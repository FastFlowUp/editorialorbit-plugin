<?php
/**
 * Settings › Sign-in: `GET|PUT /settings/auth` and Locked right now (SCR-AUTH-07).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Auth;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Rest\LockoutsController;
use EditorialOrbit\Core\Auth\Settings\AuthTab;
use EditorialOrbit\Core\Auth\Settings\SignInSettingsScreen;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * EO-AUTH-006, EO-AUTH-007; R98.
 */
final class SignInSettingsTest extends AuthTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset so routes register.
		rest_get_server();
	}

	/**
	 * A REST call.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Defaults read back; Free shows Email and password on.
	 *
	 * @covers TC-AUTH-006
	 */
	public function test_defaults(): void {
		$response = $this->call( 'GET', '/settings/auth' );
		$this->assertSame( 200, $response->get_status() );

		$values = $response->get_data()['values'];
		$this->assertTrue( $values['methods.password'] );
		$this->assertFalse( $values['methods.google'] );
		$this->assertSame( 14, $values['keep_signed_in_days'] );
		$this->assertSame( 5, $values['lockout.attempts'] );
		$this->assertSame( 15, $values['lockout.minutes'] );
	}

	/**
	 * Others get 403 from the route and don't see the tab.
	 *
	 * @covers TC-AUTH-006b
	 */
	public function test_no_access_without_the_capability(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		$this->assertSame( 403, $this->call( 'GET', '/settings/auth' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/auth/lockouts' )->get_status() );
		$this->assertArrayNotHasKey( 'sign-in', $this->container()->get( SettingsRegistry::class )->visible_tabs( $editor ) );
	}

	/**
	 * A saved value applies and logs `auth.settings_changed`; out of range is 400.
	 *
	 * @covers TC-AUTH-006c
	 */
	public function test_save_and_range(): void {
		$response = $this->call( 'PUT', '/settings/auth', array( 'values' => array( 'keep_signed_in_days' => 30 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 30, $response->get_data()['values']['keep_signed_in_days'] );
		$this->assertSame( 30, $this->container()->get( AuthSettings::class )->keep_signed_in_days() );

		$rows = $this->auth_rows( 'auth.settings_changed' );
		$this->assertCount( 1, $rows );
		$this->assertStringContainsString( 'keep_signed_in_days', (string) $rows[0]->meta );

		$response = $this->call( 'PUT', '/settings/auth', array( 'values' => array( 'keep_signed_in_days' => 120 ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );

		// The lockout values reach the lockout.
		$this->call(
			'PUT',
			'/settings/auth',
			array(
				'values' => array(
					'lockout.attempts' => 7,
					'lockout.minutes'  => 30,
				),
			)
		);
		$this->assertSame( 7, $this->container()->get( AuthSettings::class )->lockout_attempts() );
		$this->assertSame( 30, $this->container()->get( AuthSettings::class )->lockout_minutes() );
		$this->assertSame( 400, $this->call( 'PUT', '/settings/auth', array( 'values' => array( 'lockout.attempts' => 2 ) ) )->get_status() );
	}

	/**
	 * Email and password can't be turned off without another way and an emergency admin.
	 *
	 * @covers TC-AUTH-006d
	 */
	public function test_password_stays_on(): void {
		$response = $this->call( 'PUT', '/settings/auth', array( 'values' => array( 'methods.password' => false ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_auth_password_required', $response->get_data()['code'] );
		$this->assertTrue( $this->container()->get( AuthSettings::class )->password_on() );
	}

	/**
	 * The tab is there with module `sign_in` off (R98).
	 *
	 * @covers TC-AUTH-006
	 */
	public function test_tab_shows_with_the_module_off(): void {
		$registry = new SettingsRegistry( static fn( string $module ): bool => 'sign_in' !== $module );
		$this->assertArrayHasKey( 'sign-in', $registry->visible_tabs( $this->admin ) );

		$schema = $this->container()->get( SettingsRegistry::class )->schema( AuthTab::KEY );
		$this->assertNotNull( $schema );
		$this->assertNull( $schema->module() );
		$this->assertSame( 'eorb_manage_sign_in', $schema->capability() );
	}

	/**
	 * `EORB_AUTH_DISABLE`: values still read; saving is refused.
	 *
	 * @covers TC-AUTH-006
	 */
	public function test_read_only_with_the_constant(): void {
		$registry = new SettingsRegistry( static fn(): bool => true );
		$registry->add_schema( new AuthTab( static fn(): bool => true ) );
		$repository = new SettingsRepository( $registry );

		$this->assertSame( 14, $repository->all( AuthTab::KEY )['keep_signed_in_days'] );

		try {
			$repository->save( AuthTab::KEY, array( 'keep_signed_in_days' => 20 ), $this->admin );
			$this->fail( 'Saving should be refused.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_locked_by_constant', $error->error_code() );
			$this->assertSame( 409, $error->status() );
		}
	}

	/**
	 * Locked right now lists a lock with a masked label; Unlock removes it and logs who.
	 *
	 * @covers TC-AUTH-007f
	 */
	public function test_locked_right_now_and_unlock(): void {
		$author = self::factory()->user->create( array( 'user_login' => 'author1' ) );
		$this->from_ip( '203.0.113.24' );
		$lockout = $this->container()->get( Lockout::class );
		for ( $i = 0; $i < 5; $i++ ) {
			$lockout->on_failed( 'author1', new WP_Error( 'incorrect_password' ) );
		}
		$lockout->end_request();

		$response = $this->call( 'GET', '/auth/lockouts' );
		$this->assertSame( 200, $response->get_status() );
		$rows = $response->get_data();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'account_ip', $rows[0]['scope'] );
		$this->assertStringContainsString( 'author1', $rows[0]['label'] );
		$this->assertStringNotContainsString( '203.0.113.24', $rows[0]['label'] );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );

		$this->assertSame( 404, $this->call( 'DELETE', '/auth/lockouts/ua_' . str_repeat( '0', 64 ) )->get_status() );
		$this->assertSame( 404, $this->call( 'DELETE', '/auth/lockouts/nonsense' )->get_status() );

		$response = $this->call( 'DELETE', '/auth/lockouts/' . $rows[0]['key'] );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['unlocked'] );
		$this->assertSame( array(), $this->call( 'GET', '/auth/lockouts' )->get_data() );

		$unlocked = $this->auth_rows( 'auth.unlocked' );
		$this->assertCount( 1, $unlocked );
		$this->assertSame( (string) $this->admin, (string) $unlocked[0]->actor_id );
		$lockout->end_request();
		$signed_in = wp_authenticate( 'author1', 'password' );
		$this->assertInstanceOf( \WP_User::class, $signed_in );
		$this->assertSame( $author, $signed_in->ID );
	}

	/**
	 * Another plugin handles lockout: `409 eorb_auth_lockout_deferred`, and the context says so.
	 *
	 * @covers TC-AUTH-020
	 */
	public function test_lockout_deferred(): void {
		$conflicts  = new ConflictDetector(
			$this->container()->get( AuthEvents::class ),
			static fn(): array => array( 'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php' )
		);
		$controller = new LockoutsController( $this->container()->get( Lockout::class ), $conflicts );
		$response   = $controller->get_items( new WP_REST_Request( 'GET', '/editorialorbit/v1/auth/lockouts' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'eorb_auth_lockout_deferred', $response->get_error_code() );

		$screen  = new SignInSettingsScreen( $conflicts, $this->container()->get( AuthEvents::class ), static fn(): bool => false );
		$context = $screen->context();
		$this->assertFalse( $context['moduleOn'] );
		$this->assertNotNull( $context['lockoutHandledBy'] );
		$this->assertArrayHasKey( 'lockout', $context['notices'] );
	}
}
