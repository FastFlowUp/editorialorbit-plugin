<?php
/**
 * Related posts: ranking, cache, markup, placement and shortcode (EO-CORE-023).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the tests fire WordPress's, Yoast SEO's and Rank Math's own hooks.

namespace EditorialOrbit\Tests\Integration\Core\Articles;

use EditorialOrbit\Core\Articles\ArticlesFrontEnd;
use EditorialOrbit\Core\Articles\RelatedPosts;
use EditorialOrbit\Core\Articles\RelatedPostsRenderer;
use WP_Post;

/**
 * Ranking, cache and output against real WordPress.
 */
final class RelatedPostsTest extends ArticlesTestCase {

	/**
	 * The ranking service.
	 */
	private function related(): RelatedPosts {
		return $this->container()->get( RelatedPosts::class );
	}

	/**
	 * The renderer.
	 */
	private function renderer(): RelatedPostsRenderer {
		return $this->container()->get( RelatedPostsRenderer::class );
	}

	/**
	 * The post as WP_Post.
	 *
	 * @param int $id Post.
	 */
	private function get( int $id ): WP_Post {
		$post = get_post( $id );
		$this->assertInstanceOf( WP_Post::class, $post );

		return $post;
	}

	/**
	 * Picks first in their order, then shared categories (3) over tags (2), recency breaking ties;
	 * never the post itself or a post that isn't public.
	 *
	 * @covers TC-CORE-023a
	 */
	public function test_ranking_puts_picks_first_then_shared_terms_and_excludes_non_public(): void {
		$news  = self::factory()->category->create( array( 'name' => 'News' ) );
		$sport = self::factory()->category->create( array( 'name' => 'Sport' ) );
		$tag   = self::factory()->tag->create( array( 'name' => 'Cup' ) );
		$tag2  = self::factory()->tag->create( array( 'name' => 'Final' ) );
		$this->set_settings( array( 'related_count' => 6 ) );

		$current = $this->post( array( 'post_category' => array( $news, $sport ) ) );
		wp_set_post_tags( $current, array( $tag, $tag2 ) );

		$two_cats = $this->post_days_ago( 40, array( 'post_category' => array( $news, $sport ) ) ); // 6 + small recency.
		$one_cat  = $this->post_days_ago( 2, array( 'post_category' => array( $news ) ) );          // 3 + recency.
		$two_tags = $this->post_days_ago( 1 );                                                    // 4 + recency.
		wp_set_post_tags( $two_tags, array( $tag, $tag2 ) );
		$one_tag = $this->post_days_ago( 1 );                                                    // 2 + recency.
		wp_set_post_tags( $one_tag, array( $tag ) );
		$pick      = $this->post_days_ago( 300 );                                                  // No shared terms.
		$draft     = $this->post(
			array(
				'post_status'   => 'draft',
				'post_category' => array( $news, $sport ),
			)
		);
		$private   = $this->post(
			array(
				'post_status'   => 'private',
				'post_category' => array( $news, $sport ),
			)
		);
		$protected = $this->post(
			array(
				'post_password' => 'secret',
				'post_category' => array( $news, $sport ),
			)
		);
		$page      = $this->post( array( 'post_type' => 'page' ) );

		$this->related()->set_picks( $current, array( $pick, $draft, $current ) );

		$ids = $this->related()->for_post( $this->get( $current ), 6 );

		$this->assertSame( array( $pick, $two_cats, $two_tags, $one_cat, $one_tag ), array_slice( $ids, 0, 5 ) );
		$this->assertNotContains( $current, $ids );
		$this->assertNotContains( $draft, $ids );
		$this->assertNotContains( $private, $ids );
		$this->assertNotContains( $protected, $ids );
		$this->assertNotContains( $page, $ids );
	}

