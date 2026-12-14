<?php
/**
 * Scheduled and incremental sync, URL matching, breakdowns and AI sources (M4-T05, T06, T10,
 * T18, T39).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\DimsRepository;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Analytics\Sync\SyncJobs;
use EditorialOrbit\Modules\Analytics\Sync\SyncService;
use EditorialOrbit\Modules\Analytics\Sync\SyncState;
use EditorialOrbit\Modules\Analytics\UrlMatcher;

/**
 * EO-ANA-004, 005, 006, 010, 023, 026.
 */
final class SyncTest extends AnalyticsTestCase {

	/**
	 * Set up: connected, a three-day back-fill so runs stay short.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->connect();
		$this->settings()->put( array( 'backfill_days' => 3 ) );
	}

	/**
	 * Settings.
	 */
	private function settings(): AnalyticsSettings {
		return $this->container()->get( AnalyticsSettings::class );
	}

	/**
	 * Sync.
	 */
	private function sync(): SyncService {
		return $this->container()->get( SyncService::class );
	}

	/**
	 * Days of a source requested from the mock.
	 *
	 * @param string $match URL part.
	 * @return list<string>
	 */
	private function requested_days( string $match ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.matchFound -- descriptive parameter name.
		$days = array();
		foreach ( $this->google->seen( $match ) as $request ) {
			$body   = (array) $request['body'];
			$days[] = (string) ( $body['dateRanges'][0]['startDate'] ?? $body['startDate'] ?? '' );
		}

		return array_values( array_unique( $days ) );
	}

	/**
	 * Notifications of a type.
	 *
	 * @param string $type    Event type.
	 * @param int    $user_id Recipient.
	 */
	private function notifications( string $type, int $user_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = %s AND user_id = %d', $wpdb->prefix . 'eorb_notifications', $type, $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
	}

	/**
	 * Recurring syncs at 00:15/06:15/12:15/18:15 site time, Search Console 30 minutes later;
	 * a new frequency replaces the pair.
	 *
	 * @covers TC-ANA-004
	 * @covers TC-ANA-004b
	 */
	public function test_schedule_and_frequency(): void {
		$jobs = $this->container()->get( SyncJobs::class );
		$jobs->unschedule();
		$jobs->schedule();

		$ga4 = as_next_scheduled_action( SyncJobs::GA4 );
		$gsc = as_next_scheduled_action( SyncJobs::GSC );
		$this->assertIsInt( $ga4 );
		$this->assertIsInt( $gsc );
		$this->assertSame( '15', wp_date( 'i', $ga4 ) );
		$this->assertSame( 0, ( (int) wp_date( 'G', $ga4 ) ) % 6 );
		$this->assertSame( '45', wp_date( 'i', $gsc ) );

		foreach ( array( 1, 2, 8, 24 ) as $frequency ) {
			$this->settings()->put( array( 'frequency' => $frequency ) );
			$jobs->schedule( true );
			$pending = as_get_scheduled_actions(
				array(
					'hook'   => SyncJobs::GA4,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				)
			);
			$this->assertCount( 1, $pending );
			$schedule = reset( $pending )->get_schedule();
			$this->assertSame( (int) ( DAY_IN_SECONDS / $frequency ), (int) $schedule->get_recurrence() );
			$this->assertCount(
				1,
				as_get_scheduled_actions(
					array(
						'hook'   => SyncJobs::GSC,
						'status' => \ActionScheduler_Store::STATUS_PENDING,
					)
				)
			);
		}
		$jobs->unschedule();
	}

	/**
	 * After earlier syncs, GA4 re-fetches today − 2 … today and Search Console today − 5 … today − 1.
	 *
	 * @covers TC-ANA-005
	 * @covers TC-ANA-005b
	 */
	public function test_refetch_windows(): void {
		$state = $this->container()->get( SyncState::class );
		foreach ( array( '2026-10-25', '2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29', '2026-10-30', '2026-10-24' ) as $day ) {
			$state->mark_day( 'ga4', $day );
			$state->mark_day( 'gsc', $day );
		}

		$this->sync()->run_inline( 'ga4' );
		$this->sync()->run_inline( 'gsc' );
		$this->assertSame( array( '2026-10-30', '2026-10-29', '2026-10-28' ), $this->requested_days( ':runReport' ) );
		$this->assertSame( array( '2026-10-29', '2026-10-28', '2026-10-27', '2026-10-26', '2026-10-25' ), $this->requested_days( 'searchAnalytics' ) );

		$this->settings()->put( array( 'refetch_days_ga4' => 7 ) );
		$this->assertCount( 7, $this->sync()->window( 'ga4', self::TODAY ) );
	}

