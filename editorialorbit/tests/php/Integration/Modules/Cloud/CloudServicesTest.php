<?php
/**
 * What's new, the signed health route and managed updates (M8-T07, M8-T08, M8-T11).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Modules\Cloud\Admin\CloudAdmin;
use EditorialOrbit\Modules\Cloud\Announcements;
use EditorialOrbit\Modules\Cloud\ManagedUpdates;
use EditorialOrbit\Modules\Cloud\Rest\CloudController;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Verifier;
use WP_REST_Request;

/**
 * EO-CLD-008, EO-CLD-009, EO-CLD-012 (plugin side).
 */
final class CloudServicesTest extends CloudTestCase {

	/**
	 * The feed: fetched signed, cached, shown per user, dismissed for good; an important item
	 * shows as a notice on EditorialOrbit screens only.
	 *
	 * @covers TC-CLD-008b
	 */
	public function test_whats_new_feed_notice_and_dismissal(): void {
		$this->cloud->routes['GET /v1/announcements'] = static fn(): array => array(
			200,
			array(
				'announcements'    => array(
					array(
						'id'           => 'a1',
						'title'        => 'Scheduled maintenance on 9 Dec',
						'body'         => 'x',
						'body_html'    => '<p>02:00 UTC. <a href="https://editorialorbit.com/status">Status</a></p>',
						'level'        => 'important',
						'url'          => 'https://editorialorbit.com/status',
						'published_at' => '2026-12-04T00:00:00Z',
					),
					array(
						'id'        => 'a2',
						'title'     => 'EditorialOrbit 1.5 is out',
						'body_html' => '<p>Timeline zoom.</p>',
						'level'     => 'update',
					),
					array(
						'id'        => 'a3',
						'title'     => 'Later',
						'body_html' => '<p>Not yet.</p>',
						'level'     => 'info',
						'starts_at' => gmdate( 'c', time() + DAY_IN_SECONDS ),
					),
				),
				'next_check_after' => gmdate( 'c', time() + 43200 ),
			),
		);
		$this->connect();
		$feed = $this->container()->get( Announcements::class );
		$this->assertCount( 1, $this->cloud->requests_to( '/v1/announcements' ), 'Fetched once on connect.' );
		$this->assertTrue( $this->cloud->requests_to( '/v1/announcements' )[0]['verified'] );

		// At most twice a day.
		$this->assertFalse( $feed->fetch() );
		$this->assertFalse( $feed->fetch( true ), 'next_check_after holds even a forced fetch.' );
		$this->assertCount( 1, $this->cloud->requests_to( '/v1/announcements' ) );

		$user  = get_current_user_id();
		$items = $feed->for_user( $user );
		$this->assertSame( array( 'cloud:a1', 'cloud:a2' ), array_column( $items, 'id' ), 'Not before its start.' );

		$admin        = new CloudAdmin( fn() => $feed, fn() => $this->settings(), static fn() => null );
		$_GET['page'] = 'eorb-plan';
		ob_start();
		$admin->notice();
		$on_ours = (string) ob_get_clean();
		$this->assertStringContainsString( 'Scheduled maintenance on 9 Dec', $on_ours );
		$this->assertStringNotContainsString( 'Timeline zoom', $on_ours, 'Only important items are notices.' );

		unset( $_GET['page'] );
		ob_start();
		$admin->notice();
		$this->assertSame( '', (string) ob_get_clean(), 'Never on Posts or other screens.' );

		$dismiss = $this->rest( 'POST', '/cloud/announcements/cloud:a1/dismiss' );
		$this->assertSame( 200, $dismiss->get_status() );
		$this->assertSame( array( 'cloud:a2' ), array_column( $dismiss->get_data()['items'], 'id' ) );
		$_GET['page'] = 'eorb-plan';
		ob_start();
		$admin->notice();
		$this->assertSame( '', (string) ob_get_clean(), 'Dismissed for good.' );

		// Another user still sees it.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertCount( 2, $feed->for_user( get_current_user_id() ) );

		// The dashboard widget lists the latest items.
		ob_start();
		$admin->render_widget();
		$widget = (string) ob_get_clean();
		$this->assertStringContainsString( 'EditorialOrbit 1.5 is out', $widget );
	}

