<?php
/**
 * The sign-in page hooks: styles, body classes, words, messages, session length and landing.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the tests fire WordPress's own sign-in hooks.

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Login\LoginScreen;
use EditorialOrbit\Modules\SignIn\Login\LoginStyles;
use EditorialOrbit\Tests\Integration\Core\Auth\AuthTestCase;
use WP_Error;

/**
 * EO-AUTH-001, EO-AUTH-002.
 */
final class LoginPageTest extends AuthTestCase {

	public function tear_down(): void {
		wp_dequeue_style( LoginStyles::HANDLE );
		wp_dequeue_script( LoginStyles::HANDLE );
		parent::tear_down();
	}

	/**
	 * The stylesheet and script come through `login_enqueue_scripts` on top of the token file;
	 * the body gets `eo-root`, `eo-login` and `eo-login--{action}`; core's own classes stay.
	 *
	 * @covers TC-AUTH-001b
	 */
	public function test_styles_and_body_classes(): void {
		if ( ! is_readable( EORB_PATH . 'build/login.css' ) ) {
			$this->markTestSkipped( 'Run `npm run build -w editorialorbit` first.' );
		}

		$this->assertNotFalse( has_action( 'login_enqueue_scripts', array( $this->container()->get( LoginStyles::class ), 'enqueue' ) ) );

		do_action( 'login_enqueue_scripts' );

		$this->assertTrue( wp_style_is( LoginStyles::HANDLE, 'enqueued' ) );
		$this->assertTrue( wp_script_is( LoginStyles::HANDLE, 'enqueued' ) );
		$this->assertContains( LoginStyles::TOKENS_HANDLE, wp_styles()->registered[ LoginStyles::HANDLE ]->deps );
		$this->assertStringEndsWith( 'build/login.css', wp_styles()->registered[ LoginStyles::HANDLE ]->src );

		$classes = apply_filters( 'login_body_class', array( 'login-action-login', 'wp-core-ui' ), 'login' );
		$this->assertContains( 'login-action-login', $classes );
		foreach ( array( 'eo-root', 'eo-login', 'eo-login--login' ) as $class ) {
			$this->assertContains( $class, $classes );
		}

		$this->assertSame( home_url( '/' ), apply_filters( 'login_headerurl', 'https://wordpress.org/' ) );
		$this->assertStringContainsString( 'eo-login__site', apply_filters( 'login_headertext', 'Powered by WordPress' ) );
	}

	/**
	 * The header is the site's: its name, with its icon when it has one. EditorialOrbit's mark,
	 * name and address never show (Guideline 10, R1002).
	 *
	 * @covers TC-AUTH-001d
	 */
	public function test_header_never_credits_editorialorbit(): void {
		$header = (string) apply_filters( 'login_headertext', 'Powered by WordPress' );
		$this->assertStringNotContainsString( '<svg', $header );
		$this->assertStringNotContainsString( '<img', $header );
		$this->assertStringContainsString( esc_html( get_bloginfo( 'name' ) ), $header );
		$this->assertStringNotContainsStringIgnoringCase( 'EditorialOrbit', wp_strip_all_tags( $header ) );

		$icon = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_option( 'site_icon', $icon );
		$this->assertStringContainsString( '<span class="eo-login__mark"><img', (string) apply_filters( 'login_headertext', '' ) );
		delete_option( 'site_icon' );
	}

	/**
	 * With LoginPress active, no EditorialOrbit styles or body classes; the notice names it.
	 *
	 * @covers TC-AUTH-001d
	 */
	public function test_steps_aside_when_another_plugin_styles_the_page(): void {
		$conflicts = new ConflictDetector(
			$this->container()->get( AuthEvents::class ),
			static fn(): array => array( 'loginpress/loginpress.php' )
		);

		( new LoginStyles( $conflicts, EORB_PATH . 'build/', EORB_URL . 'build/' ) )->enqueue();
		$this->assertFalse( wp_style_is( LoginStyles::HANDLE, 'enqueued' ) );

		$screen = new LoginScreen( $conflicts, $this->container()->get( Lockout::class ) );
		$this->assertSame( array( 'login-action-login' ), $screen->body_class( array( 'login-action-login' ), 'login' ) );
		$this->assertSame( 'Powered by WordPress', $screen->header_text( 'Powered by WordPress' ) );

		$this->assertSame( 'LoginPress styles your login page, so EditorialOrbit leaves it alone.', $conflicts->notices()['styles'] );

		// Messages still come from EditorialOrbit.
		$messages = new LoginMessages( $this->container()->get( Lockout::class ), $this->container()->get( AuthEvents::class ) );
		$errors   = $messages->login_errors( new WP_Error( 'incorrect_password', 'core' ) );
		$this->assertStringContainsString( 'don&#039;t match', $errors->get_error_message() );
	}

	/**
	 * Keep me signed in lasts `keep_signed_in_days`; unticked keeps core's 2 days.
	 *
	 * @covers TC-AUTH-002b
	 */
	public function test_keep_signed_in_length(): void {
		$two_days = 2 * DAY_IN_SECONDS;

		$this->assertSame( 14 * DAY_IN_SECONDS, apply_filters( 'auth_cookie_expiration', $two_days, 1, true ) );
		$this->assertSame( $two_days, apply_filters( 'auth_cookie_expiration', $two_days, 1, false ) );

		update_option( AuthSettings::OPTION, array( 'keep_signed_in_days' => 30 ) );
		$this->assertSame( 30 * DAY_IN_SECONDS, apply_filters( 'auth_cookie_expiration', $two_days, 1, true ) );

		update_option( AuthSettings::OPTION, array( 'keep_signed_in_days' => 120 ) );
		$this->assertSame( 90 * DAY_IN_SECONDS, apply_filters( 'auth_cookie_expiration', $two_days, 1, true ) );
	}

