<?php
/**
 * The featured image on a connected site, through the real receive path (M2-T57, EO-WF-042, R66).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

/**
 * Signed `PUT /connector/publications/{remote_id}` with the main site's `featured_image` and
 * `seo.og` blocks (the shape `PayloadBuilder` sends, `Sites\FeaturedImageTest`): the thumbnail,
 * its alt text and caption, the Open Graph image keys of Yoast and Rank Math, link mode, a
 * failed sideload, removal, and a site edit of the image.
 */
final class FeaturedImageTest extends IntegrationTestCase {

	/**
	 * Image bytes served at `https://cdn.lumen.test/fi/{name}`.
	 *
	 * @var array<string, string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		$this->allow_cdn();
		// After the shared 1×1 PNG answer (priority 20), which would overwrite these files.
		$this->add( 'pre_http_request', array( $this, 'serve' ), 25 );
		foreach ( array( 'lumen-onboarding-dashboard.png', 'lumen-onboarding-dashboard-1200x630.png', 'team-templates.png', 'team-templates-1200x630.png' ) as $n => $name ) {
			$this->files[ $name ] = self::png( 40 * $n, 120, 200 - 30 * $n );
		}
		$this->pair();
	}

	/**
	 * Sync to two sites with an override on one: blog (Yoast) gets the task's image, emea
	 * (Rank Math) its own; both get the share image's keys.
	 *
	 * @covers TC-WF-042
	 */
	public function test_the_image_and_its_share_keys_reach_yoast_and_rank_math_sites(): void {
		$this->seo_plugin( 'yoast' );
		$blog = $this->send( 'pt_blog', $this->with_image( 'lumen-onboarding-dashboard', 'Lumen onboarding dashboard' ) );
		$this->assertSame( 201, $blog->get_status(), (string) wp_json_encode( $blog->get_data() ) );
		$post = (int) $blog->get_data()['post_id'];

		$thumbnail = (int) get_post_thumbnail_id( $post );
		$this->assertSame( $thumbnail, $blog->get_data()['featured_image_id'] );
		$this->assertSame( $this->sha( 'lumen-onboarding-dashboard.png' ), get_post_meta( $thumbnail, '_eorb_hub_media_sha256', true ) );
		$this->assertSame( 'Lumen onboarding dashboard', get_post_meta( $thumbnail, '_wp_attachment_image_alt', true ) );
		$featured = json_decode( (string) get_post_meta( $post, '_eorb_featured_image', true ), true );
		$this->assertSame( 'Lumen onboarding dashboard', $featured['alt'] );
		$this->assertSame( 'The new onboarding', $featured['caption'] );
		$this->assertSame( 812, $featured['master_attachment_id'] );

		$og     = $this->attachment( 'lumen-onboarding-dashboard-1200x630.png' );
		$og_url = (string) wp_get_attachment_image_url( $og, 'full' );
		$this->assertGreaterThan( 0, $og );
		$this->assertSame( $og_url, get_post_meta( $post, '_yoast_wpseo_opengraph-image', true ) );
		$this->assertSame( (string) $og, get_post_meta( $post, '_yoast_wpseo_opengraph-image-id', true ) );
		$this->assertSame( $og_url, get_post_meta( $post, '_yoast_wpseo_twitter-image', true ) );
		$this->assertSame( (string) $og, get_post_meta( $post, '_yoast_wpseo_twitter-image-id', true ) );
		$this->assertSame(
			array( '_yoast_wpseo_opengraph-image', '_yoast_wpseo_opengraph-image-id', '_yoast_wpseo_twitter-image', '_yoast_wpseo_twitter-image-id' ),
			get_post_meta( $post, '_eorb_seo_written', true )
		);

		$this->seo_plugin( 'rank_math' );
		$emea = $this->send( 'pt_emea', array( 'slug' => 'q4-emea' ) + $this->with_image( 'team-templates', 'Lumen team templates gallery', true ) );
		$this->assertSame( 201, $emea->get_status(), (string) wp_json_encode( $emea->get_data() ) );
		$emea_post = (int) $emea->get_data()['post_id'];
		$emea_img  = (int) get_post_thumbnail_id( $emea_post );
		$this->assertNotSame( $thumbnail, $emea_img, 'emea has its own image.' );
		$this->assertSame( $this->sha( 'team-templates.png' ), get_post_meta( $emea_img, '_eorb_hub_media_sha256', true ) );
		$this->assertSame( 'Lumen team templates gallery', get_post_meta( $emea_img, '_wp_attachment_image_alt', true ) );

		$emea_og = $this->attachment( 'team-templates-1200x630.png' );
		$this->assertSame( (string) wp_get_attachment_image_url( $emea_og, 'full' ), get_post_meta( $emea_post, 'rank_math_facebook_image', true ) );
		$this->assertSame( (string) $emea_og, get_post_meta( $emea_post, 'rank_math_facebook_image_id', true ) );
		$this->assertSame( 'on', get_post_meta( $emea_post, 'rank_math_twitter_use_facebook', true ) );
		$this->assertSame( '', get_post_meta( $emea_post, '_yoast_wpseo_opengraph-image', true ) );

		$this->assertSame( $thumbnail, (int) get_post_thumbnail_id( $post ), 'blog keeps the task\'s image.' );
	}

