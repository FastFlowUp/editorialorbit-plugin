<?php
/**
 * Two-step verification: set-up, the check at sign-in, backup codes, devices, reset, role rule
 * and stepping aside for other plugins.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Modules\SignIn\Support\Cookies;
use EditorialOrbit\Modules\SignIn\TwoStep\Base32;
use EditorialOrbit\Modules\SignIn\TwoStep\DeviceTrust;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepChallenge;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepManager;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepSetup;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepStore;
use EditorialOrbit\Modules\SignIn\TwoStep\Totp;
use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * EO-AUTH-016…020 (auth.md §5).
 */
final class TwoStepTest extends SignInMethodsTestCase {

	/**
	 * The person.
	 *
	 * @var WP_User
	 */
	private WP_User $editor;

	public function tear_down(): void {
		unset( $_POST['rememberme'], $GLOBALS['wp_rest_application_password_uuid'], $GLOBALS['wp_rest_application_password_status'] );
		parent::tear_down();
	}

	public function set_up(): void {
		parent::set_up();
		$this->editor = self::factory()->user->create_and_get(
			array(
				'role'       => 'editor',
				'user_login' => 'editor1',
				'user_email' => 'editor1@lumen.test',
				'user_pass'  => 'violet-harbour-kettle-92',
			)
		);
	}

	private function manager(): TwoStepManager {
		return $this->container()->get( TwoStepManager::class );
	}

	private function challenge(): TwoStepChallenge {
		return $this->container()->get( TwoStepChallenge::class );
	}

	/**
	 * Turn two-step on for the editor; returns the raw key and the backup codes.
	 *
	 * @return array{key: string, codes: list<string>}
	 */
	private function enroll(): array {
		$key   = Totp::new_key();
		$codes = $this->container()->get( TwoStepStore::class )->enable( $this->editor->ID, $key, 0 );

		return array(
			'key'   => $key,
			'codes' => $codes,
		);
	}

	/**
	 * The current code for a key.
	 *
	 * @param string $key Key.
	 * @param int    $offset Steps from now.
	 */
	private static function code( string $key, int $offset = 0 ): string {
		return Totp::code( $key, Totp::step( time() ) + $offset );
	}

	/**
	 * Sign in with the password as wp-login.php would; returns the redirect.
	 */
	private function password_sign_in(): string {
		$_POST['rememberme'] = 'forever';

		return $this->halted(
			fn() => wp_signon(
				array(
					'user_login'    => 'editor1',
					'user_password' => 'violet-harbour-kettle-92',
					'remember'      => true,
				),
				false
			)
		);
	}

