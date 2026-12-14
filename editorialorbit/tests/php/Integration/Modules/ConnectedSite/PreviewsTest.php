<?php
/**
 * Preview copies on a connected site (M2-T30; EO-HUB-003, EO-HUB-018).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the tests fire WordPress's and plugins' own hooks and set core globals.

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Core\Previews\PreviewExclusion;
use EditorialOrbit\Core\Previews\PreviewLink as CorePreviewLink;
use EditorialOrbit\Plugin;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Previews\PreviewCopies;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Previews\PreviewLink;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Schema\Schemas;

/**
 * One copy per task, refreshed in place; excluded from every list; signed link that expires and
 * dies with the pairing; delete and the 48-hour sweep.
 *
 * @covers TC-HUB-003
 * @covers TC-HUB-003b
 * @covers TC-HUB-003c
 * @covers TC-HUB-003d
 * @covers TC-HUB-003e
 * @covers TC-HUB-003f
 * @covers TC-HUB-003h
 * @covers TC-HUB-018b
 */
final class PreviewsTest extends IntegrationTestCase {

	/**
	 * Task key.
	 *
	 * @var string
	 */
	private string $task_key = '';

	public function set_up(): void {
		parent::set_up();
		$this->allow_cdn();
		$this->pair();
		$this->task_key = $this->master->identity['master_id'] . ':42';
	}

