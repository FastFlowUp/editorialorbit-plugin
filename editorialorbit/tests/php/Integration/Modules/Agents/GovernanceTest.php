<?php
/**
 * What agents can do, logging, limits, the kill switch, connected agents, the Abilities API
 * and the route walker (EO-AGT-001, 002, 008…012).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Agents;

use EditorialOrbit\Modules\Agents\Abilities\WpAbilitiesBridge;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use EditorialOrbit\Modules\Agents\Jobs\AgentJobs;

/**
 * TC-AGT-001…002d, 008…012e, SEC-01.
 */
final class GovernanceTest extends AgentsTestCase {

	/**
	 * Tool result.
	 *
	 * @param McpClient            $client Client.
	 * @param string               $tool   Tool.
	 * @param array<string, mixed> $args   Arguments.
	 * @return array<string, mixed>
	 */
	private function result( McpClient $client, string $tool, array $args = array() ): array {
		$body = self::body( $client->call( $tool, $args ) );
		$this->assertArrayHasKey( 'result', $body, (string) wp_json_encode( $body ) );

		return $body['result'];
	}

	/**
	 * Settings › Agents is for people who manage integrations.
	 *
	 * @covers TC-AGT-001c
	 */
	public function test_settings_need_manage_integrations(): void {
		wp_set_current_user( $this->people['maya'] );
		$this->assertContains( $this->call( 'GET', '/settings/agents' )->get_status(), array( 403, 404 ) );
		$this->assertSame( 403, $this->call( 'GET', '/agents/abilities' )->get_status() );
		wp_set_current_user( $this->people['admin'] );
		$this->assertSame( 200, $this->call( 'GET', '/settings/agents' )->get_status() );
		$state = $this->call( 'GET', '/agents/abilities' )->get_data();
		$this->assertCount( 10, $state['abilities'] );
		$this->assertCount( 9, $state['rows'] );
		$this->assertSame( WpAbilitiesBridge::available(), $state['wp_abilities_api'] );
	}

	/**
	 * Plain http (not localhost) refuses agents.
	 *
	 * @covers TC-AGT-001d
	 */
	public function test_https_is_required(): void {
		$header = $this->agent( 'daniel' )->authorization;
		unset( $_SERVER['HTTPS'] );
		$home    = static fn(): string => 'http://eo.test';
		add_filter( 'home_url', $home );
		$refused = ( new McpClient( $header ) )->send( 'tools/list' );
		wp_set_current_user( $this->people['admin'] );
		$secure = $this->call( 'GET', '/agents/abilities' )->get_data()['secure'];
		remove_filter( 'home_url', $home );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'eorb_agents_https_required', self::body( $refused )['error']['data']['code'] );
		$this->assertFalse( $secure );

