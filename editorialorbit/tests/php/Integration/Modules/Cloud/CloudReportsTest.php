<?php
/**
 * Reports through EditorialOrbit Cloud on the site (M8-T20, EO-CLD-029).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Analytics\Sync\SyncService;
use EditorialOrbit\Modules\Analytics\Sync\SyncState;
use EditorialOrbit\Modules\Cloud\CloudReports;
use EditorialOrbit\Modules\Cloud\CloudServiceProvider;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Tests\Integration\Modules\Analytics\AnalyticsTestCase;

/**
 * The Analytics sync with its provider set to `cloud` reads the cloud's rolled-up rows through
 * signed requests (the mock cloud verifies every one); Google itself is never called.
 */
final class CloudReportsTest extends AnalyticsTestCase {

	/**
	 * The mock cloud.
	 *
	 * @var MockCloud
	 */
	private MockCloud $cloud;

	/**
	 * What `GET /v1/reports/google` answers.
	 *
	 * @var array<string, mixed>
	 */
	private array $answer = array(
		'connected'      => true,
		'status'         => 'connected',
		'google_email'   => 'ana@lumen.example',
		'ga4_property'   => 'properties/123',
		'gsc_site'       => null,
		'last_good_date' => '2026-10-29',
	);

	/**
	 * Set up: connected to the mock cloud, analytics from the cloud.
	 */
	public function set_up(): void {
		parent::set_up();
		CloudServiceProvider::uninstall();
		$this->container()->get( CloudSettings::class )->flush();
		$this->cloud = new MockCloud();
		$this->cloud->install();
		$this->cloud->routes['GET /v1/reports/google'] = fn(): array => array(
			200,
			array(
				'google'    => $this->answer,
				'available' => true,
			),
		);
		$this->cloud->routes['GET /v1/reports/rows']   = static function ( array $body, array $request ): array {
			$q    = $request['query'];
			$rows = array();
			if ( 'base' === $q['query'] ) {
				$rows[] = array(
					'url'                => 'https://lumen.example/hello-cloud/',
					'pageviews'          => 42,
					'users'              => 30,
					'engagement_seconds' => 600,
					'key_events'         => 2,
					'sessions'           => 33,
					'engaged_sessions'   => 20,
				);
			}
			return array(
				200,
				array(
					'rows'      => $rows,
					'quota_low' => false,
				),
			);
		};

		$this->sign_in( 'administrator' );
		$connect = $this->call( 'POST', '/cloud/connect', array( 'code' => MockCloud::code() ) );
		$this->assertSame( 200, $connect->get_status(), (string) wp_json_encode( $connect->get_data() ) );
		$this->container()->get( CloudSettings::class )->flush();
		$this->container()->get( AnalyticsSettings::class )->put(
			array(
				'provider'  => 'cloud',
				'hostnames' => array( 'lumen.example', 'www.lumen.example' ),
			)
		);
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$this->cloud->uninstall();
		CloudServiceProvider::uninstall();
		$this->container()->get( CloudSettings::class )->flush();
		parent::tear_down();
	}

	/**
	 * Mark earlier days done, so a run re-fetches only the last three days.
	 */
	private function earlier_days_done(): void {
		$state = $this->container()->get( SyncState::class );
		foreach ( array( '2026-10-24', '2026-10-25', '2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29', '2026-10-30' ) as $day ) {
			$state->mark_day( 'ga4', $day );
		}
	}

	/**
	 * With Reports on, the sync stores the cloud's rows per post; with Reports off it doesn't ask
	 * the cloud at all.
	 *
	 * @covers TC-CLD-029
	 */
	public function test_sync_reads_the_cloud_rows(): void {
		$post = $this->post( 'hello-cloud' );
		$this->assertSame( 200, $this->call( 'GET', '/cloud/reports' )->get_status() );
		$reports = $this->container()->get( CloudReports::class );
		$this->assertTrue( $reports->can_sync( 'ga4' ) );
		$this->assertFalse( $reports->can_sync( 'gsc' ), 'No Search Console site chosen at the cloud.' );

		$this->earlier_days_done();
		$this->container()->get( SyncService::class )->run_inline( 'ga4' );

		$asked = $this->cloud->requests_to( '/v1/reports/rows' );
		$this->assertNotEmpty( $asked );
		foreach ( $asked as $request ) {
			$this->assertTrue( $request['verified'], 'Every read is signed with the site key.' );
			$this->assertSame( 'ga4', $request['query']['source'] );
		}
		$this->assertContains( 'lumen.example', (array) $asked[0]['query']['hosts'] );
		$day = $this->container()->get( MetricsRepository::class )->day( 'ga4', '2026-10-30' );
		$row = array_values( array_filter( $day, static fn( array $r ): bool => (int) $r['post_id'] === $post ) );
		$this->assertCount( 1, $row );
		$this->assertSame( 42, (int) $row[0]['pageviews'] );
		$this->assertSame( array(), $this->google->requests, 'Google itself is never called.' );

		// Reports off for this site: the sync can't use the cloud and sends nothing.
		$this->call( 'PATCH', '/cloud/services', array( 'services' => array( 'reports' => false ) ) );
		$this->container()->get( CloudSettings::class )->flush();
		$before = count( $this->cloud->requests_to( '/v1/reports/rows' ) );
		$this->assertNull( apply_filters( 'eorb_cloud_transport', null ) );
		$this->assertNull( $this->container()->get( SyncService::class )->run_inline( 'ga4' ) );
		$this->assertCount( $before, $this->cloud->requests_to( '/v1/reports/rows' ) );
	}

