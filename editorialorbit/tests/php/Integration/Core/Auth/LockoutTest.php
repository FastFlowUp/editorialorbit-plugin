<?php
/**
 * Lockout and rate limits against real WordPress sign-in (wp_authenticate, XML-RPC).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the tests fire WordPress's own sign-in hooks.

namespace EditorialOrbit\Tests\Integration\Core\Auth;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use WP_Error;
use WP_User;

/**
 * EO-AUTH-007, EO-AUTH-008, EO-AUTH-009 (never account-locked).
 */
final class LockoutTest extends AuthTestCase {

	/**
	 * The lockout the plugin booted.
	 */
	private function lockout(): Lockout {
		return $this->container()->get( Lockout::class );
	}

	/**
	 * An author with a known password.
	 */
	private function author(): WP_User {
		return self::factory()->user->create_and_get(
			array(
				'user_login' => 'author1',
				'user_email' => 'author1@lumen.test',
				'user_pass'  => 'right-pass-123',
				'role'       => 'author',
			)
		);
	}

	/**
	 * 5 wrong passwords from IP A lock the account for A for 15 minutes with the lockout
	 * message; the right password from A is refused the same way; from B it works. One
	 * `auth.locked_out` and one owner email.
	 *
	 * @covers TC-AUTH-007
	 */
	public function test_five_failures_lock_account_for_that_ip(): void {
		$subjects = array();
		$capture  = static function ( $mail ) use ( &$subjects ) {
			$subjects[] = $mail['subject'];
			return $mail;
		};
		add_filter( 'wp_mail', $capture );
		$this->author();

		for ( $i = 1; $i <= 4; $i++ ) {
			$this->assertSame( 'incorrect_password', wp_authenticate( 'author1', 'wrong-' . $i )->get_error_code() );
			$this->assertNull( $this->lockout()->current_lock() );
		}

		$fifth = wp_authenticate( 'author1', 'wrong-5' );
		$this->assertInstanceOf( WP_Error::class, $fifth );

		$lock = $this->lockout()->current_lock();
		$this->assertNotNull( $lock );
		$this->assertSame( 'account_ip', $lock['scope'] );
		$this->assertSame( 15 * 60, $lock['until'] - $lock['since'] );
		$this->assertSame( 'Too many attempts. Try again in 15 minutes, or reset your password.', Lockout::message( $this->lockout()->minutes_left( $lock ) ) );

		// The card shows the lockout message (with the reference of the locked_out row).
		$errors = apply_filters( 'wp_login_errors', new WP_Error( 'incorrect_password', 'core' ), admin_url() );
		$this->assertSame( array( Lockout::ERROR_CODE ), $errors->get_error_codes() );
		$this->assertStringContainsString( 'Too many attempts.', $errors->get_error_message() );
		$this->assertStringContainsString( (string) $this->container()->get( AuthEvents::class )->last_reference(), $errors->get_error_message() );

		$this->lockout()->end_request();
		$right = wp_authenticate( 'author1', 'right-pass-123' );
		$this->assertInstanceOf( WP_Error::class, $right );
		$this->assertSame( Lockout::ERROR_CODE, $right->get_error_code() );

		$this->lockout()->end_request();
		$this->from_ip( '198.51.100.99' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'author1', 'right-pass-123' ) );

		$this->assertCount( 1, $this->auth_rows( 'auth.locked_out' ) );