		$basic = $this->app_password( 'maya' );
		unset( $_SERVER['HTTPS'] );
		$local = static fn(): string => 'http://localhost:8888';
		add_filter( 'home_url', $local );
		$ok    = ( new McpClient( $basic ) )->send( 'tools/list' );
		remove_filter( 'home_url', $local );
		$this->assertSame( 200, $ok->get_status() );
	}

	/**
	 * Every switched-on ability is registered with WordPress.
	 *
	 * @covers TC-AGT-002
	 * @covers TC-AGT-002b
	 */
	public function test_wordpress_abilities(): void {
		if ( ! WpAbilitiesBridge::available() ) {
			$this->markTestSkipped( 'Needs WordPress 7.0+.' );
		}
		$this->settings( array( 'abilities' => array( 'draft-content' => false ) ) );
		$this->reinit_abilities();
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), 'editorialorbit/' ) ) {
				$names[] = $ability->get_name();
				$this->assertSame( 'editorialorbit', $ability->get_category() );
				$this->assertNotEmpty( $ability->get_input_schema() );
				$this->assertNotEmpty( $ability->get_output_schema() );
			}
		}
		$this->assertContains( 'editorialorbit/list-tasks', $names );
		$this->assertContains( 'editorialorbit/create-task', $names );
		$this->assertNotContains( 'editorialorbit/draft-content', $names );
		$this->assertNotContains( 'editorialorbit/approve-task', $names );
		$this->assertNotContains( 'editorialorbit/publish-task', $names );
		$this->assertCount( 7, $names );
	}

	/**
	 * The Abilities API runs the same path: refusal, success, call log, activity.
	 *
	 * @covers TC-AGT-002d
	 */
	public function test_wordpress_ability_execution(): void {
		if ( ! WpAbilitiesBridge::available() ) {
			$this->markTestSkipped( 'Needs WordPress 7.0+.' );
		}
		$this->reinit_abilities();
		$ability = wp_get_ability( 'editorialorbit/create-task' );
		$this->assertNotNull( $ability );

		wp_set_current_user( $this->people['contrib'] );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' ); // Core reports refused permission this way.
		$this->assertInstanceOf( \WP_Error::class, $ability->execute( array( 'title' => 'From contributor' ) ) );

		wp_set_current_user( $this->people['daniel'] );
		$made = $ability->execute( array( 'title' => 'From abilities' ) );
		$this->assertIsArray( $made, is_wp_error( $made ) ? $made->get_error_message() : '' );
		$this->assertSame( 'From abilities', $made['title'] );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . $wpdb->prefix . 'eorb_agent_calls ORDER BY id DESC LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
		$this->assertSame( 'abilities', $row['channel'] );
		$this->assertSame( 'ok', $row['result'] );
		$this->assertSame( '0', $row['agent_client_id'] );
		$this->assertSame( 'agent', $wpdb->get_var( $wpdb->prepare( 'SELECT origin FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_tasks', $made['id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
	}

	/**
	 * Approve is off by default; turning it on needs confirm, logs and emails.
	 *
	 * @covers TC-AGT-008b
	 * @covers TC-AGT-008c
	 */
	public function test_approve_off_and_confirmation(): void {
		$bot    = new McpClient( $this->app_password( 'priya' ) );
		$names  = array_column( self::body( $bot->send( 'tools/list' ) )['result']['tools'], 'name' );
		$result = $this->result( $bot, 'eorb_approve_task', array( 'task' => 1 ) );
		$this->assertNotContains( 'eorb_approve_task', $names );
		$this->assertTrue( $result['isError'] );
		$this->assertSame( 'This site doesn\'t let agents approve tasks.', $result['content'][0]['text'] );

		wp_set_current_user( $this->people['admin'] );
		$values  = array( 'values' => array( 'abilities' => array( 'approve-task' => true ) ) );
		$refused = $this->call( 'PUT', '/settings/agents', $values );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'eorb_confirm_required', $refused->get_data()['code'] );
		$this->assertSame( 'Agents will be able to approve (or publish) for people who can. The approval check still applies and every action is logged.', $refused->get_data()['message'] );
		$saved = $this->call( 'PUT', '/settings/agents', $values + array( 'confirm' => true ) );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );

		global $wpdb;
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action = %s', $wpdb->prefix . 'eorb_activity', 'agent.ability_enabled' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$second = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertGreaterThan( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = %s', $wpdb->prefix . 'eorb_notifications', 'agent_access_changed' ) ) + ( $second > 0 ? 0 : 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
	}

	/**
	 * With approve on, approvers approve through the same rules; others are refused.
	 *
	 * @covers TC-AGT-008d
	 */
	public function test_approve_through_agent(): void {
		$this->settings( array( 'abilities' => array( 'approve-task' => true ) ) );
		$id = $this->task( 'daniel', 'For approval' );
		wp_set_current_user( $this->people['daniel'] );
		$this->assertSame( 200, $this->call( 'POST', "/tasks/{$id}/run/submit" )->get_status() );
		wp_set_current_user( 0 );

		$daniel = $this->result( $this->agent( 'daniel' ), 'eorb_approve_task', array( 'task' => $id ) );
		$this->assertTrue( $daniel['isError'] );

		$bot    = new McpClient( $this->app_password( 'priya', 'Bot' ) );
		$result = $this->result( $bot, 'eorb_approve_task', array( 'task' => $id ) );
		$this->assertFalse( $result['isError'], (string) wp_json_encode( $result ) );
		$this->assertNotNull( $result['structuredContent']['undo_until'] );

		global $wpdb;
		$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE task_id = %d AND source = %s AND action LIKE %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_activity', $id, 'agent', '%approv%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertNotNull( $entry );
		$this->assertSame( 'Priya · by agent (Bot)', $entry['actor_label'] );
		$this->assertSame( $this->people['priya'], (int) $entry['actor_id'] );
	}

	/**
	 * Publish through an agent follows the approval check.
	 *
	 * @covers TC-AGT-008e
	 */
	public function test_publish_follows_the_approval_check(): void {
		$this->settings( array( 'abilities' => array( 'publish-task' => true ) ) );
		$id      = $this->task( 'maya', 'Not approved yet' );
		$client  = $this->agent( 'maya' );
		$names   = array_column( self::body( $client->send( 'tools/list' ) )['result']['tools'], 'name' );
		$refused = self::body(
			$client->call(
				'eorb_publish_task',
				array(
					'task' => $id,
					'when' => 'now',
				)
			)
		)['result'];
		$this->assertContains( 'eorb_publish_task', $names );
		$this->assertTrue( $refused['isError'], (string) wp_json_encode( $refused ) );
		wp_set_current_user( $this->people['maya'] );
		$this->assertNotSame( 'published', $this->call( 'GET', "/tasks/{$id}" )->get_data()['status'] );

		$missing = self::body(
			$client->call(
				'eorb_publish_task',
				array(
					'task' => $id,
					'when' => 'scheduled',
				)
			)
		)['error'];
		$this->assertSame( 'at', $missing['data']['field'] );
	}

	/**
	 * Unticked abilities aren't listed for that agent.
	 *
	 * @covers TC-AGT-008f
	 */
	public function test_per_agent_subset(): void {
		$tokens = $this->oauth( 'daniel', 'Claude', array( 'read', 'create', 'comment', 'submit', 'checks', 'reports' ) );
		$names  = array_column( self::body( ( new McpClient( 'Bearer ' . $tokens['access_token'] ) )->send( 'tools/list' ) )['result']['tools'], 'name' );
		$this->assertNotContains( 'eorb_draft_content', $names );
		$this->assertContains( 'eorb_create_task', $names );
		global $wpdb;
		$this->assertStringNotContainsString( 'draft-content', (string) $wpdb->get_var( 'SELECT abilities FROM ' . $wpdb->prefix . 'eorb_agent_clients WHERE user_id > 0' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
	}

	/**
	 * Agent credentials authenticate nothing but `/mcp`.
	 *
	 * @covers TC-AGT-008g
	 * @covers TC-AGT-SEC-01
	 */
	public function test_agent_credentials_work_only_on_mcp(): void {
		$tokens = $this->oauth( 'admin' );
		foreach ( array( '/settings/general', '/settings/modules', '/agents', '/tasks' ) as $path ) {
			$request = new \WP_REST_Request( 'GET', '/editorialorbit/v1' . $path );
			$request->set_header( 'Authorization', 'Bearer ' . $tokens['access_token'] );
			wp_set_current_user( 0 );
			$status = rest_get_server()->dispatch( $request )->get_status();
			$this->assertContains( $status, array( 401, 403 ), $path );
		}

		$auth = $this->container()->get( \EditorialOrbit\Modules\Agents\Auth\AgentAuthenticator::class );
		$auth->remember_app_password( null, array( 'app_id' => 'eorb-agent' ) );
		$this->assertInstanceOf( \WP_Error::class, $auth->keep_agent_passwords_on_mcp( null ) );
		$auth->remember_app_password( null, array( 'app_id' => 'other-tool' ) );
		$this->assertNull( $auth->keep_agent_passwords_on_mcp( null ) );

		// Every agent route has a real permission callback; no token value leaks into responses.
		foreach ( rest_get_server()->get_routes( 'editorialorbit/v1' ) as $route => $handlers ) {
			if ( ! preg_match( '#/(mcp|oauth|agents)#', $route ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				$this->assertNotSame( '__return_true', $handler['permission_callback'], $route );
				$this->assertNotNull( $handler['permission_callback'], $route );
			}
		}
		wp_set_current_user( $this->people['admin'] );
		$this->assertStringNotContainsString( $tokens['access_token'], (string) wp_json_encode( $this->call( 'GET', '/agents' )->get_data() ) );
	}

	/**
	 * Agent writes are "by agent" in the Activity log.
	 *
	 * @covers TC-AGT-009
	 */
	public function test_activity_by_agent(): void {
		$client = $this->agent( 'daniel' );
		$made   = $this->result( $client, 'eorb_create_task', array( 'title' => 'Agent made' ) )['structuredContent'];
		global $wpdb;
		$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE action = %s AND object_id = %d', $wpdb->prefix . 'eorb_activity', 'task.created', $made['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( 'agent', $entry['source'] );
		$this->assertSame( $this->people['daniel'], (int) $entry['actor_id'] );
		$this->assertSame( 'Daniel · by agent (Claude)', $entry['actor_label'] );
		$meta = json_decode( (string) $entry['meta'], true );
		$this->assertSame( 'Claude', $meta['agent_name'] );
		$this->assertGreaterThan( 0, $meta['agent_client_id'] );

		wp_set_current_user( $this->people['admin'] );
		$this->call( 'POST', '/tasks', array( 'title' => 'Made by a person' ) );
		$log = $this->call( 'GET', '/activity-log', array( 'source' => array( 'agent' ) ) );
		$this->assertSame( 200, $log->get_status(), (string) wp_json_encode( $log->get_data() ) );
		$entries = $log->get_data();
		$entries = $entries['entries'] ?? $entries;
		$this->assertNotEmpty( $entries );
		foreach ( $entries as $item ) {
			$this->assertSame( 'agent', $item['source'], (string) wp_json_encode( $item ) );
		}

		$export = $this->container()->get( \EditorialOrbit\Modules\Workflows\ActivityLog\ActivityLogExport::class );
		$this->assertContains( 'By agent', $export->columns() );
		$stored = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT a.*, NULL AS task_title, NULL AS campaign_title FROM %i a WHERE id = %d', $wpdb->prefix . 'eorb_activity', $entry['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		foreach ( array( 'id', 'object_id', 'actor_id' ) as $key ) {
			$stored[ $key ] = (int) $stored[ $key ];
		}
		foreach ( array( 'task_id', 'campaign_id', 'workflow_id' ) as $key ) {
			$stored[ $key ] = null === $stored[ $key ] ? null : (int) $stored[ $key ];
		}
		$row = $export->row( $stored );
		$this->assertContains( 'Claude', $row );
	}

	/**
	 * The call log keeps results, never arguments; it's pruned after 30 days.
	 *
	 * @covers TC-AGT-009c
	 * @covers TC-AGT-009d
	 */
	public function test_call_log(): void {
		$client = $this->agent( 'daniel' );
		$this->result( $client, 'eorb_list_tasks' );
		$this->result( $client, 'eorb_get_task', array( 'task' => 'TSK-424242' ) );
		$this->result( $client, 'eorb_approve_task', array( 'task' => 1 ) );
		global $wpdb;
		$table   = $wpdb->prefix . 'eorb_agent_calls';
		$results = $wpdb->get_col( 'SELECT result FROM ' . $table . ' ORDER BY id' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
		$this->assertSame( array( 'ok', 'refused', 'refused' ), $results );
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
		$this->assertNotContains( 'arguments', $columns );

		wp_set_current_user( $this->people['daniel'] );
		$id    = (int) $this->call( 'GET', '/agents' )->get_data()[0]['id'];
		$calls = $this->call( 'GET', "/agents/{$id}/calls" )->get_data();
		$this->assertCount( 3, $calls );
		$this->assertSame( 424242, $calls[1]['task']['id'] );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE result = %s', $table, gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ), 'ok' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE result = %s', $table, gmdate( 'Y-m-d H:i:s', time() - 29 * DAY_IN_SECONDS ), 'refused' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$this->container()->get( AgentJobs::class )->prune_calls();
		$this->assertSame( array( 'refused', 'refused' ), $wpdb->get_col( 'SELECT result FROM ' . $table . ' ORDER BY id' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
	}

	/**
	 * Over the per-minute limit: 429, Retry-After, JSON-RPC data; notification on the tenth.
	 *
	 * @covers TC-AGT-010
	 * @covers TC-AGT-010d
	 */
	public function test_rate_limit(): void {
		$this->settings( array( 'limits' => array( 'calls_per_min' => 10 ) ) );
		$client = $this->agent( 'daniel' );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 200, $client->call( 'eorb_list_tasks' )->get_status() );
		}
		$limited = $client->call( 'eorb_list_tasks' );
		$this->assertSame( 429, $limited->get_status() );
		$this->assertArrayHasKey( 'Retry-After', $limited->get_headers() );
		$this->assertSame( 'eorb_agent_rate_limited', self::body( $limited )['error']['data']['code'] );
		$this->assertSame( '0', $limited->get_headers()['RateLimit-Remaining'] );
		for ( $i = 0; $i < 9; $i++ ) {
			$client->call( 'eorb_list_tasks' );
		}
		global $wpdb;
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = %s AND user_id = %d', $wpdb->prefix . 'eorb_notifications', 'agent_rate_limited', $this->people['admin'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( '10', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . "eorb_agent_calls WHERE result = 'rate_limited'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
	}

	/**
	 * Limits are validated.
	 *
	 * @covers TC-AGT-010c
	 */
	public function test_limit_ranges(): void {
		wp_set_current_user( $this->people['admin'] );
		foreach ( array( array( 'calls_per_min' => 5 ), array( 'calls_per_min' => 601 ), array( 'writes_per_hour' => 9 ), array( 'writes_per_hour' => 1001 ) ) as $bad ) {
			$this->assertSame( 400, $this->call( 'PUT', '/settings/agents', array( 'values' => array( 'limits' => $bad ) ) )->get_status(), (string) wp_json_encode( $bad ) );
		}
		$ok = $this->call(
			'PUT',
			'/settings/agents',
			array(
				'values' => array(
					'limits' => array(
						'calls_per_min'   => 30,
						'writes_per_hour' => 50,
					),
				),
			)
		);
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 30, ( new AgentsSettings() )->limits()['calls_per_min'] );
	}

	/**
	 * More than the hourly create limit is refused with its sentence.
	 *
	 * @covers TC-AGT-010e
	 */
	public function test_create_limit(): void {
		$this->settings( array( 'limits' => array( 'creates_per_hour' => 2 ) ) );
		$client = $this->agent( 'daniel' );
		$this->result( $client, 'eorb_create_task', array( 'title' => 'One' ) );
		$this->result( $client, 'eorb_create_task', array( 'title' => 'Two' ) );
		$third = $client->call( 'eorb_create_task', array( 'title' => 'Three' ) );
		$this->assertSame( 429, $third->get_status() );
		$this->assertSame( 'This agent created a lot of tasks in the last hour. Try again later.', self::body( $third )['error']['message'] );
	}

	/**
	 * Turn off: refused at once, connections kept, logged; back on works again.
	 *
	 * @covers TC-AGT-011
	 * @covers TC-AGT-011c
	 * @covers TC-AGT-011d
	 */
	public function test_kill_switch(): void {
		$client = $this->agent( 'daniel' );
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() );
		wp_set_current_user( $this->people['admin'] );
		$this->assertSame( 200, $this->call( 'PUT', '/settings/agents', array( 'values' => array( 'enabled' => false ) ) )->get_status() );

		$off = $client->send( 'tools/list' );
		$this->assertSame( 403, $off->get_status() );
		$this->assertSame( 'eorb_agents_off', self::body( $off )['error']['data']['code'] );
		$this->assertSame( 'Agent access is turned off on this site.', self::body( $off )['error']['message'] );
		wp_set_current_user( $this->people['admin'] );
		$this->assertCount( 1, $this->call( 'GET', '/agents' )->get_data() );
		$this->assertSame( 403, $this->call( 'POST', '/oauth/token', array( 'grant_type' => 'refresh_token' ) )->get_status() );

		$this->assertSame( 200, $this->call( 'PUT', '/settings/agents', array( 'values' => array( 'enabled' => true ) ) )->get_status() );
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() );
		global $wpdb;
		$this->assertSame( array( 'agent.access_off', 'agent.access_on' ), $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE action LIKE %s ORDER BY id', $wpdb->prefix . 'eorb_activity', 'agent.access%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
	}

	/**
	 * Disconnect removes tokens, refuses the next call, notifies the person and logs.
	 *
	 * @covers TC-AGT-012b
	 */
	public function test_disconnect(): void {
		$client = $this->agent( 'daniel' );
		wp_set_current_user( $this->people['admin'] );
		$id = (int) $this->call( 'GET', '/agents' )->get_data()[0]['id'];
		$this->assertSame( array( 'disconnected' => true ), $this->call( 'DELETE', "/agents/{$id}" )->get_data() );
		$this->assertSame( 401, $client->send( 'tools/list' )->get_status() );
		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE agent_client_id = %d', $wpdb->prefix . 'eorb_agent_tokens', $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = %s AND user_id = %d', $wpdb->prefix . 'eorb_notifications', 'agent_disconnected', $this->people['daniel'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.

		$bot = new McpClient( $this->app_password( 'priya', 'Bot' ) );
		wp_set_current_user( $this->people['priya'] );
		$own = $this->call( 'GET', '/agents' )->get_data();
		$this->assertCount( 1, $own ); // Only her own.
		$this->call( 'DELETE', '/agents/' . $own[0]['id'] );
		$this->assertSame( array(), \WP_Application_Passwords::get_user_application_passwords( $this->people['priya'] ) );
		$this->assertSame( 401, $bot->send( 'tools/list' )->get_status() );
	}

	/**
	 * OAuth agents unused for 90 days expire.
	 *
	 * @covers TC-AGT-012c
	 */
	public function test_idle_agents_expire(): void {
		$this->oauth( 'daniel' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s, last_used_at = NULL WHERE user_id > 0', $wpdb->prefix . 'eorb_agent_clients', gmdate( 'Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$done = $this->container()->get( AgentJobs::class )->prune_tokens();
		$this->assertSame( 1, $done['expired'] );
		$this->assertSame( 'expired', $wpdb->get_var( 'SELECT status FROM ' . $wpdb->prefix . 'eorb_agent_clients WHERE user_id > 0' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'eorb_agent_tokens' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
	}

	/**
	 * Losing `eorb_use_agents` pauses the agent.
	 *
	 * @covers TC-AGT-012d
	 */
	public function test_pause_when_the_person_loses_access(): void {
		$client = $this->agent( 'daniel' );
		get_role( 'author' )->remove_cap( 'eorb_use_agents' );
		$response = $client->send( 'tools/list' );
		get_role( 'author' )->add_cap( 'eorb_use_agents' );
		$this->assertSame( 401, $response->get_status() );
		global $wpdb;
		$this->assertSame( 'paused', $wpdb->get_var( 'SELECT status FROM ' . $wpdb->prefix . 'eorb_agent_clients WHERE user_id > 0' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test assertion.
		$this->assertSame( 200, $client->send( 'tools/list' )->get_status() ); // Works again once access is back.
	}

	/**
	 * Fire the Abilities API init again so this test's switches apply.
	 */
	private function reinit_abilities(): void {
		foreach ( array( 'WP_Abilities_Registry', 'WP_Ability_Categories_Registry' ) as $class ) {
			$property = new \ReflectionProperty( $class, 'instance' );
			$property->setAccessible( true );
			$property->setValue( null, null );
		}
		$bridge = $this->container()->get( WpAbilitiesBridge::class );
		add_action( 'wp_abilities_api_categories_init', array( $bridge, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $bridge, 'register_abilities' ) );
		\WP_Ability_Categories_Registry::get_instance();
		\WP_Abilities_Registry::get_instance();
	}
}