	/**
	 * The same payload again is a no-op; a new alt text updates the post without adding files.
	 *
	 * @covers TC-WF-042b
	 */
	public function test_updates_reuse_the_files_by_hash(): void {
		$this->seo_plugin( 'yoast' );
		$payload = $this->with_image( 'lumen-onboarding-dashboard', 'Lumen onboarding dashboard' );
		$post    = (int) $this->send( 'pt_blog', $payload )->get_data()['post_id'];
		$files   = $this->attachments();
		$fetched = count( $this->cdn_requests() );
		$this->assertSame( 2, $fetched, 'The featured image and its share image, once each.' );

		$again = $this->send( 'pt_blog', $payload );
		$this->assertTrue( $again->get_data()['unchanged'] );

		$changed                              = $payload;
		$changed['featured_image']['alt']     = 'Onboarding dashboard, new layout';
		$changed['featured_image']['caption'] = 'The onboarding, rebuilt';
		$changed['seo']['og']['image_alt']    = 'Onboarding dashboard, new layout';
		$changed['content_hash']              = str_repeat( 'c', 64 );
		$update                               = $this->send( 'pt_blog', $changed );
		$this->assertSame( 200, $update->get_status() );
		$this->assertFalse( $update->get_data()['unchanged'] );

		$this->assertSame( 'Onboarding dashboard, new layout', json_decode( (string) get_post_meta( $post, '_eorb_featured_image', true ), true )['alt'] );
		// The shared attachment keeps its own alt text; this post's featured image prints the new one.
		$this->assertSame( 'Lumen onboarding dashboard', get_post_meta( (int) get_post_thumbnail_id( $post ), '_wp_attachment_image_alt', true ) );
		$this->assertStringContainsString( 'alt="Onboarding dashboard, new layout"', get_the_post_thumbnail( $post ) );
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- in the loop, as a theme prints it.
		$this->assertSame( 'The onboarding, rebuilt', get_the_post_thumbnail_caption() );
		unset( $GLOBALS['post'] );
		$this->assertSame( $files, $this->attachments(), 'No new attachment: both files deduped by sha256.' );
		$this->assertCount( $fetched, $this->cdn_requests(), 'Nothing downloaded again.' );
	}