		remove_filter( 'wp_mail', $capture );
		$this->assertSame( array( 'Someone tried to sign in to your ' . get_bloginfo( 'name' ) . ' account' ), $subjects );
	}

	/**
	 * A locked attempt never runs a password check (no oracle, refused at priority 1).
	 *
	 * @covers TC-AUTH-007
	 */
	public function test_locked_attempt_checks_no_password(): void {
		$this->author();
		for ( $i = 1; $i <= 5; $i++ ) {
			wp_authenticate( 'author1', 'wrong-' . $i );
		}
		$this->lockout()->end_request();

		$checks = 0;
		$count  = static function ( $check ) use ( &$checks ) {
			++$checks;
			return $check;
		};
		add_filter( 'check_password', $count );

		$this->assertSame( Lockout::ERROR_CODE, wp_authenticate( 'author1', 'right-pass-123' )->get_error_code() );
		$this->assertSame( 0, $checks );

		remove_filter( 'check_password', $count );
		$this->assertSame( 20, has_filter( 'authenticate', 'wp_authenticate_username_password' ), 'Core checks are put back.' );
	}

	/**
	 * Lock lengths double on each repeat within 24 hours: 15, 30, 60 … capped at 1440.
	 *
	 * @covers TC-AUTH-007b
	 */
	public function test_lock_lengths_double_up_to_a_day(): void {
		$this->author();
		$now     = 1_900_000_000;
		$limiter = new RateLimiter(
			static function () use ( &$now ): int {
				return $now;
			}
		);
		$lockout = new Lockout( $limiter, new AuthSettings(), $this->container()->get( AuthEvents::class ), static fn(): string => '198.51.100.20' );

		$lengths = array();
		for ( $round = 0; $round < 9; $round++ ) {
			for ( $i = 0; $i < 5; $i++ ) {
				$lockout->on_failed( 'author1', new WP_Error( 'incorrect_password', 'x' ) );
			}
			$lock      = $lockout->current_lock();
			$lengths[] = intdiv( $lock['until'] - $lock['since'], 60 );
			$now       = $lock['until'] + 60;
			$lockout->end_request();
		}

		$this->assertSame( array( 15, 30, 60, 120, 240, 480, 960, 1440, 1440 ), $lengths );
	}

	/**
	 * 20 failures from one IP across 20 usernames lock the IP for 60 minutes, for every account.
	 *
	 * @covers TC-AUTH-007c
	 */
	public function test_twenty_failures_lock_the_ip(): void {
		$this->author();
		$this->from_ip( '198.51.100.30' );

		for ( $i = 1; $i <= 20; $i++ ) {
			wp_authenticate( 'nobody' . $i . '@lumen.test', 'x' );
		}

		$lock = $this->lockout()->current_lock();
		$this->assertNotNull( $lock );
		$this->assertSame( 'ip', $lock['scope'] );
		$this->assertSame( 60 * 60, $lock['until'] - $lock['since'] );
		$this->assertTrue( $this->lockout()->is_ip_locked() );

		$this->lockout()->end_request();
		$this->assertSame( Lockout::ERROR_CODE, wp_authenticate( 'author1', 'right-pass-123' )->get_error_code() );
	}

	/**
	 * Security QA (R290): a dual-stack server reports IPv4 clients as `::ffff:a.b.c.d`. Those
	 * count as the IPv4 address, so 20 failures from one client don't lock every IPv4 visitor
	 * (grouped by /64 they would all have been `::/64`).
	 *
	 * @covers TC-AUTH-007c
	 */
	public function test_ipv4_mapped_clients_are_counted_one_by_one(): void {
		$this->author();
		$this->from_ip( '::ffff:198.51.100.30' );

		for ( $i = 1; $i <= 20; $i++ ) {
			wp_authenticate( 'nobody' . $i . '@lumen.test', 'x' );
		}
		$this->assertTrue( $this->lockout()->is_ip_locked() );

		$this->lockout()->end_request();
		$this->from_ip( '::ffff:203.0.113.40' );
		$this->assertFalse( $this->lockout()->is_ip_locked(), 'Another IPv4 client is not locked.' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'author1', 'right-pass-123' ) );

		$this->lockout()->end_request();
		$this->from_ip( '198.51.100.30' );
		$this->assertTrue( $this->lockout()->is_ip_locked(), 'The mapped and plain forms are one client.' );
	}

	/**
	 * XML-RPC password sign-ins count against the same limits.
	 *
	 * @covers TC-AUTH-007e
	 */
	public function test_xmlrpc_failures_lock_like_the_form(): void {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';

		$this->author();

		for ( $i = 1; $i <= 5; $i++ ) {
			$server = new \wp_xmlrpc_server();
			$this->assertInstanceOf( \IXR_Error::class, $server->wp_getUsersBlogs( array( 'author1', 'wrong-' . $i ) ) );
		}

		$this->assertSame( 'account_ip', $this->lockout()->current_lock()['scope'] ?? null );

		$this->lockout()->end_request();
		$server = new \wp_xmlrpc_server();
		$this->assertInstanceOf( \IXR_Error::class, $server->wp_getUsersBlogs( array( 'author1', 'right-pass-123' ) ) );
	}

	/**
	 * Unlock removes the lock and its counters and logs `auth.unlocked` with the admin.
	 *
	 * @covers TC-AUTH-007f
	 */
	public function test_unlock(): void {
		$this->author();
		for ( $i = 1; $i <= 5; $i++ ) {
			wp_authenticate( 'author1', 'wrong-' . $i );
		}

		$locked = $this->lockout()->locked_now();
		$this->assertCount( 1, $locked );
		$this->assertStringStartsWith( 'author1 · 198.51.100.x', $locked[0]['label'] );

		$this->assertTrue( $this->lockout()->unlock( $locked[0]['key'], 1 ) );
		$this->assertSame( array(), $this->lockout()->locked_now() );
		$this->assertFalse( $this->lockout()->unlock( 'not a key', 1 ) );

		$this->lockout()->end_request();
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'author1', 'right-pass-123' ) );

		$row = $this->auth_rows( 'auth.unlocked' )[0];
		$this->assertSame( '1', (string) $row->actor_id );
		$this->assertSame( 1, json_decode( $row->meta, true )['by'] );
	}

	/**
	 * Lock keys, counters and the lock list hold no raw address or email.
	 *
	 * @covers TC-AUTH-007g
	 */
	public function test_nothing_stored_in_clear(): void {
		global $wpdb;

		$this->from_ip( '203.0.113.77' );
		for ( $i = 1; $i <= 5; $i++ ) {
			wp_authenticate( 'maya@lumen.test', 'wrong-' . $i );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%eorb_auth%'" );
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			$this->assertStringNotContainsString( '203.0.113.77', $row->option_name . $row->option_value );
			$this->assertStringNotContainsString( 'maya@lumen.test', $row->option_name . $row->option_value );
		}
	}

	/**
	 * The emergency admin is never account-locked; IP locks still apply.
	 *
	 * @covers TC-AUTH-009b
	 */
	public function test_emergency_admin_is_never_account_locked(): void {
		$admin = self::factory()->user->create_and_get(
			array(
				'user_login' => 'boss',
				'user_pass'  => 'boss-pass-123',
				'role'       => 'administrator',
			)
		);
		update_option( AuthSettings::OPTION, array( 'emergency_admin_id' => $admin->ID ) );

		for ( $i = 1; $i <= 19; $i++ ) {
			$this->from_ip( '192.0.2.' . $i );
			wp_authenticate( 'boss', 'wrong' );
		}
		$this->from_ip( '192.0.2.200' );
		for ( $i = 1; $i <= 8; $i++ ) {
			wp_authenticate( 'boss', 'wrong' );
		}

		foreach ( $this->lockout()->locked_now() as $lock ) {
			$this->assertSame( 'ip', $lock['scope'] );
		}

		$this->lockout()->end_request();
		$this->from_ip( '192.0.2.250' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'boss', 'boss-pass-123' ) );

		$this->from_ip( '192.0.2.201' );
		for ( $i = 1; $i <= 20; $i++ ) {
			wp_authenticate( 'boss', 'wrong' );
		}
		$this->lockout()->end_request();
		$this->assertSame( Lockout::ERROR_CODE, wp_authenticate( 'boss', 'boss-pass-123' )->get_error_code() );
	}

	/**
	 * Sign-in, failure and sign-out each write one `auth.*` row with method, IP address,
	 * browser and an `AUTH-` reference, and never the password.
	 *
	 * @covers TC-AUTH-008
	 * @covers TC-AUTH-008c
	 */
	public function test_events_are_logged_without_secrets(): void {
		$user                       = $this->author();
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 TestBrowser';

		wp_authenticate( 'author1', 'S3cret-typed-pass' );

		$logged = array();
		$listen = static function ( $id, $entry ) use ( &$logged ) {
			$logged[] = $entry;
		};
		add_action( 'eorb_activity_logged', $listen, 10, 2 );
		do_action( 'wp_login', 'author1', $user );
		do_action( 'wp_logout', $user->ID );
		remove_action( 'eorb_activity_logged', $listen, 10 );

		$this->assertSame( array( 'auth.login', 'auth.logout' ), array_column( $logged, 'action' ) );

		$failed = $this->auth_rows( 'auth.login_failed' )[0];
		$login  = $this->auth_rows( 'auth.login' )[0];

		foreach ( array( $failed, $login ) as $row ) {
			$meta = json_decode( $row->meta, true );
			$this->assertSame( 'password', $meta['method'] );
			$this->assertSame( '198.51.100.10', $meta['ip'] );
			$this->assertSame( 'Mozilla/5.0 TestBrowser', $meta['user_agent'] );
			$this->assertMatchesRegularExpression( '/^AUTH-[A-Z0-9]{8}$/', $meta['reference'] );
			$this->assertStringNotContainsString( 'S3cret-typed-pass', wp_json_encode( $row ) );
		}

		$this->assertSame( 'bad_credentials', json_decode( $failed->meta, true )['reason'] );
		$this->assertSame( (string) $user->ID, (string) $login->actor_id );
		$this->assertSame( 'Sign-in', $failed->actor_label );

		unset( $_SERVER['HTTP_USER_AGENT'] );
	}
}
