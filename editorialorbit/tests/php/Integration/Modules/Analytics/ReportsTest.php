<?php
/**
 * Google reports read from stored metrics (M4-T19…T24, T27, T40, T08).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\DimsRepository;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

/**
 * EO-ANA-008, 011, 012, 013, 014, 017, 019, 020, 022, 026.
 */
final class ReportsTest extends AnalyticsTestCase {

	/**
	 * Metrics for a post on a day.
	 *
	 * @param int                  $post   Post (0 = unmatched).
	 * @param string               $date   Day.
	 * @param array<string, mixed> $values Metric values.
	 * @param string               $source Source.
	 */
	private function metrics( int $post, string $date, array $values, string $source = 'ga4' ): void {
		$repo = $this->container()->get( MetricsRepository::class );
		$rows = array();
		foreach ( $repo->day( $source, $date ) as $row ) {
			$rows[ (int) $row['post_id'] ] = array_merge(
				MetricsRepository::zero(),
				array_intersect_key( array_map( 'floatval', $row ), MetricsRepository::zero() ),
				array( 'position_weight' => (float) $row['position_weight'] )
			);
		}
		$rows[ $post ] = array_merge( MetricsRepository::zero(), $values );
		$repo->replace_day( $source, $date, $rows );
	}

	/**
	 * Breakdown rows for a dimension and day.
	 *
	 * @param string                                          $dimension Dimension.
	 * @param string                                          $date      Day.
	 * @param array<int, array<string, array<string, mixed>>> $rows   Post => value => metrics.
	 * @param string                                          $source    Source.
	 */
	private function dims( string $dimension, string $date, array $rows, string $source = 'ga4' ): void {
		$full = array();
		foreach ( $rows as $post => $values ) {
			foreach ( $values as $value => $m ) {
				$full[ $post ][ $value ] = array_merge( MetricsRepository::zero(), $m );
			}
		}
		$this->container()->get( DimsRepository::class )->replace_day( $source, $date, $dimension, $full );
	}

	/**
	 * Overview KPIs, channel split and top content match hand-computed values; the comparison
	 * is the 28 days before.
	 *
	 * @covers TC-ANA-011b
	 * @covers TC-ANA-019
	 */
	public function test_overview(): void {
		$a = $this->post( 'introducing-lumen-3' );
		$b = $this->post( 'pricing-guide' );
		$this->metrics(
			$a,
			'2026-10-20',
			array(
				'pageviews'          => 300,
				'users'              => 200,
				'engagement_seconds' => 4000,
				'sessions'           => 250,
				'engaged_sessions'   => 150,
				'key_events'         => 4,
			)
		);
		$this->metrics(
			$b,
			'2026-10-21',
			array(
				'pageviews'          => 100,
				'users'              => 50,
				'engagement_seconds' => 1000,
				'sessions'           => 50,
				'engaged_sessions'   => 50,
			)
		);
		$this->metrics(
			0,
			'2026-10-21',
			array(
				'pageviews' => 40,
				'users'     => 30,
			)
		);
		$this->metrics(
			$a,
			'2026-10-22',
			array(
				'clicks'          => 30,
				'impressions'     => 600,
				'position_weight' => 2400,
			),
			'gsc'
		);
		$this->metrics(
			$a,
			'2026-09-25',
			array(
				'pageviews'        => 200,
				'users'            => 100,
				'sessions'         => 100,
				'engaged_sessions' => 50,
			)
		);
		$this->dims(
			'channel',
			'2026-10-20',
			array(
				$a => array(
					'Organic Search' => array(
						'sessions'  => 150,
						'pageviews' => 180,
					),
					'Direct'         => array(
						'sessions'  => 50,
						'pageviews' => 60,
					),
				),
			)
		);

		$this->sign_in( 'editor' );
		$data = $this->call( 'GET', '/reports/overview' )->get_data();
		$kpis = $data['kpis'];
		$this->assertSame( 440, $kpis['pageviews']['value'] );
		$this->assertSame( 200, $kpis['pageviews']['previous'] );
		$this->assertSame( 120.0, $kpis['pageviews']['delta']['pct'] );
		$this->assertSame( 280, $kpis['users']['value'] );
		$this->assertSame( 0.6667, $kpis['engagement_rate']['value'] );
		$this->assertSame( 30, $kpis['clicks']['value'] );
		$this->assertSame( '2026-10-03', $data['range']['from'] );
		$this->assertSame( '2026-09-05', $data['compare']['from'] );
		$this->assertSame( array( 'Organic Search', 'Direct' ), array_column( $data['channels'], 'channel' ) );
		$this->assertSame( 0.75, $data['channels'][0]['share'] );
		$this->assertSame( array( $a, $b ), array_column( $data['top_content'], 'post_id' ) );
		$this->assertCount( 28, $data['top_content'][0]['sparkline'] );
		$this->assertCount( 28, $data['trend'] );
	}

