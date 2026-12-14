<?php
/**
 * Accept an invite (SCR-AUTH-04) and Resend invite.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Modules\SignIn\Invite\InviteFlow;
use EditorialOrbit\Modules\SignIn\Invite\UsersRowAction;
use EditorialOrbit\Modules\SignIn\Rest\InvitesController;
use EditorialOrbit\Modules\SignIn\Tokens\TokenHasher;
use EditorialOrbit\Modules\SignIn\Tokens\TokenRepository;
use EditorialOrbit\Modules\SignIn\Tokens\TokensCleanupJob;
use EditorialOrbit\Tests\Integration\Core\Auth\AuthTestCase;
use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * EO-AUTH-005, EO-AUTH-007.
 */
final class InviteFlowTest extends AuthTestCase {

	/**
	 * The inviting administrator.
	 *
	 * @var WP_User
	 */
	private WP_User $admin;

	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', array( self::class, 'from_address' ) );
		$this->admin = self::factory()->user->create_and_get(
			array(
				'role'         => 'administrator',
				'display_name' => 'Daniel Okafor',
			)
		);
		if ( is_multisite() ) {
			grant_super_admin( $this->admin->ID ); // Only super admins can create users on a network.
		}
		wp_set_current_user( $this->admin->ID );
	}

	/**
	 * A valid sender (the test site's host has no dot).
	 */
	public static function from_address(): string {
		return 'wordpress@lumen.test';
	}

	public function tear_down(): void {
		remove_filter( 'wp_mail_from', array( self::class, 'from_address' ) );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	private function flow(): InviteFlow {
		return $this->container()->get( InviteFlow::class );
	}

	/**
	 * Create a user the way Users › Add New does with "Send the new user an email" ticked, and
	 * return the key from the invite email.
	 *
	 * @param string $login Login.
	 * @param string $role  Role.
	 * @return array{user: WP_User, key: string, email: array<string, mixed>}
	 */
	private function invite( string $login = 'newwriter', string $role = 'author' ): array {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => $login,
				'user_email' => $login . '@lumen.test',
				'role'       => $role,
			)
		);
		wp_new_user_notification( $user_id, null, 'user' );

		$sent          = array_values( (array) tests_retrieve_phpmailer_instance()->mock_sent );
		$email         = (array) end( $sent );
		$email['body'] = quoted_printable_decode( (string) ( $email['body'] ?? '' ) );
		$this->assertSame( 1, preg_match( '/[?&;]eorb_key=([A-Za-z0-9_-]{43})/', (string) $email['body'], $match ), 'The invite email has a link.' );

		return array(
			'user'  => get_userdata( $user_id ),
			'key'   => $match[1],
			'email' => $email,
		);
	}

	private function accept( string $key, int $user_id, string $password ) {
		return $this->flow()->accept( $key, $user_id, $password, wp_create_nonce( $this->flow()->nonce_action( $key ) ) );
	}

	/**
	 * The token row for a key.
	 *
	 * @param string $key Key.
	 * @return array<string, mixed>|null
	 */
	private function row( string $key ): ?array {
		return ( new TokenRepository() )->find_by_hash( $this->container()->get( TokenHasher::class )->hash( $key ) );
	}

	/**
	 * The invite email replaces core's; the link opens the welcome page.
	 *
	 * @covers TC-AUTH-005
	 */
	public function test_invite_email(): void {
		$invite = $this->invite();
		$email  = $invite['email'];
		$site   = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		$this->assertSame( 'Daniel Okafor invited you to ' . $site, $email['subject'] );
		$this->assertStringContainsString( 'You&#039;ll write and submit posts for review.', $email['body'] );
		$this->assertStringContainsString( 'This invite works for 7 days.', $email['body'] );
		$this->assertStringContainsString( 'Accept invite', $email['body'] );
		$this->assertStringContainsString( 'action=eorb_invite', $email['body'] );
		$this->assertStringNotContainsString( 'Username:', $email['body'] );

		$this->assertCount( 1, $this->auth_rows( 'auth.invite_sent' ) );
		$this->assertSame( (string) $this->admin->ID, (string) get_user_meta( $invite['user']->ID, InviteFlow::META_INVITED_BY, true ) );

		$row = $this->row( $invite['key'] );
		$this->assertNotNull( $row );
		$this->assertSame( TokenRepository::PURPOSE_INVITE, $row['purpose'] );
		$this->assertNotSame( $invite['key'], $row['token_hash'] );
		$this->assertEqualsWithDelta( time() + InviteFlow::EXPIRY, strtotime( $row['expires_at'] . ' UTC' ), 5 );

		$open = $this->flow()->open( $invite['key'], $invite['user']->ID );
		$this->assertNotNull( $open );
		$this->assertSame( $invite['user']->ID, $open['user']->ID );
	}

	/**
	 * GETs don't use it; the first POST does; the second is refused; used once.
	 *
	 * @covers TC-AUTH-005b
	 */
	public function test_get_never_uses_and_post_uses_once(): void {
		$invite = $this->invite();
		$id     = $invite['user']->ID;
		wp_set_current_user( 0 );

		$this->assertNotNull( $this->flow()->open( $invite['key'], $id ) );
		$this->assertNotNull( $this->flow()->open( $invite['key'], $id ) );
		$this->assertNull( $this->row( $invite['key'] )['used_at'] );

		$user = $this->accept( $invite['key'], $id, 'violet-harbour-kettle-92' );
		$this->assertInstanceOf( WP_User::class, $user );
		$used_at = $this->row( $invite['key'] )['used_at'];
		$this->assertNotNull( $used_at );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( $invite['user']->user_login, 'violet-harbour-kettle-92' ) );
		$accepted = $this->auth_rows( 'auth.invite_accepted' );
		$this->assertCount( 1, $accepted );
		$this->assertStringContainsString( '"method":"password"', (string) $accepted[0]->meta );

		$again = $this->accept( $invite['key'], $id, 'another-violet-harbour-93' );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'eorb_invite_expired', $again->get_error_code() );
		$this->assertStringContainsString( 'This invite has expired or was already used.', $again->get_error_message() );
		$this->assertSame( $used_at, $this->row( $invite['key'] )['used_at'] );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( $invite['user']->user_login, 'violet-harbour-kettle-92' ) );
	}

	/**
	 * An invite older than 7 days opens the expired page; nothing changes.
	 *
	 * @covers TC-AUTH-005c
	 */
	public function test_expired_invite(): void {
		global $wpdb;

		$invite = $this->invite();
		$wpdb->update( $wpdb->prefix . 'eorb_auth_tokens', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $this->row( $invite['key'] )['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.

		$this->assertNull( $this->flow()->open( $invite['key'], $invite['user']->ID ) );
		$result = $this->accept( $invite['key'], $invite['user']->ID, 'violet-harbour-kettle-92' );
		$this->assertSame( 'eorb_invite_expired', $result->get_error_code() );
		$this->assertNull( $this->row( $invite['key'] )['used_at'] );

		// The daily clean-up removes it 7 days after it expired.
		$this->assertSame( 0, $this->container()->get( TokensCleanupJob::class )->run() );
		$this->assertSame( 1, $this->container()->get( TokensCleanupJob::class )->run( time() + 8 * DAY_IN_SECONDS ) );
		$this->assertNull( $this->row( $invite['key'] ) );
	}

	/**
	 * Security QA (R290): resetting the password through Forgot password ends the open invite,
	 * so the old invite link can't set another password over the one the person chose.
	 *
	 * @covers TC-AUTH-005c
	 */
	public function test_a_password_reset_ends_the_open_invite(): void {
		$invite = $this->invite();

		reset_password( $invite['user'], 'my-own-harbour-kettle-41' );

		$this->assertNull( $this->flow()->open( $invite['key'], $invite['user']->ID ) );
		$result = $this->accept( $invite['key'], $invite['user']->ID, 'violet-harbour-kettle-92' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( $invite['user']->user_login, 'my-own-harbour-kettle-41' ), 'The password the person chose still works.' );
	}

	/**
	 * A Weak password is refused and the invite stays open; a wrong user or key never opens it.
	 *
	 * @covers TC-AUTH-005
	 */
	public function test_weak_password_and_wrong_user(): void {
		$invite = $this->invite();
		$weak   = $this->accept( $invite['key'], $invite['user']->ID, 'password1' );
		$this->assertSame( 'eorb_password_weak', $weak->get_error_code() );
		$this->assertNull( $this->row( $invite['key'] )['used_at'] );

		$this->assertNull( $this->flow()->open( $invite['key'], $this->admin->ID ) );
		$this->assertNull( $this->flow()->open( str_repeat( 'A', 43 ), $invite['user']->ID ) );
	}

	/**
	 * Resend: a new email, the old link refused, `auth.invite_resent`; the row action shows only
	 * until the first sign-in.
	 *
	 * @covers TC-AUTH-005e
	 */
	public function test_resend_invite(): void {
		$invite = $this->invite();
		$user   = $invite['user'];

		$actions = $this->container()->get( UsersRowAction::class )->row_actions( array(), $user );
		$this->assertArrayHasKey( 'eorb_resend_invite', $actions );
		$this->assertStringContainsString( 'Resend invite', $actions['eorb_resend_invite'] );

		reset_phpmailer_instance();
		$result = $this->flow()->resend( $user, $this->admin->ID );
		$this->assertIsArray( $result );
		$sent = array_values( (array) tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertCount( 1, $sent );
		$this->assertSame( 1, preg_match( '/[?&;]eorb_key=([A-Za-z0-9_-]{43})/', quoted_printable_decode( (string) $sent[0]['body'] ), $match ) );
		$this->assertNotSame( $invite['key'], $match[1] );

		$this->assertNull( $this->flow()->open( $invite['key'], $user->ID ) );
		$this->assertNotNull( $this->flow()->open( $match[1], $user->ID ) );
		$this->assertCount( 1, $this->auth_rows( 'auth.invite_resent' ) );

		// First sign-in by any method: open invites are revoked and Resend goes away.
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$this->assertNull( $this->flow()->open( $match[1], $user->ID ) );
		$this->assertSame( array(), $this->container()->get( UsersRowAction::class )->row_actions( array(), get_userdata( $user->ID ) ) );
		$again = $this->flow()->resend( $user, $this->admin->ID );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'eorb_auth_already_signed_in', $again->get_error_code() );
	}

	/**
	 * `POST /users/{id}/invite`: administrators only; 409 once signed in.
	 *
	 * @covers TC-AUTH-005e
	 */
	public function test_rest_resend(): void {
		$invite = $this->invite();
		$route  = '/editorialorbit/v1/users/' . $invite['user']->ID . '/invite';

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset so routes register.
		rest_get_server();

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'POST', $route ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'expires_at', $response->get_data() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( 'POST', $route ) )->get_status() );

		wp_set_current_user( $this->admin->ID );
		update_user_meta( $invite['user']->ID, InviteFlow::META_FIRST_SIGN_IN, '2026-12-04 10:00:00' );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'POST', $route ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_auth_already_signed_in', $response->get_data()['code'] );

		$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/editorialorbit/v1/users/999999/invite' ) )->get_status() );
		$this->assertInstanceOf( InvitesController::class, $this->container()->get( InvitesController::class ) );
	}

	/**
	 * Wrong keys count against the address: the 10th locks it for every sign-in action.
	 *
	 * @covers TC-AUTH-007c
	 */
	public function test_wrong_keys_lock_the_address(): void {
		$invite = $this->invite();
		wp_set_current_user( 0 );
		$this->from_ip( '203.0.113.41' );

		for ( $i = 0; $i < 10; $i++ ) {
			$result = $this->flow()->accept( $this->container()->get( TokenHasher::class )->new_key(), $invite['user']->ID, 'violet-harbour-kettle-92', '' );
			$this->assertSame( 'eorb_invite_expired', $result->get_error_code() );
		}

		$this->assertTrue( $this->container()->get( Lockout::class )->is_ip_locked() );
		$locked = $this->accept( $invite['key'], $invite['user']->ID, 'violet-harbour-kettle-92' );
		$this->assertSame( Lockout::ERROR_CODE, $locked->get_error_code() );
		$this->assertNull( $this->row( $invite['key'] )['used_at'] );
	}
}
