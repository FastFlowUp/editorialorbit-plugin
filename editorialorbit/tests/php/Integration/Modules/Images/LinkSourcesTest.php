<?php
/**
 * Version URLs for connected sites in `link` media mode (EO-IMG-007, EO-IMG-016, M3-T51,
 * M3-T59): the featured image and every image in the content carry `sources`, and the site
 * prints the same `<picture>`.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\ConnectorCore\Receive\LinkedPicture;
use EditorialOrbit\ConnectorCore\Receive\MediaSideloader;
use EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\Presets\FocalCrop;
use EditorialOrbit\Modules\Images\Sites\SitePresetMapper;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;

/**
 * Link-mode payloads and the receiving site's `<picture>`.
 *
 * @covers \EditorialOrbit\Modules\Images\Sites\SitePresetMapper
 * @covers \EditorialOrbit\ConnectorCore\Receive\LinkedPicture
 */
final class LinkSourcesTest extends ImagesTestCase {

	/**
	 * A mapper whose sites are emea (Hero / Social) and blog (its own sizes).
	 */
	private function mapper(): SitePresetMapper {
		$sites      = array(
			7 => Site::from_row(
				array(
					'id'       => 7,
					'url'      => 'https://emea.lumen.com',
					'name'     => 'emea.lumen.com',
					'status'   => 'connected',
					'settings' => (string) wp_json_encode(
						array(
							'media_mode' => 'link',
							'images'     => array(
								'featured_size' => 'hero',
								'share_size'    => 'social',
							),
						)
					),
				)
			),
			8 => Site::from_row(
				array(
					'id'       => 8,
					'url'      => 'https://blog.lumen.com',
					'name'     => 'blog.lumen.com',
					'status'   => 'connected',
					'settings' => (string) wp_json_encode(
						array(
							'media_mode' => 'sideload',
							'images'     => array(
								'featured_size' => null,
								'share_size'    => null,
							),
						)
					),
				)
			),
		);
		$repository = new class( $sites ) extends SiteRepository {
			/**
			 * Sites.
			 *
			 * @var array<int, Site>
			 */
			private array $list;

			/**
			 * Build it.
			 *
			 * @param array<int, Site> $sites Sites.
			 */
			public function __construct( array $sites ) { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- no database.
				$this->list = $sites;
			}

			/**
			 * One site.
			 *
			 * @param int $id ID.
			 */
			public function find( int $id ): ?Site {
				return $this->list[ $id ] ?? null;
			}

			/**
			 * Every site.
			 *
			 * @return list<Site>
			 */
			public function connected(): array {
				return array_values( $this->list );
			}
		};

		return new SitePresetMapper( static fn() => $repository );
	}

	/**
	 * A payload as PayloadBuilder makes it (before `eorb_publish_target_payload`).
	 *
	 * @param int    $id   Featured image.
	 * @param string $mode Media mode.
	 * @param string $html Content.
	 * @return array<string, mixed>
	 */
	private static function payload( int $id, string $mode, string $html ): array {
		$large = wp_get_attachment_image_src( $id, 'large' );

		return array(
			'post_type'      => 'post',
			'title'          => 'Q4 pricing explainer',
			'content_html'   => $html,
			'status'         => 'publish',
			'media_mode'     => $mode,
			'featured_image' => array(
				'mode'                 => $mode,
				'master_attachment_id' => $id,
				'url'                  => (string) $large[0],
				'width'                => (int) $large[1],
				'height'               => (int) $large[2],
				'alt'                  => 'Pricing tiers chart',
			),
			'seo'            => array( 'og' => array( 'image' => (string) $large[0] ) ),
			'content_hash'   => str_repeat( 'a', 64 ),
		);
	}

	/**
	 * Formats this server writes.
	 *
	 * @return list<string>
	 */
	private static function formats(): array {
		$caps = new \EditorialOrbit\Modules\Images\Capabilities();
		return array_values( array_filter( array( 'webp', 'avif' ), static fn( string $f ): bool => $caps->can_write( $f ) ) );
	}