	/**
	 * "Same period last year" compares the same dates a year earlier.
	 *
	 * @covers TC-ANA-019c
	 */
	public function test_compare_last_year(): void {
		$this->sign_in( 'editor' );
		$data = $this->call(
			'GET',
			'/reports/overview',
			array(
				'from'    => '2026-10-01',
				'to'      => '2026-10-28',
				'compare' => 'last_year',
			)
		)->get_data();
		$this->assertSame(
			array(
				'mode' => 'last_year',
				'from' => '2025-10-01',
				'to'   => '2025-10-28',
			),
			$data['compare']
		);
	}

	/**
	 * Sorting is an allow-list; posts a reader can't read are left out of rows and totals.
	 *
	 * @covers TC-ANA-008b
	 * @covers TC-ANA-008c
	 */
	public function test_content_allow_list_and_read_access(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$public  = $this->post( 'public-post' );
		$private = $this->post(
			'private-post',
			array(
				'post_status' => 'private',
				'post_author' => $admin,
			)
		);
		$this->metrics( $public, '2026-10-20', array( 'pageviews' => 10 ) );
		$this->metrics( $private, '2026-10-20', array( 'pageviews' => 99 ) );

		$this->sign_in( 'author' );
		$this->assertSame( 400, $this->call( 'GET', '/reports/content', array( 'orderby' => 'foo' ) )->get_status() );
		$data = $this->call( 'GET', '/reports/content', array( 'group_by' => 'post' ) )->get_data();
		$this->assertSame( array( $public ), array_column( $data['rows'], 'group_id' ) );
		$this->assertSame( 10, $data['totals']['pageviews']['value'] );

		wp_set_current_user( $admin );
		$this->assertCount( 2, $this->call( 'GET', '/reports/content', array( 'group_by' => 'post' ) )->get_data()['rows'] );
	}

	/**
	 * The task page gets `metrics` (last 28 days against the previous 28).
	 *
	 * @covers TC-ANA-008e
	 * @covers TC-ANA-008k
	 */
	public function test_task_summary(): void {
		$post = $this->post( 'introducing-lumen-3' );
		$task = $this->container()->get( TaskRepository::class )->insert(
			array(
				'title'      => 'Introducing Lumen 3.0',
				'post_id'    => $post,
				'status'     => 'published',
				'created_by' => 1,
			)
		);
		$this->metrics( $post, '2026-10-20', array( 'pageviews' => 70 ) );
		$this->metrics( $post, '2026-09-20', array( 'pageviews' => 35 ) );

		$this->sign_in( 'administrator' );
		$data = $this->call( 'GET', '/tasks/' . $task )->get_data();
		$this->assertSame( 70, $data['metrics']['kpis']['pageviews']['value'] );
		$this->assertSame( 35, $data['metrics']['kpis']['pageviews']['previous'] );
		$this->assertStringContainsString( 'tab=post&post_id=' . $post, $data['metrics']['url'] );
		$this->assertCount( 28, $data['metrics']['trend'] );
		$this->assertSame( 70, array_sum( array_column( $data['metrics']['trend'], 'pageviews' ) ) );
		$this->assertTrue( $data['metrics']['has_data'] );
		$this->assertSame( $data['metrics']['range']['from'], gmdate( 'Y-m-d', strtotime( $data['metrics']['compare']['to'] . ' +1 day' ) ) );
	}