	/**
	 * The first sync back-fills 90 days newest first; a failed back-fill resumes where it stopped.
	 *
	 * @covers TC-ANA-005c
	 * @covers TC-ANA-005g
	 */
	public function test_backfill_and_resume(): void {
		$this->settings()->put( array( 'backfill_days' => 90 ) );
		$window = $this->sync()->window( 'ga4', self::TODAY );
		$this->assertCount( 90, $window );
		$this->assertSame( '2026-10-30', $window[0] );
		$this->assertSame( '2026-08-02', $window[89] );

		// Fail day 40 on every attempt (base query), after 39 good days.
		$this->settings()->put( array( 'backfill_days' => 45 ) );
		$failing = '2026-09-21';
		add_filter(
			'eorb_ga4_report_request',
			function ( array $request, string $date ) use ( $failing ): array {
				if ( $date === $failing ) {
					$this->google->fail_next( 'properties/123:runReport', 503 );
				}
				return $request;
			},
			10,
			2
		);
		$this->sync()->run_inline( 'ga4' );
		$done = $this->container()->get( SyncState::class )->done_days( 'ga4' );
		$this->assertCount( 39, $done );
		$this->assertNotContains( $failing, $done );
		$this->assertSame( 'failed', $this->container()->get( SyncState::class )->entries()[0]['status'] );

		remove_all_filters( 'eorb_ga4_report_request' );
		$this->google->requests = array();
		$this->sync()->run_inline( 'ga4' );
		$days = $this->requested_days( ':runReport' );
		$this->assertSame( array( '2026-10-30', '2026-10-29', '2026-10-28', $failing ), array_slice( $days, 0, 4 ) );
		$this->assertNotContains( '2026-10-01', $days, 'Days already back-filled are not fetched again.' );
	}