	/**
	 * Link mode: a linked attachment pointing at the CDN, no local file, only the URL keys.
	 *
	 * @covers TC-WF-042d
	 */
	public function test_link_mode_makes_a_linked_attachment_and_writes_only_url_keys(): void {
		$this->seo_plugin( 'yoast' );
		$payload                           = $this->with_image( 'lumen-onboarding-dashboard', 'Lumen onboarding dashboard' );
		$payload['media_mode']             = 'link';
		$payload['featured_image']['mode'] = 'link';
		$response                          = $this->send( 'pt_blog', $payload );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$post = (int) $response->get_data()['post_id'];

		$cdn       = 'https://cdn.lumen.test/fi/lumen-onboarding-dashboard.png';
		$thumbnail = (int) get_post_thumbnail_id( $post );
		$this->assertGreaterThan( 0, $thumbnail );
		$this->assertSame( $cdn, get_post_meta( $thumbnail, '_eorb_linked_url', true ) );
		$this->assertSame( '', (string) get_post_meta( $thumbnail, '_wp_attached_file', true ), 'No local file.' );
		$this->assertSame( $cdn, wp_get_attachment_url( $thumbnail ) );
		$this->assertSame( array(), $this->cdn_requests(), 'Link mode downloads nothing.' );

		$share = 'https://cdn.lumen.test/fi/lumen-onboarding-dashboard-1200x630.png';
		$this->assertSame( $share, get_post_meta( $post, '_yoast_wpseo_opengraph-image', true ) );
		$this->assertSame( $share, get_post_meta( $post, '_yoast_wpseo_twitter-image', true ) );
		$this->assertSame( array( '_yoast_wpseo_opengraph-image', '_yoast_wpseo_twitter-image' ), get_post_meta( $post, '_eorb_seo_written', true ) );
	}