	/**
	 * Post analytics: per-site URLs add up to the total; private posts are 404 for others.
	 *
	 * @covers TC-ANA-012b
	 * @covers TC-ANA-012c
	 * @covers TC-ANA-026d
	 */
	public function test_post_analytics(): void {
		$post = $this->post( 'introducing-lumen-3' );
		$this->metrics(
			$post,
			'2026-10-20',
			array(
				'pageviews' => 100,
				'users'     => 60,
			)
		);
		$this->dims(
			'host',
			'2026-10-20',
			array(
				$post => array(
					'lumen.example'      => array( 'pageviews' => 70 ),
					'emea.lumen.example' => array( 'pageviews' => 30 ),
				),
			)
		);
		$this->dims( 'scroll', '2026-10-20', array( $post => array( '90' => array( 'pageviews' => 40 ) ) ) );
		$this->dims( 'ai_source', '2026-10-20', array( $post => array( 'chatgpt' => array( 'sessions' => 4 ) ) ) );

		$this->sign_in( 'editor' );
		$data = $this->call( 'GET', '/reports/posts/' . $post )->get_data();
		$this->assertSame( 100, array_sum( array_column( $data['by_site'], 'pageviews' ) ) );
		$this->assertCount( 2, $data['by_site'] );
		$this->assertSame( 0.4, $data['scroll_90_rate'] );
		$this->assertSame( 4, $data['ai_assistants']['visits'] );
		$this->assertSame( 'ChatGPT', $data['ai_assistants']['assistants'][0]['label'] );

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$private = $this->post(
			'secret',
			array(
				'post_status' => 'private',
				'post_author' => $admin,
			)
		);
		$this->sign_in( 'author' );
		$this->assertSame( 404, $this->call( 'GET', '/reports/posts/' . $private )->get_status() );
	}

	/**
	 * Search: days Search Console hasn't reported are "not yet available"; a query lists the
	 * posts that ranked for it.
	 *
	 * @covers TC-ANA-013b
	 * @covers TC-ANA-013c
	 */
	public function test_search(): void {
		$posts   = array( $this->post( 'one' ), $this->post( 'two' ), $this->post( 'three' ) );
		$queries = array();
		foreach ( $posts as $i => $post ) {
			$this->metrics(
				$post,
				'2026-10-26',
				array(
					'clicks'          => 10 + $i,
					'impressions'     => 100,
					'position_weight' => 300,
				),
				'gsc'
			);
			$queries[ $post ] = array(
				'lumen pricing' => array(
					'clicks'          => 5,
					'impressions'     => 50,
					'position_weight' => 100,
				),
			);
		}
		$this->dims( 'query', '2026-10-26', $queries, 'gsc' );

		$this->sign_in( 'editor' );
		$data = $this->call( 'GET', '/reports/search' )->get_data();
		$this->assertSame( array( '2026-10-28', '2026-10-29', '2026-10-30' ), $data['unavailable_days'] );
		$last = end( $data['trend'] );
		$this->assertNull( $last['clicks'] );
		$this->assertSame( 33, $data['kpis']['clicks']['value'] );
		$this->assertSame( 3.0, $data['kpis']['position']['value'] );
		$this->assertSame( 'lumen pricing', $data['top_queries'][0]['query'] );

		$this->assertCount( 3, $this->call( 'GET', '/reports/search/queries', array( 'query' => 'lumen pricing' ) )->get_data() );
		$this->assertSame( 400, $this->call( 'GET', '/reports/search/queries' )->get_status() );
	}

	/**
	 * One card per goal; hidden goals are left out and renamed ones show their name.
	 *
	 * @covers TC-ANA-014
	 * @covers TC-ANA-014b
	 * @covers TC-ANA-014c
	 */
	public function test_conversions(): void {
		$post = $this->post( 'introducing-lumen-3' );
		$this->metrics( $post, '2026-10-20', array( 'pageviews' => 200 ) );
		$this->dims(
			'event',
			'2026-10-20',
			array(
				$post => array(
					'sign_up'       => array( 'key_events' => 10 ),
					'file_download' => array( 'key_events' => 5 ),
					'demo_request'  => array( 'key_events' => 2 ),
				),
			)
		);
		$this->container()->get( AnalyticsSettings::class )->put(
			array(
				'events' => array(
					'file_download' => array(
						'label'  => '',
						'hidden' => true,
					),
					'demo_request'  => array(
						'label'  => 'Demo requests',
						'hidden' => false,
					),
				),
			)
		);

		$this->sign_in( 'editor' );
		$events = $this->call( 'GET', '/reports/conversions' )->get_data()['events'];
		$this->assertSame( array( 'sign_up', 'demo_request' ), array_column( $events, 'event_name' ) );
		$this->assertSame( 'Demo requests', $events[1]['label'] );
		$this->assertSame( 0.05, $events[0]['top_posts'][0]['rate'] );
		$this->assertCount( 28, $events[0]['sparkline'] );
	}

