<?php
/**
 * Email me a sign-in link.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Modules\SignIn\Link\SignInLinkController;
use EditorialOrbit\Modules\SignIn\Tokens\TokenRepository;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepChallenge;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepStore;
use EditorialOrbit\Modules\SignIn\TwoStep\Totp;
use WP_Error;
use WP_User;

/**
 * EO-AUTH-014, EO-AUTH-015 (auth.md §4).
 */
final class SignInLinkTest extends SignInMethodsTestCase {

	/**
	 * The approver.
	 *
	 * @var WP_User
	 */
	private WP_User $approver;

	public function set_up(): void {
		parent::set_up();
		$this->settings( array( 'methods.sign_in_link' => true ) );
		$this->approver             = self::factory()->user->create_and_get(
			array(
				'role'       => 'author',
				'user_login' => 'approver1',
				'user_email' => 'approver1@lumen.test',
			)
		);
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTP_USER_AGENT'] );
		parent::tear_down();
	}

	private function links(): SignInLinkController {
		return $this->container()->get( SignInLinkController::class );
	}

	/**
	 * The key and user ID from the last email.
	 *
	 * @return array{key: string, u: int}
	 */
	private function from_email(): array {
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotFalse( $mail, 'An email should have been sent.' );
		preg_match( '/eorb_key=([A-Za-z0-9_-]{43})(?:&amp;|&)u=(\d+)/', (string) $mail->body, $match );
		$this->assertNotEmpty( $match );

		return array(
			'key' => $match[1],
			'u'   => (int) $match[2],
		);
	}

