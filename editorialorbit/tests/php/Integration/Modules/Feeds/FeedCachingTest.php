<?php
/**
 * Conditional requests, discovery and switching the module (EO-FEED-004).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Feeds;

use EditorialOrbit\Modules\Feeds\Discovery;
use EditorialOrbit\Modules\Feeds\FeedsServiceProvider;
use EditorialOrbit\Modules\Feeds\JsonFeed;

/**
 * ETag, Last-Modified, 304, discovery and the module switch.
 *
 * @covers TC-FEED-004
 */
final class FeedCachingTest extends FeedsTestCase {

	/**
	 * TC-FEED-004: weak ETag, Last-Modified of the newest post, Cache-Control.
	 *
	 * @covers TC-FEED-004
	 */
	public function test_cache_headers(): void {
		$this->publish( 'Old' );
		$new = $this->publish( 'New' );

		$headers = $this->json_feed()['headers'];

		$this->assertMatchesRegularExpression( '#^W/"[a-f0-9]{32}"$#', $headers['ETag'] );
		$this->assertSame( gmdate( 'D, d M Y H:i:s', (int) strtotime( get_post( $new )->post_modified_gmt . ' UTC' ) ) . ' GMT', $headers['Last-Modified'] );
		$this->assertSame( 'public, max-age=300', $headers['Cache-Control'] );
	}

	/**
	 * TC-FEED-004b, TC-FEED-004c: matching If-None-Match or If-Modified-Since → 304, no body.
	 *
	 * @covers TC-FEED-004b
	 * @covers TC-FEED-004c
	 */
	public function test_not_modified(): void {
		$this->publish( 'Stable' );
		$first = $this->json_feed();

		$by_etag = $this->json_feed( array(), array( 'if-none-match' => $first['headers']['ETag'] ) );
		$this->assertSame( 304, $by_etag['status'] );
		$this->assertSame( '', $by_etag['body'] );

		$by_date = $this->json_feed( array(), array( 'if-modified-since' => $first['headers']['Last-Modified'] ) );
		$this->assertSame( 304, $by_date['status'] );
		$this->assertSame( '', $by_date['body'] );
	}

	/**
	 * TC-FEED-004d, TC-FEED-004g: an included post's update changes the ETag; a draft's doesn't.
	 *
	 * @covers TC-FEED-004d
	 * @covers TC-FEED-004g
	 */
	public function test_etag_follows_published_changes_only(): void {
		$post  = $this->publish( 'Edited' );
		$draft = $this->publish( 'Draft', array( 'post_status' => 'draft' ) );
		$etag  = $this->json_feed()['headers']['ETag'];

		global $wpdb;
		$later = gmdate( 'Y-m-d H:i:s', time() + 120 );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified_gmt' => $later,
				'post_modified'     => $later,
			),
			array( 'ID' => $draft )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
		clean_post_cache( $draft );
		$this->assertSame( 304, $this->json_feed( array(), array( 'if-none-match' => $etag ) )['status'] );

		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified_gmt' => $later,
				'post_modified'     => $later,
			),
			array( 'ID' => $post )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
		clean_post_cache( $post );
		$fresh = $this->json_feed( array(), array( 'if-none-match' => $etag ) );
		$this->assertSame( 200, $fresh['status'] );
		$this->assertNotSame( $etag, $fresh['headers']['ETag'] );
	}

	/**
	 * TC-FEED-004e, TC-FEED-004f: the query is part of the ETag; an empty feed uses lastpostmodified.
	 *
	 * @covers TC-FEED-004e
	 * @covers TC-FEED-004f
	 */
	public function test_query_in_etag_and_empty_feed(): void {
		self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->publish( 'Any' );

		$this->assertNotSame( $this->json_feed()['headers']['ETag'], $this->json_feed( array( 'category' => 'news' ) )['headers']['ETag'] );

		$empty = $this->json_feed( array( 'category' => 'news' ) );
		$this->assertSame( array(), $empty['feed']['items'] );
		$this->assertSame( gmdate( 'D, d M Y H:i:s', (int) strtotime( get_lastpostmodified( 'gmt' ) . ' UTC' ) ) . ' GMT', $empty['headers']['Last-Modified'] );
	}

	/**
	 * TC-FEED-004h: the discovery link in the head.
	 *
	 * @covers TC-FEED-004h
	 */
	public function test_discovery_link(): void {
		update_option( 'blogname', 'Lumen' );
		ob_start();
		$this->container()->get( Discovery::class )->print_link();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'rel="alternate" type="application/feed+json" title="Lumen » JSON Feed"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( get_feed_link( 'json' ) ) . '"', $html );

		update_option( 'eorb_settings_feeds', array( 'discovery_link' => false ) );
		ob_start();
		$this->container()->get( Discovery::class )->print_link();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * TC-FEED-004i, TC-FEED-004j: switching off removes the rewrite rules (no stale rule) and the
	 * feed; switching on brings them back without saving permalinks.
	 *
	 * @covers TC-FEED-004i
	 * @covers TC-FEED-004j
	 */
	public function test_switching_off_and_on_flushes_rules(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$provider = new FeedsServiceProvider();
		$provider->register( $this->container() );

		$provider->activate();
		$rules = (array) get_option( 'rewrite_rules' );
		$this->assertNotEmpty( preg_grep( '/\|json\)/', array_keys( $rules ) ) );
		$this->assertArrayHasKey( '^feed/eo/([a-z0-9-]+)\.(rss|atom|json)/?$', $rules );

		$provider->deactivate();
		$rules = (array) get_option( 'rewrite_rules' );
		$this->assertEmpty( preg_grep( '/\|json\)/', array_keys( $rules ) ) );
		$this->assertArrayNotHasKey( '^feed/eo/([a-z0-9-]+)\.(rss|atom|json)/?$', $rules );
		$this->assertFalse( has_action( 'do_feed_json' ) );

		$provider->activate();
		FeedsServiceProvider::add_feed();
		$this->assertNotEmpty( preg_grep( '/\|json\)/', array_keys( (array) get_option( 'rewrite_rules' ) ) ) );
		$this->assertNotFalse( has_action( 'do_feed_' . JsonFeed::FEED ) );
	}

	/**
	 * TC-FEED-004k: core RSS and Atom are unchanged.
	 *
	 * @covers TC-FEED-004k
	 */
	public function test_core_feeds_unchanged(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/feed/' ) );
		$this->assertTrue( is_feed( 'feed' ) || is_feed( 'rss2' ) );
		$this->go_to( home_url( '/feed/atom/' ) );
		$this->assertTrue( is_feed( 'atom' ) );
		$this->assertFalse( has_filter( 'pre_get_posts', array( $this->container()->get( Discovery::class ), 'skip_main_query' ) ) );
	}

	/**
	 * TC-FEED-004l: the 304 path builds no items (only the small probe query runs).
	 *
	 * @covers TC-FEED-004l
	 */
	public function test_not_modified_path_is_cheap(): void {
		for ( $i = 0; $i < 30; $i++ ) {
			$this->publish( 'Bulk ' . $i );
		}
		$etag = $this->json_feed()['headers']['ETag'];

		global $wpdb;
		$before = $wpdb->num_queries;
		$items  = 0;
		$count  = static function ( $item ) use ( &$items ) {
			++$items;
			return $item;
		};
		add_filter( 'eorb_feed_item', $count );
		$this->assertSame( 304, $this->json_feed( array(), array( 'if-none-match' => $etag ) )['status'] );
		remove_filter( 'eorb_feed_item', $count );

		$this->assertSame( 0, $items );
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
	}
}
