<?php
/**
 * Receiving publications (M2-T27; EO-HUB-002, EO-HUB-012).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the tests fire WordPress's and plugins' own hooks and set core globals.

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Schema\Schemas;

/**
 * Create, no-op, update, media, SEO for Yoast, Rank Math and neither, fields, unpublish and
 * trash, kses, invalid payloads, refused media addresses.
 *
 * @covers TC-HUB-002
 * @covers TC-HUB-002b
 * @covers TC-HUB-002c
 * @covers TC-HUB-002f
 * @covers TC-HUB-002g
 * @covers TC-HUB-002h
 * @covers TC-HUB-002i
 * @covers TC-HUB-012
 * @covers TC-HUB-012b
 * @covers TC-HUB-012c
 */
final class PublicationsTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 3 ) . '/Integration/Core/Fields/acf-stub.php';
		$this->allow_cdn();
		register_post_meta(
			'post',
			'subtitle',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => false,
			)
		);
		$this->pair();
	}

	public function tear_down(): void {
		unregister_post_meta( 'post', 'subtitle' );
		parent::tear_down();
	}

	/**
	 * The full §6 payload against this site.
	 *
	 * @param int $author   Site user.
	 * @param int $category Category.
	 * @return array<string, mixed>
	 */
	private function full_payload( int $author, int $category ): array {
		return $this->payload(
			array(
				'master_task_id' => 'task_42',
				'target_id'      => 9,
				'author'         => array( 'remote_user_id' => $author ),
				'terms'          => array(
					'category' => array( $category ),
					'post_tag' => array( 'tiers' ),
				),
				'featured_image' => array(
					'mode'                 => 'sideload',
					'master_attachment_id' => 812,
					'url'                  => 'https://cdn.lumen.test/pricing.png',
					'sha256'               => self::png_sha256(),
					'mime'                 => 'image/png',
					'alt'                  => 'Pricing tiers chart',
					'caption'              => 'The three new tiers',
				),
				'media_mode'     => 'sideload',
				'seo'            => array(
					'title'         => 'Pricing | Lumen',
					'description'   => 'How the tiers work',
					'focus_keyword' => 'pricing',
					'canonical'     => 'https://emea.lumen.com/q4-pricing/',
					'og'            => array(
						'title'       => 'Pricing',
						'description' => 'Tiers',
					),
				),
				'fields'         => array(
					'acf'  => array( 'field_abc123' => 'EMEA' ),
					'meta' => array(
						'subtitle'     => 'Three tiers',
						'_not_allowed' => 'x',
					),
				),
				'approval'       => array(
					'approved_by' => 'Sam (master)',
					'approved_at' => '2026-11-10T15:02:00Z',
				),
			)
		);
	}

	public function test_a_publication_creates_the_post_with_everything_on_it(): void {
		$this->add( 'eorb_hub_seo_plugin', static fn() => 'yoast' );
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$category = self::factory()->category->create( array( 'name' => 'Pricing' ) );
		$payload  = $this->full_payload( $author, $category );
		$this->assertSame( array(), Schemas::validate( 'publication', $payload ) );

		$response = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $payload );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( array(), Schemas::validate( 'publication-response', $data ) );
		$this->assertSame( $payload['content_hash'], $data['content_hash'] );
		$this->assertSame( 'publish', $data['status'] );

		$post = get_post( $data['post_id'] );
		$this->assertSame( 'Q4 pricing explainer', $post->post_title );
		$this->assertSame( 'q4-pricing-explainer', $post->post_name );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $post->post_content );
		$this->assertSame( 'How the new tiers work.', $post->post_excerpt );
		$this->assertSame( $author, (int) $post->post_author );
		$this->assertSame( array( $category ), wp_get_post_categories( $post->ID ) );
		$this->assertSame( array( 'tiers' ), wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ) );

		$thumbnail = (int) get_post_thumbnail_id( $post );
		$this->assertGreaterThan( 0, $thumbnail );
		$this->assertSame( 'Pricing tiers chart', get_post_meta( $thumbnail, '_wp_attachment_image_alt', true ) );
		$this->assertSame( self::png_sha256(), get_post_meta( $thumbnail, '_eorb_hub_media_sha256', true ) );

		$this->assertSame( 'Pricing | Lumen', get_post_meta( $post->ID, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'How the tiers work', get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ) );
		$this->assertSame( 'pricing', get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true ) );
		$this->assertSame( 'https://emea.lumen.com/q4-pricing/', get_post_meta( $post->ID, '_yoast_wpseo_canonical', true ) );
		$this->assertSame( 'Pricing', get_post_meta( $post->ID, '_yoast_wpseo_opengraph-title', true ) );
		$this->assertSame( 'Tiers', get_post_meta( $post->ID, '_yoast_wpseo_opengraph-description', true ) );

		// The ACF stand-in shared with the custom fields tests stores a field under its key.
		$this->assertSame( 'EMEA', get_post_meta( $post->ID, 'field_abc123', true ) );
		$this->assertSame( 'Three tiers', get_post_meta( $post->ID, 'subtitle', true ) );
		$this->assertSame( '', get_post_meta( $post->ID, '_not_allowed', true ) );
		$this->assertContains(
			array(
				'code'  => 'field_ignored',
				'field' => 'meta._not_allowed',
			),
			$data['warnings']
		);

		$origin = json_decode( (string) get_post_meta( $post->ID, '_eorb_hub_origin', true ), true );
		$this->assertSame( $this->master->identity['master_id'], $origin['master_id'] );
		$this->assertSame( 'pt_01', $origin['remote_id'] );
		$this->assertSame( 9, $origin['target_id'] );
		$this->assertSame( 'none', get_post_meta( $post->ID, '_eorb_hub_drift', true ) );
		$this->assertSame( 'Sam (master)', json_decode( (string) get_post_meta( $post->ID, '_eorb_hub_approval', true ), true )['approved_by'] );
	}

	public function test_same_hash_is_a_no_op_and_a_new_hash_updates_the_same_post(): void {
		$payload = $this->payload();
		$post_id = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $payload )->get_data()['post_id'];
		$before  = get_post( $post_id );
		$revs    = count( wp_get_post_revisions( $post_id ) );

		$again = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $payload );
		$this->assertSame( 200, $again->get_status() );
		$this->assertTrue( $again->get_data()['unchanged'] );
		$this->assertSame( $before->post_modified_gmt, get_post( $post_id )->post_modified_gmt );
		$this->assertCount( $revs, wp_get_post_revisions( $post_id ) );

		$changed = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload( array( 'title' => 'New tiers explained' ) ) );
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( $post_id, $changed->get_data()['post_id'] );
		$this->assertSame( 'New tiers explained', get_post( $post_id )->post_title );
		$this->assertCount(
			1,
			get_posts(
				array(
					'meta_key'    => '_eorb_hub_remote_id',
					'meta_value'  => 'pt_01',
					'post_status' => 'any',
				)
			)
		);
	}

	public function test_sideloaded_images_are_reused_and_link_mode_downloads_nothing(): void {
		$image = array(
			'url'    => 'https://cdn.lumen.test/pricing.png',
			'sha256' => self::png_sha256(),
			'alt'    => 'Chart',
		);
		$one   = $this->signed(
			'PUT',
			'/connector/publications/pt_a',
			array(),
			$this->payload(
				array(
					'remote_id'      => 'pt_a',
					'featured_image' => $image,
				)
			)
		)->get_data();
		$two   = $this->signed(
			'PUT',
			'/connector/publications/pt_b',
			array(),
			$this->payload(
				array(
					'remote_id'      => 'pt_b',
					'slug'           => 'other',
					'featured_image' => $image,
				)
			)
		)->get_data();

		$this->assertSame( $one['featured_image_id'], $two['featured_image_id'] );
		$this->assertCount(
			1,
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'meta_key'    => '_eorb_hub_media_sha256',
					'meta_value'  => self::png_sha256(),
				)
			)
		);
		$downloads = array_filter( $this->http, static fn( array $r ): bool => str_starts_with( $r['url'], 'https://cdn.lumen.test/' ) );
		$this->assertCount( 1, $downloads );

		$this->http = array();
		$linked     = $this->signed(
			'PUT',
			'/connector/publications/pt_c',
			array(),
			$this->payload(
				array(
					'remote_id'      => 'pt_c',
					'slug'           => 'linked',
					'media_mode'     => 'link',
					'content_html'   => '<p><img src="https://cdn.lumen.test/inline.png" alt="" /></p>',
					'featured_image' => array(
						'url'    => 'https://cdn.lumen.test/hero.jpg',
						'sha256' => str_repeat( 'e', 64 ),
						'mime'   => 'image/jpeg',
						'width'  => 1200,
						'height' => 630,
					),
				)
			)
		)->get_data();
		$this->assertSame( array(), array_filter( $this->http, static fn( array $r ): bool => str_starts_with( $r['url'], 'https://cdn.lumen.test/' ) ), 'Link mode fetches nothing.' );
		$this->assertStringContainsString( 'https://cdn.lumen.test/inline.png', get_post( $linked['post_id'] )->post_content );
		$this->assertSame( 'https://cdn.lumen.test/hero.jpg', wp_get_attachment_url( (int) $linked['featured_image_id'] ) );
		$this->assertSame( 'https://cdn.lumen.test/hero.jpg', wp_get_attachment_image_src( (int) $linked['featured_image_id'], 'thumbnail' )[0] );
	}

	public function test_media_route_refuses_private_addresses_without_fetching(): void {
		foreach ( array( 'http://169.254.169.254/latest/meta-data/', 'http://localhost/wp-admin/', 'http://127.0.0.1:8080/x.png', 'http://10.0.0.2/x.png' ) as $url ) {
			$response = $this->signed( 'POST', '/connector/media', array(), array( 'url' => $url ) );
			$this->assertSame( 400, $response->get_status(), $url );
			$this->assertSame( 'eorb_media_url_refused', $response->get_data()['code'] );
		}
		$fetched = array_filter( $this->http, static fn( array $r ): bool => ! str_starts_with( $r['url'], 'https://lumen.test' ) );
		$this->assertSame( array(), $fetched );

		$ok = $this->signed(
			'POST',
			'/connector/media',
			array(),
			array(
				'url'    => 'https://cdn.lumen.test/a.png',
				'sha256' => self::png_sha256(),
				'alt'    => 'A',
			)
		);
		$this->assertSame( 201, $ok->get_status() );
		$this->assertSame(
			200,
			$this->signed(
				'POST',
				'/connector/media',
				array(),
				array(
					'url'    => 'https://cdn.lumen.test/a.png',
					'sha256' => self::png_sha256(),
				)
			)->get_status()
		);

		$bad = $this->signed(
			'POST',
			'/connector/media',
			array(),
			array(
				'url'    => 'https://cdn.lumen.test/b.png',
				'sha256' => str_repeat( '0', 64 ),
			)
		);
		$this->assertSame( 'eorb_media_checksum', $bad->get_data()['code'] );
	}

	public function test_unpublish_then_trash_are_logged(): void {
		$post_id = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload() )->get_data()['post_id'];

		$draft = $this->signed( 'DELETE', '/connector/publications/pt_01', array( 'mode' => 'unpublish' ) );
		$this->assertSame(
			array(
				'post_id' => $post_id,
				'status'  => 'draft',
			),
			$draft->get_data()
		);
		$trash = $this->signed( 'DELETE', '/connector/publications/pt_01', array( 'mode' => 'trash' ) );
		$this->assertSame( 'trash', $trash->get_data()['status'] );

		$this->assertCount( 1, $this->connector->log->find( 'hub.publication_unpublished' ) );
		$this->assertCount( 1, $this->connector->log->find( 'hub.publication_trashed' ) );
		$this->assertSame( 404, $this->signed( 'DELETE', '/connector/publications/pt_zz', array( 'mode' => 'trash' ) )->get_status() );
	}

	/**
	 * Another site brings no script in, whether or not the acts-as user has `unfiltered_html` (R998).
	 *
	 * @dataProvider with_and_without_unfiltered_html
	 *
	 * @param bool $unfiltered Whether the acts-as user has it.
	 */
	public function test_scripts_are_filtered_whoever_the_request_acts_as( bool $unfiltered ): void {
		$this->add( 'map_meta_cap', fn( $caps, $cap, $user_id ) => 'unfiltered_html' === $cap && $user_id === $this->bot ? array( $unfiltered ? 'exist' : 'do_not_allow' ) : $caps );
		if ( $unfiltered ) {
			kses_remove_filters();
		}

		$post_id = $this->signed(
			'PUT',
			'/connector/publications/pt_x',
			array(),
			$this->payload(
				array(
					'remote_id'    => 'pt_x',
					'content_html' => '<p>Hi</p><script>alert(1)</script><img src="x.png" onerror="alert(2)" />',
				)
			)
		)->get_data()['post_id'];

		$content = get_post( $post_id )->post_content;
		$this->assertStringNotContainsString( '<script', $content );
		$this->assertStringNotContainsString( 'onerror', $content );
		$this->assertStringContainsString( '<p>Hi</p>', $content );
	}

	/**
	 * Both kinds of acts-as user.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public static function with_and_without_unfiltered_html(): array {
		return array(
			'with'    => array( true ),
			'without' => array( false ),
		);
	}

	public function test_invalid_payloads_write_nothing_and_unknown_fields_are_ignored(): void {
		$payload = $this->payload( array( 'post_type' => 'no_such_type' ) );
		unset( $payload['title'] );

		$response = $this->signed( 'PUT', '/connector/publications/pt_bad', array(), $payload );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_invalid_payload', $response->get_data()['code'] );
		$paths = array_column( $response->get_data()['data']['errors'], 'path' );
		$this->assertContains( '/title', $paths );
		$this->assertSame( 0, $this->connector->receiver()->find( 'pt_bad' ) );

		$extra = $this->signed(
			'PUT',
			'/connector/publications/pt_ok',
			array(),
			$this->payload(
				array(
					'remote_id'      => 'pt_ok',
					'slug'           => 'ok',
					'a_future_field' => array( 'x' => 1 ),
				)
			)
		);
		$this->assertSame( 201, $extra->get_status() );
	}

	public function test_rank_math_keys_get_the_values_sent_for_this_site(): void {
		$this->add( 'eorb_hub_seo_plugin', static fn() => 'rank_math' );
		$post_id = $this->signed(
			'PUT',
			'/connector/publications/pt_rm',
			array(),
			$this->payload(
				array(
					'remote_id' => 'pt_rm',
					'slug'      => 'rm',
					'seo'       => array(
						'title'         => 'EMEA title',
						'description'   => 'EMEA description',
						'focus_keyword' => 'emea',
						'canonical'     => 'https://emea.lumen.com/rm/',
						'noindex'       => true,
					),
				)
			)
		)->get_data()['post_id'];

		$this->assertSame( 'EMEA title', get_post_meta( $post_id, 'rank_math_title', true ) );
		$this->assertSame( 'EMEA description', get_post_meta( $post_id, 'rank_math_description', true ) );
		$this->assertSame( 'emea', get_post_meta( $post_id, 'rank_math_focus_keyword', true ) );
		$this->assertSame( 'https://emea.lumen.com/rm/', get_post_meta( $post_id, 'rank_math_canonical_url', true ) );
		$this->assertSame( array( 'noindex' ), get_post_meta( $post_id, 'rank_math_robots', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
	}

	public function test_without_an_seo_plugin_our_tags_are_printed_escaped(): void {
		$this->markTestSkipped( 'M7-T11: needs a real connected site (no editorial modules); in this suite the main site\'s modules are loaded.' );

		$post_id = $this->signed(
			'PUT',
			'/connector/publications/pt_eo',
			array(),
			$this->payload(
				array(
					'remote_id'  => 'pt_eo',
					'slug'       => 'eo-tags',
					'seo'        => array(
						'title'       => 'Fallback <title>',
						'description' => 'Say "hi" & <b>bye</b>',
						'canonical'   => 'https://emea.lumen.com/eo/',
						'og'          => array(
							'title' => 'OG "title"',
							'image' => 'https://cdn.lumen.test/og.jpg',
						),
					),
					'media_mode' => 'link',
				)
			)
		)->get_data()['post_id'];

		$this->assertSame( 'Fallback <title>', get_post_meta( $post_id, '_eorb_seo_title', true ) );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertSame( 'Fallback <title>', apply_filters( 'pre_get_document_title', '' ) );

		ob_start();
		do_action( 'wp' );
		wp_head();
		$head = (string) ob_get_clean();

		$this->assertStringContainsString( '<meta name="description" content="Say &quot;hi&quot; &amp; &lt;b&gt;bye&lt;/b&gt;" />', $head );
		$this->assertSame( 1, substr_count( $head, 'rel="canonical"' ) );
		$this->assertStringContainsString( '<link rel="canonical" href="https://emea.lumen.com/eo/" />', $head );
		$this->assertStringContainsString( '<meta property="og:title" content="OG &quot;title&quot;" />', $head );
		$this->assertStringContainsString( '<meta property="og:image" content="https://cdn.lumen.test/og.jpg" />', $head );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $head );
	}
}