	/**
	 * The emea site (link) gets the version URLs of the content's images and prints the same `<picture>`;
	 * blog (sideload) gets no `content_sources`.
	 *
	 * @covers TC-IMG-007h
	 */
	public function test_link_mode_sends_content_versions_and_the_site_prints_picture(): void {
		$this->as_admin();
		$formats = self::formats();
		if ( ! in_array( 'webp', $formats, true ) ) {
			$this->markTestSkipped( 'This image editor writes no WebP.' );
		}
		update_option(
			ImagesSettings::OPTION,
			array(
				'webp' => true,
				'avif' => in_array( 'avif', $formats, true ),
			)
		);
		$id     = $this->upload_ok( ImageFixtures::jpeg_gps( 'link-content.jpg', 1600, 1000 ) );
		$inline = $this->upload_ok( ImageFixtures::jpeg_gps( 'link-inline.jpg', 1200, 800 ) );
		$src    = (string) wp_get_attachment_image_url( $inline, 'medium_large' );
		$html   = '<!-- wp:image {"id":' . $inline . '} --><figure class="wp-block-image"><img src="' . esc_url( $src ) . '" alt="Chart" class="wp-image-' . $inline . '"/></figure><!-- /wp:image --><p>Text</p>';

		$emea = $this->mapper()->payload( self::payload( $id, 'link', $html ), (object) array( 'site_id' => 7 ) );
		$this->assertArrayHasKey( 'content_sources', $emea );
		$this->assertCount( 1, $emea['content_sources'] );
		$entry = $emea['content_sources'][0];
		$this->assertSame( $src, $entry['url'] );
		$mimes = array_column( $entry['sources'], 'mime' );
		$this->assertContains( 'image/webp', $mimes );
		// An AVIF version exists only when it's smaller than the original and the WebP (never bigger),
		// which depends on the libavif build: the PHP 8.4 wp-env image makes this noisy fixture bigger.
		if ( in_array( 'avif', $formats, true ) && in_array( 'image/avif', $mimes, true ) ) {
			$this->assertSame( 'image/avif', $mimes[0], 'The best format comes first.' );
		}
		foreach ( $entry['sources'] as $source ) {
			$this->assertStringStartsWith( dirname( $src ) . '/', $source['url'] );
			$this->assertMatchesRegularExpression( '/\.(webp|avif)$/', $source['url'] );
		}
		$this->assertNull( PublicationReceiver::invalid( $emea ), 'The payload matches publication.json.' );

		$blog = $this->mapper()->payload( self::payload( $id, 'sideload', $html ), (object) array( 'site_id' => 8 ) );
		$this->assertArrayNotHasKey( 'content_sources', $blog );

		// The receiving site stores the map and prints `<picture>` for that image.
		$post = self::factory()->post->create( array( 'post_content' => $html ) );
		LinkedPicture::store( $post, $emea );
		$this->go_to( get_permalink( $post ) );
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loop's post for get_the_ID().
		setup_postdata( $GLOBALS['post'] );
		$out = ( new LinkedPicture() )->content( $html );
		$this->assertStringContainsString( '<picture class="eo-picture">', $out );
		$this->assertStringContainsString( '<source type="image/webp" srcset="' . esc_url( $entry['sources'][ array_search( 'image/webp', $mimes, true ) ]['url'] ) . '"', $out );
		$this->assertStringContainsString( '<figure class="wp-block-image"><picture', $out, 'The figure stays outside.' );
		$this->assertSame( $out, ( new LinkedPicture() )->content( $out ), 'Never wrapped twice.' );

		LinkedPicture::store( $post, $blog );
		$this->assertSame( '', get_post_meta( $post, LinkedPicture::META, true ), 'Sideload mode clears it.' );
		wp_reset_postdata();
	}

	/**
	 * The emea site's featured image is its Hero size and the share image its Social size, both around
	 * the focal point and with `sources`; blog keeps the full featured image.
	 *
	 * @covers TC-IMG-016b
	 */
	public function test_site_sizes_in_the_payload(): void {
		$this->as_admin();
		if ( ! in_array( 'webp', self::formats(), true ) ) {
			$this->markTestSkipped( 'This image editor writes no WebP.' );
		}
		update_option( ImagesSettings::OPTION, array( 'webp' => true ) );
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'link-featured.jpg', 2400, 1500 ) );
		FocalCrop::save( $id, 0.8, 0.3 );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, (string) get_attached_file( $id ) ) );

		$base = self::payload( $id, 'link', '<p>No images</p>' );
		$emea = $this->mapper()->payload( $base, (object) array( 'site_id' => 7 ) );
		$hero = image_get_intermediate_size( $id, 'eorb-hero' );
		$this->assertIsArray( $hero );
		$this->assertSame( $hero['url'], $emea['featured_image']['url'] );
		$this->assertSame( 'eorb-hero', $emea['featured_image']['size'] );
		$this->assertContains( 'image/webp', array_column( $emea['featured_image']['sources'], 'mime' ) );
		$social = image_get_intermediate_size( $id, 'eorb-social' );
		$this->assertSame( $social['url'], $emea['seo']['og']['image'] );
		$this->assertArrayNotHasKey( 'content_sources', $emea );
		$this->assertNull( PublicationReceiver::invalid( $emea ) );

		// Cropped around the focal point: the Hero file differs from a centre crop.
		$this->assertSame( array( 1920, 800 ), array( (int) $hero['width'], (int) $hero['height'] ) );

		$blog = $this->mapper()->payload( self::payload( $id, 'sideload', '<p>x</p>' ), (object) array( 'site_id' => 8 ) );
		$this->assertSame( $base['featured_image']['url'], $blog['featured_image']['url'] );
		$this->assertArrayNotHasKey( 'sources', $blog['featured_image'] );

		// The site's linked attachment prints `<picture>` with those sources.
		$linked = ( new MediaSideloader() )->linked( $emea['featured_image'] );
		$this->assertIsInt( $linked );
		$html = ( new LinkedPicture() )->thumbnail( '<img src="' . esc_url( $emea['featured_image']['url'] ) . '" alt="">', 0, $linked );
		$this->assertStringContainsString( '<picture class="eo-picture"><source type="image/webp"', $html );
		wp_delete_attachment( $linked, true );
	}
}