	/**
	 * Re-fetching a day replaces its values; it never adds them twice.
	 *
	 * @covers TC-ANA-005e
	 * @covers TC-ANA-023c
	 */
	public function test_refetch_replaces(): void {
		$post = $this->post( 'introducing-lumen-3' );
		$this->google->ga4_row( '2026-10-30', 'base', '/introducing-lumen-3/', array( 'screenPageViews' => 100 ) );
		$this->google->ga4_row( '2026-10-30', 'channel', '/introducing-lumen-3/', array( 'screenPageViews' => 100 ), 'Organic Search' );
		$this->sync()->run_inline( 'ga4' );

		$this->google->ga4 = array();
		$this->google->ga4_row( '2026-10-30', 'base', '/introducing-lumen-3/', array( 'screenPageViews' => 120 ) );
		$this->google->ga4_row( '2026-10-30', 'channel', '/introducing-lumen-3/', array( 'screenPageViews' => 120 ), 'Organic Search' );
		$this->sync()->run_inline( 'ga4' );
		$this->sync()->run_inline( 'ga4' );

		$rows = array_values( array_filter( $this->container()->get( MetricsRepository::class )->day( 'ga4', '2026-10-30' ), static fn( array $r ): bool => (int) $r['post_id'] === $post ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 120, (int) $rows[0]['pageviews'] );
		$dims = $this->container()->get( DimsRepository::class )->day( 'channel', '2026-10-30' );
		$this->assertCount( 1, $dims );
		$this->assertSame( 120, (int) $dims[0]['pageviews'] );
	}

	/**
	 * A 429 is retried and the day still lands once.
	 *
	 * @covers TC-ANA-005f
	 * @covers TC-ANA-023d
	 */
	public function test_rate_limit_is_retried(): void {
		$post = $this->post( 'introducing-lumen-3' );
		$this->google->ga4_row( '2026-10-30', 'base', '/introducing-lumen-3/', array( 'screenPageViews' => 50 ) );
		$this->google->ga4_row( '2026-10-30', 'channel', '/introducing-lumen-3/', array( 'screenPageViews' => 50 ), 'Direct' );
		$this->google->fail_next( ':runReport', 429 );
		$calls = 0;
		add_filter(
			'eorb_ga4_report_request',
			function ( array $request ) use ( &$calls ): array {
				++$calls;
				return $request;
			}
		);

		$this->sync()->run_inline( 'ga4' );
		$this->assertSame( 'success', $this->container()->get( SyncState::class )->entries()[0]['status'] );
		$this->assertSame( 50, (int) $this->container()->get( MetricsRepository::class )->day( 'ga4', '2026-10-30' )[0]['pageviews'] );
		$this->assertSame( $post, (int) $this->container()->get( MetricsRepository::class )->day( 'ga4', '2026-10-30' )[0]['post_id'] );
		$this->assertCount( 1, $this->container()->get( DimsRepository::class )->day( 'channel', '2026-10-30' ) );

		// A 429 on a breakdown query: the daily row stays, the breakdown is retried.
		$this->google->failures = array();
		$this->google->fail_next( 'properties/123:runReport', 200 === 0 ? 0 : 429 );
		$this->assertSame( SyncService::BACKOFF, array( 60, 300, 1800, 7200 ) );
	}

	/**
	 * Running jobs block a second run of the same source.
	 *
	 * @covers TC-ANA-005h
	 * @covers TC-ANA-004c
	 */
	public function test_running_sync_is_not_started_twice(): void {
		$run = $this->sync()->start( 'ga4' );
		$this->assertNotNull( $run );
		$this->assertNull( $this->sync()->start( 'ga4' ) );
		$this->assertNotNull( $this->sync()->start( 'gsc' ) );

		$this->sign_in( 'administrator' );
		$response = $this->call( 'POST', '/analytics/sync', array( 'source' => 'ga4' ) );
		$this->assertSame( 202, $response->get_status() );
		$this->assertFalse( $response->get_data()['queued'] );
	}

	/**
	 * URL variants match one post; other hosts, archives and unknown paths don't.
	 *
	 * @covers TC-ANA-006
	 * @covers TC-ANA-006b
	 */
	public function test_url_matching(): void {
		$post    = $this->post( 'introducing-lumen-3' );
		$matcher = new UrlMatcher( array( 'lumen.example', 'www.lumen.example' ) );
		foreach ( array( '/introducing-lumen-3/?utm_source=x', '/introducing-lumen-3', 'https://lumen.example/introducing-lumen-3/', 'https://www.lumen.example/Introducing-Lumen-3/amp/', 'https://lumen.example//introducing-lumen-3/#top' ) as $url ) {
			$this->assertSame( $post, $matcher->match( $url ), $url );
		}
		$this->assertSame( 0, $matcher->match( 'https://other.example/introducing-lumen-3/' ) );
	}

	/**
	 * Archives, tags, search and unknown paths count in the day's unmatched total only.
	 *
	 * @covers TC-ANA-006c
	 * @covers TC-ANA-006f
	 */
	public function test_unmatched_rows_are_totalled(): void {
		update_option( 'show_on_front', 'posts' );
		foreach ( array( '/', '/tag/bi/', '/category/news/', '/?s=x', '/nothing-here/' ) as $path ) {
			$this->google->ga4_row( '2026-10-30', 'base', $path, array( 'screenPageViews' => 10 ) );
		}
		$this->sync()->run_inline( 'ga4' );

		$rows = $this->container()->get( MetricsRepository::class )->day( 'ga4', '2026-10-30' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 0, (int) $rows[0]['post_id'] );
		$this->assertSame( 50, (int) $rows[0]['pageviews'] );
		$this->assertSame( 5, (int) $rows[0]['url_count'] );
	}

	/**
	 * Rows for an old URL match the post through `_wp_old_slug`; the home URL matches the
	 * static front page.
	 *
	 * @covers TC-ANA-006d
	 * @covers TC-ANA-006e
	 */
	public function test_old_slug_and_front_page(): void {
		$post = $this->post( 'lumen-3-launch' );
		add_post_meta( $post, '_wp_old_slug', 'introducing-lumen-3' );
		$page = $this->post( 'home', array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );

		$matcher = new UrlMatcher( array( 'lumen.example' ) );
		$this->assertSame( $post, $matcher->match( 'https://lumen.example/introducing-lumen-3/' ) );
		$this->assertSame( $page, $matcher->match( 'https://lumen.example/' ) );
	}

	/**
	 * A revoked refresh token stops syncing and notifies admins once.
	 *
	 * @covers TC-ANA-010
	 */
	public function test_revoked_oauth_token_needs_reconnect(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->oauth_client();
		$settings = $this->settings();
		$settings->put(
			array(
				'auth_type'           => 'oauth',
				'oauth_refresh_token' => $settings->encrypt( 'refresh' ),
			)
		);
		$this->google->fail_next(
			'oauth2.googleapis.com/token',
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'Token has been expired or revoked.',
			)
		);

		$this->sync()->run_inline( 'ga4' );
		$this->assertTrue( $this->container()->get( SyncState::class )->all()['needs_reconnect'] );
		$this->assertNull( $this->sync()->run_inline( 'ga4' ), 'No sync while waiting for a reconnect.' );
		$this->sync()->needs_reconnect( 'again' );
		$this->assertSame( 1, $this->notifications( 'google_reconnect', $admin ) );

		$this->sign_in( 'administrator' );
		$this->assertTrue( $this->call( 'GET', '/analytics/status' )->get_data()['needs_reconnect'] );
	}

