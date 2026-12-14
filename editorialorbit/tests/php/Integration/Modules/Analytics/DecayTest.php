<?php
/**
 * Losing traffic: the scan, the list and "Create refresh task" (M4-T41, T42, T43).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Modules\Analytics\Decay\DecayRepository;
use EditorialOrbit\Modules\Analytics\Decay\DecayScanner;
use EditorialOrbit\Modules\Analytics\DimsRepository;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;

/**
 * EO-ANA-024, EO-ANA-025.
 */
final class DecayTest extends AnalyticsTestCase {

	/**
	 * Clicks (GSC) and page views (GA4) for a post: one day in the "before" window, one in "now".
	 *
	 * @param int $post   Post.
	 * @param int $before Clicks before.
	 * @param int $now    Clicks now.
	 * @param int $vb     Views before.
	 * @param int $vn     Views now.
	 */
	private function traffic( int $post, int $before, int $now, int $vb = 0, int $vn = 0 ): void {
		$metrics = $this->container()->get( MetricsRepository::class );
		foreach ( array(
			'2026-09-02' => array( $before, $vb ),
			'2026-10-01' => array( $now, $vn ),
		) as $day => [ $clicks, $views ] ) {
			$gsc = array();
			foreach ( $metrics->day( 'gsc', $day ) as $row ) {
				$gsc[ (int) $row['post_id'] ] = array_merge(
					MetricsRepository::zero(),
					array(
						'clicks'          => (int) $row['clicks'],
						'impressions'     => (int) $row['impressions'],
						'position_weight' => (float) $row['position_weight'],
					)
				);
			}
			$gsc[ $post ] = array_merge(
				MetricsRepository::zero(),
				array(
					'clicks'          => $clicks,
					'impressions'     => $clicks * 10,
					'position_weight' => $clicks * 10 * 4.0,
				)
			);
			$metrics->replace_day( 'gsc', $day, $gsc );
			$ga4 = array();
			foreach ( $metrics->day( 'ga4', $day ) as $row ) {
				$ga4[ (int) $row['post_id'] ] = array_merge( MetricsRepository::zero(), array( 'pageviews' => (int) $row['pageviews'] ) );
			}
			$ga4[ $post ] = array_merge( MetricsRepository::zero(), array( 'pageviews' => $views ) );
			$metrics->replace_day( 'ga4', $day, $ga4 );
		}
	}

	/**
	 * A post published long ago.
	 *
	 * @param string $slug Slug.
	 * @param string $date Publish date.
	 */
	private function old_post( string $slug, string $date = '2026-05-01 10:00:00' ): int {
		return $this->post(
			$slug,
			array(
				'post_date'     => $date,
				'post_date_gmt' => $date,
			)
		);
	}

	/**
	 * Scanner.
	 */
	private function scanner(): DecayScanner {
		return $this->container()->get( DecayScanner::class );
	}

	/**
	 * A flagged post gets its figures, position change and the queries that lost most.
	 *
	 * @covers TC-ANA-024
	 * @covers TC-ANA-024j
	 */
	public function test_scan_flags_and_stores_evidence(): void {
		$post = $this->old_post( 'introducing-lumen-3' );
		$this->traffic( $post, 200, 120 );
		$this->container()->get( DimsRepository::class )->replace_day(
			'gsc',
			'2026-09-02',
			'query',
			array(
				$post => array(
					'lumen pricing' => array_merge(
						MetricsRepository::zero(),
						array(
							'clicks'          => 50,
							'impressions'     => 500,
							'position_weight' => 1000,
						)
					),
				),
			)
		);
		$this->container()->get( DimsRepository::class )->replace_day(
			'gsc',
			'2026-10-01',
			'query',
			array(
				$post => array(
					'lumen pricing' => array_merge(
						MetricsRepository::zero(),
						array(
							'clicks'          => 10,
							'impressions'     => 400,
							'position_weight' => 2400,
						)
					),
				),
			)
		);
		$outgoing = 0;
		add_filter(
			'pre_http_request',
			static function ( $preempt ) use ( &$outgoing ) {
				++$outgoing;
				return $preempt;
			},
			0
		);

		$result = $this->scanner()->scan( self::TODAY );
		$this->assertSame( 'done', $result['status'] );
		$this->assertCount( 1, $result['new'] );
		$row = $this->container()->get( DecayRepository::class )->find( $result['new'][0] );
		$this->assertSame( 'open', $row['status'] );
		$this->assertSame( -40.0, $row['change_pct'] );
		$this->assertSame( 200, $row['clicks_before'] );
		$this->assertSame( 120, $row['clicks_now'] );
		$this->assertSame( 'lumen pricing', $row['queries'][0]['q'] );
		$this->assertEquals( 2.0, $row['queries'][0]['position_before'] );
		$this->assertEquals( 6.0, $row['queries'][0]['position_now'] );
		$this->assertSame( 0, $outgoing );
	}