	/**
	 * Bodies keep links only; scripts, raw HTML and remote images are escaped or dropped.
	 *
	 * @covers TC-CLD-008c
	 */
	public function test_bodies_are_escaped_except_links(): void {
		$html = Announcements::kses( '<p>Hi <script>alert(1)</script><img src="https://evil.test/x.png" onerror="x()"><iframe src="https://evil.test"></iframe><a href="https://editorialorbit.com" onclick="x()">Read</a> <a href="javascript:alert(1)">bad</a> <div style="color:red">x</div></p>' );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertStringNotContainsString( 'onclick', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringNotContainsString( '<div', $html );
		$this->assertStringContainsString( '<a href="https://editorialorbit.com" target="_blank" rel="noopener noreferrer">Read</a>', $html );
	}

	/**
	 * Not connected, What's new lists this version's changelog and makes no request.
	 *
	 * @covers TC-CLD-008b
	 */
	public function test_not_connected_shows_the_bundled_changelog_only(): void {
		$items = $this->container()->get( Announcements::class )->for_user( get_current_user_id() );
		foreach ( $items as $item ) {
			$this->assertSame( 'changelog', $item['source'] );
		}
		$this->assertSame( array(), $this->cloud_requests() );
	}

	/**
	 * The health route answers only a request signed with the pinned cloud key, and signs its
	 * answer with the site key; replays, other keys and Monitoring off are refused.
	 *
	 * @covers TC-CLD-012
	 */
	public function test_health_route_is_signed_both_ways(): void {
		$this->connect();
		$site_key = (string) $this->cloud->site_key;

		$request  = $this->signed_health( $this->cloud->keys );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'ok', $data );
		$this->assertSame( array( 'admin', 'rest', 'cron', 'fatal_errors' ), array_keys( $data['checks'] ) );

		$headers = array();
		foreach ( $response->get_headers() as $name => $value ) {
			$headers[ strtolower( $name ) ] = $value;
		}
		$check = ( new Verifier( static fn(): ?string => null, NonceStore::memory() ) )->verify_response( 200, CloudController::HEALTH_ROUTE, (string) $request->get_header( 'x_eo_nonce' ), CloudController::body( $response ), $headers, $site_key );
		$this->assertNotInstanceOf( SignatureError::class, $check, 'The answer verifies with the site key.' );

		$this->assertSame( 401, rest_get_server()->dispatch( $request )->get_status(), 'A replay is refused.' );
		$this->assertSame( 401, rest_get_server()->dispatch( $this->signed_health( KeyPair::generate() ) )->get_status(), 'Another key is refused.' );

		$this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'monitoring' => false ) ) );
		$this->settings()->flush();
		$this->assertSame( 401, rest_get_server()->dispatch( $this->signed_health( $this->cloud->keys ) )->get_status(), 'Monitoring off: no answer.' );
	}

	/**
	 * After an update: the health check runs, the report is sent signed when Monitoring is on,
	 * and Roll back reinstalls the previous version from wordpress.org.
	 *
	 * @covers TC-CLD-009
	 * @covers TC-CLD-009b
	 */
	public function test_post_update_check_report_and_roll_back(): void {
		$this->connect();
		$updates = $this->container()->get( ManagedUpdates::class );

		update_option(
			ManagedUpdates::OPTION,
			array(
				'from'       => '0.0.1',
				'to'         => null,
				'updated_at' => gmdate( 'c' ),
				'health'     => null,
			),
			false
		);
		add_filter( 'pre_http_request', array( self::class, 'loopback_ok' ), 5, 3 );
		$updates->check();
		remove_filter( 'pre_http_request', array( self::class, 'loopback_ok' ), 5 );

		$state = $updates->state();
		$this->assertIsArray( $state['health'] );
		$this->assertSame( '0.0.1', $state['previous'] );
		$reports = $this->cloud->requests_to( '/v1/monitoring/report' );
		$this->assertCount( 1, $reports );
		$this->assertTrue( $reports[0]['verified'] );
		$this->assertSame( 'update', $reports[0]['body']['health']['trigger'] );
		$this->assertArrayHasKey( 'checks', $reports[0]['body']['health'] );

		$this->assertSame( 'https://downloads.wordpress.org/plugin/editorialorbit.0.0.1.zip', ManagedUpdates::package_url( '0.0.1' ) );
		$asked = array();
		$stop  = static function ( $reply, $package ) use ( &$asked ) {
			$asked[] = $package;
			return new \WP_Error( 'eorb_test_stop', 'Stopped in the test.' );
		};
		add_filter( 'upgrader_pre_download', $stop, 10, 2 );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() ); // On a network only super admins update plugins.
		}
		$response = $this->rest( 'POST', '/cloud/rollback' );
		remove_filter( 'upgrader_pre_download', $stop, 10 );
		$this->assertSame( array( 'https://downloads.wordpress.org/plugin/editorialorbit.0.0.1.zip' ), $asked, 'Only wordpress.org; nothing from the cloud.' );
		$this->assertSame( 502, $response->get_status() );
		foreach ( $this->cloud->requests as $request ) {
			$this->assertNotSame( '/v1/updates/package', $request['path'] );
		}
	}

	/**
	 * The update policy from the cloud decides automatic updates of this plugin only; without
	 * one WordPress decides.
	 *
	 * @covers TC-CLD-009
	 */
	public function test_update_policy_controls_auto_updates(): void {
		$item = (object) array(
			'plugin'      => ManagedUpdates::basename(),
			'new_version' => '1.5.0',
		);
		$this->assertSame( 'wp', apply_filters( 'auto_update_plugin', 'wp', $item ), 'Not connected: unchanged.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.

		$this->connect();
		$this->assertSame( 'wp', apply_filters( 'auto_update_plugin', 'wp', $item ), 'No policy: unchanged.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.

		foreach ( array(
			array( array( 'policy' => 'hold' ), false ),
			array( array( 'policy' => 'auto' ), true ),
			array(
				array(
					'policy'          => 'staged',
					'allowed_version' => '1.4.9',
				),
				false,
			),
			array(
				array(
					'policy'          => 'staged',
					'allowed_version' => '1.5.0',
				),
				true,
			),
		) as [ $updates, $expected ] ) {
			$this->cloud->extra = array( 'updates' => $updates );
			$this->rest( 'GET', '/cloud' );
			$this->container()->get( \EditorialOrbit\Modules\Cloud\CloudService::class )->refresh( true );
			$this->settings()->flush();
			$this->assertSame( $expected, apply_filters( 'auto_update_plugin', 'wp', $item ), wp_json_encode( $updates ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		}

		$other = (object) array(
			'plugin'      => 'akismet/akismet.php',
			'new_version' => '9.0',
		);
		$this->assertSame( 'wp', apply_filters( 'auto_update_plugin', 'wp', $other ), 'Other plugins are never touched.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	/**
	 * Reports get the signed client as their transport only while connected; refusals keep
	 * the HTTP status for the sync's retry rules.
	 *
	 * @covers TC-CLD-029
	 */
	public function test_reports_transport_only_while_connected(): void {
		$this->assertNull( apply_filters( 'eorb_cloud_transport', null ) );
		$this->assertSame( array(), $this->cloud_requests() );

		$this->connect();
		$transport = apply_filters( 'eorb_cloud_transport', null );
		$this->assertInstanceOf( \EditorialOrbit\Modules\Analytics\Provider\CloudTransport::class, $transport );

		$this->cloud->routes['GET /v1/reports/rows'] = static fn( array $body, array $request ): array => array(
			200,
			array(
				'rows' => array( array( 'url' => 'https://lumen.test/a' ) ),
				'echo' => $request['query'],
			),
		);
		$out = $transport->get( '/v1/reports/rows', array( 'source' => 'ga4' ) );
		$this->assertSame( 'ga4', $out['echo']['source'] );
		$this->assertTrue( $this->cloud->requests_to( '/v1/reports/rows' )[0]['verified'] );

		$this->cloud->routes['GET /v1/reports/rows'] = static fn(): array => array( 403, MockCloud::error( 'eorb_cloud_service_off', 'Reports are off.', 403 ) );
		try {
			$transport->get( '/v1/reports/rows' );
			$this->fail( 'A refusal throws.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 403, $error->getCode() );
		}
	}

	/**
	 * A health request signed by a key.
	 *
	 * @param KeyPair $keys Keys.
	 */
	private function signed_health( KeyPair $keys ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', CloudController::HEALTH_ROUTE );
		foreach ( ( new Signer( $keys ) )->sign_request( 'GET', CloudController::HEALTH_ROUTE, array(), '' ) as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return $request;
	}

	/**
	 * Loopbacks answer 200 in the test.
	 *
	 * @param mixed  $pre  Pre.
	 * @param mixed  $args Args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public static function loopback_ok( $pre, $args, $url ) {
		unset( $args );
		if ( str_starts_with( (string) $url, home_url() ) || str_starts_with( (string) $url, site_url() ) ) {
			return array(
				'headers'  => array(),
				'body'     => '0',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		return $pre;
	}
}
