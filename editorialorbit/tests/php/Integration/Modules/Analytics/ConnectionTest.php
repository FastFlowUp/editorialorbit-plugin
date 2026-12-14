<?php
/**
 * Connect Google, pick properties, disconnect (M4-T02, T03, T04).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\ConnectionService;
use EditorialOrbit\Modules\Analytics\Google\OAuthClient;

/**
 * EO-ANA-002, EO-ANA-003, EO-SET-011.
 */
final class ConnectionTest extends AnalyticsTestCase {

	/**
	 * The consent URL asks for read-only scopes with PKCE, offline access and a signed state.
	 *
	 * @covers TC-ANA-002
	 */
	public function test_oauth_start_builds_a_read_only_pkce_url(): void {
		$this->sign_in( 'administrator' );
		$this->oauth_client();

		$response = $this->call( 'POST', '/analytics/oauth/start' );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$url = (string) $response->get_data()['auth_url'];
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertStringStartsWith( OAuthClient::AUTH_URL, $url );
		$this->assertSame( 'https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly', $query['scope'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertSame( 'offline', $query['access_type'] );
		$this->assertSame( get_current_user_id(), OAuthClient::verify_state( (string) $query['state'] ) );
	}

	/**
	 * Without a client the route says so.
	 *
	 * @covers TC-ANA-002e
	 */
	public function test_oauth_start_needs_a_client(): void {
		$this->sign_in( 'administrator' );
		$response = $this->call( 'POST', '/analytics/oauth/start' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_oauth_client_missing', $response->get_data()['code'] );
	}

	/**
	 * The callback stores the refresh token encrypted; REST shows only that it is set.
	 *
	 * @covers TC-ANA-002b
	 */
	public function test_callback_stores_the_token_encrypted(): void {
		$user = $this->sign_in( 'administrator' );
		$this->oauth_client();
		$this->call( 'POST', '/analytics/oauth/start' );
		$state = OAuthClient::state( $user );

		$result = $this->container()->get( ConnectionService::class )->finish_oauth( $user, 'mock-code', $state );
		$this->assertNull( $result );

		$stored = get_option( AnalyticsSettings::OPTION );
		$this->assertNotSame( 'mock-refresh-token', $stored['oauth_refresh_token'] );
		$this->assertStringNotContainsString( 'mock-refresh-token', (string) wp_json_encode( $stored ) );
		$this->assertSame( 'oauth', $stored['auth_type'] );

		$status = $this->call( 'GET', '/analytics/status' )->get_data();
		$this->assertTrue( $status['connected'] );
		$this->assertTrue( $status['secrets']['oauth_refresh_token']['set'] );
		$this->assertSame( 'analytics@lumen.example', $status['account_email'] );
		$this->assertStringNotContainsString( 'mock-refresh-token', (string) wp_json_encode( $status ) );
		$this->assertStringNotContainsString( 'mock-refresh-token', (string) wp_json_encode( $this->call( 'GET', '/settings/analytics' )->get_data() ) );
		$token_call = $this->google->seen( 'oauth2.googleapis.com/token' )[0];
		$this->assertSame( 'authorization_code', $token_call['body']['grant_type'] );
		$this->assertNotEmpty( $token_call['body']['code_verifier'] );
	}

	/**
	 * A tampered or expired state is refused and nothing is stored.
	 *
	 * @covers TC-ANA-002c
	 */
	public function test_callback_refuses_a_bad_state(): void {
		$user = $this->sign_in( 'administrator' );
		set_transient( ConnectionService::PKCE . $user, 'verifier', 600 );
		$service = $this->container()->get( ConnectionService::class );

		$this->assertNotNull( $service->finish_oauth( $user, 'mock-code', OAuthClient::state( $user ) . 'x' ) );
		$this->assertNotNull( $service->finish_oauth( $user, 'mock-code', OAuthClient::state( $user, time() - 700 ) ) );
		$this->assertSame( 'none', $this->container()->get( AnalyticsSettings::class )->auth_type() );
		$this->assertSame( array(), $this->google->seen( 'oauth2.googleapis.com/token' ) );
	}

	/**
	 * A state made for an admin, opened by an editor, is refused.
	 *
	 * @covers TC-ANA-002d
	 */
	public function test_callback_refuses_another_user(): void {
		$admin  = $this->sign_in( 'administrator' );
		$state  = OAuthClient::state( $admin );
		$editor = $this->sign_in( 'editor' );
		set_transient( ConnectionService::PKCE . $editor, 'verifier', 600 );

		$this->assertNotNull( $this->container()->get( ConnectionService::class )->finish_oauth( $editor, 'mock-code', $state ) );
		$this->assertFalse( $this->container()->get( AnalyticsSettings::class )->is_connected() );
	}

	/**
	 * A valid key connects and only the client email comes back.
	 *
	 * @covers TC-ANA-002f
	 * @covers TC-ANA-002h
	 */
	public function test_service_account_connects(): void {
		$this->sign_in( 'administrator' );
		$response = $this->call( 'POST', '/analytics/service-account', array( 'json' => MockGoogle::service_account_json() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'connected'    => true,
				'client_email' => 'reports@lumen-analytics.iam.gserviceaccount.com',
			),
			$response->get_data()
		);
		$status = $this->call( 'GET', '/analytics/status' )->get_data();
		$this->assertSame( 'reports@lumen-analytics.iam.gserviceaccount.com', $status['client_email'] );
		$this->assertStringNotContainsString( 'PRIVATE KEY', (string) wp_json_encode( $status ) );
		$this->assertStringNotContainsString( 'PRIVATE KEY', (string) wp_json_encode( get_option( AnalyticsSettings::OPTION ) ) );
	}

	/**
	 * Keys that aren't service-account keys are refused and nothing is stored.
	 *
	 * @covers TC-ANA-002g
	 */
	public function test_bad_service_account_keys_are_refused(): void {
		$this->sign_in( 'administrator' );
		$good = json_decode( MockGoogle::service_account_json(), true );
		$bad  = array(
			(string) wp_json_encode( array_merge( $good, array( 'type' => 'authorized_user' ) ) ),
			(string) wp_json_encode( array_diff_key( $good, array( 'private_key' => 1 ) ) ),
			(string) wp_json_encode( array_diff_key( $good, array( 'client_email' => 1 ) ) ),
			'not json',
		);
		foreach ( $bad as $json ) {
			$response = $this->call( 'POST', '/analytics/service-account', array( 'json' => $json ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'eorb_invalid_service_account', $response->get_data()['code'] );
		}
		$this->assertFalse( $this->container()->get( AnalyticsSettings::class )->is_connected() );
	}

	/**
	 * Disconnect needs `confirm`, revokes best effort, deletes credentials and keeps metrics.
	 *
	 * @covers TC-ANA-002j
	 * @covers TC-ANA-002k
	 * @covers TC-ANA-002l
	 */
	public function test_disconnect(): void {
		$user = $this->sign_in( 'administrator' );
		$this->oauth_client();
		set_transient( ConnectionService::PKCE . $user, 'verifier', 600 );
		$this->container()->get( ConnectionService::class )->finish_oauth( $user, 'mock-code', OAuthClient::state( $user ) );
		$this->container()->get( \EditorialOrbit\Modules\Analytics\MetricsRepository::class )->replace_day( 'ga4', '2026-10-01', array( 0 => \EditorialOrbit\Modules\Analytics\MetricsRepository::zero() ) );

		$this->assertSame( 400, $this->call( 'DELETE', '/analytics/connection' )->get_status() );
		$this->assertTrue( $this->container()->get( AnalyticsSettings::class )->is_connected() );

		$this->google->fail_next( '/revoke', 500 );
		$response = $this->call( 'DELETE', '/analytics/connection', array( 'confirm' => true ) );
		$this->assertSame(
			array(
				'disconnected' => true,
				'metrics_kept' => true,
			),
			$response->get_data()
		);
		$this->assertCount( 1, $this->google->seen( '/revoke' ) );
		$this->assertFalse( $this->container()->get( AnalyticsSettings::class )->is_connected() );
		$this->assertSame( 1, $this->container()->get( \EditorialOrbit\Modules\Analytics\MetricsRepository::class )->count() );
	}

	/**
	 * Editors and approvers can't use the connection routes.
	 *
	 * @covers TC-ANA-002m
	 * @covers TC-ANA-010f
	 */
	public function test_routes_need_manage_integrations(): void {
		foreach ( array( 'editor', 'eorb_approver' ) as $role ) {
			$this->sign_in( $role );
			$this->assertSame( 403, $this->call( 'POST', '/analytics/oauth/start' )->get_status() );
			$this->assertSame( 403, $this->call( 'POST', '/analytics/service-account', array( 'json' => '{}' ) )->get_status() );
			$this->assertSame( 403, $this->call( 'DELETE', '/analytics/connection', array( 'confirm' => true ) )->get_status() );
			$this->assertSame( 403, $this->call( 'GET', '/analytics/status' )->get_status() );
		}
	}

	/**
	 * The pickers list readable properties and sites, skip unverified ones and preselect the
	 * domain property.
	 *
	 * @covers TC-ANA-003
	 * @covers TC-ANA-003b
	 */
	public function test_properties_list(): void {
		$this->sign_in( 'administrator' );
		$this->connect();

		$data = $this->call( 'GET', '/analytics/properties' )->get_data();
		$this->assertCount( 3, $data['ga4'] );
		$this->assertSame( array( 'sc-domain:lumen.example', 'https://lumen.example/' ), array_column( $data['gsc'], 'site_url' ) );
		$this->assertSame( 'sc-domain:lumen.example', $data['suggested_gsc'] );
	}

	/**
	 * Without a domain property the URL-prefix property for the home URL is suggested.
	 *
	 * @covers TC-ANA-003c
	 */
	public function test_url_prefix_suggestion(): void {
		$sites = array(
			array(
				'site_url'         => 'https://lumen.example/',
				'permission_level' => 'siteOwner',
			),
		);
		$this->assertSame( 'https://lumen.example/', ConnectionService::suggest_gsc( $sites, 'https://lumen.example' ) );
	}

	/**
	 * Saving a property the credentials can't read is refused with Google's error.
	 *
	 * @covers TC-ANA-003d
	 */
	public function test_unreadable_property_is_refused(): void {
		$this->sign_in( 'administrator' );
		$this->connect();
		$this->google->fail_next( 'properties/999:runReport', 403 );

		$response = $this->call( 'PUT', '/settings/analytics', array( 'values' => array( 'ga4_property' => 'properties/999' ) ) );
		$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Mock error 403', $response->get_data()['data']['params']['ga4_property'] );
		$this->assertSame( 'properties/123', $this->container()->get( AnalyticsSettings::class )->ga4_property() );
	}

	/**
	 * A Google error on the list answers 502.
	 *
	 * @covers TC-ANA-003e
	 */
	public function test_properties_google_error(): void {
		$this->sign_in( 'administrator' );
		$this->connect();
		$this->google->fail_next( 'accountSummaries', 500 );

		$response = $this->call( 'GET', '/analytics/properties' );
		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'eorb_external_error', $response->get_data()['code'] );
	}

	/**
	 * Sync without a connection is refused; with one it queues once.
	 *
	 * @covers TC-ANA-004d
	 */
	public function test_sync_needs_configuration(): void {
		$this->sign_in( 'administrator' );
		$response = $this->call( 'POST', '/analytics/sync' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_not_configured', $response->get_data()['code'] );
	}

	/**
	 * "Update now" queues once; until it starts the status says it is queued, so the button
	 * stays busy, and a second click is a no-op (R663).
	 *
	 * @covers TC-ANA-004c
	 */
	public function test_update_now_shows_queued_until_it_runs(): void {
		$this->connect();
		$this->sign_in( 'administrator' );
		$this->assertFalse( $this->call( 'GET', '/analytics/status' )->get_data()['queued'] );

		$first = $this->call( 'POST', '/analytics/sync' );
		$this->assertSame( 202, $first->get_status() );
		$this->assertTrue( $first->get_data()['queued'] );
		$this->assertTrue( $this->call( 'GET', '/analytics/status' )->get_data()['queued'] );

		$again = $this->call( 'POST', '/analytics/sync' );
		$this->assertSame( 202, $again->get_status() );
		$this->assertFalse( $again->get_data()['queued'] );
	}

	/**
	 * The archive can't be switched on without Storage & CDN.
	 *
	 * @covers TC-ANA-007d
	 */
	public function test_archive_needs_storage(): void {
		$this->sign_in( 'administrator' );
		$response = $this->call( 'PUT', '/settings/analytics', array( 'values' => array( 'archive_enabled' => true ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( (bool) $this->container()->get( AnalyticsSettings::class )->get( 'archive_enabled' ) );
	}

	/**
	 * Frequency and back-fill limits.
	 *
	 * @covers TC-ANA-004b
	 * @covers TC-ANA-005d
	 */
	public function test_frequency_and_backfill_limits(): void {
		$this->sign_in( 'administrator' );
		$this->assertSame( 400, $this->call( 'PUT', '/settings/analytics', array( 'values' => array( 'frequency' => 3 ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'PUT', '/settings/analytics', array( 'values' => array( 'backfill_days' => 510 ) ) )->get_status() );
		foreach ( AnalyticsSettings::FREQUENCIES as $frequency ) {
			$saved = $this->call( 'PUT', '/settings/analytics', array( 'values' => array( 'frequency' => $frequency ) ) );
			$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		}
	}
}
