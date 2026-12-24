<?php
/**
 * Forgot and reset password (SCR-AUTH-03).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the tests fire WordPress's own hooks.

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Password\ResetFlow;
use EditorialOrbit\Tests\Integration\Core\Auth\AuthTestCase;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

/**
 * EO-AUTH-003, EO-AUTH-004, EO-AUTH-007.
 */
final class ResetFlowTest extends AuthTestCase {

	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
		unset( $_POST['user_login'], $_POST['pass1'] );
		LoginMessages::set_heading( null );
		add_filter( 'wp_mail_from', array( self::class, 'from_address' ) );
	}

	/**
	 * A valid sender (the test site's host has no dot).
	 */
	public static function from_address(): string {
		return 'wordpress@lumen.test';
	}

	public function tear_down(): void {
		unset( $_POST['user_login'], $_POST['pass1'] );
		LoginMessages::set_heading( null );
		remove_filter( 'wp_mail_from', array( self::class, 'from_address' ) );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	private function flow(): ResetFlow {
		return $this->container()->get( ResetFlow::class );
	}

	/**
	 * Emails sent so far.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function sent(): array {
		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = array();
		foreach ( (array) $mailer->mock_sent as $mail ) {
			$mail['body'] = quoted_printable_decode( (string) $mail['body'] );
			$sent[]       = $mail;
		}

		return $sent;
	}

	/**
	 * Ask for a reset like the form does.
	 *
	 * @param string $typed What was typed.
	 */
	private function ask( string $typed ): string {
		$_POST['user_login'] = $typed;

		return $this->flow()->handle_request( $typed );
	}

	/**
	 * Same answer for a real and an unknown account; one EditorialOrbit email for the real one.
	 *
	 * @covers TC-AUTH-003
	 */
	public function test_same_answer_and_one_email(): void {
		$editor = self::factory()->user->create_and_get(
			array(
				'role'       => 'editor',
				'user_email' => 'editor1@lumen.test',
			)
		);

		$this->assertSame( 'sent', $this->ask( 'editor1@lumen.test' ) );
		$this->assertSame( 'sent', $this->ask( 'nobody@lumen.test' ) );
		$this->assertSame( 'sent', $this->ask( 'nobody' ) );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( 'editor1@lumen.test', $sent[0]['to'][0][0] );
		$this->assertStringStartsWith( 'Reset your ', $sent[0]['subject'] );
		$this->assertStringEndsWith( ' password', $sent[0]['subject'] );
		$this->assertStringContainsString( 'Choose a new password', $sent[0]['body'] );
		$this->assertStringContainsString( 'You can ignore this email. Your password stays the same until someone uses the link.', $sent[0]['body'] );
		$this->assertStringContainsString( 'action=rp', $sent[0]['body'] );
		// No author byline in emails to users (R134).
		$this->assertStringNotContainsString( 'rhy.io', $sent[0]['body'] );
		$this->assertStringNotContainsString( 'Rhythm Shahriar', $sent[0]['body'] );

		$this->assertCount( 1, $this->auth_rows( 'auth.password_reset_requested' ) );
		$this->assertSame( (string) $editor->ID, (string) $this->auth_rows( 'auth.password_reset_requested' )[0]->object_id );
	}

	/**
	 * The reset link works for 1 hour.
	 *
	 * @covers TC-AUTH-003
	 */
	public function test_link_expiry_is_one_hour(): void {
		$this->assertSame( HOUR_IN_SECONDS, apply_filters( 'password_reset_expiration', DAY_IN_SECONDS ) );
	}

	/**
	 * 3 per account an hour, 10 per IP address: the rest are silent and logged.
	 *
	 * @covers TC-AUTH-003b
	 */
	public function test_rate_limits(): void {
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'editor1',
				'user_email' => 'editor1@lumen.test',
			)
		);

		$this->from_ip( '203.0.113.31' );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertSame( 'sent', $this->ask( 'editor1' ) );
		}
		$this->assertCount( 3, $this->sent() );
		$limited = $this->auth_rows( 'auth.rate_limited' );
		$this->assertCount( 1, $limited );
		$this->assertStringContainsString( 'lost_password', (string) $limited[0]->meta );

		// 11 requests from one address for different users: the 11th is silent.
		reset_phpmailer_instance();
		$this->from_ip( '203.0.113.32' );
		for ( $i = 1; $i <= 11; $i++ ) {
			self::factory()->user->create(
				array(
					'user_login' => 'writer' . $i,
					'user_email' => 'writer' . $i . '@lumen.test',
				)
			);
			$this->assertSame( 'sent', $this->ask( 'writer' . $i ) );
		}
		$this->assertCount( 10, $this->sent() );
	}

	/**
	 * Password sign-in off: no email, same page; the emergency admin still gets one.
	 *
	 * @covers TC-AUTH-003c
	 */
	public function test_no_email_when_passwords_are_off_except_emergency_admin(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		self::factory()->user->create(
			array(
				'user_login' => 'editor1',
				'role'       => 'editor',
			)
		);
		update_option(
			AuthSettings::OPTION,
			array(
				'methods.password'   => false,
				'emergency_admin_id' => $admin,
			)
		);

		$this->assertSame( 'sent', $this->ask( 'editor1' ) );
		$this->assertCount( 0, $this->sent() );

		$this->assertSame( 'sent', $this->ask( get_userdata( $admin )->user_login ) );
		$this->assertCount( 1, $this->sent() );
	}

	/**
	 * An IP address locked for every sign-in action sees the lockout on the form instead.
	 *
	 * @covers TC-AUTH-007c
	 */
	public function test_ip_lock_refuses_with_the_lockout_message(): void {
		self::factory()->user->create( array( 'user_login' => 'editor1' ) );
		$this->from_ip( '203.0.113.33' );

		$lockout = $this->container()->get( Lockout::class );
		for ( $i = 0; $i < 20; $i++ ) {
			$lockout->on_failed( 'nobody' . $i, new WP_Error( 'invalid_username' ) );
		}
		$this->assertTrue( $lockout->is_ip_locked() );

		$this->assertSame( 'core', $this->ask( 'editor1' ) );

		$errors = new WP_Error();
		$this->flow()->lostpassword_post( $errors, get_user_by( 'login', 'editor1' ) );
		$this->assertStringContainsString( 'Too many attempts', $errors->get_error_message( Lockout::ERROR_CODE ) );
		$this->assertCount( 0, $this->sent() );
	}

	/**
	 * Weak is refused on the server too; the heading names the account.
	 *
	 * @covers TC-AUTH-004
	 */
	public function test_weak_password_refused(): void {
		$author = self::factory()->user->create_and_get(
			array(
				'role'       => 'author',
				'user_email' => 'author1@lumen.test',
			)
		);

		$_POST['pass1'] = 'password1';
		$errors         = new WP_Error();
		do_action( 'validate_password_reset', $errors, $author );
		$this->assertSame( 'Choose a stronger password. Try a few unrelated words.', $errors->get_error_message( ResetFlow::WEAK_CODE ) );

		$heading = LoginMessages::heading( 'rp' );
		$this->assertSame( 'Choose a new password', $heading['title'] );
		$this->assertSame( 'for author1@lumen.test', $heading['lead'] );

		$_POST['pass1'] = 'violet-harbour-kettle-92';
		$errors         = new WP_Error();
		do_action( 'validate_password_reset', $errors, $author );
		$this->assertFalse( $errors->has_errors() );

		// The weak message shows under the field, not in the box.
		$_POST['pass1'] = 'password1';
		do_action( 'validate_password_reset', new WP_Error(), $author );
		$shown = apply_filters( 'wp_login_errors', new WP_Error( ResetFlow::WEAK_CODE, 'x' ), '' );
		$this->assertNotContains( ResetFlow::WEAK_CODE, $shown->get_error_codes() );
	}

	/**
	 * A finished reset ends every session, forgets devices, emails the person and logs.
	 *
	 * @covers TC-AUTH-004
	 */
	public function test_finished_reset_ends_sessions_and_tells_the_person(): void {
		$author   = self::factory()->user->create_and_get(
			array(
				'role'       => 'author',
				'user_email' => 'author1@lumen.test',
			)
		);
		$sessions = WP_Session_Tokens::get_instance( $author->ID );
		$sessions->create( time() + HOUR_IN_SECONDS );
		$sessions->create( time() + HOUR_IN_SECONDS );
		update_user_meta( $author->ID, 'eorb_two_step_devices', array( array( 'selector' => 'abc' ) ) );

		reset_password( $author, 'violet-harbour-kettle-92' );

		$this->assertSame( array(), WP_Session_Tokens::get_instance( $author->ID )->get_all() );
		$this->assertSame( '', get_user_meta( $author->ID, 'eorb_two_step_devices', true ) );
		$this->assertCount( 1, $this->auth_rows( 'auth.password_reset' ) );

		$subjects = array_column( $this->sent(), 'subject' );
		$this->assertNotEmpty( array_filter( $subjects, static fn( $s ) => str_ends_with( (string) $s, 'password was changed' ) ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( $author->user_login, 'violet-harbour-kettle-92' ) );
	}

	/**
	 * Core's words become the plain ones on the reset pages.
	 *
	 * @covers TC-AUTH-003
	 */
	public function test_plain_words(): void {
		$flow = $this->flow();
		$this->assertSame( 'Email me a reset link', $flow->gettext( 'Get New Password', 'Get New Password', 'default' ) );
		$this->assertSame( 'Save password and sign in', $flow->gettext( 'Save Password', 'Save Password', 'default' ) );
		$this->assertSame( 'Back to sign in', $flow->gettext( 'Log in', 'Log in', 'default' ) );

		$heading = LoginMessages::heading( 'lostpassword' );
		$this->assertSame( 'Reset your password', $heading['title'] );
	}
}