	/**
	 * Under 56 days of data the scan stops early.
	 *
	 * @covers TC-ANA-024f
	 */
	public function test_not_enough_data(): void {
		$post = $this->old_post( 'new-site' );
		$this->container()->get( MetricsRepository::class )->replace_day( 'gsc', '2026-10-01', array( $post => array_merge( MetricsRepository::zero(), array( 'clicks' => 5 ) ) ) );
		$this->assertSame( 'not_enough_data', $this->scanner()->scan( self::TODAY )['status'] );
		$this->assertSame( 'not_enough_data', $this->scanner()->last()['last_status'] );
	}

	/**
	 * Posts younger than the minimum age are skipped.
	 *
	 * @covers TC-ANA-024d
	 */
	public function test_young_posts_are_skipped(): void {
		$post = $this->old_post( 'fresh-post', '2026-09-01 10:00:00' );
		$this->traffic( $post, 200, 100 );
		$this->assertSame( array(), $this->scanner()->scan( self::TODAY )['new'] );
	}

	/**
	 * Two scans at 90% of the baseline mark the post Recovered.
	 *
	 * @covers TC-ANA-024h
	 */
	public function test_recovery_after_two_scans(): void {
		$post = $this->old_post( 'recovering' );
		$this->traffic( $post, 200, 120 );
		$id = $this->scanner()->scan( self::TODAY )['new'][0];

		$this->traffic( $post, 200, 184 );
		$this->scanner()->scan( self::TODAY );
		$row = $this->container()->get( DecayRepository::class )->find( $id );
		$this->assertSame( 1, $row['recovered_streak'] );
		$this->assertSame( 'open', $row['status'] );
		$this->scanner()->scan( self::TODAY );
		$this->assertSame( 'recovered', $this->container()->get( DecayRepository::class )->find( $id )['status'] );
	}

	/**
	 * Dismissed posts and posts with an open refresh task aren't flagged again.
	 *
	 * @covers TC-ANA-025g
	 * @covers TC-ANA-025f
	 */
	public function test_dismissed_posts_stay_out(): void {
		$post = $this->old_post( 'dismiss-me' );
		$this->traffic( $post, 200, 100 );
		$id = $this->scanner()->scan( self::TODAY )['new'][0];

		$this->sign_in( 'editor' );
		$this->assertSame( 400, $this->call( 'POST', "/analytics/decay/{$id}/dismiss", array( 'for' => 'later' ) )->get_status() );
		$dismissed = $this->call(
			'POST',
			"/analytics/decay/{$id}/dismiss",
			array(
				'for'    => 'good',
				'reason' => 'Seasonal product',
			)
		)->get_data();
		$this->assertSame( 'dismissed', $dismissed['status'] );
		$this->assertSame( array(), $this->scanner()->scan( self::TODAY )['new'] );
		$this->assertSame( 'dismissed', $this->container()->get( DecayRepository::class )->find( $id )['status'] );
		$this->assertCount( 1, $this->call( 'GET', '/analytics/decay', array( 'status' => 'dismissed' ) )->get_data()['rows'] );

		$this->assertSame( 'open', $this->call( 'POST', "/analytics/decay/{$id}/undismiss" )->get_data()['status'] );
		$this->assertSame( 409, $this->call( 'POST', "/analytics/decay/{$id}/undismiss" )->get_status() );
	}

