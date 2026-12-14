<?php
/**
 * Require SSO with Email and password off: one emergency email, one banner (R720).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\SignIn\Emergency\EmergencyAdmin as SignInEmergencyAdmin;
use EditorialOrbit\Modules\Sso\Login\EmergencyAdmin as SsoEmergencyAdmin;
use EditorialOrbit\Modules\Sso\SsoSettings;
use WP_User;

/**
 * EO-SSO-008, EO-AUTH-009: Sign-in's emergency admin reports the sign-in; single sign-on
 * hands it the email and the banner and only logs its own event.
 */
final class EmergencyHandOverTest extends SsoTestCase {

	/**
	 * The emergency admin.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Logged-in cookie of the last sign-in.
	 *
	 * @var string
	 */
	private string $cookie = '';

	/**
	 * Require SSO on, Email and password off, an emergency admin and a second administrator.
	 *
	 * @param bool $password_on Whether Email and password stays on.
	 */
	private function both_on( bool $password_on = false ): void {
		$this->admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'boss',
				'user_pass'  => 'emergency-pass',
			)
		);
		self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option(
			'eorb_settings_auth',
			array(
				'emergency_admin_id' => $this->admin,
				'methods.password'   => $password_on,
			)
		);
		update_option( SsoSettings::OPTION, array( 'require_sso' => true ) );
		$this->connection();
		// This test site's address is `localhost`, which PHPMailer refuses as `wordpress@localhost`.
		add_filter( 'wp_mail_from', static fn(): string => 'wordpress@example.org' );
		add_action(
			'set_logged_in_cookie',
			function ( $cookie ): void {
				$this->cookie = (string) $cookie;
			}
		);
	}

	/**
	 * Sign in on the emergency form, then open wp-admin as that session.
	 */
	private function emergency_sign_in(): WP_User {
		reset_phpmailer_instance();

		$_GET['eorb_emergency'] = '1';
		$user                   = wp_signon(
			array(
				'user_login'    => 'boss',
				'user_password' => 'emergency-pass',
			)
		);
		unset( $_GET['eorb_emergency'] );
		$this->assertInstanceOf( WP_User::class, $user );
		$_COOKIE[ LOGGED_IN_COOKIE ] = $this->cookie;
		wp_set_current_user( $user->ID );

		return $user;
	}

	/**
	 * The admin notices on a wp-admin page.
	 */
	private function notices(): string {
		// The modules' own banners only, from the container's instances (set_up boots the
		// single sign-on provider again for every test).
		remove_all_actions( 'admin_notices' );
		add_action( 'admin_notices', array( $this->container()->get( SsoEmergencyAdmin::class ), 'banner' ) );
		add_action( 'admin_notices', array( $this->container()->get( SignInEmergencyAdmin::class ), 'banner' ) );
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.

		return (string) ob_get_clean();
	}

	/**
	 * Emails about the emergency sign-in.
	 *
	 * @return list<string> Subjects.
	 */
	private static function emergency_emails(): array {
		$mailer   = tests_retrieve_phpmailer_instance();
		$subjects = array();
		foreach ( $mailer->mock_sent as $sent ) {
			$subject = (string) ( $sent['subject'] ?? '' );
			if ( false !== stripos( $subject, 'emergency' ) ) {
				$subjects[] = $subject;
			}
		}

		return $subjects;
	}

	/**
	 * Both modules on: one email per administrator, one banner with the SSO sentence.
	 *
	 * @covers TC-SSO-008
	 * @covers TC-AUTH-009
	 */
	public function test_one_email_and_one_banner(): void {
		$this->assertTrue( $this->container()->has( SignInEmergencyAdmin::class ), 'Sign-in is loaded.' );
		$this->both_on();

		$this->emergency_sign_in();

		global $wpdb;
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = 'auth.emergency_login'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.emergency_login'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( '0', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_notifications WHERE event_type = 'sso_emergency_login'" ), 'Single sign-on sends no second notice.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertCount( count( get_users( array( 'role' => 'administrator' ) ) ), self::emergency_emails(), 'One email to each administrator, not two.' );

		$html = $this->notices();
		$this->assertSame( 1, substr_count( $html, 'You signed in with the emergency password.' ), 'One banner.' );
		$this->assertStringContainsString( 'Everyone else must use single sign-on. Fix the problem, then sign out.', $html );
		$this->assertStringContainsString( '<!--eorb-page-banner-->', $html );
	}

	/**
	 * Email and password on: Sign-in doesn't report it, so single sign-on keeps its own banner.
	 *
	 * @covers TC-SSO-008
	 */
	public function test_sso_banner_when_password_on(): void {
		$this->both_on( true );

		$this->emergency_sign_in();

		$html = $this->notices();
		$this->assertSame( 1, substr_count( $html, 'You signed in with the emergency password.' ), 'One banner: ' . $html );
		$this->assertStringContainsString( 'You signed in with the emergency password. Everyone else must use single sign-on. Fix the problem, then sign out.', $html );
		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = 'auth.emergency_login'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
	}
}