	/**
	 * A day the cloud couldn't pull is retried later, not a reconnect: the cloud alerts after
	 * three days itself, and the screen shows the last good day.
	 *
	 * @covers TC-CLD-029b
	 */
	public function test_failed_pull_is_retried_and_shows_last_good_day(): void {
		$this->answer['status']                      = 'revoked';
		$this->answer['failures']                    = 3;
		$this->cloud->routes['GET /v1/reports/rows'] = static fn(): array => array( 503, MockCloud::error( 'eorb_reports_pull_failed', 'Google access for Reports was removed.', 503 ) );
		$status                                      = $this->call( 'GET', '/cloud/reports' );
		$this->assertSame( '2026-10-29', $status->get_data()['google']['last_good_date'] );
		$this->assertSame( 'revoked', $status->get_data()['google']['status'] );

		$this->earlier_days_done();
		$this->container()->get( SyncService::class )->run_inline( 'ga4' );
		$this->assertEmpty( $this->container()->get( SyncState::class )->all()['needs_reconnect'] ?? false, 'Not a reconnect on the site: one alert, from the cloud.' );
	}

	/**
	 * Connect Google through the cloud, choose the property, disconnect: administrators only;
	 * a start address from anywhere but the cloud is refused.
	 *
	 * @covers TC-CLD-029
	 */
	public function test_connect_choose_disconnect(): void {
		$this->cloud->routes['POST /v1/reports/google/connect'] = static fn( array $body ): array => array(
			201,
			array( 'url' => MockCloud::API . '/v1/oauth/start?t=' . rawurlencode( admin_url( 'admin.php?page=eorb-settings&tab=cloud' ) === (string) $body['return_url'] ? 'ok-token-1234567890' : 'bad' ) ),
		);
		$start = $this->call( 'POST', '/cloud/reports/connect' );
		$this->assertSame( 200, $start->get_status(), (string) wp_json_encode( $start->get_data() ) );
		$this->assertSame( MockCloud::API . '/v1/oauth/start?t=ok-token-1234567890', $start->get_data()['url'] );

		$this->cloud->routes['POST /v1/reports/google/connect'] = static fn(): array => array( 201, array( 'url' => 'https://evil.test/phish' ) );
		$this->assertSame( 'eorb_cloud_bad_answer', $this->call( 'POST', '/cloud/reports/connect' )->get_data()['code'] );

		$this->cloud->routes['PUT /v1/reports/google'] = function ( array $body ): array {
			$this->answer = array_merge( $this->answer, $body );
			return array( 200, array( 'google' => $this->answer ) );
		};
		$chosen                                        = $this->call( 'PUT', '/cloud/reports', array( 'gsc_site' => 'sc-domain:lumen.example' ) );
		$this->assertSame( 'sc-domain:lumen.example', $chosen->get_data()['google']['gsc_site'] );
		$this->assertTrue( $this->container()->get( CloudReports::class )->can_sync( 'gsc' ) );

		$this->cloud->routes['DELETE /v1/reports/google'] = static fn(): array => array( 200, array( 'google' => array( 'connected' => false ) ) );
		$this->call( 'DELETE', '/cloud/reports' );
		$this->assertFalse( $this->container()->get( CloudReports::class )->can_sync( 'ga4' ) );

		$this->sign_in( 'editor' );
		$this->assertSame( 403, $this->call( 'GET', '/cloud/reports' )->get_status() );
	}
}