	/**
	 * The list: biggest drop first; empty list says so through `total`.
	 *
	 * @covers TC-ANA-025
	 * @covers TC-ANA-025h
	 */
	public function test_list_order(): void {
		$this->sign_in( 'editor' );
		$this->assertSame( 0, $this->call( 'GET', '/analytics/decay' )->get_data()['total'] );

		$a = $this->old_post( 'small-drop' );
		$b = $this->old_post( 'big-drop' );
		$this->traffic( $a, 200, 130 );
		$this->traffic( $b, 200, 60 );
		$this->scanner()->scan( self::TODAY );
		$rows = $this->call( 'GET', '/analytics/decay' )->get_data()['rows'];
		$this->assertSame( array( $b, $a ), array_column( $rows, 'post_id' ) );
		$this->assertSame( array( '2026-09-30', '2026-10-27' ), $this->call( 'GET', '/analytics/decay' )->get_data()['window']['now'] );
	}

	/**
	 * The label and site filters of the list (M4-T42): a label by term ID (or term-taxonomy ID)
	 * on the post or its task, a site by the task's publish targets.
	 *
	 * @covers TC-ANA-025
	 */
	public function test_list_label_and_site_filters(): void {
		$this->sign_in( 'administrator' );
		$a = $this->old_post( 'labelled-drop' );
		$b = $this->old_post( 'other-drop' );
		$this->traffic( $a, 200, 100 );
		$this->traffic( $b, 200, 60 );
		$this->scanner()->scan( self::TODAY );

		$term = wp_insert_term( 'Pricing', 'category' );
		$this->assertIsArray( $term );
		wp_set_post_terms( $a, array( (int) $term['term_id'] ), 'category' );
		$ids = static fn( array $data ): array => array_column( $data['rows'], 'post_id' );
		$this->assertSame( array( $a ), $ids( $this->call( 'GET', '/analytics/decay', array( 'label' => (int) $term['term_id'] ) )->get_data() ) );
		$this->assertSame( array( $a ), $ids( $this->call( 'GET', '/analytics/decay', array( 'label' => (int) $term['term_taxonomy_id'] ) )->get_data() ) );

		$tasks = $this->container()->get( TaskRepository::class );
		$task  = $tasks->find_by_post( $b );
		$task  = null === $task ? $tasks->insert(
			array(
				'title'      => 'Other drop',
				'post_id'    => $b,
				'status'     => 'published',
				'created_by' => 1,
			)
		) : $task->id;
		// The Sites module's table and repository (the module may be off in this run).
		$schema = new \EditorialOrbit\Modules\Sites\Schema();
		if ( array() !== $schema->missing() ) {
			$schema->install();
		}
		if ( ! $this->container()->has( \EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository::class ) ) {
			$this->container()->instance( \EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository::class, new \EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository() );
		}
		$this->container()->get( \EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository::class )->create(
			array(
				'task_id'     => $task,
				'site_id'     => 7,
				'target_type' => 'site',
				'status'      => 'live',
			)
		);
		$this->assertSame( array( $b ), $ids( $this->call( 'GET', '/analytics/decay', array( 'site' => 7 ) )->get_data() ) );
		$this->assertSame( array(), $ids( $this->call( 'GET', '/analytics/decay', array( 'site' => 8 ) )->get_data() ) );
		$this->assertCount( 2, $this->call( 'GET', '/analytics/decay' )->get_data()['rows'] );
	}

