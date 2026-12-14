<?php
/**
 * The emergency admin, Email and password off, and the M5 settings rules.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Settings\AuthTab;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\SignIn\Emergency\EmergencyAdmin;
use EditorialOrbit\Modules\SignIn\SignInMethods;
use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * EO-AUTH-009, EO-AUTH-006, EO-AUTH-012, EO-AUTH-013, EO-AUTH-020.
 */
final class EmergencyAndSettingsTest extends SignInMethodsTestCase {

	/**
	 * The emergency admin.
	 *
	 * @var WP_User
	 */
	private WP_User $admin;

	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create_and_get(
			array(
				'role'       => 'administrator',
				'user_login' => 'admin1',
				'user_email' => 'admin1@lumen.test',
				'user_pass'  => 'violet-harbour-kettle-92',
			)
		);
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'editor1',
				'user_pass'  => 'violet-harbour-kettle-92',
			)
		);
		AuthTab::set_incoming( array() );
	}

	/**
	 * A PUT through REST as the admin.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function put( array $values ): \WP_REST_Response {
		wp_set_current_user( $this->admin->ID );
		$request = new WP_REST_Request( 'PUT', '/editorialorbit/v1/settings/auth' );
		$request->set_param( 'values', $values );

		return rest_do_request( $request );
	}

	/**
	 * Password off: only the emergency admin signs in with a password; logged, admins emailed,
	 * banner until sign-out.
	 *
	 * @covers TC-AUTH-009
	 */
	public function test_emergency_sign_in(): void {
		$this->settings(
			array(
				'methods.password'     => false,
				'methods.sign_in_link' => true,
				'emergency_admin_id'   => $this->admin->ID,
			)
		);
		self::factory()->user->create( array( 'role' => 'administrator' ) );

		$refused = wp_authenticate( 'editor1', 'violet-harbour-kettle-92' );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'eorb_method_off', $refused->get_error_code() );

		$signed = wp_signon(
			array(
				'user_login'    => 'admin1',
				'user_password' => 'violet-harbour-kettle-92',
			),
			false
		);
		$this->assertInstanceOf( WP_User::class, $signed );
		$this->assertNotEmpty( $this->auth_rows( 'auth.emergency_login' ) );
		$this->assertStringContainsString( 'used the emergency sign-in', (string) tests_retrieve_phpmailer_instance()->get_sent()->subject );
		$this->assertNotSame( '', (string) get_user_meta( $this->admin->ID, EmergencyAdmin::META_SESSION, true ) );

		do_action( 'wp_logout', $this->admin->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$this->assertSame( '', (string) get_user_meta( $this->admin->ID, EmergencyAdmin::META_SESSION, true ) );
	}

	/**
	 * Losing the Administrator role turns Email and password back on.
	 *
	 * @covers TC-AUTH-009e
	 */
	public function test_emergency_admin_lost(): void {
		$this->settings(
			array(
				'methods.password'     => false,
				'methods.sign_in_link' => true,
				'emergency_admin_id'   => $this->admin->ID,
			)
		);
		$this->admin->set_role( 'editor' );

		$settings = new AuthSettings();
		$this->assertTrue( $settings->password_on() );
		$this->assertSame( 0, $settings->emergency_admin_id() );
		$this->assertTrue( (bool) get_option( EmergencyAdmin::LOST_OPTION ) );
		$this->assertNotEmpty( $this->auth_rows( 'auth.emergency_admin_changed' ) );
	}

	/**
	 * Saving rules: password off needs another way and an emergency admin; clearing the emergency
	 * admin while password is off is refused.
	 *
	 * @covers TC-AUTH-009
	 */
	public function test_password_and_emergency_rules(): void {
		$response = $this->put( array( 'methods.password' => false ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_auth_password_required', $response->as_error()->get_error_code() );

		$response = $this->put(
			array(
				'methods.password'     => false,
				'methods.sign_in_link' => true,
				'emergency_admin_id'   => $this->admin->ID,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$response = $this->put( array( 'emergency_admin_id' => 0 ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_auth_emergency_required', $response->as_error()->get_error_code() );

		$editor   = get_user_by( 'login', 'editor1' );
		$response = $this->put( array( 'emergency_admin_id' => $editor->ID ) );
		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * Domains: required for Create accounts, cleaned to punycode, webmail needs a confirmation.
	 *
	 * @covers TC-AUTH-012c
	 */
	public function test_domains(): void {
		$response = $this->put( array( 'create_accounts' => true ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_auth_domains_required', $response->as_error()->get_error_code() );

		$response = $this->put( array( 'allowed_domains' => array( 'LUMEN.com', 'lumen.com', 'bad domain', 'bücher.de' ) ) );
		$this->assertSame( 400, $response->get_status() );

		$response = $this->put( array( 'allowed_domains' => array( 'LUMEN.com', 'lumen.com', 'bücher.de' ) ) );
		$this->assertSame( array( 'lumen.com', 'xn--bcher-kva.de' ), $response->get_data()['values']['allowed_domains'] );

		$response = $this->put( array( 'allowed_domains' => array( 'gmail.com' ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( 'Anyone with a gmail.com address could sign in.', $response->as_error()->get_error_message() );

		$response = $this->put(
			array(
				'allowed_domains' => array( 'gmail.com' ),
				'confirm_webmail' => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['values']['confirm_webmail'] );
		$stored = get_option( AuthSettings::OPTION );
		$this->assertArrayNotHasKey( 'confirm_webmail', $stored );
	}

	/**
	 * Default role: never Administrator; Editor needs a confirmation.
	 *
	 * @covers TC-AUTH-013g
	 */
	public function test_default_role(): void {
		$this->assertSame( 400, $this->put( array( 'default_role' => 'administrator' ) )->get_status() );
		$this->assertSame( 400, $this->put( array( 'default_role' => 'editor' ) )->get_status() );
		$this->assertSame(
			200,
			$this->put(
				array(
					'default_role' => 'editor',
					'confirm'      => true,
				)
			)->get_status()
		);
		$this->assertSame( 'editor', ( new AuthSettings() )->default_role() );
	}

	/**
	 * A provider can't be switched on without its set-up; with it, it can. The secret is write-only.
	 *
	 * @covers TC-AUTH-010
	 */
	public function test_provider_switch_needs_set_up(): void {
		$this->assertSame( 400, $this->put( array( 'methods.google' => true ) )->get_status() );

		$response = $this->put(
			array(
				'methods.google'       => true,
				'google.client_id'     => 'site.apps.googleusercontent.com',
				'google.client_secret' => 'GOCSPX-secret-1234',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'google.client_secret', $data['values'] );
		$this->assertSame( '1234', $data['secrets']['google.client_secret']['last4'] );
		$this->assertSame( 'GOCSPX-secret-1234', ( new AuthSettings() )->client_secret( 'google' ) );
		$this->assertStringStartsWith( 'eo1:', get_option( AuthSettings::OPTION )['google.client_secret'] );

		$this->assertSame( 400, $this->put( array( 'google.client_id' => 'nope' ) )->get_status() );
	}

	/**
	 * A social-login plugin is allowed with a warning in the screen context.
	 *
	 * @covers TC-AUTH-020e
	 */
	public function test_social_plugin_warning(): void {
		add_filter( 'option_active_plugins', static fn( $plugins ) => array_merge( (array) $plugins, array( 'nextend-facebook-connect/nextend-facebook-connect.php' ) ) );
		$context = SignInMethods::settings_context( $this->container(), array() );
		$this->assertArrayHasKey( 'socialHandledBy', $context );
		$this->assertSame( 'https://editorialorbit.com/docs/sign-in/google', $context['guides']['google'] );
		$this->assertSame( 'not_connected', $context['cloudBroker']['status'] );
	}

	/**
	 * The M5 defaults (settings-schema.md §12e).
	 */
	public function test_repository_reads_m5_defaults(): void {
		$repo = $this->container()->get( SettingsRepository::class );
		$this->assertSame( 'organizations', $repo->get( 'auth', 'microsoft.audience' ) );
		$this->assertSame( array( 'administrator' ), $repo->get( 'auth', 'link_blocked_roles' ) );
		$this->assertSame( 7, $repo->get( 'auth', 'two_step.grace_days' ) );
		$this->assertTrue( $repo->get( 'auth', 'two_step.remember_devices' ) );
	}

	/**
	 * Every M5 sign-in route has a permission check: signed out 401; a subscriber reaches only
	 * their own `/me/*` routes (set-up may ask for the password again).
	 */
	public function test_routes_are_protected(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$mine   = array_filter(
			array_keys( $routes ),
			static fn( string $route ): bool => 1 === preg_match( '#/(me/two-step|me/sign-in-methods|users/\(\?P<id>\\d\+\)/two-step|auth/providers)#', $route )
		);
		$this->assertCount( 8, $mine );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		foreach ( $mine as $route ) {
			$path = (string) preg_replace( '#\(\?P<[^>]+>[^)]+\)#', 'google', $route );
			$path = str_replace( '/users/google/', '/users/1/', $path );
			foreach ( $routes[ $route ] as $handler ) {
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					wp_set_current_user( 0 );
					$this->assertSame( 401, rest_do_request( new WP_REST_Request( $method, $path ) )->get_status(), "signed out: $method $route" );

					wp_set_current_user( $subscriber );
					$response = rest_do_request( new WP_REST_Request( $method, $path ) );
					if ( str_contains( $route, '/me/' ) ) {
						$code = $response->get_data()['code'] ?? '';
						$this->assertTrue( 403 !== $response->get_status() || 'eorb_reauth_required' === $code, "subscriber: $method $route" );
					} else {
						$this->assertContains( $response->get_status(), array( 401, 403 ), "subscriber: $method $route" );
					}
				}
			}
		}
	}
}
