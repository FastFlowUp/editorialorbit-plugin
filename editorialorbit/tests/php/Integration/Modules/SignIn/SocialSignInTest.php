<?php
/**
 * Continue with Google and Microsoft: the flow, the ID token checks, domains and linking.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Modules\SignIn\Oidc\OidcClient;
use EditorialOrbit\Modules\SignIn\Oidc\SignInFailure;
use EditorialOrbit\Modules\SignIn\Oidc\StateStore;
use EditorialOrbit\Modules\SignIn\Social\GoogleProvider;
use EditorialOrbit\Modules\SignIn\Social\IdentityLinker;
use EditorialOrbit\Modules\SignIn\Social\MicrosoftProvider;
use EditorialOrbit\Modules\SignIn\Social\SocialLoginController;
use EditorialOrbit\Modules\SignIn\Support\Cookies;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepChallenge;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepStore;
use EditorialOrbit\Modules\SignIn\TwoStep\Totp;
use WP_User;

/**
 * EO-AUTH-010…013, EO-AUTH-019 (auth.md §3).
 */
final class SocialSignInTest extends SignInMethodsTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->providers_on();
		$_GET = array();
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	private function controller(): SocialLoginController {
		return $this->container()->get( SocialLoginController::class );
	}

	/**
	 * Start a flow as a browser would and return `{state, nonce, cookie}`.
	 *
	 * @param string $provider Provider.
	 * @param string $intent   Intent.
	 * @param array  $extra    More query arguments.
	 * @return array{state: string, nonce: string, cookie: string, url: string}
	 */
	private function start( string $provider, string $intent = 'sign_in', array $extra = array() ): array {
		$_GET = array_merge(
			array(
				'provider' => $provider,
				'intent'   => $intent,
			),
			$extra
		);
		$url  = $this->halted( fn() => $this->controller()->start() );
		$_GET = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertStringStartsWith( 'https://idp.test/' . $provider . '/authorize?', $url );

		return array(
			'state'  => (string) $query['state'],
			'nonce'  => (string) $query['nonce'],
			'cookie' => Cookies::$sent[ StateStore::COOKIE ] ?? '',
			'url'    => $url,
		);
	}

	/**
	 * Come back from the provider with a code; returns the redirect target.
	 *
	 * @param array                $flow   From start().
	 * @param array<string, mixed> $claims ID token claims.
	 * @param string|null          $cookie Browser cookie (defaults to the flow's).
	 */
	private function come_back( array $flow, array $claims, ?string $cookie = null ): string {
		$code = 'code-' . wp_generate_password( 8, false );
		set_transient( 'eorb_test_nonce_' . $code, $flow['nonce'], 600 );
		$this->next_claims = $claims;

		return $this->halted( fn() => $this->controller()->handle_return( $flow['state'], $code, '', '', $cookie ?? $flow['cookie'] ) );
	}

	/**
	 * Messages on the sign-in page come back as `eorb_auth_msg`.
	 *
	 * @param string $url Redirect.
	 */
	private static function message( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return (string) ( $query['eorb_auth_msg'] ?? '' );
	}

	/**
	 * The authorize request: code flow, PKCE S256, state, nonce, select_account.
	 *
	 * @covers TC-AUTH-010
	 */
	public function test_authorize_request(): void {
		$flow = $this->start( 'google' );
		parse_str( (string) wp_parse_url( $flow['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'code', $query['response_type'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertSame( 43, strlen( (string) $query['code_challenge'] ) );
		$this->assertSame( 'openid email profile', $query['scope'] );
		$this->assertSame( 'select_account', $query['prompt'] );
		$this->assertSame( OidcClient::redirect_uri(), $query['redirect_uri'] );
		$this->assertSame( hash( 'sha256', $flow['state'] ), $flow['cookie'] );
	}

	/**
	 * A linked person signs in with Google: `auth.login` with `method: google`, no two-step.
	 *
	 * @covers TC-AUTH-010
	 * @covers TC-AUTH-013e
	 */
	public function test_linked_google_sign_in(): void {
		$maya = self::factory()->user->create_and_get(
			array(
				'role'       => 'author',
				'user_email' => 'maya@lumen.com',
			)
		);
		update_user_meta( $maya->ID, IdentityLinker::META_KEYS['google'], 'g-maya' );
		$this->settings( array( 'allowed_domains' => array( 'lumen.com' ) ) );

		$to = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-maya', 'maya.chen@lumen.com' ) );

		$this->assertSame( $maya->ID, get_current_user_id() );
		$this->assertStringNotContainsString( 'wp-login.php', $to );
		$login = $this->auth_rows( 'auth.login' );
		$this->assertNotEmpty( $login );
		$this->assertSame( 'google', json_decode( (string) $login[0]->meta, true )['method'] );
		$this->assertSame( 'maya@lumen.com', get_userdata( $maya->ID )->user_email, 'A changed provider email changes nothing.' );
	}

	/**
	 * The ID token checks.
	 *
	 * @covers TC-AUTH-010b
	 */
	public function test_id_token_validation(): void {
		$client   = new OidcClient();
		$provider = $this->container()->get( GoogleProvider::class );
		$jwks     = 'https://idp.test/google/jwks';
		$good     = $this->google_claims( 'g-1', 'a@lumen.com', array( 'nonce' => 'n1' ) );

		$this->assertSame( 'g-1', $client->validate( $provider, self::jwt( $good ), $jwks, 'n1' )['sub'] );

		$bad = array(
			'aud'     => array( self::jwt( array_merge( $good, array( 'aud' => 'other' ) ) ), 'n1' ),
			'iss'     => array( self::jwt( array_merge( $good, array( 'iss' => 'https://evil.test' ) ) ), 'n1' ),
			'none'    => array( self::jwt( $good, array( 'alg' => 'none' ) ), 'n1' ),
			'hs256'   => array( self::jwt( $good, array( 'alg' => 'HS256' ) ), 'n1' ),
			'expired' => array( self::jwt( array_merge( $good, array( 'exp' => time() - 600 ) ) ), 'n1' ),
			'nonce'   => array( self::jwt( $good ), 'n2' ),
		);
		foreach ( $bad as $case => $input ) {
			try {
				$client->validate( $provider, $input[0], $jwks, $input[1] );
				$this->fail( $case . ' should be refused' );
			} catch ( SignInFailure $failure ) {
				$this->assertContains( $failure->log_reason, array( 'provider_error', 'state_mismatch' ), $case );
			}
		}

		// Rotation: an unknown kid re-reads the JWKS once; a second unknown kid within 5 minutes doesn't.
		$rotated        = self::key()['jwk'];
		$rotated['kid'] = 'k2';
		$this->jwks     = array( $rotated );
		$before         = count( $this->requests );
		$this->assertSame( 'g-1', $client->validate( $provider, self::jwt( $good, array( 'kid' => 'k2' ) ), $jwks, 'n1' )['sub'] );
		$this->assertGreaterThan( $before, count( $this->requests ) );
		$before = count( $this->requests );
		try {
			$client->validate( $provider, self::jwt( $good, array( 'kid' => 'k2' ) ), $jwks, 'n1' );
			$client->validate( $provider, self::jwt( $good, array( 'kid' => 'k9' ) ), $jwks, 'n1' );
		} catch ( SignInFailure $failure ) {
			$this->assertSame( 'provider_error', $failure->log_reason );
		}
		$after_first = count( $this->requests );
		try {
			$client->validate( $provider, self::jwt( $good, array( 'kid' => 'k9' ) ), $jwks, 'n1' );
		} catch ( SignInFailure $failure ) {
			$this->assertSame( 'provider_error', $failure->log_reason );
		}
		$this->assertSame( $after_first, count( $this->requests ), 'The same unknown kid isn\'t re-read within 5 minutes.' );
		$this->assertLessThanOrEqual( $before + 1, $after_first );
	}

	/**
	 * Unverified Google email: refused, nothing linked.
	 *
	 * @covers TC-AUTH-010c
	 */
	public function test_unverified_google_email(): void {
		$this->settings(
			array(
				'allowed_domains' => array( 'lumen.com' ),
				'create_accounts' => true,
			)
		);
		$to = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-u', 'unverified@lumen.com', array( 'email_verified' => false ) ) );

		$this->assertSame( 'email_not_verified', self::message( $to ) );
		$this->assertFalse( get_user_by( 'email', 'unverified@lumen.com' ) );
	}

	/**
	 * Cancelling at the provider is information, not a failure.
	 *
	 * @covers TC-AUTH-010d
	 */
	public function test_cancel_is_not_a_failure(): void {
		$flow   = $this->start( 'google' );
		$before = count( $this->auth_rows( 'auth.login_failed' ) );
		$to     = $this->halted( fn() => $this->controller()->handle_return( $flow['state'], '', 'access_denied', '', $flow['cookie'] ) );

		$this->assertSame( 'cancelled', self::message( $to ) );
		$this->assertCount( $before, $this->auth_rows( 'auth.login_failed' ) );
	}

	/**
	 * Another browser's cookie and a replayed state are refused.
	 *
	 * @covers TC-AUTH-010e
	 */
	public function test_state_binding_and_single_use(): void {
		$maya = self::factory()->user->create( array( 'user_email' => 'maya@lumen.com' ) );
		update_user_meta( $maya, IdentityLinker::META_KEYS['google'], 'g-maya' );

		$flow = $this->start( 'google' );
		$to   = $this->come_back( $flow, $this->google_claims( 'g-maya', 'maya@lumen.com' ), hash( 'sha256', 'other-browser' ) );
		$this->assertSame( 'state_mismatch', self::message( $to ) );

		$to = $this->come_back( $flow, $this->google_claims( 'g-maya', 'maya@lumen.com' ) );
		$this->assertSame( 'state_mismatch', self::message( $to ), 'The state was used up.' );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Buttons: official look and order, never recoloured classes.
	 *
	 * @covers TC-AUTH-010f
	 */
	public function test_buttons(): void {
		ob_start();
		$this->controller()->buttons();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'eo-login-provider--google', $html );
		$this->assertStringContainsString( 'eo-login-provider--microsoft', $html );
		$this->assertStringContainsString( 'Continue with Google', $html );
		$this->assertStringContainsString( 'Continue with Microsoft', $html );
		$this->assertStringContainsString( 'width="18"', $html );
		$this->assertStringContainsString( 'width="21"', $html );
		$this->assertStringNotContainsString( 'button-primary', $html );
		$this->assertLessThan( strpos( $html, 'microsoft' ), strpos( $html, 'google' ) );
		$this->assertStringContainsString( 'eo-login__divider', $html );
	}

	/**
	 * Microsoft linked by `tid:oid`.
	 *
	 * @covers TC-AUTH-011
	 */
	public function test_microsoft_linked_sign_in(): void {
		$tid  = 'aaaaaaaa-0000-0000-0000-000000000001';
		$maya = self::factory()->user->create( array( 'user_email' => 'maya@lumen.com' ) );
		update_user_meta( $maya, IdentityLinker::META_KEYS['microsoft'], $tid . ':oid-maya' );

		$this->come_back( $this->start( 'microsoft' ), $this->microsoft_claims( $tid, 'OID-MAYA', 'maya@lumen.com' ) );

		$this->assertSame( $maya, get_current_user_id() );
		$this->assertSame( 'microsoft', json_decode( (string) $this->auth_rows( 'auth.login' )[0]->meta, true )['method'] );
	}

	/**
	 * Only our organisation refuses another tenant; an issuer that doesn't match `tid` is refused.
	 *
	 * @covers TC-AUTH-011b
	 */
	public function test_tenant_rules(): void {
		$a = 'aaaaaaaa-0000-0000-0000-00000000000a';
		$b = 'bbbbbbbb-0000-0000-0000-00000000000b';
		$this->settings(
			array(
				'microsoft.audience'  => 'tenant',
				'microsoft.tenant_id' => $a,
			)
		);
		$provider = $this->container()->get( MicrosoftProvider::class );

		$this->assertTrue( $provider->issuer_ok( $this->microsoft_claims( $a, 'o', 'x@lumen.com' ) ) );
		$this->assertFalse( $provider->issuer_ok( $this->microsoft_claims( $b, 'o', 'x@lumen.com' ) ) );
		$this->assertSame( 'not_in_org', $provider->issuer_reason( $this->microsoft_claims( $b, 'o', 'x@lumen.com' ) ) );
		$this->assertFalse( $provider->issuer_ok( $this->microsoft_claims( $a, 'o', 'x@lumen.com', array( 'iss' => 'https://login.microsoftonline.com/' . $b . '/v2.0' ) ) ) );
	}

	/**
	 * No `xms_edov`, or a personal account: never linked by email.
	 *
	 * @covers TC-AUTH-011c
	 * @covers TC-AUTH-011d
	 */
	public function test_microsoft_email_trust(): void {
		self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'kim@lumen.com',
			)
		);
		self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'pat@outlook.com',
			)
		);
		$this->settings( array( 'allowed_domains' => array( 'lumen.com', 'outlook.com' ) ) );

		$to = $this->come_back( $this->start( 'microsoft' ), $this->microsoft_claims( 'aaaaaaaa-0000-0000-0000-000000000001', 'oid-kim', 'kim@lumen.com', array( 'xms_edov' => null ) ) );
		$this->assertSame( 'email_not_verified', self::message( $to ) );

		$this->settings( array( 'microsoft.audience' => 'common' ) );
		$to = $this->come_back( $this->start( 'microsoft' ), $this->microsoft_claims( MicrosoftProvider::PERSONAL_TENANT, 'oid-pat', 'pat@outlook.com' ) );
		$this->assertSame( 'email_not_verified', self::message( $to ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Admin consent needed.
	 *
	 * @covers TC-AUTH-011e
	 */
	public function test_admin_consent(): void {
		$flow = $this->start( 'microsoft' );
		$to   = $this->halted( fn() => $this->controller()->handle_return( $flow['state'], '', 'access_denied', 'AADSTS65001: The user or administrator has not consented', $flow['cookie'] ) );
		$this->assertSame( 'consent_required', self::message( $to ) );
		parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $query );
		$details = get_transient( SocialLoginController::DETAILS_PREFIX . strtolower( (string) $query['ref'] ) );
		$this->assertStringContainsString( '/adminconsent', $details['consent_url'] );
	}

	/**
	 * Domains: refused outside the list (nothing created); `hd` must match; `*.` covers sub-domains.
	 *
	 * @covers TC-AUTH-012
	 * @covers TC-AUTH-012b
	 * @covers TC-AUTH-012d
	 */
	public function test_allowed_domains(): void {
		$this->settings(
			array(
				'allowed_domains' => array( 'lumen.com' ),
				'create_accounts' => true,
			)
		);
		foreach ( array( 'pat@gmail.com', 'ext@other.com' ) as $email ) {
			$to = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-' . $email, $email ) );
			$this->assertSame( 'domain_not_allowed', self::message( $to ), $email );
			$this->assertFalse( get_user_by( 'email', $email ) );
		}
		$failed = json_decode( (string) $this->auth_rows( 'auth.login_failed' )[0]->meta, true );
		$this->assertSame( 'domain_not_allowed', $failed['reason'] );

		$to = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-hd', 'maya@lumen.com', array( 'hd' => 'other.com' ) ) );
		$this->assertSame( 'domain_not_allowed', self::message( $to ) );

		$this->settings( array( 'create_accounts' => false ) );
		$sub = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'sam@sub.lumen.com',
			)
		);
		$to  = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-sub', 'sam@sub.lumen.com' ) );
		$this->assertSame( 'domain_not_allowed', self::message( $to ) );

		$this->settings( array( 'allowed_domains' => array( '*.lumen.com' ) ) );
		$this->come_back( $this->start( 'google' ), $this->google_claims( 'g-sub', 'sam@sub.lumen.com' ) );
		$this->assertSame( $sub, get_current_user_id() );
	}

	/**
	 * Linking by verified email, then later by `sub`; admins are refused; creating and not creating.
	 *
	 * @covers TC-AUTH-013
	 * @covers TC-AUTH-013b
	 * @covers TC-AUTH-013c
	 * @covers TC-AUTH-013d
	 */
	public function test_linking_and_creating(): void {
		$this->settings( array( 'allowed_domains' => array( 'lumen.com' ) ) );
		$editor = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'editor1@lumen.com',
			)
		);
		self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'sam@lumen.com',
			)
		);

		$this->come_back( $this->start( 'google' ), $this->google_claims( 'g-ed', 'editor1@lumen.com' ) );
		$this->assertSame( $editor, get_current_user_id() );
		$this->assertSame( 'g-ed', get_user_meta( $editor, IdentityLinker::META_KEYS['google'], true ) );
		$this->assertNotEmpty( $this->auth_rows( 'auth.identity_linked' ) );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertStringContainsString( 'Google is now a way to sign in', (string) $mail->subject );
		wp_set_current_user( 0 );

		$to = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-sam', 'sam@lumen.com' ) );
		$this->assertSame( 'email_in_use', self::message( $to ) );

		$to = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-new', 'newhire@lumen.com' ) );
		$this->assertSame( 'no_account', self::message( $to ) );
		$this->assertFalse( get_user_by( 'email', 'newhire@lumen.com' ) );

		$this->settings( array( 'create_accounts' => true ) );
		$this->come_back( $this->start( 'google' ), $this->google_claims( 'g-new', 'newhire@lumen.com' ) );
		$new = get_user_by( 'email', 'newhire@lumen.com' );
		$this->assertInstanceOf( WP_User::class, $new );
		$this->assertSame( array( 'contributor' ), array_values( $new->roles ) );
		$this->assertSame( 'New Hire', $new->display_name );
		$this->assertSame( '1', (string) get_user_meta( $new->ID, IdentityLinker::META_NO_PASSWORD, true ) );
		$this->assertNotEmpty( $this->auth_rows( 'auth.user_created' ) );
	}

	/**
	 * "Also ask after Google or Microsoft" sends a two-step person to the check.
	 *
	 * @covers TC-AUTH-019c
	 */
	public function test_two_step_after_provider(): void {
		$maya = self::factory()->user->create( array( 'user_email' => 'maya@lumen.com' ) );
		update_user_meta( $maya, IdentityLinker::META_KEYS['google'], 'g-maya' );
		$store = $this->container()->get( TwoStepStore::class );
		$store->enable( $maya, Totp::new_key(), 1 );

		$this->come_back( $this->start( 'google' ), $this->google_claims( 'g-maya', 'maya@lumen.com' ) );
		$this->assertSame( $maya, get_current_user_id(), 'Off by default.' );
		wp_set_current_user( 0 );

		$this->settings( array( 'two_step.after_provider' => true ) );
		$to = $this->come_back( $this->start( 'google' ), $this->google_claims( 'g-maya', 'maya@lumen.com' ) );
		$this->assertStringContainsString( 'action=' . TwoStepChallenge::ACTION, $to );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Linking from the profile, then the profile's REST list and Remove rules.
	 *
	 * @covers TC-AUTH-013f
	 */
	public function test_link_from_profile_and_remove(): void {
		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'admin@lumen.com',
				'user_pass'  => 'correct horse battery staple',
			)
		);
		wp_set_current_user( $admin );
		$nonce = wp_create_nonce( 'eorb_auth_link_google' );
		$to    = $this->come_back( $this->start( 'google', 'link', array( '_wpnonce' => $nonce ) ), $this->google_claims( 'g-admin', 'admin@lumen.com' ) );
		$this->assertStringContainsString( 'eorb_linked=google', $to );
		$this->assertSame( 'g-admin', get_user_meta( $admin, IdentityLinker::META_KEYS['google'], true ) );

		$request = new \WP_REST_Request( 'GET', '/editorialorbit/v1/me/sign-in-methods' );
		$data    = rest_do_request( $request )->get_data();
		$this->assertTrue( $data['password'] );
		$this->assertSame( 'admin@lumen.com', $data['google']['email'] );

		$delete = new \WP_REST_Request( 'DELETE', '/editorialorbit/v1/me/sign-in-methods/google' );
		$this->assertSame( 403, rest_do_request( $delete )->get_status() );
		$delete->set_param( 'password', 'correct horse battery staple' );
		$this->assertTrue( rest_do_request( $delete )->get_data()['removed'] );

		// A Google-only account can't remove its only way to sign in.
		$only = self::factory()->user->create( array( 'user_email' => 'only@lumen.com' ) );
		update_user_meta( $only, IdentityLinker::META_NO_PASSWORD, 1 );
		update_user_meta( $only, IdentityLinker::META_KEYS['google'], 'g-only' );
		update_user_meta(
			$only,
			IdentityLinker::META_IDENTITIES,
			array(
				array(
					'provider' => 'google',
					'id'       => 'g-only',
					'email'    => 'only@lumen.com',
				),
			)
		);
		wp_set_current_user( $only );
		$response = rest_do_request( new \WP_REST_Request( 'DELETE', '/editorialorbit/v1/me/sign-in-methods/google' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_auth_last_method', $response->as_error()->get_error_code() );
	}

	/**
	 * Check set-up reads discovery and the client ID format.
	 *
	 * @covers TC-AUTH-010
	 */
	public function test_check_set_up(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$request = new \WP_REST_Request( 'POST', '/editorialorbit/v1/auth/providers/google/check' );
		$data    = rest_do_request( $request )->get_data();
		$this->assertTrue( $data['ok'] );
		$this->assertSame( 'https://idp.test/google/jwks', $data['discovery']['jwks_uri'] );

		$request->set_param( 'client_id', 'not-a-google-id' );
		$data = rest_do_request( $request )->get_data();
		$this->assertFalse( $data['client_id_format_ok'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}
}