	/**
	 * Settings limits; the scan is unscheduled when switched off.
	 *
	 * @covers TC-ANA-024g
	 */
	public function test_settings_limits(): void {
		$this->sign_in( 'administrator' );
		$this->assertSame( 400, $this->call( 'PUT', '/settings/analytics', array( 'values' => array( 'decay' => array( 'drop_pct' => 9 ) ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'PUT', '/settings/analytics', array( 'values' => array( 'decay' => array( 'min_age_days' => 800 ) ) ) )->get_status() );
		$this->assertSame(
			200,
			$this->call(
				'PUT',
				'/settings/analytics',
				array(
					'values' => array(
						'decay' => array(
							'drop_pct'     => 50,
							'min_age_days' => 30,
						),
					),
				)
			)->get_status()
		);
		$decay = $this->container()->get( \EditorialOrbit\Modules\Analytics\AnalyticsSettings::class )->decay();
		$this->assertSame( 50, $decay['drop_pct'] );
		$this->assertSame( 30, $decay['min_age_days'] );
	}

	/**
	 * One notification per opted-in reader; Authors only when they switched it on.
	 *
	 * @covers TC-ANA-024i
	 */
	public function test_notifications(): void {
		global $wpdb;
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		foreach ( range( 1, 5 ) as $i ) {
			$this->traffic( $this->old_post( 'falling-' . $i ), 200, 100 );
		}
		$this->scanner()->scan( self::TODAY );

		$count = static fn( int $user ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = %s AND user_id = %d', $wpdb->prefix . 'eorb_notifications', 'posts_losing_traffic', $user ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->assertSame( 1, $count( $editor ) );
		$this->assertSame( 0, $count( $author ) );

		$this->scanner()->scan( self::TODAY );
		$this->assertSame( 1, $count( $editor ), 'No new posts, no new notification.' );
	}

	/**
	 * "Create refresh task" moves the post link, holds sync, links both tasks and fills the brief.
	 *
	 * @covers TC-ANA-025b
	 * @covers TC-ANA-025c
	 * @covers TC-ANA-025i
	 */
	public function test_refresh_task(): void {
		$post     = $this->old_post( 'introducing-lumen-3' );
		$tasks    = $this->container()->get( TaskRepository::class );
		$existing = $tasks->find_by_post( $post );
		$original = null === $existing ? $tasks->insert(
			array(
				'title'        => 'Introducing Lumen 3.0',
				'post_id'      => $post,
				'status'       => 'published',
				'created_by'   => 1,
				'published_at' => '2026-05-01 10:00:00',
			)
		) : $existing->id;
		if ( null === $this->container()->get( ContentRepository::class )->find_by_task( $original ) ) {
			$this->container()->get( ContentRepository::class )->create(
				array(
					'task_id'    => $original,
					'post_id'    => $post,
					'doc'        => '{"type":"doc","content":[]}',
					'word_count' => 900,
				)
			);
		}
		$this->traffic( $post, 200, 120 );
		$id = $this->scanner()->scan( self::TODAY )['new'][0];

		$this->sign_in( 'eorb_approver' );
		$this->assertSame( 403, $this->call( 'POST', "/analytics/decay/{$id}/refresh-task" )->get_status() );

		$this->sign_in( 'administrator' );
		$response = $this->call( 'POST', "/analytics/decay/{$id}/refresh-task" );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( $original, $data['original_task_id'] );
		$refresh = (int) $data['task']['id'];

		$tasks->forget();
		$this->assertNull( $tasks->get( $original )->post_id );
		$this->assertSame( $post, $tasks->get( $refresh )->post_id );
		$this->assertSame( $original, $tasks->get( $refresh )->refresh_of_task_id );
		$this->assertSame( 'refresh', $tasks->get( $refresh )->origin );
		$this->assertSame( 'Refresh: Introducing Lumen 3', $tasks->get( $refresh )->title );
		$content = $this->container()->get( ContentRepository::class )->find_by_task( $refresh );
		$this->assertTrue( $content->hold_sync );
		$this->assertSame( $post, $content->post_id );
		$this->assertNull( $this->container()->get( ContentRepository::class )->find_by_task( $original )->post_id );
		$links = $this->container()->get( \EditorialOrbit\Modules\Plan\Links\TaskLinkRepository::class );
		$this->assertTrue( $links->exists( $refresh, $original, 'related' ) );
		$brief = $this->container()->get( \EditorialOrbit\Modules\Briefs\BriefRepository::class )->find_by_task( $refresh );
		$this->assertNotNull( $brief );
		$this->assertStringContainsString( '200', (string) $brief->sections['notes'] );

		$row = $this->container()->get( DecayRepository::class )->find( $id );
		$this->assertSame( 'refresh_planned', $row['status'] );
		$this->assertSame( $refresh, $row['refresh_task_id'] );
		$this->assertSame( 409, $this->call( 'POST', "/analytics/decay/{$id}/refresh-task" )->get_status() );
		$this->assertGreaterThan( 0, (int) get_option( \EditorialOrbit\Modules\Analytics\Decay\RefreshTaskFactory::BUILT_IN_OPTION ) );

		$this->check_update_on_site( $refresh, $post );
	}

	/**
	 * A refresh task's saves don't reach the live post; Update on site on this site's card
	 * (`POST …/content/sync {update_live}`) is refused until its approval check passes, then
	 * clears `hold_sync`, writes the post (still published) and later saves sync (M4-T43).
	 *
	 * @covers TC-ANA-025d
	 * @param int $refresh Refresh task.
	 * @param int $post    Its post.
	 */
	private function check_update_on_site( int $refresh, int $post ): void {
		$contents = $this->container()->get( ContentRepository::class );
		$before   = (string) get_post( $post )->post_content;
		$doc      = static fn( string $text ): array => array(
			'type'    => 'doc',
			'content' => array(
				array(
					'type'    => 'paragraph',
					'content' => array(
						array(
							'type' => 'text',
							'text' => $text,
						),
					),
				),
			),
		);
		$version  = (int) $this->call( 'GET', "/tasks/{$refresh}/content" )->get_data()['version'];
		$save     = function ( string $text ) use ( $refresh, $doc, &$version ): void {
			$saved = $this->call(
				'PUT',
				"/tasks/{$refresh}/content",
				array(
					'doc'              => $doc( $text ),
					'expected_version' => $version,
				)
			);
			$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
			$version = (int) $saved->get_data()['version'];
		};

		$save( 'Refreshed for 2027.' );
		$save( 'Refreshed for 2027, with new pricing.' );
		clean_post_cache( $post );
		$this->assertSame( $before, (string) get_post( $post )->post_content, 'Saves are held back from the live post.' );
		$this->assertTrue( $this->call( 'GET', "/tasks/{$refresh}" )->get_data()['hold_sync'] );

		$runs = $this->container()->get( \EditorialOrbit\Modules\Workflows\Runs\RunRepository::class );
		$run  = $runs->open_for_task( $refresh );
		$this->assertNotNull( $run );
		$refused = $this->call( 'POST', "/tasks/{$refresh}/content/sync", array( 'update_live' => true ) );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'eorb_publish_gate', $refused->get_data()['code'] );
		$this->assertTrue( $contents->find_by_task( $refresh )->hold_sync );

		$this->sign_in( 'contributor' );
		$this->assertContains( $this->call( 'POST', "/tasks/{$refresh}/content/sync", array( 'update_live' => true ) )->get_status(), array( 403, 404 ) );
		$this->sign_in( 'administrator' );

		$runs->update( $run->id, array( 'gate_state' => \EditorialOrbit\Modules\Workflows\Runs\Run::GATE_PASSED_IMPORTED ) );
		$released = $this->call( 'POST', "/tasks/{$refresh}/content/sync", array( 'update_live' => true ) );
		$this->assertSame( 200, $released->get_status(), (string) wp_json_encode( $released->get_data() ) );
		$this->assertTrue( $released->get_data()['released'] );
		$this->assertFalse( $contents->find_by_task( $refresh )->hold_sync );
		clean_post_cache( $post );
		$this->assertStringContainsString( 'with new pricing', (string) get_post( $post )->post_content );
		$this->assertSame( 'publish', get_post_status( $post ) );

		$save( 'Refreshed again after the update.' );
		clean_post_cache( $post );
		$this->assertStringContainsString( 'Refreshed again', (string) get_post( $post )->post_content, 'Saves sync again once released.' );
		$this->assertFalse( $this->call( 'POST', "/tasks/{$refresh}/content/sync", array( 'update_live' => true ) )->get_data()['released'] );
	}
}
