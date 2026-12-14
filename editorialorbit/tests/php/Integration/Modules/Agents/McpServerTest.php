<?php
/**
 * The MCP server (EO-AGT-003): both protocol eras, errors, origin, sessions.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Agents;

use EditorialOrbit\Modules\Agents\Mcp\McpServer;
use EditorialOrbit\Vendor\Opis\JsonSchema\Validator;

/**
 * TC-AGT-003…003j.
 */
final class McpServerTest extends AgentsTestCase {

	/**
	 * Initialize answers with server info and a session.
	 *
	 * @covers TC-AGT-003
	 */
	public function test_initialize_answers_with_server_info_and_a_session(): void {
		$client          = $this->agent( 'daniel' );
		$client->version = '2025-06-18';
		$response        = $client->send(
			'initialize',
			array(
				'protocolVersion' => '2025-06-18',
				'capabilities'    => new \stdClass(),
				'clientInfo'      => array(
					'name'    => 'claude-ai',
					'version' => '1.0',
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$result = self::body( $response )['result'];
		$this->assertSame( 'EditorialOrbit', $result['serverInfo']['title'] );
		$this->assertSame( 'editorialorbit', $result['serverInfo']['name'] );
		$this->assertSame( '2025-06-18', $result['protocolVersion'] );
		$this->assertArrayHasKey( 'tools', $result['capabilities'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $response->get_headers()['Mcp-Session-Id'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );

		// A newer legacy client gets 2025-11-25; an unknown version gets the newest legacy one.
		$this->assertSame( '2025-11-25', self::body( $client->send( 'initialize', array( 'protocolVersion' => '2025-11-25' ) ) )['result']['protocolVersion'] );
		$this->assertSame( '2025-11-25', self::body( $client->send( 'initialize', array( 'protocolVersion' => '2024-11-05' ) ) )['result']['protocolVersion'] );
	}

	/**
	 * Modern clients discover without a handshake.
	 *
	 * @covers TC-AGT-003
	 */
	public function test_modern_clients_discover_without_a_handshake(): void {
		$client   = $this->agent( 'daniel' );
		$response = $client->send( 'server/discover' );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$result = self::body( $response )['result'];
		$this->assertSame( 'complete', $result['resultType'] );
		$this->assertContains( '2026-07-28', $result['supportedVersions'] );
		$this->assertContains( '2025-06-18', $result['supportedVersions'] );
		$this->assertSame( 'EditorialOrbit', $result['_meta'][ McpServer::META_SERVER ]['title'] );
		$this->assertSame( 'private', $result['cacheScope'] );
		$this->assertArrayNotHasKey( 'Mcp-Session-Id', $response->get_headers() );
	}

	/**
	 * Modern header rules.
	 *
	 * @covers TC-AGT-003
	 */
	public function test_modern_header_rules(): void {
		$client = $this->agent( 'daniel' );

		$mismatch = $client->send( 'tools/list', array(), false, array( 'MCP-Protocol-Version' => '2025-06-18' ) );
		$this->assertSame( 400, $mismatch->get_status() );
		$this->assertSame( -32020, self::body( $mismatch )['error']['code'] );

		$method = $client->send( 'tools/list', array(), false, array( 'Mcp-Method' => 'tools/call' ) );
		$this->assertSame( -32020, self::body( $method )['error']['code'] );

		$name = $client->send(
			'tools/call',
			array(
				'name'      => 'eorb_list_tasks',
				'arguments' => new \stdClass(),
			),
			false,
			array( 'Mcp-Name' => 'eorb_get_task' )
		);
		$this->assertSame( -32020, self::body( $name )['error']['code'] );

		$encoded = $client->send(
			'tools/call',
			array(
				'name'      => 'eorb_list_tasks',
				'arguments' => new \stdClass(),
			),
			false,
			array( 'Mcp-Name' => '=?base64?' . base64_encode( 'eorb_list_tasks' ) . '?=' ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- MCP header encoding.
		);
		$this->assertSame( 200, $encoded->get_status(), (string) wp_json_encode( $encoded->get_data() ) );

		$future          = $this->agent( 'daniel', 'Future' );
		$future->version = '2099-01-01';
		$unsupported     = $future->send( 'tools/list', array(), false, array( 'Mcp-Method' => 'tools/list' ) );
		$this->assertSame( 400, $unsupported->get_status() );
		$this->assertSame( -32022, self::body( $unsupported )['error']['code'] );
		$this->assertContains( '2026-07-28', self::body( $unsupported )['error']['data']['supported'] );
	}

	/**
	 * Initialized notification and ping.
	 *
	 * @covers TC-AGT-003b
	 */
	public function test_initialized_notification_and_ping(): void {
		$client          = $this->agent( 'daniel' );
		$client->version = '2025-06-18';
		$note            = $client->send( 'notifications/initialized', array(), true );
		$this->assertSame( 202, $note->get_status() );
		$this->assertNull( $note->get_data() );

		$ping = $client->send( 'ping' );
		$this->assertSame( 200, $ping->get_status() );
		$this->assertSame( '{}', (string) wp_json_encode( $ping->get_data()['result'] ) );
	}

	/**
	 * Tools list and a valid call.
	 *
	 * @covers TC-AGT-003c
	 * @covers TC-AGT-003e
	 */
	public function test_tools_list_and_a_valid_call(): void {
		foreach ( array( '2026-07-28', '2025-06-18' ) as $version ) {
			$client          = $this->agent( 'daniel' );
			$client->version = $version;
			$tools           = self::body( $client->send( 'tools/list' ) )['result']['tools'];
			$names           = array_column( $tools, 'name' );
			$this->assertSame( array( 'eorb_list_tasks', 'eorb_get_task', 'eorb_create_task', 'eorb_draft_content', 'eorb_add_comment', 'eorb_submit_for_review', 'eorb_run_checks', 'eorb_get_report' ), $names, $version );
			foreach ( $tools as $tool ) {
				foreach ( array( 'title', 'description', 'inputSchema', 'outputSchema', 'annotations' ) as $key ) {
					$this->assertArrayHasKey( $key, $tool, $tool['name'] );
				}
				if ( in_array( $tool['name'], array( 'eorb_list_tasks', 'eorb_get_task', 'eorb_get_report', 'eorb_run_checks' ), true ) ) {
					$this->assertTrue( $tool['annotations']['readOnlyHint'] );
				} else {
					$this->assertFalse( $tool['annotations']['destructiveHint'] );
				}
			}
		}

		$this->task( 'daniel', 'Lumen launch post' );
		$client   = $this->agent( 'daniel' );
		$response = $client->call( 'eorb_list_tasks' );
		$result   = self::body( $response )['result'];
		$this->assertFalse( $result['isError'], (string) wp_json_encode( $result ) );
		$this->assertSame( 'text', $result['content'][0]['type'] );
		$this->assertSame( 'complete', $result['resultType'] );

		$schema = null;
		foreach ( self::body( $client->send( 'tools/list' ) )['result']['tools'] as $tool ) {
			if ( 'eorb_list_tasks' === $tool['name'] ) {
				$schema = $tool['outputSchema'];
			}
		}
		$valid = ( new Validator() )->validate( json_decode( (string) wp_json_encode( $result['structuredContent'] ) ), (string) wp_json_encode( $schema ) );
		$this->assertTrue( $valid->isValid() );
		$this->assertSame( 'Lumen launch post', $result['structuredContent']['tasks'][0]['title'] );
	}

	/**
	 * Tools follow capabilities.
	 *
	 * @covers TC-AGT-003d
	 */
	public function test_tools_follow_capabilities(): void {
		// Contributors can't use agents by default; give them the capability, not analytics.
		get_role( 'contributor' )->add_cap( 'eorb_use_agents' );
		$names = array_column( self::body( $this->agent( 'contrib' )->send( 'tools/list' ) )['result']['tools'], 'name' );
		get_role( 'contributor' )->remove_cap( 'eorb_use_agents' );
		$this->assertNotContains( 'eorb_get_report', $names );
		$this->assertContains( 'eorb_list_tasks', $names );
	}

	/**
	 * Invalid arguments name the field.
	 *
	 * @covers TC-AGT-003f
	 */
	public function test_invalid_arguments_name_the_field(): void {
		$client = $this->agent( 'daniel' );
		$error  = self::body( $client->call( 'eorb_create_task', array( 'title' => '' ) ) )['error'];
		$this->assertSame( -32602, $error['code'] );
		$this->assertSame( 'title', $error['data']['field'] );

		$extra = self::body( $client->call( 'eorb_list_tasks', array( 'nope' => 1 ) ) )['error'];
		$this->assertSame( 'nope', $extra['data']['field'] );
	}

	/**
	 * No credentials asks for oauth.
	 *
	 * @covers TC-AGT-003g
	 */
	public function test_no_credentials_asks_for_oauth(): void {
		$response = ( new McpClient() )->send( 'server/discover' );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'Bearer resource_metadata="' . home_url( '/.well-known/oauth-protected-resource' ) . '"', $response->get_headers()['WWW-Authenticate'] );
		$this->assertSame( array( 'error' => 'invalid_token' ), $response->get_data() );

		$bad = ( new McpClient( 'Bearer eoa_nope' ) )->send( 'tools/list' );
		$this->assertSame( 401, $bad->get_status() );
	}

	/**
	 * Get batch and unknown methods.
	 *
	 * @covers TC-AGT-003h
	 */
	public function test_get_batch_and_unknown_methods(): void {
		$client = $this->agent( 'daniel' );
		$get    = $client->raw( 'GET', '' );
		$this->assertSame( 405, $get->get_status() );
		$this->assertSame( 'POST', $get->get_headers()['Allow'] );

		$batch = $client->raw( 'POST', '[{"jsonrpc":"2.0","id":1,"method":"tools/list"}]', array( 'Content-Type' => 'application/json' ) );
		$this->assertSame( 400, $batch->get_status() );
		$this->assertSame( -32600, self::body( $batch )['error']['code'] );

		$parse = $client->raw( 'POST', '{nope', array( 'Content-Type' => 'application/json' ) );
		$this->assertSame( -32700, self::body( $parse )['error']['code'] );

		$legacy          = $this->agent( 'daniel', 'Legacy' );
		$legacy->version = '2025-06-18';
		$unknown         = $legacy->send( 'resources/list' );
		$this->assertSame( 200, $unknown->get_status() );
		$this->assertSame( -32601, self::body( $unknown )['error']['code'] );

		$modern = $client->send( 'resources/list' );
		$this->assertSame( 404, $modern->get_status() );
		$this->assertSame( -32601, self::body( $modern )['error']['code'] );
	}

	/**
	 * Origin is checked.
	 *
	 * @covers TC-AGT-003i
	 */
	public function test_origin_is_checked(): void {
		$client         = $this->agent( 'daniel' );
		$client->origin = 'https://evil.example';
		$this->assertSame( 403, $client->send( 'tools/list' )->get_status() );
		$this->assertSame( 'refused', $this->container()->get( \EditorialOrbit\Modules\Agents\CallLog::class )->recent( $this->client_id( 'Claude' ) )[0]['result'] ?? null );

		$client->origin = McpServer::origin_of( home_url() );
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() );
		$client->origin = null;
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() );

		$this->settings( array( 'allowed_origins' => array( 'https://app.example' ) ) );
		$client->origin = 'https://app.example';
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() );
	}

	/**
	 * Calls work without a session.
	 *
	 * @covers TC-AGT-003j
	 */
	public function test_calls_work_without_a_session(): void {
		$client          = $this->agent( 'daniel' );
		$client->version = '2025-06-18';
		$response        = $client->call( 'eorb_list_tasks' );
		$this->assertFalse( self::body( $response )['result']['isError'] );
		$rows = $this->container()->get( \EditorialOrbit\Modules\Agents\CallLog::class )->recent( $this->client_id( 'Claude' ) );
		$this->assertSame( 'ok', $rows[0]['result'] );

		global $wpdb;
		$this->assertNull( $wpdb->get_var( 'SELECT session_id FROM ' . $wpdb->prefix . 'eorb_agent_calls ORDER BY id DESC LIMIT 1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.

		$client->call( 'eorb_list_tasks' );
		$with = $client->raw(
			'POST',
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 9,
					'method'  => 'tools/call',
					'params'  => array( 'name' => 'eorb_list_tasks' ),
				)
			),
			array(
				'MCP-Protocol-Version' => '2025-06-18',
				'Mcp-Session-Id'       => str_repeat( 'ab', 16 ),
			)
		);
		$this->assertSame( 200, $with->get_status() );
		$this->assertSame( str_repeat( 'ab', 16 ), $wpdb->get_var( 'SELECT session_id FROM ' . $wpdb->prefix . 'eorb_agent_calls ORDER BY id DESC LIMIT 1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
	}

	/**
	 * The newest connection's ID with a name.
	 *
	 * @param string $name Name.
	 */
	private function client_id( string $name ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name = %s AND user_id > 0 ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_agent_clients', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test helper.
	}
}