	/**
	 * Someone changes the featured image on the site: its local hash changes, `post.updated`
	 * goes to the main site and the post is drifted; "Use the EditorialOrbit version" puts the
	 * main site's image back.
	 *
	 * @covers TC-WF-042f
	 */
	public function test_a_featured_image_changed_on_the_site_is_drift_and_master_wins_restores_it(): void {
		$payload   = $this->with_image( 'lumen-onboarding-dashboard', 'Lumen onboarding dashboard' );
		$post      = (int) $this->send( 'pt_blog', $payload )->get_data()['post_id'];
		$thumbnail = (int) get_post_thumbnail_id( $post );
		$this->assertSame( array(), $this->connector->events->all() );

		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Blog Editor',
			)
		);
		$theirs = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		wp_set_current_user( $editor );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $post );
		$request->set_param( 'featured_media', $theirs );
		$saved = rest_do_request( $request );
		wp_set_current_user( 0 );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->assertSame( $theirs, (int) get_post_thumbnail_id( $post ) );

		$this->assertSame( 'drifted', get_post_meta( $post, '_eorb_hub_drift', true ) );
		$events = array_values( array_filter( $this->connector->events->all(), static fn( array $e ): bool => 'post.updated' === $e['event'] ) );
		$this->assertCount( 1, $events );
		$this->assertSame( 'pt_blog', $events[0]['data']['remote_id'] );
		$this->assertSame( 'Blog Editor', $events[0]['data']['editor']['name'] );

		$resolved = $this->signed(
			'POST',
			'/connector/publications/pt_blog/resolve',
			array(),
			array(
				'winner'  => 'master',
				'payload' => $payload,
			)
		);
		$this->assertSame( 200, $resolved->get_status(), (string) wp_json_encode( $resolved->get_data() ) );
		$this->assertSame( $thumbnail, (int) get_post_thumbnail_id( $post ), 'The main site\'s image is back.' );
		$this->assertSame( 'none', get_post_meta( $post, '_eorb_hub_drift', true ) );
	}

	/**
	 * A file over the site's upload limit: the post is saved without a featured image and the
	 * answer says `media_failed` on `featured_image`; the same payload again tries once more.
	 *
	 * @covers TC-WF-042g
	 */
	public function test_a_failed_sideload_saves_the_post_without_the_image(): void {
		$limit    = static fn(): int => 10;
		$this->add( 'eorb_hub_media_max_bytes', $limit );
		$payload  = $this->with_image( 'lumen-onboarding-dashboard', 'Lumen onboarding dashboard' );
		$response = $this->send( 'pt_blog', $payload );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$post = (int) $response->get_data()['post_id'];
		$this->assertInstanceOf( \WP_Post::class, get_post( $post ), 'The post is saved.' );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $post ) );
		$this->assertNull( $response->get_data()['featured_image_id'] );
		$this->assertContains(
			array(
				'code'  => 'media_failed',
				'field' => 'featured_image',
			),
			$response->get_data()['warnings']
		);

		// Try again on the main site sends the same payload (same hash): it isn't a no-op while
		// the image is missing.
		remove_filter( 'eorb_hub_media_max_bytes', $limit, 10 );
		$retry = $this->send( 'pt_blog', $payload );
		$this->assertFalse( $retry->get_data()['unchanged'] );
		$this->assertSame( array(), $retry->get_data()['warnings'] );
		$this->assertGreaterThan( 0, (int) get_post_thumbnail_id( $post ) );
	}

	/**
	 * Removing the featured image: the thumbnail goes on both sites, only the keys in
	 * `_eorb_seo_written` are cleared, a hand-set value elsewhere stays, and the files stay in
	 * the Media Library.
	 *
	 * @covers TC-WF-042h
	 */
	public function test_removing_the_image_clears_only_the_keys_we_wrote(): void {
		$this->seo_plugin( 'yoast' );
		$blog = (int) $this->send( 'pt_blog', $this->with_image( 'lumen-onboarding-dashboard', 'Lumen onboarding dashboard' ) )->get_data()['post_id'];
		$this->seo_plugin( 'rank_math' );
		$emea  = (int) $this->send( 'pt_emea', array( 'slug' => 'q4-emea' ) + $this->with_image( 'team-templates', 'Lumen team templates gallery', true ) )->get_data()['post_id'];
		$files = $this->attachments();
		$this->assertCount( 4, $files );

		// Set by hand: an OG image on a detached copy of another post, an OG title on blog's post.
		$other = self::factory()->post->create( array( 'post_title' => 'Detached copy' ) );
		update_post_meta( $other, '_yoast_wpseo_opengraph-image', 'https://blog.lumen.test/hand-picked.png' );
		update_post_meta( $blog, '_yoast_wpseo_opengraph-title', 'Chosen by the blog team' );

		$removed = array(
			'featured_image' => null,
			'seo'            => array(),
			'content_hash'   => str_repeat( 'd', 64 ),
		);
		$this->seo_plugin( 'yoast' );
		$this->assertSame( 200, $this->send( 'pt_blog', $removed + $this->payload( array( 'remote_id' => 'pt_blog' ) ) )->get_status() );
		$this->seo_plugin( 'rank_math' );
		$this->assertSame(
			200,
			$this->send(
				'pt_emea',
				$removed + $this->payload(
					array(
						'remote_id' => 'pt_emea',
						'slug'      => 'q4-emea',
					)
				)
			)->get_status()
		);

		foreach ( array( $blog, $emea ) as $post ) {
			$this->assertSame( 0, (int) get_post_thumbnail_id( $post ) );
			$this->assertSame( '', get_post_meta( $post, '_eorb_featured_image', true ) );
			$this->assertSame( '', get_post_meta( $post, '_eorb_seo_written', true ) );
		}
		foreach ( array( '_yoast_wpseo_opengraph-image', '_yoast_wpseo_opengraph-image-id', '_yoast_wpseo_twitter-image', '_yoast_wpseo_twitter-image-id' ) as $key ) {
			$this->assertFalse( metadata_exists( 'post', $blog, $key ), $key );
		}
		foreach ( array( 'rank_math_facebook_image', 'rank_math_facebook_image_id', 'rank_math_twitter_use_facebook' ) as $key ) {
			$this->assertFalse( metadata_exists( 'post', $emea, $key ), $key );
		}
		$this->assertSame( 'Chosen by the blog team', get_post_meta( $blog, '_yoast_wpseo_opengraph-title', true ), 'A key we never wrote stays.' );
		$this->assertSame( 'https://blog.lumen.test/hand-picked.png', get_post_meta( $other, '_yoast_wpseo_opengraph-image', true ) );

		$this->assertSame( $files, $this->attachments(), 'The sideloaded files stay in the Media Library.' );
		foreach ( $files as $file ) {
			$this->assertFileExists( (string) get_attached_file( $file ) );
		}
	}

	/**
	 * A payload with a featured image and its share image, as the main site builds it.
	 *
	 * @param string $name       File name without `.png`.
	 * @param string $alt        Alt text.
	 * @param bool   $overridden The site's own image.
	 * @return array<string, mixed>
	 */
	private function with_image( string $name, string $alt, bool $overridden = false ): array {
		$payload = $this->payload(
			array(
				'featured_image' => array(
					'mode'                 => 'sideload',
					'master_attachment_id' => $overridden ? 915 : 812,
					'url'                  => 'https://cdn.lumen.test/fi/' . $name . '.png',
					'sha256'               => $this->sha( $name . '.png' ),
					'mime'                 => 'image/png',
					'width'                => 4,
					'height'               => 4,
					'alt'                  => $alt,
					'caption'              => 'The new onboarding',
					'overridden'           => $overridden,
				),
				'media_mode'     => 'sideload',
				'seo'            => array(
					'og' => array(
						'image'        => 'https://cdn.lumen.test/fi/' . $name . '-1200x630.png',
						'image_width'  => 1200,
						'image_height' => 630,
						'image_alt'    => $alt,
						'image_sha256' => $this->sha( $name . '-1200x630.png' ),
					),
				),
			)
		);

		return $payload;
	}

	/**
	 * Send a publication.
	 *
	 * @param string               $remote_id Remote ID.
	 * @param array<string, mixed> $payload   Payload.
	 */
	private function send( string $remote_id, array $payload ): \WP_REST_Response {
		$payload['remote_id'] = $remote_id;

		return $this->signed( 'PUT', '/connector/publications/' . $remote_id, array(), $payload );
	}

	/**
	 * Say which SEO plugin the site has.
	 *
	 * @param string $plugin `yoast` or `rank_math`.
	 */
	private function seo_plugin( string $plugin ): void {
		remove_all_filters( 'eorb_hub_seo_plugin' );
		add_filter( 'eorb_hub_seo_plugin', static fn() => $plugin );
	}

	/**
	 * SHA-256 of a served file.
	 *
	 * @param string $name File name.
	 */
	private function sha( string $name ): string {
		return hash( 'sha256', $this->files[ $name ] );
	}

	/**
	 * The attachment sideloaded from a served file.
	 *
	 * @param string $name File name.
	 */
	private function attachment( string $name ): int {
		$ids = get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'fields'      => 'ids',
				'meta_key'    => '_eorb_hub_media_sha256', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test read.
				'meta_value'  => $this->sha( $name ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- test read.
			)
		);
		$this->assertCount( 1, $ids, $name );

		return (int) $ids[0];
	}

	/**
	 * IDs of every sideloaded attachment.
	 *
	 * @return list<int>
	 */
	private function attachments(): array {
		$ids = array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => -1,
					'meta_key'       => '_eorb_hub_media_sha256', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test read.
				)
			)
		);
		sort( $ids );

		return $ids;
	}

	/**
	 * Requests to the fake CDN.
	 *
	 * @return list<array{url: string, method: string}>
	 */
	private function cdn_requests(): array {
		return array_values( array_filter( $this->http, static fn( array $r ): bool => str_starts_with( $r['url'], 'https://cdn.lumen.test/' ) ) );
	}

	/**
	 * `pre_http_request`: serve the test's files under `https://cdn.lumen.test/fi/`.
	 *
	 * @param mixed $pre  Short-circuit.
	 * @param mixed $args Args.
	 * @param mixed $url  URL.
	 * @return mixed
	 */
	public function serve( $pre, $args, $url ) {
		$name = is_string( $url ) && str_starts_with( $url, 'https://cdn.lumen.test/fi/' ) ? substr( $url, strlen( 'https://cdn.lumen.test/fi/' ) ) : '';
		if ( ! isset( $this->files[ $name ] ) ) {
			return $pre;
		}
		if ( ! empty( $args['stream'] ) && is_string( $args['filename'] ?? null ) ) {
			file_put_contents( $args['filename'], $this->files[ $name ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture, as the HTTP API's stream would.
		}

		return array(
			'headers'  => array( 'content-type' => 'image/png' ),
			'body'     => empty( $args['stream'] ) ? $this->files[ $name ] : '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => $args['filename'] ?? null,
		);
	}

	/**
	 * A small PNG of one colour.
	 *
	 * @param int $red   Red.
	 * @param int $green Green.
	 * @param int $blue  Blue.
	 */
	private static function png( int $red, int $green, int $blue ): string {
		$image = imagecreatetruecolor( 4, 4 );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, $red, $green, $blue ) );
		ob_start();
		imagepng( $image );

		return (string) ob_get_clean();
	}
}
