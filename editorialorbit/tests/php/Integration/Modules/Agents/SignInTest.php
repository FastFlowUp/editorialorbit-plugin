<?php
/**
 * Agent sign-in: application passwords and OAuth 2.1 (EO-AGT-007).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Agents;

use EditorialOrbit\Modules\Agents\OAuth\Metadata;

/**
 * TC-AGT-007…007l.
 */
final class SignInTest extends AgentsTestCase {

	/**
	 * Connect with an app password: "Agent: Bot", listed, works as the person.
	 *
	 * @covers TC-AGT-007
	 */
	public function test_app_password(): void {
		$client = new McpClient( $this->app_password( 'daniel', 'Bot' ) );
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() );
		$passwords = \WP_Application_Passwords::get_user_application_passwords( $this->people['daniel'] );
		$this->assertSame( 'Agent: Bot', $passwords[0]['name'] );
		$this->assertSame( 'eorb-agent', $passwords[0]['app_id'] );

		wp_set_current_user( $this->people['admin'] );
		$list = $this->call( 'GET', '/agents' )->get_data();
		$this->assertSame( 'Bot', $list[0]['name'] );
		$this->assertSame( 'app_password', $list[0]['auth_type'] );
		$this->assertSame( $this->people['daniel'], $list[0]['user']['id'] );
	}

	/**
	 * A password made in the profile is listed on its first call.
	 *
	 * @covers TC-AGT-007
	 */
	public function test_profile_password_is_listed_on_first_use(): void {
		$user         = get_userdata( $this->people['daniel'] );
		[ $password ] = \WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'My laptop agent' ) );
		$client       = new McpClient( 'Basic ' . base64_encode( $user->user_login . ':' . $password ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic.
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() );
		wp_set_current_user( $this->people['daniel'] );
		$this->assertSame( 'My laptop agent', $this->call( 'GET', '/agents' )->get_data()[0]['name'] );
	}

	/**
	 * Discovery documents and registration.
	 *
	 * @covers TC-AGT-007b
	 */
	public function test_metadata_and_registration(): void {
		$metadata = $this->container()->get( Metadata::class );
		$resource = $metadata->document( '/.well-known/oauth-protected-resource' );
		$this->assertSame( 200, $resource['status'] );
		$this->assertSame( Metadata::mcp_url(), $resource['body']['resource'] );
		$this->assertSame( 200, $metadata->document( '.well-known/oauth-protected-resource/wp-json/editorialorbit/v1/mcp' )['status'] );
		$server = $metadata->document( '.well-known/oauth-authorization-server' )['body'];
		$this->assertSame( Metadata::issuer(), $server['issuer'] );
		$this->assertSame( array( 'S256' ), $server['code_challenge_methods_supported'] );
		$this->assertTrue( $server['client_id_metadata_document_supported'] );
		$this->assertStringContainsString( 'page=eorb-agent-connect', $server['authorization_endpoint'] );
		$this->assertNull( $metadata->document( '.well-known/security.txt' ) );

		$registered = $this->call(
			'POST',
			'/oauth/register',
			array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback', 'http://127.0.0.1:33418/callback' ),
			)
		);
		$this->assertSame( 201, $registered->get_status() );
		$this->assertMatchesRegularExpression( '/^eoc_[A-Za-z0-9]{24}$/', $registered->get_data()['client_id'] );
		$this->assertSame( 'none', $registered->get_data()['token_endpoint_auth_method'] );

		$bad = $this->call(
			'POST',
			'/oauth/register',
			array(
				'client_name'   => 'Phish',
				'redirect_uris' => array( 'http://evil.example/cb' ),
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'invalid_redirect_uri', $bad->get_data()['error'] );
	}

	/**
	 * The consent page asks the right question and Allow returns a code with state and iss.
	 *
	 * @covers TC-AGT-007c
	 */
	public function test_consent_screen(): void {
		wp_set_current_user( 0 );
		$client_id = (string) $this->call(
			'POST',
			'/oauth/register',
			array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)->get_data()['client_id'];
		$screen    = $this->container()->get( \EditorialOrbit\Modules\Agents\OAuth\ConsentScreen::class );
		$query     = array(
			'client_id'             => $client_id,
			'redirect_uri'          => 'https://claude.ai/api/mcp/auth_callback',
			'response_type'         => 'code',
			'code_challenge'        => str_repeat( 'A', 43 ),
			'code_challenge_method' => 'S256',
			'state'                 => 's1',
		);
		update_option( 'blogname', 'Lumen' );
		$page = $screen->handle( $query, null, get_userdata( $this->people['daniel'] ) );
		$this->assertSame( 200, $page['status'] );
		$this->assertStringContainsString( 'Allow Claude to work for you on Lumen?', $page['html'] );
		$this->assertStringContainsString( 'Wants to connect from claude.ai', $page['html'] );
		$this->assertStringContainsString( 'Find and read tasks', $page['html'] );
		$this->assertStringNotContainsString( 'Approve tasks', $page['html'] ); // Off on the site.
		$this->assertStringContainsString( 'id="editorialorbit-agent-consent-inline-css"', str_replace( "'", '"', $page['html'] ), 'WordPress prints the page\'s registered style…' );
		$this->assertStringContainsString( 'orbit-tokens.css', $page['html'] );
		$this->assertStringContainsString( 'editorialorbit-agent-consent-js-after', $page['html'], '…and script.' );

		$flow = $this->authorize( 'daniel' );
		$this->assertSame( 'xyz', $flow['query']['state'] );
		$this->assertSame( Metadata::issuer(), $flow['query']['iss'] );
		$this->assertStringStartsWith( 'https://claude.ai/api/mcp/auth_callback?', $flow['url'] );

		$cancel = $screen->handle(
			$query,
			array(
				'_wpnonce' => wp_create_nonce( \EditorialOrbit\Modules\Agents\OAuth\ConsentScreen::NONCE ),
				'cancel'   => '1',
			),
			get_userdata( $this->people['daniel'] )
		);
		$this->assertStringContainsString( 'error=access_denied', $cancel['url'] );
	}

	/**
	 * Tokens: 1 hour, 30 days, hashes only.
	 *
	 * @covers TC-AGT-007d
	 */
	public function test_token_exchange(): void {
		$tokens = $this->oauth( 'daniel' );
		$this->assertStringStartsWith( 'eoa_', $tokens['access_token'] );
		$this->assertStringStartsWith( 'eor_', $tokens['refresh_token'] );
		$this->assertSame( 3600, $tokens['expires_in'] );
		$this->assertSame( 'Bearer', $tokens['token_type'] );

		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT kind, token_hash, expires_at, resource FROM ' . $wpdb->prefix . 'eorb_agent_tokens', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
		$dump = (string) wp_json_encode( $rows );
		$this->assertStringNotContainsString( $tokens['access_token'], $dump );
		$this->assertStringNotContainsString( $tokens['refresh_token'], $dump );
		$this->assertContains( hash( 'sha256', $tokens['access_token'] ), array_column( $rows, 'token_hash' ) );
		foreach ( $rows as $row ) {
			if ( 'refresh' === $row['kind'] ) {
				$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, strtotime( $row['expires_at'] . ' UTC' ), 60 );
			}
			$this->assertSame( Metadata::mcp_url(), $row['resource'] );
		}
	}

	/**
	 * No PKCE, or `plain`, gives no code.
	 *
	 * @covers TC-AGT-007e
	 */
	public function test_pkce_is_required(): void {
		foreach ( array( array( 'code_challenge' => '' ), array( 'code_challenge_method' => 'plain' ) ) as $override ) {
			$flow = $this->authorize( 'daniel', 'Claude', null, $override );
			$this->assertSame( 'invalid_request', $flow['query']['error'] ?? null );
			$this->assertArrayNotHasKey( 'code', $flow['query'] );
		}
	}

	/**
	 * A code works once; reuse revokes what it gave.
	 *
	 * @covers TC-AGT-007f
	 */
	public function test_code_reuse(): void {
		$tokens = $this->oauth( 'daniel' );
		$again  = $this->call(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $tokens['code'],
				'code_verifier' => $tokens['verifier'],
				'redirect_uri'  => 'https://claude.ai/api/mcp/auth_callback',
				'client_id'     => $tokens['client_id'],
			)
		);
		$this->assertSame( 'invalid_grant', $again->get_data()['error'] );
		$this->assertSame( 401, ( new McpClient( 'Bearer ' . $tokens['access_token'] ) )->send( 'tools/list' )->get_status() );
	}

	/**
	 * Refresh rotates; reuse revokes the family.
	 *
	 * @covers TC-AGT-007g
	 */
	public function test_refresh_rotation(): void {
		$tokens  = $this->oauth( 'daniel' );
		$refresh = array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $tokens['refresh_token'],
			'client_id'     => $tokens['client_id'],
		);
		$first   = $this->call( 'POST', '/oauth/token', $refresh );
		$this->assertSame( 200, $first->get_status() );
		$this->assertNotSame( $tokens['refresh_token'], $first->get_data()['refresh_token'] );

		$reuse = $this->call( 'POST', '/oauth/token', $refresh );
		$this->assertSame( 'invalid_grant', $reuse->get_data()['error'] );
		$this->assertSame( 401, ( new McpClient( 'Bearer ' . $first->get_data()['access_token'] ) )->send( 'tools/list' )->get_status() );
	}

	/**
	 * A token for another server's address is refused (audience).
	 *
	 * @covers TC-AGT-007h
	 */
	public function test_audience(): void {
		$tokens = $this->oauth( 'daniel' );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'eorb_agent_tokens', array( 'resource' => 'https://other.example/wp-json/editorialorbit/v1/mcp' ), array( 'token_hash' => hash( 'sha256', $tokens['access_token'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$this->assertSame( 401, ( new McpClient( 'Bearer ' . $tokens['access_token'] ) )->send( 'tools/list' )->get_status() );

		$target = $this->call(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $tokens['refresh_token'],
				'resource'      => 'https://other.example/mcp',
			)
		);
		$this->assertSame( 'invalid_target', $target->get_data()['error'] );
	}

	/**
	 * Expired access tokens are refused; refresh still works.
	 *
	 * @covers TC-AGT-007i
	 */
	public function test_expired_access_token(): void {
		$tokens = $this->oauth( 'daniel' );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'eorb_agent_tokens', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 10 ) ), array( 'token_hash' => hash( 'sha256', $tokens['access_token'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$expired = ( new McpClient( 'Bearer ' . $tokens['access_token'] ) )->send( 'tools/list' );
		$this->assertSame( 401, $expired->get_status() );
		$this->assertArrayHasKey( 'WWW-Authenticate', $expired->get_headers() );
		$this->assertSame(
			200,
			$this->call(
				'POST',
				'/oauth/token',
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $tokens['refresh_token'],
				)
			)->get_status()
		);
	}

	/**
	 * People without the capability can't connect.
	 *
	 * @covers TC-AGT-007j
	 */
	public function test_no_capability_no_code(): void {
		$flow = $this->authorize( 'contrib' );
		$this->assertSame( 403, $flow['result']['status'] );
		$this->assertStringContainsString( 'You can&#039;t connect agents on this site. Ask an administrator', $flow['result']['html'] );
		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . "eorb_agent_tokens WHERE kind = 'code'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
	}

	/**
	 * Core refusing application passwords (Require SSO) refuses agent passwords; OAuth works.
	 *
	 * @covers TC-AGT-007k
	 */
	public function test_app_passwords_refused_by_core(): void {
		$header = $this->app_password( 'daniel' );
		add_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
		$this->assertSame( 401, ( new McpClient( $header ) )->send( 'tools/list' )->get_status() );
		$this->assertSame( 200, $this->agent( 'daniel' )->send( 'tools/list' )->get_status() );
		remove_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
	}

	/**
	 * OAuth switched off: no registration, no consent, no metadata; app passwords still work.
	 *
	 * @covers TC-AGT-007l
	 */
	public function test_oauth_off(): void {
		$header = $this->app_password( 'daniel' );
		$this->settings(
			array(
				'auth' => array(
					'oauth'         => false,
					'app_passwords' => true,
				),
			)
		);
		$this->assertSame( 404, $this->call( 'POST', '/oauth/register', array( 'redirect_uris' => array( 'https://a.example/cb' ) ) )->get_status() );
		$this->assertSame( 404, $this->container()->get( Metadata::class )->document( '.well-known/oauth-authorization-server' )['status'] );
		$this->assertSame( 200, ( new McpClient( $header ) )->send( 'tools/list' )->get_status() );
	}

	/**
	 * A Client ID Metadata Document client connects without registering.
	 *
	 * @covers TC-AGT-007c
	 */
	public function test_client_id_metadata_document(): void {
		$url = 'https://claude.ai/oauth/mcp-client-metadata.json';
		add_filter(
			'eorb_agent_client_metadata',
			static fn( $doc, $asked ) => $asked === $url ? array(
				'client_id'     => $url,
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			) : $doc,
			10,
			2
		);
		$screen   = $this->container()->get( \EditorialOrbit\Modules\Agents\OAuth\ConsentScreen::class );
		$verifier = str_repeat( 'k', 50 );
		$result   = $screen->handle(
			array(
				'client_id'             => $url,
				'redirect_uri'          => 'https://claude.ai/api/mcp/auth_callback',
				'response_type'         => 'code',
				'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE.
				'code_challenge_method' => 'S256',
				'state'                 => 'c',
			),
			array(
				'_wpnonce'  => wp_create_nonce( \EditorialOrbit\Modules\Agents\OAuth\ConsentScreen::NONCE ),
				'allow'     => '1',
				'abilities' => array( 'read' ),
			),
			get_userdata( $this->people['daniel'] )
		);
		$query    = array();
		wp_parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		$token = $this->call(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $query['code'],
				'code_verifier' => $verifier,
				'redirect_uri'  => 'https://claude.ai/api/mcp/auth_callback',
				'client_id'     => $url,
			)
		);
		$this->assertSame( 200, $token->get_status(), (string) wp_json_encode( $token->get_data() ) );
		$names = array_column( self::body( ( new McpClient( 'Bearer ' . $token->get_data()['access_token'] ) )->send( 'tools/list' ) )['result']['tools'], 'name' );
		$this->assertSame( array( 'eorb_list_tasks', 'eorb_get_task' ), $names ); // Only what was ticked.
	}

	/**
	 * Redirect addresses are kept only when sanitising leaves them as they are, from a
	 * registration and from a metadata document, and are compared character for character.
	 *
	 * @covers TC-AGT-007m
	 */
	public function test_redirect_addresses_are_sanitised_before_they_are_kept(): void {
		wp_set_current_user( 0 );
		foreach ( array( 'https://claude.ai/cb?x=<script>', "https://claude.ai/cb\n", 'https://user:pw@claude.ai/cb', 'javascript://claude.ai/%0aalert(1)', 'https://claude.ai/"onload' ) as $bad ) {
			$answer = $this->call(
				'POST',
				'/oauth/register',
				array(
					'client_name'   => 'X',
					'redirect_uris' => array( $bad ),
				)
			);
			$this->assertSame( 400, $answer->get_status(), $bad );
		}

		$url = 'https://agent.example/client.json';
		add_filter(
			'eorb_agent_client_metadata',
			static fn() => array(
				'client_id'     => $url,
				'client_name'   => 'Agent <b>One</b>',
				'redirect_uris' => array( 'https://agent.example/cb?a=1', 'https://agent.example/<img>', 'http://127.0.0.1:8123/cb', array( 'x' ) ),
			)
		);
		$client = $this->container()->get( \EditorialOrbit\Modules\Agents\OAuth\AuthorizationServer::class )->client( $url );
		remove_all_filters( 'eorb_agent_client_metadata' );
		$this->assertSame( array( 'https://agent.example/cb?a=1', 'http://127.0.0.1:8123/cb' ), $client['redirect_uris'] );
		$this->assertSame( $client, get_transient( 'eorb_agt_cimd_' . md5( $url ) ), 'What is stored is what was checked.' );
	}

	/**
	 * The consent page reads only its own parameters, sanitised; `state` comes back unchanged.
	 *
	 * @covers TC-AGT-007c
	 */
	public function test_consent_reads_named_parameters_only(): void {
		$screen = \EditorialOrbit\Modules\Agents\OAuth\ConsentScreen::class;
		$_GET   = wp_slash(
			array(
				'page'         => 'eorb-agent-connect',
				'client_id'    => 'https://agent.example/client.json',
				'redirect_uri' => 'https://agent.example/cb?a=1&b=2',
				'state'        => 'a%20b<c>"d\'',
				'extra'        => 'dropped',
			)
		);
		$_POST  = wp_slash(
			array(
				'_wpnonce'  => 'abc<b>',
				'abilities' => array( 'Find<i>', 'read' ),
				'extra'     => 'dropped',
			)
		);
		$query  = $screen::read_query();
		$post   = $screen::read_post();
		$_GET   = array( 'state' => "bad\0" );
		$bad    = $screen::read_query()['state'];
		$_GET   = array();
		$_POST  = array();

		$this->assertArrayNotHasKey( 'extra', $query );
		$this->assertSame( 'https://agent.example/client.json', $query['client_id'] );
		$this->assertSame( 'https://agent.example/cb?a=1&b=2', $query['redirect_uri'] );
		$this->assertSame( 'a%20b<c>"d\'', $query['state'] );
		$this->assertSame( '', $bad );
		$this->assertSame( array( '_wpnonce', 'abilities' ), array_keys( $post ) );
		$this->assertSame( 'abc', $post['_wpnonce'] );
		$this->assertSame( array( 'findi', 'read' ), $post['abilities'] );
	}
}
