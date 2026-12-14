<?php
/**
 * The site JSON Feed: endpoint, items, paging and exclusions (EO-FEED-001).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Feeds;

use EditorialOrbit\Modules\Feeds\JsonFeed;

/**
 * The `/feed/json` endpoint and its items.
 *
 * @covers TC-FEED-001
 */
final class JsonFeedTest extends FeedsTestCase {

	/**
	 * TC-FEED-001: content type, version, top-level keys, newest first.
	 *
	 * @covers TC-FEED-001
	 */
	public function test_feed_has_the_json_feed_shape(): void {
		$this->publish( 'Older' );
		$this->publish( 'Newer' );

		$out = $this->json_feed();

		$this->assertSame( 200, $out['status'] );
		$this->assertSame( 'application/feed+json; charset=UTF-8', $out['headers']['Content-Type'] );
		$this->assertSame( 'https://jsonfeed.org/version/1.1', $out['feed']['version'] );
		foreach ( array( 'title', 'home_page_url', 'feed_url', 'items' ) as $key ) {
			$this->assertArrayHasKey( $key, $out['feed'] );
		}
		$this->assertSame( array( 'Newer', 'Older' ), self::titles( $out['feed'] ) );
	}

	/**
	 * TC-FEED-001b: plain permalinks use `?feed=json`, and the request is a JSON feed.
	 *
	 * @covers TC-FEED-001b
	 */
	public function test_plain_permalinks_use_the_query_string(): void {
		$this->set_permalink_structure( '' );
		$this->publish( 'Plain' );

		$this->go_to( home_url( '/?feed=json' ) );
		$this->assertTrue( is_feed( JsonFeed::FEED ) );
		$this->assertTrue( has_action( 'do_feed_json' ) );

		$out = $this->json_feed();
		$this->assertStringContainsString( 'feed=json', $out['feed']['feed_url'] );
		$this->assertSame( array( 'Plain' ), self::titles( $out['feed'] ) );
	}

	/**
	 * TC-FEED-001c: `/category/news/feed/json` holds only that category.
	 *
	 * @covers TC-FEED-001c
	 */
	public function test_category_feed(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$news = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->publish( 'In news', array( 'post_category' => array( $news ) ) );
		$this->publish( 'Elsewhere' );

		\EditorialOrbit\Modules\Feeds\FeedsServiceProvider::add_feed(); // WP_Rewrite::init() reset the feed list.
		create_initial_taxonomies();
		flush_rewrite_rules( false );
		$this->go_to( home_url( '/category/news/feed/json' ) );
		$this->assertTrue( is_feed( JsonFeed::FEED ) );
		global $wp_query;
		$context = JsonFeed::context( $wp_query );
		$this->assertSame( array( 'category_name' => 'news' ), $context );
		$out = $this->json_feed( array(), array(), $context );

		$this->assertSame( array( 'In news' ), self::titles( $out['feed'] ) );
		$this->assertStringContainsString( '/category/news/feed/json', $out['feed']['feed_url'] );
	}

	/**
	 * TC-FEED-001d: every item field.
	 *
	 * @covers TC-FEED-001d
	 */
	public function test_item_fields(): void {
		$author = self::factory()->user->create( array( 'display_name' => 'Rae Lin' ) );
		$cat_a  = self::factory()->category->create( array( 'name' => 'Pricing' ) );
		$cat_b  = self::factory()->category->create( array( 'name' => 'Guides' ) );
		$post   = $this->publish(
			'Q4 pricing explainer',
			array(
				'post_author'   => $author,
				'post_category' => array( $cat_a, $cat_b ),
				'tags_input'    => array( 'tiers' ),
			)
		);
		$image  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post );
		set_post_thumbnail( $post, $image );

		$item = $this->json_feed()['feed']['items'][0];

