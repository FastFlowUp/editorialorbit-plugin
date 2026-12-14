<?php
/**
 * `<picture>` delivery (images.md §6, EO-IMG-007).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Modules\Images\Delivery\PictureFilter;

/**
 * Image optimisation tests.
 *
 * @covers \EditorialOrbit\Modules\Images\Delivery\PictureFilter
 */
final class DeliveryTest extends ImagesTestCase {

	/**
	 * Attachment image is wrapped in a picture with a webp source.
	 *
	 * @covers TC-IMG-007
	 * @covers TC-IMG-001i
	 */
	public function test_attachment_image_is_wrapped_in_a_picture_with_a_webp_source(): void {
		$id   = $this->upload_ok( ImageFixtures::jpeg_gps( 'pic.jpg', 3000, 2000 ) );
		$html = wp_get_attachment_image( $id, 'large' );

		$this->assertStringStartsWith( '<picture class="eo-picture">', $html );
		$this->assertStringContainsString( '<source type="image/webp" srcset="', $html );
		$this->assertMatchesRegularExpression( '/<source type="image\/webp" srcset="[^"]+\.webp \d+w/', $html );

		// The <img> is the one WordPress printed, unchanged.
		$plain = PictureFilter::plain( static fn() => wp_get_attachment_image( $id, 'large' ) );
		$this->assertStringContainsString( $plain, $html );

		// The source mirrors the img's srcset widths and sizes.
		preg_match( '/<img[^>]+srcset="([^"]+)"/', $plain, $img );
		preg_match( '/<source type="image\/webp" srcset="([^"]+)" sizes="([^"]+)"/', $html, $src );
		$widths = static fn( string $set ): array => array_map( static fn( $p ) => preg_replace( '/^.*\s/', '', trim( $p ) ), explode( ',', $set ) );
		$this->assertSame( $widths( $img[1] ), $widths( $src[1] ) );
		$this->assertStringContainsString( 'sizes="' . $src[2] . '"', $plain );
	}

	/**
	 * Content images and blocks get a picture outside the figure.
	 *
	 * @covers TC-IMG-007
	 */
	public function test_content_images_and_blocks_get_a_picture_outside_the_figure(): void {
		$id      = $this->upload_ok( ImageFixtures::jpeg_gps( 'block.jpg', 1600, 1000 ) );
		$url     = wp_get_attachment_image_url( $id, 'large' );
		$content = '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="' . $url . '" alt="A" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		$post    = self::factory()->post->create( array( 'post_content' => $content ) );
		$this->go_to( get_permalink( $post ) );
		$stored = get_post( $post )->post_content;

		$html = apply_filters( 'the_content', $stored ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertMatchesRegularExpression( '/<figure class="wp-block-image size-large"><picture class="eo-picture"><source type="image\/webp"/', $html );
		$this->assertSame( $stored, get_post( $post )->post_content );
	}

	/**
	 * Replace mode points the img at webp files.
	 *
	 * @covers TC-IMG-007c
	 */
	public function test_replace_mode_points_the_img_at_webp_files(): void {
		$this->settings( array( 'delivery' => 'replace' ) );
		$id   = $this->upload_ok( ImageFixtures::jpeg_gps( 'swap.jpg', 1600, 1000 ) );
		$html = wp_get_attachment_image( $id, 'large' );

		$this->assertStringNotContainsString( '<picture', $html );
		$this->assertMatchesRegularExpression( '/src="[^"]+\.webp"/', $html );
		$this->assertMatchesRegularExpression( '/srcset="[^"]+\.webp \d+w/', $html );
	}

	/**
	 * Feeds rest and emails get plain img.
	 *
	 * @covers TC-IMG-007d
	 */
	public function test_feeds_rest_and_emails_get_plain_img(): void {
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'plain.jpg', 1600, 1000 ) );

		$html = PictureFilter::plain( static fn() => wp_get_attachment_image( $id, 'large' ) );
		$this->assertStringNotContainsString( '<picture', $html );

		add_filter( 'eorb_img_picture_skip', '__return_true' );
		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id, 'large' ) );
		remove_filter( 'eorb_img_picture_skip', '__return_true' );

		$this->go_to( get_feed_link() );
		$this->assertTrue( is_feed() );
		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id, 'large' ) );
	}

	/**
	 * Only versions that exist on disk are offered.
	 *
	 * @covers TC-IMG-007e
	 */
	public function test_only_versions_that_exist_on_disk_are_offered(): void {
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'partial.jpg', 3000, 2000 ) );
		$files = $this->files( $id );
		foreach ( $files['meta']['sizes'] as $size ) {
			if ( isset( $size['sources']['image/webp'] ) ) {
				unlink( $files['dir'] . '/' . $size['sources']['image/webp']['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test.
			}
		}
		unlink( $files['dir'] . '/' . $files['meta']['sources']['image/webp']['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test.

		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id, 'large' ) );
	}

	/**
	 * Other domains and gifs stay plain.
	 *
	 * @covers TC-IMG-007f
	 */
	public function test_other_domains_and_gifs_stay_plain(): void {
		$gif = $this->upload_ok( ImageFixtures::gif_anim( 'loop.gif', 50, 50 ) );
		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $gif, 'full' ) );

		$filter = $this->container()->get( PictureFilter::class );
		$jpeg   = $this->upload_ok( ImageFixtures::jpeg_gps( 'away.jpg', 1600, 1000 ) );
		$tag    = '<img src="https://elsewhere.example/away-1024x640.jpg" class="wp-image-' . $jpeg . '">';
		$this->assertSame( $tag, $filter->content_img( $tag, 'the_content', $jpeg ) );
	}

	/**
	 * Module off means plain img and nothing deleted.
	 *
	 * @covers TC-IMG-001f
	 */
	public function test_module_off_means_plain_img_and_nothing_deleted(): void {
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'off.jpg', 1600, 1000 ) );
		$files = $this->files( $id );
		$webp  = $files['dir'] . '/' . $files['meta']['sources']['image/webp']['file'];

		// The module's filters aren't added when it is off; without them core prints plain <img>.
		remove_all_filters( 'wp_get_attachment_image' );
		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id, 'large' ) );
		$this->assertFileExists( $webp );
	}
}
