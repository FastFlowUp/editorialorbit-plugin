<?php
/**
 * OpenID Connect sign-in, test sign-in and sign-out (M6-T07, M6-T13).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Login\LoginErrors;
use EditorialOrbit\Modules\Sso\Login\ProtocolRegistry;
use EditorialOrbit\Modules\Sso\Oidc\BackChannelLogout;
use EditorialOrbit\Modules\Sso\Oidc\Discovery;
use EditorialOrbit\Modules\Sso\Oidc\OidcModule;
use EditorialOrbit\Modules\Sso\Oidc\StateStore;
use EditorialOrbit\Modules\Sso\Support\Keys;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;
use WP_Session_Tokens;

/**
 * EO-SSO-003, EO-SSO-004, EO-SSO-009, EO-SSO-015.
 */
final class OidcSignInTest extends SsoTestCase {

	/**
	 * The mock provider.
	 *
	 * @var MockOidcProvider
	 */
	private MockOidcProvider $idp;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->idp = new MockOidcProvider();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$this->idp->stop();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/**
	 * An active OIDC connection.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function oidc_connection( array $data = array() ): int {
		return $this->connection(
			array_merge(
				array(
					'slug'               => 'keycloak-oidc',
					'name'               => 'Lumen SSO',
					'protocol'           => 'oidc',
					'preset'             => 'generic_oidc',
					'idp_entity_id'      => MockOidcProvider::ISSUER,
					'oidc_client_id'     => MockOidcProvider::CLIENT,
					'oidc_client_secret' => Keys::encrypt( 'client-s3cret' ),
					'attribute_map'      => array(
						'email'        => 'email',
						'first_name'   => 'given_name',
						'last_name'    => 'family_name',
						'display_name' => 'name',
						'groups'       => 'groups',
						'external_id'  => 'sub',
					),
				),
				$data
			)
		);
	}

	/**
	 * Start a sign-in and return the authorize request's query.
	 *
	 * @param int                  $id    Connection.
	 * @param array<string, mixed> $relay Relay.
	 * @param bool                 $force Test sign-in.
	 * @return array<string, string>
	 */
	private function start( int $id, array $relay = array(), bool $force = false ): array {
		$connection = ( new ConnectionRepository() )->find( $id );
		$this->assertNotNull( $connection );
		try {
			$this->container()->get( ProtocolRegistry::class )->start( $connection, array_merge( array( 'c' => $connection->slug() ), $relay ), $force );
			$this->fail( 'Start must redirect.' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
		$this->assertStringStartsWith( MockOidcProvider::ISSUER . '/protocol/openid-connect/auth?', $this->responder->location );
		parse_str( (string) wp_parse_url( $this->responder->location, PHP_URL_QUERY ), $query );

		return array_map( 'strval', $query );
	}

	/**
	 * Come back from the provider.
	 *
	 * @param array<string, string> $get Query.
	 */
	private function return_from_provider( array $get ): void {
		$_GET = $get;
		try {
			OidcModule::callback();
			$this->fail( 'The callback must end with a response.' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
	}

	/**
	 * The reason behind the login page the responder was sent to.
	 */
	private function error_reason(): ?string {
		parse_str( (string) wp_parse_url( $this->responder->location, PHP_URL_QUERY ), $args );

		return isset( $args['eorb_sso_error'] ) ? LoginErrors::reason_for( (string) $args['eorb_sso_error'] ) : null;
	}

	/**
	 * Code flow with PKCE signs a new person in, sends the secret to the token endpoint and
	 * keeps `sid` and `id_token_hint` in the WordPress session.
	 *
	 * @covers TC-SSO-003
	 * @covers TC-SSO-005
	 */
	public function test_code_flow_signs_in(): void {
		$id    = $this->oidc_connection();
		$query = $this->start( $id );

		$this->assertSame( 'code', $query['response_type'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertSame( MockOidcProvider::CLIENT, $query['client_id'] );
		$this->assertStringContainsString( 'openid', $query['scope'] );
		$this->assertArrayNotHasKey( 'prompt', $query );
		$this->assertSame( hash( 'sha256', $query['state'] ), $_COOKIE[ StateStore::COOKIE ] ?? '' );

		$this->idp->claims = MockOidcProvider::claims_for( $query['nonce'] );
		$this->return_from_provider(
			array(
				'code'  => 'code-1',
				'state' => $query['state'],
			)
		);

		$user = get_user_by( 'email', 'maya@lumen.com' );
		$this->assertNotFalse( $user );
		$this->assertSame( $user->ID, get_current_user_id() );
		$this->assertSame( 'Maya Chen', $user->display_name );
		$this->assertSame( $user->ID, ( new IdentityLinkRepository() )->find_user( $id, 'kc-maya' )['local_id'] ?? 0 );

		$token_call = array_values( array_filter( $this->idp->requests, static fn( array $r ): bool => str_ends_with( $r[0], '/token' ) ) )[0] ?? null;
		$this->assertNotNull( $token_call );
		$this->assertSame( 'client-s3cret', $token_call[1]['body']['client_secret'] ?? '' );
		$this->assertSame( 'authorization_code', $token_call[1]['body']['grant_type'] ?? '' );
		$this->assertSame( 43, strlen( (string) ( $token_call[1]['body']['code_verifier'] ?? '' ) ) );

		$sessions = (array) get_user_meta( $user->ID, 'session_tokens', true );
		$session  = array_values( $sessions )[0] ?? array();
		$this->assertSame( 'sid-maya-1', $session['eorb_sso']['sid'] ?? '' );
		$this->assertSame( 3, count( explode( '.', (string) ( $session['eorb_sso']['id_token_hint'] ?? '' ) ) ) );

		// The state is single use.
		wp_set_current_user( 0 );
		$_COOKIE[ StateStore::COOKIE ] = hash( 'sha256', $query['state'] );
		$this->return_from_provider(
			array(
				'code'  => 'code-1',
				'state' => $query['state'],
			)
		);
		$this->assertSame( 'state_mismatch', $this->error_reason() );
	}

	/**
	 * The ID token is kept only inside the person's own session record (R523, confirmed R752):
	 * not in the Activity log (the CSV export reads it), any other user meta, the person's link,
	 * options or transients, or WordPress's personal data export; it goes with the session.
	 *
	 * @covers TC-SSO-009f
	 */
	public function test_the_id_token_stays_only_in_the_session(): void {
		global $wpdb;
		$id    = $this->oidc_connection();
		$query = $this->start( $id );

		$this->idp->claims = MockOidcProvider::claims_for( $query['nonce'] );
		$this->return_from_provider(
			array(
				'code'  => 'code-1',
				'state' => $query['state'],
			)
		);
		$user = get_user_by( 'email', 'maya@lumen.com' );
		$this->assertNotFalse( $user );

		$sessions = (array) get_user_meta( $user->ID, 'session_tokens', true );
		$token    = (string) ( ( array_values( $sessions )[0] ?? array() )['eorb_sso']['id_token_hint'] ?? '' );
		$this->assertSame( 3, count( explode( '.', $token ) ), 'Kept in the session for sign-out.' );
		$like = '%' . $wpdb->esc_like( $token ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test checks across tables.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE meta LIKE %s OR before_value LIKE %s OR after_value LIKE %s", $like, $like, $like ) ), 'Never logged.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key <> 'session_tokens' AND meta_value LIKE %s", $like ) ), 'In no other user meta.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_identity_links WHERE attributes LIKE %s", $like ) ), 'Not on the link.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s", $like ) ), 'Not in options or transients.' );
		// phpcs:enable

		$export = '';
		foreach ( apply_filters( 'wp_privacy_personal_data_exporters', array() ) as $exporter ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
			if ( is_callable( $exporter['callback'] ?? null ) ) {
				$export .= (string) wp_json_encode( call_user_func( $exporter['callback'], 'maya@lumen.com', 1 ) );
			}
		}
		$this->assertNotSame( '', $export );
		$this->assertStringNotContainsString( $token, $export, 'Not in the personal data export.' );

		WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( get_user_meta( $user->ID ) ), 'Gone when the session ends.' );
	}

	/**
	 * Wrong state, a state from another browser and a wrong nonce are refused.
	 *
	 * @covers TC-SSO-003b
	 */
	public function test_state_cookie_and_nonce(): void {
		$id    = $this->oidc_connection();
		$query = $this->start( $id );
		$this->return_from_provider(
			array(
				'code'  => 'c',
				'state' => 'not-the-state',
			)
		);
		$this->assertSame( 'state_mismatch', $this->error_reason() );

		$query                         = $this->start( $id );
		$_COOKIE[ StateStore::COOKIE ] = hash( 'sha256', 'another-browser' );
		$this->return_from_provider(
			array(
				'code'  => 'c',
				'state' => $query['state'],
			)
		);
		$this->assertSame( 'state_mismatch', $this->error_reason() );

		$query             = $this->start( $id );
		$this->idp->claims = MockOidcProvider::claims_for( 'wrong-nonce' );
		$this->return_from_provider(
			array(
				'code'  => 'c',
				'state' => $query['state'],
			)
		);
		$this->assertSame( 'state_mismatch', $this->error_reason() );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertFalse( get_user_by( 'email', 'maya@lumen.com' ) );
	}

	/**
	 * The provider's `error` answer is `idp_error`.
	 *
	 * @covers TC-SSO-003b
	 */
	public function test_provider_error(): void {
		$query = $this->start( $this->oidc_connection() );
		$this->return_from_provider(
			array(
				'error' => 'access_denied',
				'state' => $query['state'],
			)
		);

		$this->assertSame( 'idp_error', $this->error_reason() );
	}

	/**
	 * A passive start (Instances link) sends `prompt=none`; `login_required` back means the
	 * normal login screen, quietly. Without the passive flag it is a refused sign-in.
	 *
	 * @covers TC-SSO-018b
	 * @covers TC-SSO-018c
	 */
	public function test_passive_start(): void {
		$id    = $this->oidc_connection();
		$home  = admin_url( 'admin.php?page=eorb-home' );
		$query = $this->start(
			$id,
			array(
				'r' => $home,
				'p' => 1,
			)
		);
		$this->assertSame( 'none', $query['prompt'] ?? '' );
		$this->return_from_provider(
			array(
				'error' => 'login_required',
				'state' => $query['state'],
			)
		);
		$this->assertSame( wp_login_url( $home ), $this->responder->location );
		$this->assertNull( $this->error_reason() );

		$query = $this->start( $id, array( 'r' => $home ) );
		$this->assertArrayNotHasKey( 'prompt', $query );
		$this->return_from_provider(
			array(
				'error' => 'login_required',
				'state' => $query['state'],
			)
		);
		$this->assertSame( 'idp_error', $this->error_reason() );
	}

	/**
	 * An unverified email never links an existing account.
	 *
	 * @covers TC-SSO-003d
	 */
	public function test_unverified_email_not_linked(): void {
		$id = $this->oidc_connection();
		self::factory()->user->create( array( 'user_email' => 'aisha@lumen.com' ) );
		$query             = $this->start( $id );
		$this->idp->claims = MockOidcProvider::claims_for(
			$query['nonce'],
			array(
				'sub'            => 'kc-aisha',
				'email'          => 'aisha@lumen.com',
				'email_verified' => false,
			)
		);

		$this->return_from_provider(
			array(
				'code'  => 'c',
				'state' => $query['state'],
			)
		);

		$this->assertSame( 'email_not_verified', $this->error_reason() );
		$this->assertNull( ( new IdentityLinkRepository() )->find_user( $id, 'kc-aisha' ) );
	}

	/**
	 * Discovery refuses a document whose issuer differs, and reads the endpoints otherwise.
	 *
	 * @covers TC-SSO-003e
	 */
	public function test_discovery_issuer_must_match(): void {
		$discovery = $this->container()->get( Discovery::class );
		$config    = $discovery->fetch( MockOidcProvider::ISSUER );
		$this->assertSame( MockOidcProvider::ISSUER . '/protocol/openid-connect/certs', $config['jwks_uri'] );
		$this->assertSame( MockOidcProvider::ISSUER . '/protocol/openid-connect/logout', $config['end_session_endpoint'] );

		$this->idp->document_issuer = 'https://evil.example/realms/lumen';
		try {
			$discovery->fetch( MockOidcProvider::ISSUER );
			$this->fail( 'A mismatching issuer was accepted.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_oidc_issuer_mismatch', $error->error_code() );
			$this->assertSame( 400, $error->status() );
		}
	}

	/**
	 * Entra's group overage: sign-in works with the default role.
	 *
	 * @covers TC-SSO-004c
	 */
	public function test_entra_overage_signs_in_with_default_role(): void {
		$id     = $this->oidc_connection(
			array(
				'preset'       => 'entra',
				'default_role' => 'author',
				'group_rules'  => array(
					array(
						'group'    => 'lumen-content-team',
						'role'     => 'editor',
						'team_ids' => array(),
					),
				),
			)
		);
		$query  = $this->start( $id );
		$claims = MockOidcProvider::claims_for( $query['nonce'], array( '_claim_names' => array( 'groups' => 'src1' ) ) );
		unset( $claims['groups'] );
		$this->idp->claims = $claims;

		$this->return_from_provider(
			array(
				'code'  => 'c',
				'state' => $query['state'],
			)
		);

		$this->assertSame( array( 'author' ), array_values( get_user_by( 'email', 'maya@lumen.com' )->roles ) );
	}

	/**
	 * Test sign-in asks the provider to sign in again, stores the checklist and leaves the
	 * admin's own session alone; no ID token is kept.
	 *
	 * @covers TC-SSO-015
	 * @covers TC-SSO-015d
	 */
	public function test_test_sign_in(): void {
		$admin   = $this->sign_in( 'administrator' );
		$id      = $this->oidc_connection( array( 'status' => 'draft' ) );
		$test_id = $this->container()->get( TestResultStore::class )->start( $admin, $id );
		$query   = $this->start( $id, array( 't' => $test_id ), true );
		$this->assertSame( 'login', $query['prompt'] );

		$this->idp->claims = MockOidcProvider::claims_for( $query['nonce'] );
		$this->return_from_provider(
			array(
				'code'  => 'c',
				'state' => $query['state'],
			)
		);

		$this->assertSame( $admin, get_current_user_id() );
		$this->assertFalse( get_user_by( 'email', 'maya@lumen.com' ) );
		$result = $this->container()->get( TestResultStore::class )->get( $test_id, $admin );
		$this->assertTrue( $result['passed'] ?? false );
		$keys = array_column( $result['checks'], 'ok', 'key' );
		foreach ( array( 'answered', 'signed', 'addressed', 'clock', 'email' ) as $key ) {
			$this->assertTrue( $keys[ $key ] ?? false, $key );
		}
		$this->assertSame( 'create', $result['would']['action'] ?? '' );
		$stored = (string) wp_json_encode( $result );
		$this->assertStringNotContainsString( 'eyJ', $stored, 'No token in the stored result.' );
		$this->assertStringNotContainsString( 'nonce', $stored );
		$this->assertSame( 'tested', ( new ConnectionRepository() )->find( $id )?->status() );
	}

	/**
	 * RP-initiated sign-out goes to end_session_endpoint with id_token_hint.
	 *
	 * @covers TC-SSO-009c
	 */
	public function test_logout_url(): void {
		$id         = $this->oidc_connection( array( 'oidc_config' => array_merge( $this->idp->document(), array( 'fetched_at' => '2026-12-06 00:00:00' ) ) ) );
		$connection = ( new ConnectionRepository() )->find( $id );
		$this->assertNotNull( $connection );

		$url = BackChannelLogout::logout_url( $connection, array( 'id_token_hint' => 'aaa.bbb.ccc' ), 'https://lumen.test/wp-login.php?loggedout=true' );
		parse_str( (string) wp_parse_url( (string) $url, PHP_URL_QUERY ), $query );

		$this->assertStringStartsWith( MockOidcProvider::ISSUER . '/protocol/openid-connect/logout?', (string) $url );
		$this->assertSame( 'aaa.bbb.ccc', $query['id_token_hint'] );
		$this->assertSame( 'https://lumen.test/wp-login.php?loggedout=true', $query['post_logout_redirect_uri'] );
		$this->assertNull( BackChannelLogout::logout_url( $connection->with( array( 'oidc_config' => array() ) ), array(), 'x' ) );
	}

	/**
	 * A valid back-channel logout token ends every session; an invalid one changes nothing.
	 *
	 * @covers TC-SSO-009d
	 */
	public function test_backchannel_logout(): void {
		$id   = $this->oidc_connection();
		$maya = self::factory()->user->create( array( 'user_email' => 'maya@lumen.com' ) );
		( new IdentityLinkRepository() )->insert(
			array(
				'connection_id' => $id,
				'object_type'   => 'user',
				'external_id'   => 'kc-maya',
				'local_id'      => $maya,
			)
		);
		$tokens = WP_Session_Tokens::get_instance( $maya );
		$tokens->create( time() + 3600 );
		$tokens->create( time() + 3600 );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET                      = array( 'connection' => 'keycloak-oidc' );

		$_POST = array( 'logout_token' => MockOidcProvider::logout_token( array( 'events' => null ) ) );
		$this->backchannel();
		$this->assertSame( 400, $this->responder->status );
		$this->assertCount( 2, $tokens->get_all() );

		$_POST = array( 'logout_token' => MockOidcProvider::logout_token() );
		$this->backchannel();
		$this->assertSame( 200, $this->responder->status );
		$this->assertCount( 0, WP_Session_Tokens::get_instance( $maya )->get_all() );

		global $wpdb;
		$meta = $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = %s AND object_id = %d ORDER BY id DESC LIMIT 1", 'sso.logout', $maya ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test check.
		$this->assertSame( 'provider', json_decode( (string) $meta, true )['source'] ?? '' );
	}

	/**
	 * Run the back-channel endpoint.
	 */
	private function backchannel(): void {
		try {
			OidcModule::backchannel();
			$this->fail( 'The endpoint must answer.' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
	}
}