	/**
	 * Unknown user and wrong password get exactly the same message, kept as
	 * `incorrect_password` so core keeps the email filled and focuses the password.
	 *
	 * @covers TC-AUTH-002c
	 */
	public function test_one_answer_for_wrong_user_and_wrong_password(): void {
		self::factory()->user->create(
			array(
				'user_login' => 'editor1',
				'user_pass'  => 'right-pass-123',
				'role'       => 'editor',
			)
		);

		$unknown = wp_authenticate( 'nobody@lumen.com', 'x' );
		$unknown = apply_filters( 'wp_login_errors', $unknown, admin_url() );
		$wrong   = wp_authenticate( 'editor1', 'x' );
		$wrong   = apply_filters( 'wp_login_errors', $wrong, admin_url() );

		$this->assertSame( array( 'incorrect_password' ), $unknown->get_error_codes() );
		$this->assertSame( array( 'incorrect_password' ), $wrong->get_error_codes() );

		$strip = static fn( string $html ): string => (string) preg_replace( '/AUTH-[A-Z0-9]{8}/', 'AUTH-REF', $html );
		$this->assertSame( $strip( $unknown->get_error_message() ), $strip( $wrong->get_error_message() ) );
		$this->assertStringContainsString( 'That email and password don&#039;t match.', $wrong->get_error_message() );
		$this->assertStringContainsString( 'Details for support', $wrong->get_error_message() );

		$reasons = array_map( static fn( $row ) => json_decode( $row->meta, true )['reason'], $this->auth_rows( 'auth.login_failed' ) );
		$this->assertSame( array( 'bad_credentials', 'bad_credentials' ), $reasons );
	}

	/**
	 * An unknown user costs one password hash check, like a wrong password (no timing oracle).
	 * Checked by counting hash checks, which is what makes the timings match.
	 *
	 * @covers TC-AUTH-002d
	 */
	public function test_unknown_user_runs_a_hash_check(): void {
		self::factory()->user->create(
			array(
				'user_login' => 'editor1',
				'user_pass'  => 'right-pass-123',
			)
		);

		$checks = 0;
		$count  = static function ( $check ) use ( &$checks ) {
			++$checks;
			return $check;
		};
		add_filter( 'check_password', $count );

		wp_authenticate( 'nobody@lumen.com', 'some-password' );
		$unknown = $checks;

		$checks = 0;
		wp_authenticate( 'editor1', 'some-password' );
		$known = $checks;

		remove_filter( 'check_password', $count );

		$this->assertSame( 1, $known );
		$this->assertSame( $known, $unknown );
	}

	/**
	 * An outside `redirect_to` is ignored (WordPress's landing page); one on this site is honoured.
	 *
	 * @covers TC-AUTH-002e
	 */
	public function test_redirect_targets(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$user->add_cap( 'eorb_view_plan' );

		$this->assertSame( admin_url(), apply_filters( 'login_redirect', admin_url(), 'https://evil.example/', $user ) );
		$this->assertSame( admin_url(), apply_filters( 'login_redirect', admin_url(), admin_url(), $user ), 'WordPress\'s own landing page stays (R1002).' );
		$this->assertSame( '/wp-admin/edit.php', apply_filters( 'login_redirect', admin_url(), '/wp-admin/edit.php', $user ) );

		$subscriber = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$this->assertSame( admin_url(), apply_filters( 'login_redirect', admin_url(), '', $subscriber ) );

		// Someone who only reviews (no posts of their own) would get their profile page.
		$subscriber->add_cap( 'eorb_view_plan' );
		$this->assertSame( admin_url( 'admin.php?page=eorb-home' ), apply_filters( 'login_redirect', admin_url( 'profile.php' ), '', $subscriber ) );
	}

	/**
	 * The plain words replace core's on wp-login.php; the heading reads "Sign in to {site}".
	 *
	 * @covers TC-AUTH-001
	 */
	public function test_words_and_heading(): void {
		$messages = $this->container()->get( LoginMessages::class );

		$this->assertSame( 'Email or username', $messages->gettext( 'Username or Email Address', 'Username or Email Address', 'default' ) );
		$this->assertSame( 'Keep me signed in', $messages->gettext( 'Remember Me', 'Remember Me', 'default' ) );
		$this->assertSame( 'Forgot password?', $messages->gettext( 'Lost your password?', 'Lost your password?', 'default' ) );
		$this->assertSame( 'Sign in', $messages->gettext( 'Log In', 'Log In', 'default' ) );
		$this->assertSame( 'Log In', $messages->gettext( 'Log In', 'Log In', 'another-plugin' ) );

		$html = $messages->login_message( '' );
		$this->assertStringContainsString( '<h1 class="eo-login__title">Sign in to ' . esc_html( get_bloginfo( 'name' ) ) . '</h1>', $html );
		$this->assertStringNotContainsString( 'Welcome back', $html, 'No lead when only one way to sign in is on.' );
	}
}