	/**
	 * Set-up through REST: QR (inline SVG), grouped key, no outbound HTTP, wrong code, expiry, on.
	 *
	 * @covers TC-AUTH-016
	 * @covers TC-AUTH-016b
	 * @covers TC-AUTH-016c
	 */
	public function test_setup_through_rest(): void {
		wp_set_current_user( $this->editor->ID );
		$http = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			},
			1
		);

		$setup = new WP_REST_Request( 'POST', '/editorialorbit/v1/me/two-step/setup' );
		$this->assertSame( 403, rest_do_request( $setup )->get_status(), 'An old session needs the password.' );
		$setup->set_param( 'password', 'violet-harbour-kettle-92' );
		$response = rest_do_request( $setup );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringStartsWith( '<svg', $data['qr_svg'] );
		$this->assertCount( 8, $data['key_groups'] );
		$this->assertStringContainsString( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 0, $http, 'No outbound HTTP during set-up.' );

		$key     = (string) Base32::decode( implode( '', $data['key_groups'] ) );
		$confirm = new WP_REST_Request( 'POST', '/editorialorbit/v1/me/two-step/confirm' );
		$confirm->set_param( 'code', '000000' === self::code( $key ) ? '111111' : '000000' );
		$wrong = rest_do_request( $confirm );
		$this->assertSame( 400, $wrong->get_status() );
		$this->assertSame( 'eorb_code_wrong', $wrong->as_error()->get_error_code() );

		$confirm->set_param( 'code', self::code( $key ) );
		$on = rest_do_request( $confirm )->get_data();
		$this->assertTrue( $on['enabled'] );
		$this->assertCount( 10, $on['backup_codes'] );
		$this->assertNotEmpty( $this->auth_rows( 'auth.two_step_enabled' ) );

		$meta = get_user_meta( $this->editor->ID, TwoStepStore::META, true );
		$this->assertStringStartsWith( 'eo1:', $meta['secret'] );
		$this->assertStringNotContainsString( Base32::encode( $key ), (string) wp_json_encode( $meta ) );
		foreach ( $meta['backup'] as $row ) {
			$this->assertNotContains( $row['hash'], $on['backup_codes'] );
		}
		$this->assertStringNotContainsString( Base32::encode( $key ), (string) wp_json_encode( $this->auth_rows() ) );

		// A set-up older than 10 minutes is gone.
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$store = $this->container()->get( TwoStepStore::class );
		$store->start_setup( $other );
		$data                       = get_user_meta( $other, TwoStepStore::META, true );
		$data['pending']['expires'] = time() - 1;
		update_user_meta( $other, TwoStepStore::META, $data );
		wp_set_current_user( $other );
		$confirm->set_param( 'code', '123456' );
		$this->assertSame( 410, rest_do_request( $confirm )->get_status() );
	}

	/**
	 * The password step creates no session; the right code signs in with Keep me signed in kept.
	 *
	 * @covers TC-AUTH-017
	 */
	public function test_password_then_code(): void {
		$enrolled = $this->enroll();
		$to       = $this->password_sign_in();

		$this->assertStringContainsString( 'action=' . TwoStepChallenge::ACTION, $to );
		$this->assertSame( 0, get_current_user_id() );
		$cid = Cookies::$sent[ TwoStepChallenge::COOKIE ] ?? '';
		$this->assertNotSame( '', $cid );

		$challenge = $this->challenge()->current();
		$this->assertNotNull( $challenge );
		$this->assertTrue( $challenge['remember'] );

		$this->halted( fn() => $this->challenge()->verify( $challenge, self::code( $enrolled['key'] ), false, false ) );
		$this->assertSame( $this->editor->ID, get_current_user_id() );
		$this->assertNull( $this->challenge()->current(), 'The challenge is used up.' );
	}

	/**
	 * A code works once; an older step after it is refused too.
	 *
	 * @covers TC-AUTH-017c
	 */
	public function test_code_reuse(): void {
		$enrolled = $this->enroll();
		$this->assertSame( 'ok', $this->manager()->verify( $this->editor, self::code( $enrolled['key'] ), false ) );
		$this->assertSame( 'code_reused', $this->manager()->verify( $this->editor, self::code( $enrolled['key'] ), false ) );
		$this->assertSame( 'code_reused', $this->manager()->verify( $this->editor, self::code( $enrolled['key'], -1 ), false ) );
	}

	/**
	 * Five wrong codes end the check and count one failed sign-in.
	 *
	 * @covers TC-AUTH-017d
	 */
	public function test_five_wrong_codes(): void {
		$this->enroll();
		$this->password_sign_in();
		$failed = count( $this->auth_rows( 'auth.login_failed' ) );

		for ( $i = 1; $i <= 4; $i++ ) {
			$this->halted( fn() => $this->challenge()->verify( (array) $this->challenge()->current(), '000000', false, false ) );
			$this->assertSame( $i, $this->challenge()->current()['attempts'] ?? null );
		}
		$to = $this->halted( fn() => $this->challenge()->verify( (array) $this->challenge()->current(), '000000', false, false ) );

		$this->assertStringContainsString( 'eorb_auth_msg=two_step_too_many', $to );
		$this->assertNull( $this->challenge()->current() );
		$this->assertCount( $failed + 1, $this->auth_rows( 'auth.login_failed' ) );
	}

	/**
	 * Remember this device: no code on the next sign-in; asked again after 30 days.
	 *
	 * @covers TC-AUTH-017e
	 */
	public function test_remember_device(): void {
		$enrolled = $this->enroll();
		$this->password_sign_in();
		$this->halted( fn() => $this->challenge()->verify( (array) $this->challenge()->current(), self::code( $enrolled['key'] ), false, true ) );
		$this->assertNotSame( '', Cookies::$sent[ DeviceTrust::COOKIE ] ?? '' );
		wp_set_current_user( 0 );

		$this->assertFalse( $this->manager()->needs_challenge( $this->editor, 'password' ) );

		$later = new DeviceTrust( static fn(): int => time() + 31 * DAY_IN_SECONDS );
		$this->assertFalse( $later->is_trusted( $this->editor->ID ) );

		$this->manager()->forget_devices( $this->editor, $this->editor->ID );
		$this->assertTrue( $this->manager()->needs_challenge( $this->editor, 'password' ) );
	}

	/**
	 * A check older than 5 minutes sends the person back to sign in.
	 *
	 * @covers TC-AUTH-017f
	 */
	public function test_challenge_expires(): void {
		$this->enroll();
		$this->password_sign_in();
		$cid            = Cookies::$sent[ TwoStepChallenge::COOKIE ];
		$key            = TwoStepChallenge::PREFIX . hash( 'sha256', $cid );
		$row            = get_transient( $key );
		$row['created'] = time() - TwoStepChallenge::TTL - 1;
		set_transient( $key, $row, 60 );

		$to = $this->halted( fn() => $this->challenge()->page() );
		$this->assertStringContainsString( 'eorb_auth_msg=two_step_expired', $to );
	}

	/**
	 * XML-RPC with the password is refused; application passwords don't run `authenticate`.
	 *
	 * @covers TC-AUTH-017g
	 */
	public function test_xmlrpc_refused(): void {
		$this->enroll();
		remove_all_filters( 'eorb_auth_on_login_page' );
		add_filter( 'eorb_auth_on_login_page', '__return_false' );
		$result = wp_authenticate( 'editor1', 'violet-harbour-kettle-92' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'eorb_two_step_required', $result->get_error_code() );

		add_filter( 'application_password_is_api_request', '__return_true' );
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->editor->ID, array( 'name' => 'Importer' ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, 'editor1', $password ) );
	}

	/**
	 * Backup codes: one sign-in each, the banner count, and normalised input.
	 *
	 * @covers TC-AUTH-018
	 * @covers TC-AUTH-018c
	 */
	public function test_backup_codes(): void {
		$enrolled = $this->enroll();
		$code     = strtoupper( str_replace( '-', ' ', $enrolled['codes'][0] ) );

		$this->assertSame( 'ok', $this->manager()->verify( $this->editor, $code, true ) );
		$this->assertSame( 9, (int) get_user_meta( $this->editor->ID, TwoStepManager::META_BACKUP_NOTICE, true ) );
		$this->assertNotEmpty( $this->auth_rows( 'auth.backup_code_used' ) );
		$this->assertSame( 'code_wrong', $this->manager()->verify( $this->editor, $enrolled['codes'][0], true ) );

		wp_set_current_user( $this->editor->ID );
		$shown = function ( string $screen ): string {
			set_current_screen( $screen );
			ob_start();
			$this->container()->get( TwoStepSetup::class )->notices();

			return (string) ob_get_clean();
		};
		$this->assertSame( '', $shown( 'edit-post' ), 'Not on every screen (R1002).' );
		$this->assertStringContainsString( 'You have 9 backup codes left.', $shown( 'profile' ) );
		$this->assertSame( '', $shown( 'profile' ), 'Said once.' );
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset.
	}

	/**
	 * An administrator's reset: everything deleted, sessions ended, email, logged with the admin.
	 *
	 * @covers TC-AUTH-018b
	 */
	public function test_admin_reset(): void {
		$this->enroll();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin ); // On a network only super admins may edit other users.
		}
		$token = \WP_Session_Tokens::get_instance( $this->editor->ID )->create( time() + 3600 );
		$this->assertNotSame( '', $token );

		wp_set_current_user( $admin );
		$request = new WP_REST_Request( 'DELETE', '/editorialorbit/v1/users/' . $this->editor->ID . '/two-step' );
		$request->set_param( 'confirm', true );
		$data = rest_do_request( $request )->get_data();

		$this->assertTrue( $data['reset'] );
		$this->assertSame( 1, $data['sessions_ended'] );
		$this->assertFalse( $this->container()->get( TwoStepStore::class )->is_enabled( $this->editor->ID ) );
		$this->assertSame( array(), \WP_Session_Tokens::get_instance( $this->editor->ID )->get_all() );
		$row = $this->auth_rows( 'auth.two_step_reset' )[0];
		$this->assertSame( $admin, (int) $row->actor_id );
		$this->assertStringContainsString( 'Two-step verification is off for your', (string) tests_retrieve_phpmailer_instance()->get_sent()->subject );

		$own = new WP_REST_Request( 'DELETE', '/editorialorbit/v1/users/' . $admin . '/two-step' );
		$own->set_param( 'confirm', true );
		$this->assertSame( 403, rest_do_request( $own )->get_status() );
	}

	/**
	 * Turning it off with a code deletes everything and emails; refused when the role requires it.
	 *
	 * @covers TC-AUTH-016d
	 * @covers TC-AUTH-019e
	 */
	public function test_turn_off(): void {
		$enrolled = $this->enroll();
		wp_set_current_user( $this->editor->ID );
		$this->settings( array( 'two_step.required_roles' => array( 'editor' ) ) );

		$request = new WP_REST_Request( 'DELETE', '/editorialorbit/v1/me/two-step' );
		$request->set_param( 'code', self::code( $enrolled['key'] ) );
		$response = rest_do_request( $request );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_two_step_required_for_role', $response->as_error()->get_error_code() );

		$this->settings( array( 'two_step.required_roles' => array() ) );
		$request->set_param( 'code', self::code( $enrolled['key'], 1 ) );
		$this->assertFalse( rest_do_request( $request )->get_data()['enabled'] );
		$this->assertSame( '', get_user_meta( $this->editor->ID, TwoStepStore::META, true ) );
		$this->assertNotEmpty( $this->auth_rows( 'auth.two_step_disabled' ) );
	}

	/**
	 * After grace: cookie REST calls refused, application passwords fine; sign-in goes to set-up.
	 *
	 * @covers TC-AUTH-019
	 * @covers TC-AUTH-019b
	 */
	public function test_role_requirement(): void {
		$this->settings(
			array(
				'two_step.required_roles' => array( 'editor' ),
				'two_step.grace_days'     => 7,
			)
		);
		$roles = $this->manager()->roles();
		$this->assertTrue( $roles->pending( $this->editor ) );
		$this->assertStringContainsString( 'action=' . TwoStepSetup::ACTION, (string) apply_filters( 'login_redirect', admin_url(), '', $this->editor ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.

		$roles->on_sign_in( $this->editor );
		$this->assertSame( 7, $roles->days_left( $this->editor ) );
		$this->assertFalse( $roles->overdue( $this->editor ) );

		$data                  = get_user_meta( $this->editor->ID, TwoStepStore::META, true );
		$data['grace_started'] = time() - 8 * DAY_IN_SECONDS;
		update_user_meta( $this->editor->ID, TwoStepStore::META, $data );
		$this->assertTrue( $roles->overdue( $this->editor ) );

		wp_set_current_user( $this->editor->ID );
		$result = $this->container()->get( TwoStepSetup::class )->enforce_rest( null );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'eorb_two_step_setup_required', $result->get_error_code() );

		// The emergency admin is never blocked.
		$this->settings( array( 'emergency_admin_id' => $this->editor->ID ) );
		$this->assertFalse( $roles->overdue( $this->editor ) );
	}

	/**
	 * The emergency admin signs in where they asked, not on the set-up page, even with no grace.
	 *
	 * @covers TC-AUTH-009c
	 */
	public function test_wpt_e2ea_emergency_admin_not_sent_to_setup(): void {
		$this->settings(
			array(
				'two_step.required_roles' => array( 'editor' ),
				'two_step.grace_days'     => 0,
				'emergency_admin_id'      => $this->editor->ID,
			)
		);
		$this->assertTrue( $this->manager()->roles()->pending( $this->editor ) );
		$this->assertStringNotContainsString( 'action=' . TwoStepSetup::ACTION, (string) apply_filters( 'login_redirect', admin_url(), '', $this->editor ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
	}

	/**
	 * The counts per role for "12 of 15 Editors".
	 *
	 * @covers TC-AUTH-019d
	 */
	public function test_counts(): void {
		$this->enroll();
		self::factory()->user->create_many( 2, array( 'role' => 'editor' ) );
		$counts = $this->manager()->roles()->counts( array( 'editor' ) );
		$this->assertSame( 3, $counts['editor']['total'] );
		$this->assertSame( 1, $counts['editor']['on'] );
	}

	/**
	 * Two Factor active: EditorialOrbit's two-step steps aside.
	 *
	 * @covers TC-AUTH-020b
	 */
	public function test_deferred_to_two_factor(): void {
		$this->enroll();
		$detector = new ConflictDetector(
			$this->container()->get( \EditorialOrbit\Core\Auth\AuthEvents::class ),
			static fn(): array => array( 'two-factor/two-factor.php' )
		);
		$manager  = new TwoStepManager(
			$this->container()->get( TwoStepStore::class ),
			$this->container()->get( DeviceTrust::class ),
			$this->manager()->roles(),
			$detector,
			$this->container()->get( \EditorialOrbit\Core\Auth\AuthSettings::class ),
			$this->container()->get( \EditorialOrbit\Core\Auth\AuthEvents::class )
		);

		$this->assertSame( 'Two Factor', $manager->status( $this->editor )['handled_by'] );
		$setup = $manager->start_setup( self::factory()->user->create_and_get() );
		$this->assertInstanceOf( WP_Error::class, $setup );
		$this->assertSame( 'eorb_two_step_deferred', $setup->get_error_code() );
		$this->assertSame( 409, $setup->get_error_data()['status'] );
		$this->assertFalse( $manager->needs_challenge( $this->editor, 'password' ) );
	}

	/**
	 * WP-CLI reset, logged as "WP-CLI".
	 *
	 * @covers TC-AUTH-018d
	 */
	public function test_cli_reset(): void {
		$this->enroll();
		$this->manager()->reset( $this->editor, 0 );
		$this->assertFalse( $this->container()->get( TwoStepStore::class )->is_enabled( $this->editor->ID ) );
		$meta = json_decode( (string) $this->auth_rows( 'auth.two_step_reset' )[0]->meta, true );
		$this->assertSame( 'WP-CLI', $meta['by'] );
	}
}