	/**
	 * Attention time is engagement seconds per user.
	 *
	 * @covers TC-ANA-020b
	 */
	public function test_audience_attention_time(): void {
		$post = $this->post( 'introducing-lumen-3' );
		$this->metrics(
			$post,
			'2026-10-20',
			array(
				'pageviews'          => 80,
				'users'              => 60,
				'engagement_seconds' => 3600,
			)
		);
		$this->dims(
			'new_vs_returning',
			'2026-10-20',
			array(
				$post => array(
					'new'       => array( 'users' => 45 ),
					'returning' => array( 'users' => 15 ),
				),
			)
		);
		$this->sign_in( 'editor' );
		$data = $this->call( 'GET', '/reports/audience' )->get_data();
		$this->assertSame( 60, $data['avg_attention_seconds'] );
		$this->assertSame( 45, $data['new_vs_returning']['new'] );
		$this->assertSame( 0.75, $data['new_vs_returning']['share'] );
		$this->assertSame( array( 'post_id', 'title', 'url', 'type', 'published_at', 'task', 'pageviews', 'users', 'pageviews_per_user', 'attention_seconds', 'engagement_rate', 'key_events' ), array_keys( $data['articles'][0] ) );
	}

	/**
	 * A campaign's report rolls up sub-campaigns unless "This campaign only".
	 *
	 * @covers TC-ANA-017b
	 */
	public function test_campaign_rollup(): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'eorb_campaigns',
			array(
				'title'      => 'Q4 Product Launch',
				'path'       => '/',
				'created_at' => '2026-10-01 00:00:00',
				'updated_at' => '2026-10-01 00:00:00',
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$parent = (int) $wpdb->insert_id;
		$wpdb->update( $wpdb->prefix . 'eorb_campaigns', array( 'path' => '/' . $parent . '/' ), array( 'id' => $parent ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_campaigns',
			array(
				'title'      => 'Launch week',
				'parent_id'  => $parent,
				'path'       => '/',
				'depth'      => 1,
				'created_at' => '2026-10-01 00:00:00',
				'updated_at' => '2026-10-01 00:00:00',
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$child = (int) $wpdb->insert_id;
		$wpdb->update( $wpdb->prefix . 'eorb_campaigns', array( 'path' => '/' . $parent . '/' . $child . '/' ), array( 'id' => $child ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.

		$tasks = $this->container()->get( TaskRepository::class );
		foreach ( array(
			$parent => 100,
			$child  => 50,
		) as $campaign => $views ) {
			$post = $this->post( 'piece-' . $campaign );
			$tasks->insert(
				array(
					'title'       => 'Piece',
					'post_id'     => $post,
					'campaign_id' => $campaign,
					'status'      => 'published',
					'created_by'  => 1,
				)
			);
			$this->metrics( $post, '2026-10-20', array( 'pageviews' => $views ) );
		}

		$this->sign_in( 'administrator' );
		$all  = $this->call( 'GET', '/reports/campaigns/' . $parent )->get_data();
		$only = $this->call( 'GET', '/reports/campaigns/' . $parent, array( 'include_sub_campaigns' => 'false' ) )->get_data();
		$this->assertSame( 150, $all['performance']['totals']['pageviews']['value'] );
		$this->assertSame( 100, $only['performance']['totals']['pageviews']['value'] );
		$this->assertArrayHasKey( 'kpis', $all['operations'] );
	}

	/**
	 * AI assistants: totals, share, assistants, and top posts limited to readable posts.
	 *
	 * @covers TC-ANA-026b
	 * @covers TC-ANA-026g
	 * @covers TC-ANA-026e
	 */
	public function test_ai_referrals(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$public  = $this->post( 'public-post' );
		$private = $this->post(
			'private-post',
			array(
				'post_status' => 'private',
				'post_author' => $admin,
			)
		);
		$this->metrics( $public, '2026-10-20', array( 'sessions' => 100 ) );
		$this->dims(
			'ai_source',
			'2026-10-20',
			array(
				$public  => array(
					'chatgpt'                 => array(
						'sessions'         => 6,
						'engaged_sessions' => 4,
					),
					'other_ai|newgpt.example' => array( 'sessions' => 2 ),
				),
				$private => array( 'perplexity' => array( 'sessions' => 9 ) ),
			)
		);

		$this->sign_in( 'author' );
		$data = $this->call( 'GET', '/analytics/ai-referrals', array( 'group' => 'post' ) )->get_data();
		$this->assertSame( 8, $data['kpis']['visits']['value'] );
		$this->assertSame( 0.08, $data['kpis']['share_of_all']['value'] );
		$this->assertSame( array( 'chatgpt', 'other_ai' ), array_column( $data['assistants'], 'key' ) );
		$this->assertSame( array( 'newgpt.example' ), $data['assistants'][1]['raw_sources'] );
		$this->assertSame( array( $public ), array_column( $data['top_posts'], 'post_id' ) );
		$this->assertContains( 'ChatGPT', array_column( $data['looked_for'], 'label' ) );

		$empty = $this->call(
			'GET',
			'/analytics/ai-referrals',
			array(
				'from' => '2026-01-01',
				'to'   => '2026-01-28',
			)
		)->get_data();
		$this->assertFalse( $empty['has_data'] );
		$this->assertNotEmpty( $empty['looked_for'] );
	}

	/**
	 * A word-count filter uses the count stored at the last content sync.
	 *
	 * @covers TC-ANA-022b
	 * @covers TC-ANA-022
	 */
	public function test_word_count_filter(): void {
		global $wpdb;
		$long  = $this->post( 'long-read' );
		$short = $this->post( 'short-read' );
		$tasks = $this->container()->get( TaskRepository::class );
		foreach ( array(
			$long  => 1500,
			$short => 900,
		) as $post => $words ) {
			$task = $tasks->insert(
				array(
					'title'      => 'Read',
					'post_id'    => $post,
					'status'     => 'published',
					'created_by' => 1,
				)
			);
			$wpdb->insert(
				$wpdb->prefix . 'eorb_contents',
				array(
					'task_id'    => $task,
					'post_id'    => $post,
					'doc'        => '{}',
					'word_count' => $words,
					'created_at' => '2026-10-01 00:00:00',
					'updated_at' => '2026-10-01 00:00:00',
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
			$this->metrics( $post, '2026-10-20', array( 'pageviews' => $words ) );
		}

		$this->sign_in( 'editor' );
		$data = $this->call(
			'GET',
			'/reports/overview',
			array(
				'word_count_min' => 1000,
				'word_count_max' => 2000,
			)
		)->get_data();
		$this->assertSame( 1500, $data['kpis']['pageviews']['value'] );
	}

	/**
	 * The dashboard summary: team figures always, Google figures only when set up.
	 *
	 * @covers TC-ANA-009
	 * @covers TC-ANA-009b
	 */
	public function test_dashboard_summary(): void {
		$this->sign_in( 'editor' );
		$plain = $this->call( 'GET', '/dashboard/summary' )->get_data();
		$this->assertNull( $plain['analytics'] );
		$this->assertArrayHasKey( 'tasks_due_this_week', $plain );

		$this->connect();
		$post = $this->post( 'introducing-lumen-3' );
		$this->metrics(
			$post,
			'2026-10-29',
			array(
				'pageviews' => 120,
				'clicks'    => 9,
			)
		);
		$this->metrics( $post, '2026-10-20', array( 'pageviews' => 100 ) );
		$data = $this->call( 'GET', '/dashboard/summary' )->get_data();
		$this->assertSame( 120, $data['analytics']['pageviews_7d'] );
		$this->assertSame( 20.0, $data['analytics']['pageviews_change']['pct'] );
		$this->assertSame( $post, $data['analytics']['top_posts'][0]['post_id'] );
	}

	/**
	 * The widget is only for people who can see reports.
	 *
	 * @covers TC-ANA-009d
	 */
	public function test_widget_needs_view_analytics(): void {
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		$this->sign_in( 'contributor' );
		$widget = new \EditorialOrbit\Core\Admin\DashboardWidget( $this->container()->get( \EditorialOrbit\Core\Admin\AssetLoader::class ) );
		$widget->add();
		global $wp_meta_boxes;
		$this->assertFalse( isset( $wp_meta_boxes['dashboard']['normal']['core'][ \EditorialOrbit\Core\Admin\DashboardWidget::ID ] ) );
		$this->sign_in( 'editor' );
		set_current_screen( 'dashboard' );
		$widget->add();
		$this->assertTrue( isset( $wp_meta_boxes['dashboard']['normal']['core'][ \EditorialOrbit\Core\Admin\DashboardWidget::ID ] ) );
	}

	/**
	 * `read_private_posts` is for posts: a private page or custom post needs its own type's
	 * capability, in the post report, in lists and in totals.
	 *
	 * @covers TC-ANA-012c
	 */
	public function test_private_posts_need_their_own_types_capability(): void {
		register_post_type(
			'eorb_case',
			array(
				'public'          => true,
				'capability_type' => array( 'eorb_case', 'eorb_cases' ),
				'map_meta_cap'    => true,
			)
		);
		$owner = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$ids   = array();
		foreach ( array( 'post', 'page', 'eorb_case' ) as $type ) {
			$ids[ $type ] = $this->post(
				'private-' . $type,
				array(
					'post_type'   => $type,
					'post_status' => 'private',
					'post_author' => $owner,
				)
			);
			$this->metrics( $ids[ $type ], '2026-10-20', array( 'pageviews' => 10 ) );
		}

		$reader = $this->sign_in( 'author' );
		get_userdata( $reader )->add_cap( 'read_private_posts' );
		wp_set_current_user( 0 );
		wp_set_current_user( $reader );

		$this->assertSame( 200, $this->call( 'GET', '/reports/posts/' . $ids['post'] )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/reports/posts/' . $ids['page'] )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/reports/posts/' . $ids['eorb_case'] )->get_status() );
		$data = $this->call( 'GET', '/reports/content', array( 'group_by' => 'post' ) )->get_data();
		$this->assertSame( array( $ids['post'] ), array_column( $data['rows'], 'group_id' ) );
		$this->assertSame( 10, $data['totals']['pageviews']['value'] );
		unregister_post_type( 'eorb_case' );
	}

	/**
	 * A report can't be filtered by, or name, a campaign the reader may not view.
	 *
	 * @covers TC-ANA-008l
	 */
	public function test_a_hidden_campaign_is_not_named_or_filtered_by(): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
			$wpdb->prefix . 'eorb_campaigns',
			array(
				'title'      => 'Secret acquisition',
				'members'    => '{"users":[],"roles":["administrator"]}',
				'path'       => '/',
				'created_at' => '2026-10-01 00:00:00',
				'updated_at' => '2026-10-01 00:00:00',
			)
		);
		$campaign = (int) $wpdb->insert_id;
		$wpdb->update( $wpdb->prefix . 'eorb_campaigns', array( 'path' => '/' . $campaign . '/' ), array( 'id' => $campaign ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		$post = $this->post( 'piece' );
		$this->container()->get( TaskRepository::class )->insert(
			array(
				'title'       => 'Piece',
				'post_id'     => $post,
				'campaign_id' => $campaign,
				'status'      => 'published',
				'created_by'  => 1,
			)
		);
		$this->metrics( $post, '2026-10-20', array( 'pageviews' => 7 ) );

		$reader = $this->sign_in( 'author' );
		get_userdata( $reader )->add_cap( 'eorb_manage_campaigns', false );
		wp_set_current_user( 0 );
		wp_set_current_user( $reader );
		$rows = $this->call( 'GET', '/reports/content', array( 'group_by' => 'campaign' ) )->get_data()['rows'];
		$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $rows ) );
		$this->assertSame( 404, $this->call( 'GET', '/reports/content', array( 'campaign' => array( $campaign ) ) )->get_status() );

		$this->sign_in( 'administrator' );
		$rows = $this->call( 'GET', '/reports/content', array( 'group_by' => 'campaign' ) )->get_data()['rows'];
		$this->assertSame( 'Secret acquisition', $rows[0]['group_label'] );
		$this->assertSame( 200, $this->call( 'GET', '/reports/content', array( 'campaign' => array( $campaign ) ) )->get_status() );
	}
}