	/**
	 * Same answer for every email; one email for the account with expiry and browser.
	 *
	 * @covers TC-AUTH-014
	 */
	public function test_request(): void {
		$this->assertTrue( $this->links()->request( 'approver1@lumen.test' ) );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertStringContainsString( 'Your sign-in link for', (string) $mail->subject );
		$this->assertStringContainsString( 'Asked from Chrome on macOS', (string) $mail->body );
		$this->assertStringContainsString( 'stops working at', (string) $mail->body );
		$this->assertNotEmpty( $this->auth_rows( 'auth.link_sent' ) );

		reset_phpmailer_instance();
		$this->assertFalse( $this->links()->request( 'nobody@lumen.test' ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * The fourth request in 15 minutes is silent.
	 *
	 * @covers TC-AUTH-014b
	 */
	public function test_rate_limit(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( $this->links()->request( 'approver1@lumen.test' ) );
		}
		$this->assertFalse( $this->links()->request( 'approver1@lumen.test' ) );
		$meta = json_decode( (string) $this->auth_rows( 'auth.rate_limited' )[0]->meta, true );
		$this->assertSame( 'sign_in_link', $meta['action'] );
	}

	/**
	 * Blocked roles get nothing and no row.
	 *
	 * @covers TC-AUTH-014c
	 */
	public function test_blocked_role(): void {
		global $wpdb;
		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'admin@lumen.test',
			)
		);
		$this->assertFalse( $this->links()->request( 'admin@lumen.test' ) );
		$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'eorb_auth_tokens', $admin ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, $rows );
	}

	/**
	 * Only the hash is stored; a second request revokes the first.
	 *
	 * @covers TC-AUTH-014d
	 */
	public function test_only_hash_stored(): void {
		global $wpdb;
		$this->links()->request( 'approver1@lumen.test' );
		$first = $this->from_email();
		reset_phpmailer_instance();
		$this->links()->request( 'approver1@lumen.test' );

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id', $wpdb->prefix . 'eorb_auth_tokens', $this->approver->ID ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertCount( 2, $rows );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $rows[0]['token_hash'] );
		$this->assertStringNotContainsString( $first['key'], (string) wp_json_encode( $rows ) );
		$this->assertNotNull( $rows[0]['revoked_at'] );
		$this->assertSame( 'expired', $this->links()->status( $first['key'], $first['u'] )['status'] );
	}

	/**
	 * GET shows the confirm page and uses nothing; POST signs in once.
	 *
	 * @covers TC-AUTH-015
	 * @covers TC-AUTH-015e
	 */
	public function test_open_then_use(): void {
		$this->links()->request( 'approver1@lumen.test' );
		$link = $this->from_email();

		$this->assertSame( 'ok', $this->links()->status( $link['key'], $link['u'] )['status'] );
		$this->assertSame( 'ok', $this->links()->status( $link['key'], $link['u'] )['status'], 'A scanner opening it twice uses nothing.' );

		$nonce = wp_create_nonce( $this->links()->nonce_action( $link['key'] ) );
		$user  = $this->links()->use( $link['key'], $link['u'], $nonce );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertNotEmpty( $this->auth_rows( 'auth.link_used' ) );
	}

	/**
	 * Used again, and two uses at once: one wins.
	 *
	 * @covers TC-AUTH-015b
	 */
	public function test_single_use(): void {
		$this->links()->request( 'approver1@lumen.test' );
		$link  = $this->from_email();
		$nonce = wp_create_nonce( $this->links()->nonce_action( $link['key'] ) );

		$this->assertInstanceOf( WP_User::class, $this->links()->use( $link['key'], $link['u'], $nonce ) );
		$again = $this->links()->use( $link['key'], $link['u'], $nonce );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'link_used', $again->get_error_code() );

		// The conditional UPDATE lets exactly one of two uses of a fresh row through.
		reset_phpmailer_instance();
		$this->links()->request( 'approver1@lumen.test' );
		$fresh  = $this->from_email();
		$row    = $this->links()->status( $fresh['key'], $fresh['u'] );
		$tokens = $this->container()->get( TokenRepository::class );
		$this->assertTrue( $tokens->use_token( $row['id'] ) );
		$this->assertFalse( $tokens->use_token( $row['id'] ) );
	}

	/**
	 * Older than 15 minutes.
	 *
	 * @covers TC-AUTH-015c
	 */
	public function test_expired(): void {
		global $wpdb;
		$this->links()->request( 'approver1@lumen.test' );
		$link = $this->from_email();
		$wpdb->update( $wpdb->prefix . 'eorb_auth_tokens', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'user_id' => $this->approver->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$result = $this->links()->use( $link['key'], $link['u'], wp_create_nonce( $this->links()->nonce_action( $link['key'] ) ) );
		$this->assertSame( 'link_expired', $result->get_error_code() );
	}

	/**
	 * A changed key or user is "invalid" and counts against the address.
	 *
	 * @covers TC-AUTH-015d
	 */
	public function test_wrong_key(): void {
		$this->links()->request( 'approver1@lumen.test' );
		$link  = $this->from_email();
		$other = self::factory()->user->create();
		$last  = substr( $link['key'], -1 );
		$bad   = substr( $link['key'], 0, -1 ) . ( 'A' === $last ? 'B' : 'A' );

		$this->assertSame( 'link_invalid', $this->links()->use( $bad, $link['u'], '' )->get_error_code() );
		$this->assertSame( 'link_invalid', $this->links()->use( $link['key'], $other, '' )->get_error_code() );

		for ( $i = 0; $i < 10; $i++ ) {
			$this->links()->use( $bad, $link['u'], '' );
		}
		$this->assertTrue( $this->container()->get( Lockout::class )->is_ip_locked() );
	}

	/**
	 * A password change revokes the open link.
	 *
	 * @covers TC-AUTH-015f
	 */
	public function test_password_change_revokes(): void {
		$this->links()->request( 'approver1@lumen.test' );
		$link = $this->from_email();
		wp_update_user(
			array(
				'ID'        => $this->approver->ID,
				'user_pass' => 'a brand new long password 42',
			)
		);

		$this->assertSame( 'expired', $this->links()->status( $link['key'], $link['u'] )['status'] );
	}

	/**
	 * Two-step is asked before the session when it's on.
	 *
	 * @covers TC-AUTH-017h
	 */
	public function test_two_step_after_link(): void {
		$this->container()->get( TwoStepStore::class )->enable( $this->approver->ID, Totp::new_key(), 0 );
		$this->links()->request( 'approver1@lumen.test' );
		$link = $this->from_email();
		$user = $this->links()->use( $link['key'], $link['u'], wp_create_nonce( $this->links()->nonce_action( $link['key'] ) ) );

		$to = $this->halted( fn() => $this->container()->get( TwoStepChallenge::class )->complete( $user, 'link', false, '' ) );
		$this->assertStringContainsString( 'action=' . TwoStepChallenge::ACTION, $to );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Links use the moved sign-in address.
	 *
	 * @covers TC-AUTH-020d
	 */
	public function test_moved_login_address(): void {
		add_filter( 'login_url', static fn() => home_url( '/team-login' ) );
		$this->links()->request( 'approver1@lumen.test' );
		$this->assertStringContainsString( '/team-login', (string) tests_retrieve_phpmailer_instance()->get_sent()->body );
	}
}
