<?php
/**
 * Provisioning keys, limits, the HTTPS rule and the provisioning log (M6-T17, M6-T20).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Scim\ScimTokenRepository;
use EditorialOrbit\Modules\Sso\SiteHealth\SsoChecks;

/**
 * EO-SSO-016.
 */
final class ScimKeysTest extends ScimTestCase {

	/**
	 * Keys rows.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function key_rows(): array {
		global $wpdb;

		return $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}eorb_scim_tokens ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
	}

	/**
	 * Created once, stored as a hash, listed by last 4.
	 *
	 * @covers TC-SSO-016
	 */
	public function test_key_shown_once_and_hashed(): void {
		$this->sign_in( 'administrator' );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}eorb_scim_tokens" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test set-up.

		$created = $this->call( 'POST', '/sso/scim-keys', array( 'connection_id' => $this->connection_id ) );

		$this->assertSame( 201, $created->get_status() );
		$key = $created->get_data()['key'];
		$this->assertMatchesRegularExpression( '/^eorb_scim_[A-Za-z0-9]{40}$/', $key );
		$this->assertStringEndsWith( '/editorialorbit/v1/scim/v2', $created->get_data()['base_url'] );
		$rows = $this->key_rows();
		$this->assertSame( substr( $key, -4 ), $rows[0]['last4'] );
		$this->assertNotSame( $key, $rows[0]['token_hash'] );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( $rows ) );
		$list = $this->call( 'GET', '/sso/scim-keys', array( 'connection_id' => $this->connection_id ) )->get_data();
		$this->assertArrayNotHasKey( 'key', $list[0] );
		$this->assertSame( substr( $key, -4 ), $list[0]['last4'] );
		$this->assertFalse( $list[0]['stale'] );
	}

	/**
	 * Two keys work, a third is refused, a removed key is refused at once.
	 *
	 * @covers TC-SSO-016b
	 */
	public function test_rotation_and_limit(): void {
		$this->sign_in( 'administrator' );
		$second = $this->call( 'POST', '/sso/scim-keys', array( 'connection_id' => $this->connection_id ) );
		$this->assertSame( 201, $second->get_status() );
		$third = $this->call( 'POST', '/sso/scim-keys', array( 'connection_id' => $this->connection_id ) );
		$this->assertSame( 409, $third->get_status() );
		$this->assertSame( 'eorb_scim_key_limit', $third->get_data()['code'] );

		$this->assertSame( 200, $this->scim( 'GET', '/Users' )->get_status() );
		$this->assertSame( 200, $this->scim( 'GET', '/Users', null, $second->get_data()['key'] )->get_status() );

		$first_id = (int) $this->key_rows()[0]['id'];
		$this->assertSame( 200, $this->call( 'DELETE', '/sso/scim-keys/' . $first_id )->get_status() );
		$refused = $this->scim( 'GET', '/Users' );
		$this->assertSame( 401, $refused->get_status() );
		$this->assertSame( array( 'urn:ietf:params:scim:api:messages:2.0:Error' ), $refused->get_data()['schemas'] );
	}

	/**
	 * Last used is written at most once a minute.
	 *
	 * @covers TC-SSO-016c
	 */
	public function test_last_used_throttled(): void {
		global $wpdb;
		$this->scim( 'GET', '/ServiceProviderConfig' );
		$first = $this->key_rows()[0]['last_used_at'];
		$this->assertNotNull( $first );
		$this->assertNotNull( $this->key_rows()[0]['last_used_ip'] );
		$stamp = gmdate( 'Y-m-d H:i:s', time() - 30 );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}eorb_scim_tokens SET last_used_at = %s", $stamp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test set-up.

		for ( $i = 0; $i < 4; $i++ ) {
			$this->scim( 'GET', '/ServiceProviderConfig' );
		}
		$this->assertSame( $stamp, $this->key_rows()[0]['last_used_at'] );

		$old = gmdate( 'Y-m-d H:i:s', time() - 120 );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}eorb_scim_tokens SET last_used_at = %s", $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test set-up.
		$this->scim( 'GET', '/ServiceProviderConfig' );
		$this->assertNotSame( $old, $this->key_rows()[0]['last_used_at'] );
	}

	/**
	 * Ten bad keys a minute from one IP, then 429.
	 *
	 * @covers TC-SSO-016d
	 */
	public function test_bad_keys_slowed_down(): void {
		$bad = ScimTokenRepository::PREFIX . str_repeat( 'x', 40 );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 401, $this->scim( 'GET', '/Users', null, $bad )->get_status(), "request {$i}" );
		}

		$eleventh = $this->scim( 'GET', '/Users', null, $bad );

		$this->assertSame( 429, $eleventh->get_status() );
		$this->assertSame( 'tooMany', $eleventh->get_data()['scimType'] );
		global $wpdb;
		$refused = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = 'scim.request_refused'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$this->assertSame( 11, (int) $refused );
	}

	/**
	 * One `scim_errors` past 20 failures in an hour.
	 *
	 * @covers TC-SSO-016f
	 */
	public function test_errors_notification_once(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		for ( $i = 0; $i < 20; $i++ ) {
			$this->scim( 'GET', '/Users', null, null, array( 'filter' => 'nope' ) );
		}
		global $wpdb;
		$count = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_notifications WHERE event_type = 'scim_errors' AND user_id = %d", $admin ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$this->assertSame( 0, $count() );

		$this->scim( 'GET', '/Users', null, null, array( 'filter' => 'nope' ) );
		$this->assertSame( 1, $count() );
		$this->scim( 'GET', '/Users', null, null, array( 'filter' => 'nope' ) );
		$this->assertSame( 1, $count() );
	}

	/**
	 * Plain HTTP is refused outside a local test setup.
	 *
	 * @covers TC-SSO-016g
	 */
	public function test_http_refused(): void {
		unset( $_SERVER['HTTPS'] );
		$_SERVER['SERVER_PORT'] = '80';

		$response = $this->scim( 'GET', '/ServiceProviderConfig' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertStringContainsString( 'HTTPS', $response->get_data()['detail'] );
	}

	/**
	 * Recent changes in words, filterable by result.
	 *
	 * @covers TC-SSO-016e
	 */
	public function test_recent_changes(): void {
		$id = $this->scim_user( 'daniel@lumen.com', 'Daniel', 'Okafor' );
		$this->scim( 'PUT', '/Users/' . $id, $this->fixture( 'okta-put-inactive' ) );
		$this->scim( 'GET', '/Users', null, null, array( 'filter' => 'nope' ) );
		$this->sign_in( 'administrator' );

		$all     = $this->call( 'GET', '/sso/scim-log' )->get_data();
		$refused = $this->call( 'GET', '/sso/scim-log', array( 'result' => 'refused' ) )->get_data();

		$summaries = array_column( $all, 'summary' );
		$this->assertContains( 'Turned off Daniel Okafor', $summaries );
		$this->assertContains( 'Created Daniel Okafor', $summaries );
		$this->assertCount( 1, $refused );
		$this->assertSame( 'refused', $refused[0]['result'] );
		$this->assertMatchesRegularExpression( '/^SSO-[A-F0-9]{8}$/', $refused[0]['ref'] );
		$this->assertSame( 403, $this->sign_in_editor_status() );
	}

	/**
	 * An editor can't read the log.
	 */
	private function sign_in_editor_status(): int {
		$this->sign_in( 'editor' );

		return $this->call( 'GET', '/sso/scim-log' )->get_status();
	}

	/**
	 * Site Health's `eorb_sec_scim_auth_header`: a loopback call with a one-time key; critical
	 * when the server strips the Authorization header; the key is gone afterwards.
	 *
	 * @covers TC-SSO-015e
	 */
	public function test_site_health_auth_header_check(): void {
		$tests = SsoChecks::register( array() );
		$this->assertArrayHasKey( 'eorb_sec_scim_auth_header', $tests['async'] );

		$status = 401;
		$sent   = '';
		$fake   = static function ( $pre, $args, $url ) use ( &$status, &$sent ) {
			if ( ! str_contains( (string) $url, '/scim/v2/ServiceProviderConfig' ) ) {
				return $pre;
			}
			$sent = (string) ( $args['headers']['Authorization'] ?? '' );

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => $status,
					'message' => '',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $fake, 10, 3 );
		$this->sign_in( 'administrator' );

		$stripped = SsoChecks::scim_auth_header();
		$this->assertSame( 'critical', $stripped['status'] );
		$this->assertStringContainsString( 'CGIPassAuth On', $stripped['description'] );
		$this->assertStringStartsWith( 'Bearer ' . ScimTokenRepository::PREFIX, $sent );

		$status = 200;
		$this->assertSame( 'good', SsoChecks::scim_auth_header()['status'] );
		$this->assertSame( array( 'Okta' ), array_column( $this->key_rows(), 'name' ), 'The one-time keys are removed.' );

		remove_filter( 'pre_http_request', $fake, 10 );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'eorb_sso_connections', array( 'scim_enabled' => 0 ), array( 'id' => $this->connection_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$this->assertArrayNotHasKey( 'eorb_sec_scim_auth_header', SsoChecks::register( array() )['async'] ?? array() );
	}
}