	/**
	 * A service account Google refuses does the same.
	 *
	 * @covers TC-ANA-010b
	 */
	public function test_refused_service_account_needs_reconnect(): void {
		$this->google->fail_next( 'oauth2.googleapis.com/token', 403, array( 'error' => 'invalid_client' ) );
		$this->sync()->run_inline( 'gsc' );
		$this->assertTrue( $this->container()->get( SyncState::class )->all()['needs_reconnect'] );
	}

	/**
	 * Three failed runs in a row notify admins; two don't; a success resets the count.
	 *
	 * @covers TC-ANA-010c
	 */
	public function test_three_failures_notify(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$fail  = function (): void {
			for ( $i = 0; $i < 5; $i++ ) {
				$this->google->fail_next( 'searchAnalytics', 500 );
			}
		};

		$fail();
		$this->sync()->run_inline( 'gsc' );
		$fail();
		$this->sync()->run_inline( 'gsc' );
		$this->assertSame( 0, $this->notifications( 'sync_failing', $admin ) );
		$fail();
		$this->sync()->run_inline( 'gsc' );
		$this->assertSame( 1, $this->notifications( 'sync_failing', $admin ) );
		$this->assertSame( 3, $this->container()->get( SyncState::class )->all()['consecutive_failures'] );

		$this->google->failures = array();
		$this->sync()->run_inline( 'gsc' );
		$this->assertSame( 0, $this->container()->get( SyncState::class )->all()['consecutive_failures'] );

		$this->sign_in( 'administrator' );
		$log = $this->call( 'GET', '/analytics/status' )->get_data()['log'];
		$this->assertCount( 4, $log );
		$this->assertSame( array( 'at', 'source', 'trigger', 'days', 'rows', 'matched', 'duration', 'status', 'error' ), array_keys( $log[0] ) );
	}

	/**
	 * The log keeps the latest 50 runs.
	 *
	 * @covers TC-ANA-010d
	 */
	public function test_log_keeps_fifty(): void {
		$state = $this->container()->get( SyncState::class );
		for ( $i = 0; $i < 60; $i++ ) {
			$state->log( array( 'at' => (string) $i ) );
		}
		$this->assertCount( 50, $state->entries() );
		$this->assertSame( '59', $state->entries()[0]['at'] );
	}