		$this->assertSame( get_the_guid( $post ), $item['id'] );
		$this->assertSame( get_permalink( $post ), $item['url'] );
		$this->assertSame( 'Q4 pricing explainer', $item['title'] );
		$this->assertStringContainsString( 'Body of Q4 pricing explainer', $item['content_html'] );
		$this->assertSame( 'Summary of Q4 pricing explainer', $item['summary'] );
		$this->assertStringEndsWith( '.jpg', $item['image'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $item['date_published'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $item['date_modified'] );
		$this->assertSame( 'Rae Lin', $item['authors'][0]['name'] );
		$this->assertEqualsCanonicalizing( array( 'Pricing', 'Guides', 'tiers' ), $item['tags'] );
	}

	/**
	 * TC-FEED-001f: excerpt mode drops `content_html`.
	 *
	 * @covers TC-FEED-001f
	 */
	public function test_excerpt_mode_has_no_content(): void {
		update_option( 'rss_use_excerpt', 1 );
		$this->publish( 'Short' );

		$item = $this->json_feed()['feed']['items'][0];

		$this->assertArrayNotHasKey( 'content_html', $item );
		$this->assertSame( 'Summary of Short', $item['summary'] );
	}

	/**
	 * TC-FEED-001g, TC-FEED-001m: pages of `posts_per_rss`; bad `paged` values read as page 1.
	 *
	 * @covers TC-FEED-001g
	 * @covers TC-FEED-001m
	 */
	public function test_paging(): void {
		for ( $i = 1; $i <= 12; $i++ ) {
			$this->publish( 'Post ' . $i );
		}

		$first = $this->json_feed()['feed'];
		$this->assertCount( 10, $first['items'] );
		$this->assertStringEndsWith( 'paged=2', $first['next_url'] );

		$second = $this->json_feed( array( 'paged' => '2' ) )['feed'];
		$this->assertCount( 2, $second['items'] );
		$this->assertArrayNotHasKey( 'next_url', $second );

		foreach ( array( '0', '-1', 'abc' ) as $bad ) {
			$this->assertSame( self::titles( $first ), self::titles( $this->json_feed( array( 'paged' => $bad ) )['feed'] ), $bad );
		}
		$far = $this->json_feed( array( 'paged' => '999' ) );
		$this->assertSame( 200, $far['status'] );
		$this->assertSame( array(), $far['feed']['items'] );
	}

	/**
	 * TC-FEED-001h, TC-FEED-001i, TC-FEED-001j: never drafts, private, password, scheduled,
	 * pending, preview copies, excluded posts or non-public types; not even for an admin.
	 *
	 * @covers TC-FEED-001h
	 * @covers TC-FEED-001i
	 * @covers TC-FEED-001j
	 */
	public function test_unpublished_and_excluded_posts_never_appear(): void {
		$this->publish( 'Visible' );
		$this->publish( 'Draft', array( 'post_status' => 'draft' ) );
		$this->publish( 'Private', array( 'post_status' => 'private' ) );
		$this->publish( 'Password', array( 'post_password' => 'secret' ) );
		$this->publish(
			'Scheduled',
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->publish( 'Pending', array( 'post_status' => 'pending' ) );
		register_post_status( 'eorb-preview', array( 'public' => false ) );
		$this->publish( 'Preview copy', array( 'post_status' => 'eorb-preview' ) );
		$excluded = $this->publish( 'Excluded' );
		update_post_meta( $excluded, '_eorb_feed_exclude', '1' );
		register_post_type( 'eorb_hidden_cpt', array( 'public' => false ) );
		$this->publish( 'Hidden type', array( 'post_type' => 'eorb_hidden_cpt' ) );
		update_option( 'eorb_settings_feeds', array( 'post_types' => array( 'post', 'eorb_hidden_cpt' ) ) );

		$this->sign_in( 'administrator' );

		$this->assertSame( array( 'Visible' ), self::titles( $this->json_feed()['feed'] ) );
	}

	/**
	 * TC-FEED-001k: the output passes the JSON Feed 1.1 schema checks.
	 *
	 * @covers TC-FEED-001k
	 */
	public function test_output_is_valid_json_feed(): void {
		$this->publish( 'One' );
		$feed = $this->json_feed()['feed'];

		$this->assertSame( array(), JsonFeedSchema::errors( $feed ) );
	}

	/**
	 * TC-FEED-001l: building the feed makes no outgoing HTTP request.
	 *
	 * @covers TC-FEED-001l
	 */
	public function test_no_outgoing_requests(): void {
		$this->publish( 'Quiet' );
		$calls = 0;
		$count = static function ( $pre ) use ( &$calls ) {
			++$calls;
			return $pre;
		};
		add_filter( 'pre_http_request', $count );
		$this->json_feed();
		remove_filter( 'pre_http_request', $count );

		$this->assertSame( 0, $calls );
	}
}