	/**
	 * "Prefer posts from the same campaign" adds weight 4 only when on.
	 *
	 * @covers TC-CORE-023b
	 */
	public function test_same_campaign_counts_only_when_switched_on(): void {
		$cat      = self::factory()->category->create();
		$current  = $this->post( array( 'post_category' => array( $cat ) ) );
		$shared   = $this->post_days_ago( 1, array( 'post_category' => array( $cat ) ) );
		$campaign = $this->post_days_ago( 5 );
		$this->task( $current, 77 );
		$this->task( $campaign, 77 );
		add_filter( 'eorb_related_posts_fill_recent', '__return_false' );

		$this->set_settings( array( 'related_same_campaign' => false ) );
		$this->assertSame( array( $shared ), $this->related()->for_post( $this->get( $current ), 2 ) );

		$this->set_settings( array( 'related_same_campaign' => true ) );
		$this->assertSame( array( $campaign, $shared ), $this->related()->for_post( $this->get( $current ), 2 ) );
	}

	/**
	 * Results are cached; publishing, a published post's term change and new picks drop them.
	 *
	 * @covers TC-CORE-023c
	 */
	public function test_cache_is_used_and_dropped_when_related_posts_can_change(): void {
		$cat     = self::factory()->category->create();
		$current = $this->post( array( 'post_category' => array( $cat ) ) );
		$first   = $this->post_days_ago( 3, array( 'post_category' => array( $cat ) ) );
		add_filter( 'eorb_related_posts_fill_recent', '__return_false' );

		$this->assertSame( array( $first ), $this->related()->for_post( $this->get( $current ), 3 ) );
		$version = RelatedPosts::version();

		// A draft sharing the category doesn't change the cache.
		$draft = $this->post(
			array(
				'post_status'   => 'draft',
				'post_category' => array( $cat ),
			)
		);
		$this->assertSame( $version, RelatedPosts::version() );

		// Publishing it does.
		wp_publish_post( $draft );
		$this->assertGreaterThan( $version, RelatedPosts::version() );
		$this->assertSame( array( $draft, $first ), $this->related()->for_post( $this->get( $current ), 3 ) );

		// A cached answer is served without ranking again.
		$version = RelatedPosts::version();
		$queries = get_num_queries();
		$this->related()->for_post( $this->get( $current ), 3 );
		$this->assertLessThan( 4, get_num_queries() - $queries );

		// A published post's terms changing drops it.
		wp_set_post_categories( $first, array() );
		$this->assertGreaterThan( $version, RelatedPosts::version() );
		$this->assertSame( array( $draft ), $this->related()->for_post( $this->get( $current ), 3 ) );

		// New picks drop it.
		$version = RelatedPosts::version();
		$this->related()->set_picks( $current, array( $first ) );
		$this->assertGreaterThan( $version, RelatedPosts::version() );
		$this->assertSame( $first, $this->related()->for_post( $this->get( $current ), 3 )[0] );
	}

	/**
	 * A cache version bump reuses each post's entry instead of leaving one orphan transient
	 * per post and version behind, and a cached answer loads its posts in one go.
	 *
	 * @covers TC-CORE-023c
	 */
	public function test_bumps_leave_no_orphan_cache_entries(): void {
		$cat     = self::factory()->category->create();
		$current = $this->post( array( 'post_category' => array( $cat ) ) );
		$others  = array(
			$this->post_days_ago( 2, array( 'post_category' => array( $cat ) ) ),
			$this->post_days_ago( 3, array( 'post_category' => array( $cat ) ) ),
			$this->post_days_ago( 4, array( 'post_category' => array( $cat ) ) ),
		);

		global $wpdb;
		$entries = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_eorb\\_rel\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.

		$this->assertSame( $others, $this->related()->for_post( $this->get( $current ), 3 ) );
		$this->assertSame( 1, $entries() );
		for ( $i = 0; $i < 3; $i++ ) {
			RelatedPosts::bump();
			$this->assertSame( $others, $this->related()->for_post( $this->get( $current ), 3 ) );
		}
		$this->assertSame( 1, $entries(), 'One entry per post, whatever the version.' );

		// Served from the cache with cold post caches: the posts come in one query, not one each.
		foreach ( $others as $id ) {
			clean_post_cache( $id );
		}
		$queries = get_num_queries();
		$this->assertSame( $others, $this->related()->for_post( $this->get( $current ), 3 ) );
		$this->assertLessThanOrEqual( 5, get_num_queries() - $queries );
	}

