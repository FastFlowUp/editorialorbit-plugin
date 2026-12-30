<?php
/**
 * What's new, the signed health route and the check after an update (M8-T07, M8-T08, M8-T11).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Modules\Cloud\Admin\CloudAdmin;
use EditorialOrbit\Modules\Cloud\Announcements;
use EditorialOrbit\Modules\Cloud\UpdateHealth;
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

		// Nothing on the WordPress Dashboard (Guideline 11).
		$this->assertFalse( has_action( 'wp_dashboard_setup', array( $admin, 'dashboard_widget' ) ) );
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
	 * After WordPress updated the plugin, with Monitoring on: the health check runs and the report
	 * is sent signed. Nothing else about the update is touched.
	 *
	 * @covers TC-CLD-009
	 */
	public function test_check_after_an_update_reports_when_monitoring_is_on(): void {
		$this->connect();
		$updates = $this->container()->get( UpdateHealth::class );
		$updates->updated( null, self::update_of( UpdateHealth::basename() ) );
		$this->assertNotFalse( wp_next_scheduled( UpdateHealth::JOB ) );
		$this->assertSame( EORB_VERSION, $updates->state()['from'] );

		add_filter( 'pre_http_request', array( self::class, 'loopback_ok' ), 5, 3 );
		$updates->check();
		$updates->check(); // Once per update.
		remove_filter( 'pre_http_request', array( self::class, 'loopback_ok' ), 5 );

		$state = $updates->state();
		$this->assertIsArray( $state['health'] );
		$this->assertTrue( $state['reported'] );
		$reports = $this->cloud->requests_to( '/v1/monitoring/report' );
		$this->assertCount( 1, $reports );
		$this->assertTrue( $reports[0]['verified'] );
		$this->assertSame( 'update', $reports[0]['body']['health']['trigger'] );
		$this->assertArrayHasKey( 'checks', $reports[0]['body']['health'] );

		$shown = $this->rest( 'GET', '/cloud' )->get_data()['update'];
		$this->assertSame( array( 'from', 'to', 'updated_at', 'health' ), array_keys( $shown ) );
	}

	/**
	 * No check, option, job or request without Monitoring, or for another plugin's update.
	 *
	 * @covers TC-CLD-009
	 */
	public function test_no_check_after_an_update_without_monitoring(): void {
		$updates = $this->container()->get( UpdateHealth::class );
		$ours    = self::update_of( UpdateHealth::basename() );
		$this->assertNotFalse( has_action( 'upgrader_process_complete' ) );
		$updates->updated( null, $ours );
		$this->assertFalse( get_option( UpdateHealth::OPTION ), 'Not connected.' );

		$this->connect();
		$updates->updated( null, self::update_of( 'akismet/akismet.php' ) );
		$this->assertFalse( get_option( UpdateHealth::OPTION ), 'Another plugin.' );

		$this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'monitoring' => false ) ) );
		$this->settings()->flush();
		$updates->updated( null, $ours );
		$this->assertFalse( get_option( UpdateHealth::OPTION ), 'Monitoring off.' );
		$this->assertFalse( wp_next_scheduled( UpdateHealth::JOB ) );
		$this->assertSame( array(), $this->cloud->requests_to( '/v1/monitoring/report' ) );
	}

	/**
	 * WordPress alone decides about updates (Guideline 8): the plugin has no callback on the
	 * updater's hooks, no roll-back route, and ignores the update policy an older cloud still sends.
	 *
	 * @covers TC-CLD-009b
	 */
	public function test_never_touches_wordpress_updates(): void {
		$this->cloud->extra = array(
			'updates' => array(
				'policy'          => 'hold',
				'allowed_version' => '1.0.0',
			),
		);
		$this->connect();
		$this->container()->get( \EditorialOrbit\Modules\Cloud\CloudService::class )->refresh( true );
		$this->settings()->flush();
		$this->assertArrayNotHasKey( 'updates', $this->settings()->summary() );
		$this->assertArrayNotHasKey( 'updates', $this->rest( 'GET', '/cloud' )->get_data() );

		$item = (object) array(
			'plugin'      => UpdateHealth::basename(),
			'new_version' => '1.5.0',
		);
		$this->assertSame( 'wp', apply_filters( 'auto_update_plugin', 'wp', $item ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertSame( 404, $this->rest( 'POST', '/cloud/rollback' )->get_status() );

		foreach ( array( 'auto_update_plugin', 'pre_set_site_transient_update_plugins', 'site_transient_update_plugins', 'plugins_api', 'upgrader_pre_download', 'upgrader_package_options' ) as $hook ) {
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$file = \EditorialOrbit\Modules\FocusedAdmin\NoticeFilter::file_of( $entry['function'] );
					$this->assertStringNotContainsString( '/editorialorbit/src/', (string) $file, $hook );
				}
			}
		}
	}

	/**
	 * What WordPress passes after updating one plugin.
	 *
	 * @param string $plugin Plugin file.
	 * @return array{type: string, action: string, plugins: list<string>}
	 */
	private static function update_of( string $plugin ): array {
		return array(
			'type'    => 'plugin',
			'action'  => 'update',
			'plugins' => array( $plugin ),
		);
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
