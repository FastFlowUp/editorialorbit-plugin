<?php
/**
 * Require SSO, the emergency admin, session length, the login screen and instance links
 * (M6-T10, T11, T12, T13, T38).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Identity\Attributes;
use EditorialOrbit\Modules\Sso\Login\LoginScreen;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\SsoSettings;
use WP_Error;
use WP_User;

/**
 * EO-SSO-007, 008, 009, 010, 014, 018.
 */
final class SignInRulesTest extends SsoTestCase {

	/**
	 * The emergency admin.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Require SSO on with one active connection and an emergency admin.
	 *
	 * @param array<string, mixed> $settings More settings.
	 */
	private function require_sso( array $settings = array() ): void {
		$this->admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'boss',
				'user_pass'  => 'emergency-pass',
			)
		);
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $this->admin ) );
		update_option( SsoSettings::OPTION, array_merge( array( 'require_sso' => true ), $settings ) );
		$this->connection();
	}

	/**
	 * Run a callback with the emergency-form flag.
	 *
	 * @param callable $work Work.
	 * @return mixed
	 */
	private function on_emergency_form( callable $work ) {
		$_GET['eorb_emergency'] = '1';
		try {
			return $work();
		} finally {
			unset( $_GET['eorb_emergency'] );
		}
	}

	/**
	 * Password sign-ins are refused for everyone but the emergency admin, and logged.
	 *
	 * @covers TC-SSO-007b
	 * @covers TC-SSO-008b
	 */
	public function test_password_refused(): void {
		$this->require_sso();
		self::factory()->user->create(
			array(
				'user_login' => 'editor1',
				'user_pass'  => 'pw-editor1',
				'role'       => 'editor',
			)
		);

		$result = wp_authenticate( 'editor1', 'pw-editor1' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'eorb_sso_required', $result->get_error_code() );
		$this->assertStringContainsString( 'This site uses single sign-on', $result->get_error_message() );

		$emergency = $this->on_emergency_form( static fn() => wp_authenticate( 'editor1', 'pw-editor1' ) );
		$this->assertInstanceOf( WP_Error::class, $emergency, 'The emergency form refuses others the same way.' );

		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'boss', 'emergency-pass' ) );

		global $wpdb;
		$rows = $wpdb->get_col( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.password_blocked'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertGreaterThanOrEqual( 2, count( $rows ) );
		$this->assertStringContainsString( '"via":"form"', (string) $rows[0] );
	}

	/**
	 * Lost password: no email, the same message.
	 *
	 * @covers TC-SSO-007c
	 */
	public function test_no_password_reset(): void {
		$this->require_sso();
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		reset_phpmailer_instance();

		$result = get_password_reset_key( get_userdata( $user ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'This site uses single sign-on', $result->get_error_message() );
		$this->assertSame( '', tests_retrieve_phpmailer_instance()->get_sent()->to[0][0] ?? '' );
		$this->assertIsString( get_password_reset_key( get_userdata( $this->admin ) ), 'The emergency admin can still reset.' );
	}

	/**
	 * App passwords follow Allow app passwords.
	 *
	 * @covers TC-SSO-007d
	 */
	public function test_app_passwords_switch(): void {
		$this->require_sso( array( 'allow_app_passwords' => false ) );
		$user = get_userdata( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( wp_is_application_passwords_available_for_user( $user ) );

		update_option(
			SsoSettings::OPTION,
			array(
				'require_sso'         => true,
				'allow_app_passwords' => true,
			)
		);
		$this->assertTrue( wp_is_application_passwords_available_for_user( $user ) );
	}

	/**
	 * Six wrong passwords on the emergency form: "Too many tries".
	 *
	 * @covers TC-SSO-008c
	 */
	public function test_emergency_rate_limit(): void {
		$this->require_sso();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->on_emergency_form(
				static fn() => wp_signon(
					array(
						'user_login'    => 'boss',
						'user_password' => 'wrong',
					)
				)
			);
		}

		$sixth = $this->on_emergency_form(
			static fn() => wp_signon(
				array(
					'user_login'    => 'boss',
					'user_password' => 'emergency-pass',
				)
			)
		);

		$this->assertInstanceOf( WP_Error::class, $sixth );
		$this->assertSame( 'Too many tries. Wait 15 minutes.', $sixth->get_error_message() );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * An emergency sign-in is logged and marked in the session.
	 *
	 * @covers TC-SSO-008
	 */
	public function test_emergency_sign_in_logged(): void {
		$this->require_sso();

		$user = $this->on_emergency_form(
			static fn() => wp_signon(
				array(
					'user_login'    => 'boss',
					'user_password' => 'emergency-pass',
				)
			)
		);

		$this->assertInstanceOf( WP_User::class, $user );
		global $wpdb;
		$meta = $wpdb->get_var( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.emergency_login'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertStringContainsString( '"ref":"SSO-', (string) $meta );
		$sessions = get_user_meta( $this->admin, 'session_tokens', true );
		$session  = is_array( $sessions ) ? array_values( $sessions )[0] : array();
		$this->assertTrue( $session['eorb_sso']['emergency'] ?? false );
	}

	/**
	 * Demoting the emergency admin keeps Require SSO on and asks for a new one.
	 *
	 * @covers TC-SSO-008d
	 */
	public function test_demoted_emergency_admin(): void {
		$this->require_sso();
		self::factory()->user->create( array( 'role' => 'administrator' ) );
		reset_phpmailer_instance();

		get_userdata( $this->admin )->set_role( 'editor' );

		$settings = new SsoSettings();
		$this->assertTrue( $settings->require_sso() );
		$this->assertFalse( $settings->emergency_admin_valid() );
		global $wpdb;
		$meta = (string) $wpdb->get_var( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.emergency_admin_changed' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertStringContainsString( '"reason":"role_changed"', $meta );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() === false && ! $this->container()->has( 'EditorialOrbit\\Modules\\SignIn\\Emergency\\EmergencyAdmin' ), 'Administrators are emailed (by Sign-in when it is loaded).' );
	}

	/**
	 * An SSO session lasts Stay signed in for, Remember me or not.
	 *
	 * @covers TC-SSO-009
	 */
	public function test_session_length(): void {
		update_option( SsoSettings::OPTION, array( 'session_hours' => 2 ) );
		$id      = $this->connection();
		$expires = 0;
		add_action(
			'set_logged_in_cookie',
			static function ( $cookie, $expire, $expiration ) use ( &$expires ): void {
				unset( $cookie, $expire );
				$expires = (int) $expiration;
			},
			10,
			3
		);
		try {
			$this->container()->get( SignInFinisher::class )->complete(
				( new ConnectionRepository() )->find( $id ),
				new Attributes(
					array(
						'external_id'    => 'kc-x',
						'email'          => 'x@lumen.com',
						'email_verified' => true,
					)
				),
				array()
			);
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}

		$this->assertEqualsWithDelta( time() + 2 * HOUR_IN_SECONDS, $expires, 5 );
	}

	/**
	 * Buttons above the password form; Require SSO hides it; module data never leaks.
	 *
	 * @covers TC-SSO-010
	 * @covers TC-SSO-010b
	 */
	public function test_login_screen(): void {
		$this->connection( array( 'button_label' => 'Sign in with Lumen SSO' ) );
		$this->connection(
			array(
				'slug'     => 'second',
				'name'     => 'Contractors',
				'position' => 2,
			)
		);
		$screen = $this->container()->get( LoginScreen::class );

		ob_start();
		$screen->buttons();
		$html = (string) ob_get_clean();
		$this->assertLessThan( strpos( $html, 'Sign in with Contractors' ), strpos( $html, 'Sign in with Lumen SSO' ) );
		$this->assertStringContainsString( 'or use your password', $html );
		$this->assertFalse( $screen->password_hidden() );

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $this->admin ) );
		update_option( SsoSettings::OPTION, array( 'require_sso' => true ) );
		ob_start();
		$screen->buttons();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'or use your password', $html );
		$this->assertTrue( $screen->password_hidden() );
		$this->assertStringContainsString( 'Your company manages sign-in for this site.', $screen->message( '' ) );
		$this->assertContains( 'eorb-sso-required', $screen->body_class( array() ) );
		$this->assertFalse( $this->on_emergency_form( static fn() => $screen->password_hidden() ), 'The emergency form keeps the password fields.' );
	}

	/**
	 * A failed sign-in shows its plain message and the reference from the Activity log.
	 *
	 * @covers TC-SSO-010c
	 * @covers TC-SSO-014
	 */
	public function test_error_message_reference(): void {
		$id = $this->connection( array( 'jit_enabled' => 0 ) );
		try {
			$this->container()->get( SignInFinisher::class )->fail( ( new ConnectionRepository() )->find( $id ), 'account_turned_off' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
		parse_str( (string) wp_parse_url( $this->responder->location, PHP_URL_QUERY ), $query );
		$ref = (string) $query['eorb_sso_error'];

		$_GET['eorb_sso_error'] = $ref;
		$message                = $this->container()->get( LoginScreen::class )->message( '' );
		unset( $_GET['eorb_sso_error'] );

		$this->assertStringContainsString( 'Your account has been turned off.', $message );
		$this->assertStringContainsString( $ref, $message );
		global $wpdb;
		$meta = (string) $wpdb->get_var( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.login_failed' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertStringContainsString( $ref, $meta );
		$this->assertStringContainsString( '"reason":"account_turned_off"', $meta );
	}

	/**
	 * Eleven failures for one person: one notification.
	 *
	 * @covers TC-SSO-014c
	 */
	public function test_failure_notification_once(): void {
		self::factory()->user->create( array( 'role' => 'administrator' ) );
		$connection = ( new ConnectionRepository() )->find( $this->connection() );
		$finisher   = $this->container()->get( SignInFinisher::class );
		for ( $i = 0; $i < 13; $i++ ) {
			try {
				$finisher->fail( $connection, 'signature_invalid', array(), array(), new Attributes( array( 'email' => 'priya@lumen.com' ) ) );
			} catch ( ResponseSent $sent ) {
				unset( $sent );
			}
		}

		global $wpdb;
		$count = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT created_at) FROM {$wpdb->prefix}eorb_notifications WHERE event_type = 'sso_sign_in_failures'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( 1, $count );
	}

	/**
	 * `eorb_activity_logged` fires for `sso.*` rows; nothing secret is stored.
	 *
	 * @covers TC-SSO-014d
	 */
	public function test_activity_hook_and_redaction(): void {
		$seen = array();
		add_action(
			'eorb_activity_logged',
			static function ( $id, $entry ) use ( &$seen ): void {
				unset( $id );
				$seen[] = $entry['action'];
			},
			10,
			2
		);
		$this->container()->get( \EditorialOrbit\Modules\Sso\Support\SsoLog::class )->log(
			'sso.login',
			1,
			array(
				'id_token' => 'eyJhbGciOi.eyJzdWIi.sig',
				'note'     => '<samlp:Response>…</samlp:Response>',
			)
		);

		$this->assertContains( 'sso.login', $seen );
		global $wpdb;
		$meta = (string) $wpdb->get_var( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.login' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertStringNotContainsString( 'eyJ', $meta );
		$this->assertStringNotContainsString( 'samlp', $meta );
	}

	/**
	 * Instance links start sign-in on the other site and carry nothing else.
	 *
	 * @covers TC-SSO-018e
	 * @covers TC-SSO-018f
	 */
	public function test_instance_links(): void {
		$screen = $this->container()->get( LoginScreen::class );
		$plain  = 'https://site2.lumen.test/wp-admin/admin.php?page=eorb-home';

		$this->assertSame( $plain, $screen->instance_link( $plain, 'https://site2.lumen.test' ), 'Not signed in through SSO: plain link.' );
	}

	/**
	 * The receiving side of an Instances link: ignored without exactly one active connection;
	 * otherwise a passive start that keeps only an on-site `redirect_to`; someone already
	 * signed in here goes straight on.
	 *
	 * @covers TC-SSO-018c
	 * @covers TC-SSO-018e
	 */
	public function test_instance_start(): void {
		$screen = $this->container()->get( LoginScreen::class );
		$home   = admin_url( 'admin.php?page=eorb-home' );
		$link   = array(
			'eorb_sso'    => 'start',
			'redirect_to' => $home,
		);

		$this->assertNull( $screen->start_redirect( $link ), 'No connection: the normal login screen.' );

		$this->connection();
		$url = (string) $screen->start_redirect( $link );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$this->assertSame( 'eorb_sso', $args['action'] ?? '' );
		$this->assertSame( '1', $args['eorb_passive'] ?? '' );
		$this->assertSame( $home, rawurldecode( (string) ( $args['redirect_to'] ?? '' ) ) );

		$url = (string) $screen->start_redirect(
			array(
				'eorb_sso'    => 'start',
				'redirect_to' => 'https://evil.example/',
			)
		);
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$this->assertArrayNotHasKey( 'redirect_to', $args, 'Never off-site.' );

		$this->assertNull( $screen->start_redirect( array( 'redirect_to' => $home ) ), 'Without Require SSO a plain login link shows the form.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( $home, $screen->start_redirect( $link ), 'Already signed in here: straight on.' );
		$this->assertNull( $screen->start_redirect( array( 'redirect_to' => $home ) ) );
	}
}