	/**
	 * Too few related posts: the newest of the same type fill in, unless filtered off.
	 *
	 * @covers TC-CORE-023d
	 */
	public function test_newest_posts_fill_in_when_too_few_are_related(): void {
		// Each in its own category: nothing is shared.
		$current = $this->post( array( 'post_category' => array( self::factory()->category->create() ) ) );
		$older   = $this->post_days_ago( 9, array( 'post_category' => array( self::factory()->category->create() ) ) );
		$newer   = $this->post_days_ago( 1, array( 'post_category' => array( self::factory()->category->create() ) ) );

		$this->assertSame( array( $newer, $older ), $this->related()->for_post( $this->get( $current ), 2 ) );

		add_filter( 'eorb_related_posts_fill_recent', '__return_false' );
		RelatedPosts::bump();
		$this->assertSame( array(), $this->related()->for_post( $this->get( $current ), 2 ) );
	}

	/**
	 * Accessible, theme-friendly markup; nothing when nothing is related; the stylesheet loads
	 * only with the list.
	 *
	 * @covers TC-CORE-023e
	 */
	public function test_markup_is_a_labelled_list_of_single_links(): void {
		$current = $this->post();
		$other   = $this->post_days_ago( 2, array( 'post_title' => 'Cup <b>final</b> report' ) );
		$image   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $other );
		set_post_thumbnail( $other, (int) $image );
		$this->container()->get( ArticlesFrontEnd::class )->register_assets();
		$this->assertTrue( wp_style_is( RelatedPostsRenderer::STYLE_HANDLE, 'registered' ) );
		wp_dequeue_style( RelatedPostsRenderer::STYLE_HANDLE );

		$html = $this->renderer()->render(
			$this->get( $current ),
			array(
				'count'        => 1,
				'layout'       => 'list',
				'show_excerpt' => true,
				'heading'      => 'Read next',
			)
		);