	/**
	 * Create or refresh the task's copy.
	 *
	 * @param array<string, mixed> $changes Payload changes.
	 * @return array<string, mixed>
	 */
	private function preview( array $changes = array() ): array {
		$response = $this->signed( 'PUT', '/connector/previews/' . $this->task_key, array(), $this->payload( $changes ) );
		$this->assertContains( $response->get_status(), array( 200, 201 ), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * Parse a preview URL's arguments.
	 *
	 * @param string $url URL.
	 * @return array<string, string>
	 */
	private static function args( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );

		return $args;
	}

	public function test_preview_creates_one_copy_and_refreshes_it_in_place(): void {
		$first = $this->preview(
			array(
				'featured_image' => array(
					'url'    => 'https://cdn.lumen.test/p.png',
					'sha256' => self::png_sha256(),
				),
			)
		);
		$this->assertSame( array(), Schemas::validate( 'preview-response', $first ) );
		$this->assertTrue( $first['created'] );

		$post = get_post( $first['post_id'] );
		$this->assertSame( PreviewCopies::STATUS, $post->post_status );
		$this->assertStringStartsWith( 'eorb-preview-', $post->post_name );
		$link = json_decode( (string) get_post_meta( $post->ID, '_eorb_preview_of_task', true ), true );
		$this->assertSame( '42', $link['task_id'] );

		$args = self::args( $first['preview_url'] );
		$this->assertSame( (string) $post->ID, $args['eorb_preview'] );
		$this->assertEqualsWithDelta( time() + 3600, (int) $args['eorb_exp'], 5 );
		$this->assertSame( PreviewLink::VALID, $this->connector->preview_links->verify( $args['eorb_preview'], $args['eorb_exp'], $args['eorb_sig'] ) );

		$second = $this->preview( array( 'title' => 'Edited before approval' ) );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $first['post_id'], $second['post_id'] );
		$this->assertSame( 'Edited before approval', get_post( $first['post_id'] )->post_title );
		$this->assertCount( 1, $this->connector->previews()->ids() );
		$this->assertSame( array(), $this->connector->events->all(), 'Previews raise no webhooks.' );

		// The real post later gets its own slug: the copy never takes it.
		$real = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload() )->get_data();
		$this->assertSame( 'q4-pricing-explainer', $real['slug'] );
	}

	public function test_copies_are_left_out_of_every_list(): void {
		$copy = $this->preview( array( 'title' => 'Secret launch' ) )['post_id'];
		self::factory()->post->create( array( 'post_title' => 'Public post' ) );

		$this->go_to( home_url( '/' ) );
		$this->assertNotContains( $copy, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );

		$this->go_to( home_url( '/?s=Secret' ) );
		$this->assertSame( 0, $GLOBALS['wp_query']->post_count );

		$this->go_to( home_url( '/?feed=rss2' ) );
		$this->assertNotContains( $copy, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );

		$asked = new \WP_Query(
			array(
				'post_status' => array( 'publish', PreviewCopies::STATUS ),
				'post_type'   => 'post',
			)
		);
		$this->assertNotContains( $copy, wp_list_pluck( $asked->posts, 'ID' ) );
		$by_id = new \WP_Query(
			array(
				'p'           => $copy,
				'post_status' => 'any',
			)
		);
		$this->assertSame( 0, $by_id->post_count );

		wp_set_current_user( $this->admin );
		$rest = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertNotContains( $copy, wp_list_pluck( $rest->get_data(), 'id' ) );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_param( 'status', array( 'publish', 'draft' ) );
		$this->assertNotContains( $copy, wp_list_pluck( rest_do_request( $request )->get_data(), 'id' ) );
		$search = new \WP_REST_Request( 'GET', '/wp/v2/search' );
		$search->set_param( 'search', 'Secret' );
		$this->assertSame( array(), rest_do_request( $search )->get_data() );
		wp_set_current_user( 0 );

		$sitemap = apply_filters( 'wp_sitemaps_posts_query_args', array( 'post_status' => array( 'publish', PreviewCopies::STATUS ) ), 'post' );
		$this->assertSame( array( 'publish' ), $sitemap['post_status'] );
		$this->assertContains( $copy, apply_filters( 'wpseo_exclude_from_sitemap_by_post_ids', array() ) );
		$this->assertFalse( apply_filters( 'rank_math/sitemap/entry', array( 'loc' => 'x' ), 'post', get_post( $copy ) ) );
		$this->assertSame( 0, apply_filters( 'wp_revisions_to_keep', 10, get_post( $copy ) ) );
	}

	public function test_the_signed_link_renders_the_copy_privately(): void {
		$data      = $this->preview();
		$exclusion = self::exclusion();
		$exclusion->reset();
		$link = self::args( $data['preview_url'] );
		$_GET = $link;
		$this->go_to( $data['preview_url'] );

		// The link is signed with the connector's key, not this site's own preview key: Core
		// accepts it through `eorb_preview_link_secrets` while paired (R334, R787).
		$this->assertNotSame( CorePreviewLink::sign( (int) $link['eorb_preview'], (int) $link['eorb_exp'] ), $link['eorb_sig'] );
		$this->assertSame( array( CorePreviewLink::VALID, $data['post_id'] ), $exclusion->signed_request() );
		$this->assertTrue( is_singular() );
		$this->assertSame( $data['post_id'], get_queried_object_id() );
		$this->assertSame( array( $data['post_id'] ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->assertSame( 'no-store, no-cache, must-revalidate, max-age=0, private', $exclusion->headers()['Cache-Control'] );
		$this->assertStringStartsWith( 'noindex, nofollow', $exclusion->headers()['X-Robots-Tag'] );
		$exclusion->prepare_page();
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertNotFalse( has_filter( 'wp_robots', 'wp_robots_no_robots' ) );

		// Without the signed link, the copy doesn't open by its ID.
		$_GET = array();
		$exclusion->reset();
		$this->go_to( add_query_arg( 'p', $data['post_id'], home_url( '/' ) ) );
		$this->assertSame( array(), $GLOBALS['wp_query']->posts );
		$exclusion->reset();
	}

	public function test_expired_or_tampered_links_are_refused(): void {
		$data  = $this->preview();
		$args  = self::args( $data['preview_url'] );
		$links = $this->connector->preview_links;

		$later = new PreviewLink(
			function (): ?string {
				$keys = $this->connector->settings->hub_keys();
				return null === $keys ? null : PreviewLink::derive_secret( $keys->secret_key );
			},
			static fn(): int => time() + 61 * 60
		);
		$this->assertSame( PreviewLink::EXPIRED, $later->verify( $args['eorb_preview'], $args['eorb_exp'], $args['eorb_sig'] ) );

		$sig = $args['eorb_sig'];
		$sig = ( 'a' === $sig[0] ? 'b' : 'a' ) . substr( $sig, 1 );
		$this->assertSame( PreviewLink::INVALID, $links->verify( $args['eorb_preview'], $args['eorb_exp'], $sig ) );
		$this->assertSame( PreviewLink::INVALID, $links->verify( $args['eorb_preview'], (string) ( (int) $args['eorb_exp'] + 60 ), $args['eorb_sig'] ) );

		$exclusion = self::exclusion();
		$exclusion->reset();
		$this->assertSame(
			array( CorePreviewLink::INVALID, 0 ),
			$exclusion->signed_request(
				array(
					'eorb_preview' => $args['eorb_preview'],
					'eorb_exp'     => $args['eorb_exp'],
					'eorb_sig'     => $sig,
				)
			)
		);
		// A link the connector signed that has run out is refused as expired.
		$keys = $this->connector->settings->hub_keys();
		$this->assertNotNull( $keys );
		$past = (string) ( time() - 60 );
		$exclusion->reset();
		$this->assertSame(
			array( CorePreviewLink::EXPIRED, 0 ),
			$exclusion->signed_request(
				array(
					'eorb_preview' => $args['eorb_preview'],
					'eorb_exp'     => $past,
					'eorb_sig'     => hash_hmac( 'sha256', $args['eorb_preview'] . '.' . $past, PreviewLink::derive_secret( $keys->secret_key ) ),
				)
			)
		);
		$exclusion->reset();
	}

	public function test_revoking_the_pairing_ends_every_link(): void {
		$args = self::args( $this->preview()['preview_url'] );
		$this->as_user( $this->admin, 'DELETE', '/pairing' );

		$this->assertSame( PreviewLink::INVALID, $this->connector->preview_links->verify( $args['eorb_preview'], $args['eorb_exp'], $args['eorb_sig'] ) );
		$exclusion = self::exclusion();
		$exclusion->reset();
		$this->assertSame( array( CorePreviewLink::INVALID, 0 ), $exclusion->signed_request( $args ) );
		$exclusion->reset();
	}

	/**
	 * Core's preview exclusion, which renders copies on this site (connector-core's
	 * `owns_previews` is false in the one plugin, M7-T08).
	 */
	private static function exclusion(): PreviewExclusion {
		return Plugin::instance()->container()->get( PreviewExclusion::class );
	}

	public function test_delete_removes_the_copy_its_revisions_and_preview_only_media(): void {
		$data       = $this->preview(
			array(
				'featured_image' => array(
					'url'    => 'https://cdn.lumen.test/only.png',
					'sha256' => hash( 'sha256', 'x' ),
				),
			)
		);
		$data       = $this->preview(
			array(
				'featured_image' => array(
					'url'    => 'https://cdn.lumen.test/only.png',
					'sha256' => self::png_sha256(),
				),
			)
		);
		$attachment = (int) get_post_thumbnail_id( $data['post_id'] );
		$this->assertGreaterThan( 0, $attachment );
		$this->assertSame( '1', get_post_meta( $attachment, '_eorb_preview_only', true ) );

		$response = $this->signed( 'DELETE', '/connector/previews/' . $this->task_key );

		$this->assertSame( array( 'deleted' => true ), $response->get_data() );
		$this->assertNull( get_post( $data['post_id'] ) );
		$this->assertNull( get_post( $attachment ) );
		$this->assertSame( array(), wp_get_post_revisions( $data['post_id'] ) );
		$this->assertSame( array( 'deleted' => false ), $this->signed( 'DELETE', '/connector/previews/' . $this->task_key )->get_data() );
	}

	public function test_daily_sweep_deletes_copies_older_than_48_hours(): void {
		$old            = $this->preview()['post_id'];
		$this->task_key = $this->master->identity['master_id'] . ':43';
		$fresh          = $this->preview( array( 'title' => 'Fresh' ) )['post_id'];

		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - 49 * HOUR_IN_SECONDS ) ), array( 'ID' => $old ) );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - 47 * HOUR_IN_SECONDS ) ), array( 'ID' => $fresh ) );
		clean_post_cache( $old );
		clean_post_cache( $fresh );

		$this->assertSame( 1, $this->connector->previews()->sweep() );
		$this->assertNull( get_post( $old ) );
		$this->assertNotNull( get_post( $fresh ) );
		$this->assertNotFalse( wp_next_scheduled( 'eorb_preview_sweep' ), 'The sweep is scheduled while paired.' );
	}
}
