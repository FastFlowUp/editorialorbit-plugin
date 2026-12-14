<?php
/**
 * Preview copies on this site and Share preview link (M1-T93, M1-T94).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Previews\Jobs\PreviewCleanupJob;
use EditorialOrbit\Core\Previews\PreviewCopies;
use EditorialOrbit\Core\Previews\PreviewExclusion;
use EditorialOrbit\Core\Previews\PreviewLink;
use EditorialOrbit\Core\Previews\PreviewRepository;
use EditorialOrbit\Plugin;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WPDieException;

/**
 * `POST /tasks/{id}/previews`, the copy, its exclusions, the signed rendering and the cleanup.
 *
 * @covers TC-WF-034
 * @covers TC-WF-034b
 * @covers TC-WF-034c
 * @covers TC-WF-034d
 * @covers TC-WF-034e
 * @covers TC-WF-034f
 * @covers TC-WF-034h
 * @covers TC-WF-035
 */
final class PreviewCopiesTest extends WorkflowsTestCase {

	/**
	 * `eorb_preview_copy_saved` calls: [post_id, task_id, created].
	 *
	 * @var list<array{0: int, 1: int, 2: bool}>
	 */
	private array $saved = array();

	public function set_up(): void {
		parent::set_up();
		$this->exclusion()->reset();
		$this->saved = array();
		add_action(
			'eorb_preview_copy_saved',
			function ( $post_id, $task_id, $created ): void {
				$this->saved[] = array( (int) $post_id, (int) $task_id, (bool) $created );
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		$this->copies()->set_clock( static fn(): int => time() );
		$this->links()->set_clock( static fn(): int => time() );
		$this->exclusion()->reset();
		remove_all_actions( 'eorb_preview_copy_saved' );
		remove_all_filters( 'wp_robots' );
		parent::tear_down();
	}

	public function test_preview_creates_one_copy_linked_to_the_task_and_signs_a_link(): void {
		$this->sign_in( 'editor' );
		$id      = $this->task_with_content();
		$post_id = (int) $this->task( $id )->post_id;
		$cat     = self::factory()->category->create( array( 'name' => 'Product' ) );
		wp_set_post_categories( $post_id, array( $cat ) );
		$before = get_post( $post_id );

		$response = $this->call( 'POST', '/tasks/' . $id . '/previews' );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertMatchesRegularExpression( '/[?&]eorb_preview=\d+&eorb_exp=\d+&eorb_sig=[0-9a-f]{64}$/', $data['preview_url'] );
		$expires = strtotime( $data['expires_at'] );
		$this->assertEqualsWithDelta( time() + 3600, $expires, 5 );

		$copy = $this->copy_of( $id );
		$this->assertSame( PreviewRepository::STATUS, $copy->post_status );
		$this->assertSame( 'post', $copy->post_type );
		$this->assertSame( $before->post_author, $copy->post_author );
		$this->assertSame( 'Q4 pricing explainer', $copy->post_title );
		$this->assertSame( array( $cat ), wp_get_post_categories( $copy->ID ) );
		$this->assertSame( 'closed', $copy->comment_status );
		$this->assertSame( 'eorb-preview-' . $id, $copy->post_name );
		$meta = json_decode( (string) get_post_meta( $copy->ID, PreviewCopies::META, true ), true );
		$this->assertSame( $id, $meta['task_id'] );
		$this->assertSame( '', get_post_meta( $copy->ID, '_eorb_task_id', true ), 'never a linked post' );
		$this->assertSame( array( array( $copy->ID, $id, true ) ), $this->saved );

		$after = get_post( $post_id );
		$this->assertSame( $before->post_content, $after->post_content, 'the linked post is never touched' );
		$this->assertSame( $before->post_modified_gmt, $after->post_modified_gmt );
		$this->assertSame( $id, (int) get_post_meta( $post_id, '_eorb_task_id', true ) );
		$this->assertNotContains( 'preview.link_copied', $this->actions( $id ) );
	}

	public function test_preview_again_updates_in_place(): void {
		$this->sign_in( 'editor' );
		$id = $this->task_with_content();

		$this->copies()->set_clock( static fn(): int => time() - 600 );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $id . '/previews' )->get_status() );
		$first = $this->row( $id );

		$this->copies()->set_clock( static fn(): int => time() );
		$this->save_doc( $id, ContentControllerTest::fixture( 'heading' ), 2 );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $id . '/previews' )->get_status() );
		$second = $this->row( $id );

		$this->assertSame( $first['remote_post_id'], $second['remote_post_id'] );
		$this->assertSame( 1, $this->row_count( $id ) );
		$this->assertGreaterThan( strtotime( $first['last_previewed_at'] ), strtotime( $second['last_previewed_at'] ) );
		$this->assertSame( 0, $second['site_id'] );
		$this->assertFalse( $this->saved[1][2], 'created=false the second time' );
		$this->assertStringContainsString( 'wp:heading', $this->copy_of( $id )->post_content );
		$this->assertCount( 0, wp_get_post_revisions( (int) $second['remote_post_id'] ), 'copies keep no revisions' );
	}

	public function test_copy_uses_saved_content_not_the_synced_post(): void {
		$this->sign_in( 'editor' );
		$id      = $this->task_with_content();
		$post_id = (int) $this->task( $id )->post_id;

		// Someone changes post_content behind the editor's back.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<p>stale</p>' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test set-up.
		clean_post_cache( $post_id );

		$this->call( 'POST', '/tasks/' . $id . '/previews' );

		$this->assertStringNotContainsString( 'stale', $this->copy_of( $id )->post_content );
		$this->assertStringContainsString( 'wp:list', $this->copy_of( $id )->post_content );
	}

	public function test_share_logs_link_copied(): void {
		$this->sign_in( 'editor' );
		$id = $this->task_with_content();

		$response = $this->call( 'POST', '/tasks/' . $id . '/previews', array( 'share' => true ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'preview.link_copied', $this->actions( $id ) );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? null );
	}

	public function test_no_content_is_409_and_unknown_task_404(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$response = $this->call( 'POST', '/tasks/' . $id . '/previews' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_no_content', $response->as_error()->get_error_code() );
		$this->assertSame( 'Write something first', $response->as_error()->get_error_message() );

		$this->assertSame( 404, $this->call( 'POST', '/tasks/999999/previews' )->get_status() );
	}

	public function test_signed_out_and_subscriber_are_refused(): void {
		$this->sign_in( 'editor' );
		$id = $this->task_with_content();

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/tasks/' . $id . '/previews' )->get_status() );

		$this->sign_in( 'subscriber' );
		$this->assertSame( 403, $this->call( 'POST', '/tasks/' . $id . '/previews' )->get_status() );
		$this->assertNull( $this->row( $id ) );
	}

	public function test_copy_is_excluded_from_queries_feeds_sitemaps_and_rest(): void {
		$this->sign_in( 'administrator' );
		$id = $this->task_with_content();
		$this->call( 'POST', '/tasks/' . $id . '/previews' );
		$copy = $this->copy_of( $id );

		$queries = array(
			'home'            => array( 'post_type' => 'post' ),
			'any status'      => array(
				'post_type'   => 'any',
				'post_status' => 'any',
			),
			'asked for'       => array(
				'post_type'   => 'post',
				'post_status' => PreviewRepository::STATUS,
			),
			'asked for, list' => array(
				'post_type'   => 'post',
				'post_status' => array( 'draft', PreviewRepository::STATUS ),
			),
			'by ID'           => array( 'p' => $copy->ID ),
			'search'          => array( 's' => 'Q4 pricing' ),
		);
		foreach ( $queries as $label => $args ) {
			$query = new WP_Query( $args + array( 'posts_per_page' => 50 ) );
			$this->assertNotContains( $copy->ID, wp_list_pluck( $query->posts, 'ID' ), $label );
		}

		$this->go_to( home_url( '/?feed=rss2' ) );
		$this->assertNotContains( $copy->ID, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'feed' );
		$this->go_to( home_url( '/?p=' . $copy->ID ) );
		$this->assertTrue( is_404(), 'a copy never opens by ID, even for an administrator' );

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the core and SEO plugin hooks under test.
		$sitemap = apply_filters( 'wp_sitemaps_posts_query_args', array( 'post_status' => array( 'publish', PreviewRepository::STATUS ) ), 'post' );
		$this->assertSame( array( 'publish' ), $sitemap['post_status'] );
		$this->assertContains( $copy->ID, apply_filters( 'wpseo_exclude_from_sitemap_by_post_ids', array() ) );
		$this->assertFalse( apply_filters( 'rank_math/sitemap/entry', array( 'loc' => 'x' ), 'post', $copy ) );
		// phpcs:enable

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_query_params(
			array(
				'status'   => 'any',
				'per_page' => 100,
			)
		);
		$this->assertNotContains( $copy->ID, wp_list_pluck( rest_get_server()->dispatch( $request )->get_data(), 'id' ), 'REST listing' );
	}

	public function test_signed_link_renders_the_copy_without_login_with_noindex(): void {
		$this->sign_in( 'editor' );
		$id  = $this->task_with_content();
		$url = $this->call( 'POST', '/tasks/' . $id . '/previews' )->get_data()['preview_url'];

		wp_set_current_user( 0 );
		$this->exclusion()->reset();
		$this->go_to( $url );

		$copy = $this->copy_of( $id );
		$this->assertTrue( is_singular( 'post' ) );
		$this->assertSame( $copy->ID, get_queried_object_id() );
		$this->assertSame( array( $copy->ID ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );

		$this->exclusion()->prepare_page();
		$this->assertStringContainsString( 'noindex', (string) get_echo( 'wp_robots' ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$headers = $this->exclusion()->headers();
		$this->assertStringContainsString( 'noindex', $headers['X-Robots-Tag'] );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertSame( 'no-referrer', $headers['Referrer-Policy'] );

		// Other queries on that page still never see the copy.
		$this->assertNotContains( $copy->ID, wp_list_pluck( ( new WP_Query( array( 'post_type' => 'post' ) ) )->posts, 'ID' ) );
	}

	public function test_bad_or_expired_link_is_403(): void {
		$this->sign_in( 'editor' );
		$id  = $this->task_with_content();
		$url = $this->call( 'POST', '/tasks/' . $id . '/previews' )->get_data()['preview_url'];
		wp_set_current_user( 0 );

		$changed = (string) preg_replace( '/eorb_sig=([0-9a-f])/', 'eorb_sig=' . ( str_contains( $url, 'eorb_sig=0' ) ? '1' : '0' ), $url );
		$this->assert_403( $changed );

		$this->links()->set_clock( static fn(): int => time() + 61 * MINUTE_IN_SECONDS );
		$this->assert_403( $url );
	}

	public function test_cleanup_deletes_copies_after_24_hours_and_orphans_after_48(): void {
		$this->sign_in( 'editor' );
		$id = $this->task_with_content();
		$this->call( 'POST', '/tasks/' . $id . '/previews' );
		$copy_id = $this->copy_of( $id )->ID;

		$orphan = self::factory()->post->create(
			array(
				'post_status'   => PreviewRepository::STATUS,
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 49 * HOUR_IN_SECONDS ),
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() - 49 * HOUR_IN_SECONDS ),
			)
		);
		$young  = self::factory()->post->create( array( 'post_status' => PreviewRepository::STATUS ) );
		$other  = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$job = Plugin::instance()->container()->get( PreviewCleanupJob::class );

		$this->copies()->set_clock( static fn(): int => time() + 23 * HOUR_IN_SECONDS );
		$job->run();
		$this->assertInstanceOf( WP_Post::class, get_post( $copy_id ), 'kept for 24 hours' );

		$this->copies()->set_clock( static fn(): int => time() + DAY_IN_SECONDS + 60 );
		$result = $job->run();

		$this->assertNull( get_post( $copy_id ) );
		$this->assertNotNull( $this->row( $id )['deleted_at'] );
		$this->assertNull( get_post( $orphan ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $young ), 'a copy without a row stays until it is 48 hours old' );
		$this->assertInstanceOf( WP_Post::class, get_post( $other ), 'other posts are never touched' );
		$this->assertSame( 1, $result['copies'] );

		// Previewing again after cleanup creates a fresh copy and revives the row.
		$this->copies()->set_clock( static fn(): int => time() );
		$this->call( 'POST', '/tasks/' . $id . '/previews' );
		$this->assertNull( $this->row( $id )['deleted_at'] );
		$this->assertNotSame( $copy_id, $this->copy_of( $id )->ID );
		$this->assertSame( 1, $this->row_count( $id ) );
	}

	public function test_a_copy_of_a_gated_post_type_is_never_a_task(): void {
		$this->sign_in( 'editor' );
		$id = $this->task_with_content();

		global $wpdb;
		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_tasks' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->call( 'POST', '/tasks/' . $id . '/previews' );
		$after = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_tasks' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertSame( $before, $after );
	}

	/**
	 * Open a link and expect `403` "This preview link has expired".
	 *
	 * @param string $url Link.
	 */
	private function assert_403( string $url ): void {
		$this->exclusion()->reset();
		$this->go_to( $url );
		try {
			$this->exclusion()->template_redirect();
			$this->fail( 'No 403 for ' . $url );
		} catch ( WPDieException $error ) {
			$this->assertStringContainsString( 'This preview link has expired', $error->getMessage() );
		}
		$this->assertFalse( $this->exclusion()->signed_request()[1] > 0 );
	}

	/**
	 * A task with the list fixture saved.
	 */
	private function task_with_content(): int {
		$id = $this->make_task();
		$this->save_doc( $id, ContentControllerTest::fixture( 'list' ), 1 );

		return $id;
	}

	/**
	 * Save a doc.
	 *
	 * @param int                  $id       Task.
	 * @param array<string, mixed> $doc      Doc.
	 * @param int                  $expected Expected version.
	 */
	private function save_doc( int $id, array $doc, int $expected ): void {
		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $expected,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The task's copy.
	 *
	 * @param int $task_id Task.
	 */
	private function copy_of( int $task_id ): WP_Post {
		$row = $this->row( $task_id );
		$this->assertNotNull( $row );
		$post = get_post( (int) $row['remote_post_id'] );
		$this->assertInstanceOf( WP_Post::class, $post );

		return $post;
	}

	/**
	 * The task's row on this site.
	 *
	 * @param int $task_id Task.
	 * @return array<string, mixed>|null
	 */
	private function row( int $task_id ): ?array {
		return Plugin::instance()->container()->get( PreviewRepository::class )->find( $task_id, 0 );
	}

	/**
	 * Rows of a task.
	 *
	 * @param int $task_id Task.
	 */
	private function row_count( int $task_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_preview_copies', $task_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Copies.
	 */
	private function copies(): PreviewCopies {
		return Plugin::instance()->container()->get( PreviewCopies::class );
	}

	/**
	 * Links.
	 */
	private function links(): PreviewLink {
		return Plugin::instance()->container()->get( PreviewLink::class );
	}

	/**
	 * Exclusions.
	 */
	private function exclusion(): PreviewExclusion {
		return Plugin::instance()->container()->get( PreviewExclusion::class );
	}
}