		$this->assertMatchesRegularExpression( '#<section class="eorb-related-posts eorb-related-posts--list" aria-labelledby="(eorb-related-posts-\d+-\d+)"><h2 id="\1"[^>]*>Read next</h2>#', $html );
		$this->assertStringContainsString( '<ul class="eorb-related-posts__list" role="list">', $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ) );
		$this->assertStringContainsString( 'href="' . get_permalink( $other ) . '"', $html );
		$this->assertMatchesRegularExpression( '#<img[^>]+alt=""#', $html );
		$this->assertMatchesRegularExpression( '#<time class="eorb-related-posts__date" datetime="\d{4}-\d{2}-\d{2}T#', $html );
		$this->assertStringContainsString( 'eorb-related-posts__excerpt', $html );
		$this->assertTrue( wp_style_is( RelatedPostsRenderer::STYLE_HANDLE, 'enqueued' ) );

		// No heading: the section is named for screen readers instead.
		$html = $this->renderer()->render( $this->get( $current ), array( 'heading' => '' ) );
		$this->assertStringContainsString( 'aria-label="Related posts"', $html );
		$this->assertStringNotContainsString( '<h2', $html );

		// Nothing related: nothing at all.
		add_filter( 'eorb_related_posts', '__return_empty_array' );
		$this->assertSame( '', $this->renderer()->render( $this->get( $current ) ) );
	}

	/**
	 * The block renders with its attributes and the block wrapper.
	 *
	 * @covers TC-CORE-023e
	 */
	public function test_block_is_registered_and_renders_on_the_server(): void {
		$this->assertTrue( \WP_Block_Type_Registry::get_instance()->is_registered( ArticlesFrontEnd::RELATED_BLOCK ) );
		$current = $this->post();
		$this->post_days_ago( 1 );
		$this->go_to( get_permalink( $current ) );
		the_post();

		$html = do_blocks( '<!-- wp:editorialorbit/related-posts {"count":1,"layout":"list","showImage":false,"heading":"More"} /-->' );

		$this->assertStringContainsString( 'wp-block-editorialorbit-related-posts', $html );
		$this->assertStringContainsString( 'eorb-related-posts--list', $html );
		$this->assertStringContainsString( '>More</h2>', $html );
		$this->assertSame( 1, substr_count( $html, '<li' ) );
		$this->assertStringNotContainsString( '<img', $html );
	}

	/**
	 * Automatic placement: off by default; on for the chosen types, after the text of the main
	 * single post only, and not when the text already has the block or the shortcode.
	 *
	 * @covers TC-CORE-023f
	 */
	public function test_automatic_placement_follows_the_setting(): void {
		$current = $this->post( array( 'post_content' => 'Body text.' ) );
		$this->post_days_ago( 1 );

		$this->assertStringNotContainsString( 'eorb-related-posts', $this->content_of( $current ) );

		$this->set_settings(
			array(
				'related_auto'       => true,
				'related_post_types' => array( 'page' ),
			)
		);
		$this->assertStringNotContainsString( 'eorb-related-posts', $this->content_of( $current ) );

		$this->set_settings(
			array(
				'related_auto'       => true,
				'related_post_types' => array( 'post' ),
			)
		);
		$content = $this->content_of( $current );
		$this->assertStringContainsString( 'eorb-related-posts', $content );
		$this->assertGreaterThan( strpos( $content, 'Body text.' ), strpos( $content, 'eorb-related-posts' ) );

		// Already in the text: once only.
		$with_code = $this->post( array( 'post_content' => 'Text [eorb_related_posts count="1"]' ) );
		$this->assertSame( 1, substr_count( $this->content_of( $with_code ), '<section' ) );

		// Not in feeds.
		$this->go_to( get_feed_link() );
		$this->assertStringNotContainsString( 'eorb-related-posts', (string) apply_filters( 'the_content', 'Feed text' ) );
	}

	/**
	 * `[eorb_related_posts]` takes count, layout, image, date, excerpt and heading.
	 *
	 * @covers TC-CORE-023g
	 */
	public function test_shortcode_takes_its_attributes(): void {
		$current = $this->post();
		$this->post_days_ago( 1 );
		$this->post_days_ago( 2 );
		$this->go_to( get_permalink( $current ) );
		the_post();

		$html = do_shortcode( '[eorb_related_posts count="2" layout="list" image="no" date="no" excerpt="yes" heading="Also read"]' );

		$this->assertStringContainsString( 'eorb-related-posts--list', $html );
		$this->assertSame( 2, substr_count( $html, '<li' ) );
		$this->assertStringNotContainsString( '<time', $html );
		$this->assertStringContainsString( '>Also read</h2>', $html );
	}

	/**
	 * Rendering never calls out.
	 *
	 * @covers TC-CORE-023l
	 */
	public function test_no_outgoing_requests(): void {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		$current = $this->post();
		$this->post_days_ago( 1 );

		$this->renderer()->render( $this->get( $current ) );

		$this->assertSame( 0, $calls );
	}

	/**
	 * `the_content` for a post's single view.
	 *
	 * @param int $post_id Post.
	 */
	private function content_of( int $post_id ): string {
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( have_posts() );
		the_post();
		$this->assertTrue( in_the_loop() );
		$this->settings()->forget();

		return (string) apply_filters( 'the_content', get_post_field( 'post_content', $post_id ) );
	}
}