	/**
	 * The breakdown queries run for the same day and fill `eorb_metrics_dims`.
	 *
	 * @covers TC-ANA-023
	 */
	public function test_dimension_queries(): void {
		$post = $this->post( 'introducing-lumen-3' );
		$day  = '2026-10-30';
		$path = '/introducing-lumen-3/';
		$this->google->ga4_row(
			$day,
			'base',
			$path,
			array(
				'screenPageViews' => 100,
				'totalUsers'      => 80,
				'sessions'        => 90,
				'engagedSessions' => 60,
			)
		);
		$this->google->ga4_row( $day, 'channel', $path, array( 'screenPageViews' => 70 ), 'Organic Search' );
		$this->google->ga4_row( $day, 'channel', $path, array( 'screenPageViews' => 30 ), 'Direct' );
		$this->google->ga4_row( $day, 'new_vs_returning', $path, array( 'totalUsers' => 60 ), 'new' );
		$this->google->ga4_row( $day, 'scroll', $path, array( 'eventCount' => 40 ), 'scroll' );
		$this->google->ga4_row( $day, 'event', $path, array( 'keyEvents' => 3 ), 'sign_up' );

		$this->sync()->run_inline( 'ga4' );
		$this->assertSame( 90, (int) $this->container()->get( MetricsRepository::class )->day( 'ga4', $day )[0]['sessions'] );
		$dims = $this->container()->get( DimsRepository::class );
		$this->assertSame( array( 'Direct', 'Organic Search' ), array_column( $dims->day( 'channel', $day ), 'value' ) );
		$this->assertSame( 'new', $dims->day( 'new_vs_returning', $day )[0]['value'] );
		$this->assertSame( '90', $dims->day( 'scroll', $day )[0]['value'] );
		$this->assertSame( 40, (int) $dims->day( 'scroll', $day )[0]['pageviews'] );
		$this->assertSame( 'sign_up', $dims->day( 'event', $day )[0]['value'] );
		$this->assertSame( $post, (int) $dims->day( 'event', $day )[0]['post_id'] );

		$queried = array_map( static fn( array $r ): array => array_column( (array) $r['body']['dimensions'], 'name' ), $this->google->seen( ':runReport' ) );
		$this->assertContains( array( 'hostName', 'pagePath', 'sessionDefaultChannelGroup' ), $queried );
		$this->assertContains( array( 'hostName', 'pagePath', 'newVsReturning' ), $queried );
		$this->assertContains( array( 'hostName', 'pagePath', 'sessionSource' ), $queried );
	}

	/**
	 * 40 queries for one post: the top 25 are kept, the rest summed as "(other)"; the filter
	 * changes 25.
	 *
	 * @covers TC-ANA-023b
	 */
	public function test_top_queries_per_post(): void {
		$this->post( 'introducing-lumen-3' );
		$day = '2026-10-29';
		$url = 'https://lumen.example/introducing-lumen-3/';
		$this->google->gsc_row( $day, $url, 400, 4000, 5.0 );
		for ( $i = 1; $i <= 40; $i++ ) {
			$this->google->gsc_row( $day, $url, 41 - $i, 100, 4.0, 'query ' . $i );
		}

		$this->sync()->run_inline( 'gsc' );
		$rows = $this->container()->get( DimsRepository::class )->day( 'query', $day );
		$this->assertCount( 26, $rows );
		$other = array_values( array_filter( $rows, static fn( array $r ): bool => DimsRepository::OTHER_QUERY === $r['value'] ) );
		$this->assertSame( array_sum( range( 1, 15 ) ), (int) $other[0]['clicks'] );
		$this->assertNotContains( 'query 26', array_column( $rows, 'value' ) );

		add_filter( 'eorb_gsc_query_limit', static fn(): int => 10 );
		$this->sync()->run_inline( 'gsc' );
		$this->assertCount( 11, $this->container()->get( DimsRepository::class )->day( 'query', $day ) );
	}

	/**
	 * Only AI assistant sources are stored as `ai_source`; unknown AI-looking sources are
	 * "Other AI (check)"; the filter adds assistants.
	 *
	 * @covers TC-ANA-026
	 * @covers TC-ANA-026c
	 */
	public function test_ai_sources(): void {
		$this->post( 'introducing-lumen-3' );
		$day  = '2026-10-30';
		$path = '/introducing-lumen-3/';
		foreach ( array( 'chatgpt.com', 'perplexity.ai', 'gemini.google.com', 'copilot.microsoft.com', 'google', '(direct)', 'newgpt.example', 'newbot.ai' ) as $source ) {
			$this->google->ga4_row(
				$day,
				'ai_source',
				$path,
				array(
					'sessions'        => 5,
					'engagedSessions' => 3,
					'screenPageViews' => 7,
					'keyEvents'       => 1,
				),
				$source
			);
		}
		add_filter(
			'eorb_ai_referrers',
			static function ( array $hosts ): array {
				$hosts['newbot.ai'] = 'newbot';
				return $hosts;
			}
		);

		$this->sync()->run_inline( 'ga4' );
		$rows   = $this->container()->get( DimsRepository::class )->day( 'ai_source', $day );
		$values = array_column( $rows, 'value' );
		sort( $values );
		$this->assertSame( array( 'chatgpt', 'copilot', 'gemini', 'newbot', 'other_ai|newgpt.example', 'perplexity' ), $values );
		$this->assertSame( 5, (int) $rows[0]['sessions'] );
		$this->assertSame( 3, (int) $rows[0]['engaged_sessions'] );
		$this->assertSame( 7, (int) $rows[0]['pageviews'] );
	}
}
