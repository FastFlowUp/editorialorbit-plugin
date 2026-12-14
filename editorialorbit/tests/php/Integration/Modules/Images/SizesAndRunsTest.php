<?php
/**
 * Image sizes made for existing images and deleted, Fit inside, delivery that never varies by
 * request, a bulk run that keeps failing, and per-site choices while Sites is off (EO-IMG-007,
 * EO-IMG-012, EO-IMG-014, EO-IMG-016).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Images\Bulk\BulkOptimiser;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\ImageState;
use EditorialOrbit\Modules\Images\Presets\Regenerator;
use EditorialOrbit\Modules\Images\Sites\SitePresetMapper;

/**
 * Integration cases the e2e specs don't reach.
 *
 * @covers \EditorialOrbit\Modules\Images\Presets\Regenerator
 * @covers \EditorialOrbit\Modules\Images\Bulk\BulkOptimiser
 */
final class SizesAndRunsTest extends ImagesTestCase {

	/**
	 * Run every pending `eorb_img_regenerate` job (and the ones they queue).
	 */
	private function run_regenerate_jobs(): void {
		$jobs = $this->container()->get( JobScheduler::class );
		for ( $round = 0; $round < 10; $round++ ) {
			$pending = $jobs->pending( Regenerator::JOB, array(), 'images' );
			if ( array() === $pending ) {
				return;
			}
			$jobs->unschedule_matching( Regenerator::JOB, array(), 'images' );
			foreach ( $pending as $job ) {
				$this->container()->get( Regenerator::class )->run( $job['payload'] );
			}
		}
	}

	/**
	 * A new size is made on upload and, on request, for existing images.
	 *
	 * @covers TC-IMG-012c
	 */
	public function test_a_new_size_is_made_for_new_and_existing_images(): void {
		$this->as_admin();
		$existing = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$existing[] = $this->upload_ok( ImageFixtures::jpeg_gps( "existing-$i.jpg", 1600, 1000 ) );
		}
		$created = $this->call(
			'POST',
			'/images/presets',
			array(
				'name'   => 'Newsletter banner',
				'width'  => 1200,
				'height' => 400,
			)
		);
		$this->assertContains( $created->get_status(), array( 200, 201 ), (string) wp_json_encode( $created->get_data() ) );

		$new = $this->upload_ok( ImageFixtures::jpeg_gps( 'new.jpg', 1600, 1000 ) );
		$this->assertArrayHasKey( 'eorb-newsletter-banner', $this->files( $new )['meta']['sizes'] );
		foreach ( $existing as $id ) {
			$this->assertArrayNotHasKey( 'eorb-newsletter-banner', (array) $this->files( $id )['meta']['sizes'] );
		}

		$generate = $this->call( 'POST', '/images/presets/newsletter-banner/generate' );
		$this->assertSame( 200, $generate->get_status(), (string) wp_json_encode( $generate->get_data() ) );
		$this->run_regenerate_jobs();
		foreach ( $existing as $id ) {
			$size = $this->files( $id )['meta']['sizes']['eorb-newsletter-banner'] ?? null;
			$this->assertIsArray( $size );
			$this->assertSame( array( 1200, 400 ), array( (int) $size['width'], (int) $size['height'] ) );
			$this->assertFileExists( dirname( (string) get_attached_file( $id ) ) . '/' . $size['file'] );
		}
	}

	/**
	 * Deleting a size removes its files and versions in the background; a block that used it
	 * still shows an image.
	 *
	 * @covers TC-IMG-012e
	 */
	public function test_deleting_a_size_removes_its_files_and_blocks_fall_back(): void {
		$this->as_admin();
		$this->settings( array( 'webp' => true ) );
		$this->call(
			'POST',
			'/images/presets',
			array(
				'name'   => 'Newsletter banner',
				'width'  => 1200,
				'height' => 400,
			)
		);
		$id   = $this->upload_ok( ImageFixtures::jpeg_gps( 'banner.jpg', 1600, 1000 ) );
		$dir  = dirname( (string) get_attached_file( $id ) );
		$size = $this->files( $id )['meta']['sizes']['eorb-newsletter-banner'];
		$made = array( $dir . '/' . $size['file'] );
		foreach ( (array) ( $size['sources'] ?? array() ) as $source ) {
			if ( is_array( $source ) && isset( $source['file'] ) && $source['file'] !== $size['file'] ) {
				$made[] = $dir . '/' . $source['file'];
			}
		}
		foreach ( $made as $path ) {
			$this->assertFileExists( $path );
		}

		$deleted = $this->call( 'DELETE', '/images/presets/newsletter-banner' );
		$this->assertSame( 200, $deleted->get_status(), (string) wp_json_encode( $deleted->get_data() ) );
		$this->assertTrue( $deleted->get_data()['deleted'] );
		$this->run_regenerate_jobs();

		foreach ( $made as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertArrayNotHasKey( 'eorb-newsletter-banner', (array) $this->files( $id )['meta']['sizes'] );

		$html = do_blocks( '<!-- wp:image {"id":' . $id . ',"sizeSlug":"eorb-newsletter-banner"} --><figure class="wp-block-image size-eorb-newsletter-banner"><img src="' . esc_url( (string) wp_get_attachment_image_url( $id, 'eorb-newsletter-banner' ) ) . '" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->' );
		$this->assertSame( 1, preg_match( '/<img[^>]+src="([^"]+)"/', $html, $match ) );
		$uploads = wp_upload_dir();
		$this->assertFileExists( str_replace( $uploads['baseurl'], $uploads['basedir'], $match[1] ), 'The block falls back to a size that exists.' );
	}

	/**
	 * A Fit inside size is never cropped.
	 *
	 * @covers TC-IMG-012f
	 */
	public function test_a_fit_inside_size_is_never_cropped(): void {
		$this->as_admin();
		$created = $this->call(
			'POST',
			'/images/presets',
			array(
				'name'   => 'Gallery',
				'width'  => 800,
				'height' => 800,
				'crop'   => false,
			)
		);
		$this->assertContains( $created->get_status(), array( 200, 201 ) );
		$id   = $this->upload_ok( ImageFixtures::jpeg_gps( 'fit.jpg', 1500, 1000 ) );
		$size = $this->files( $id )['meta']['sizes']['eorb-gallery'];
		$this->assertSame( array( 800, 533 ), array( (int) $size['width'], (int) $size['height'] ) );
	}

	/**
	 * Delivery never depends on the request and never edits `post_content`.
	 *
	 * @covers TC-IMG-007g
	 */
	public function test_delivery_is_the_same_for_every_request(): void {
		$this->as_admin();
		$this->settings( array( 'webp' => true ) );
		$id      = $this->upload_ok( ImageFixtures::jpeg_gps( 'same.jpg', 1600, 1000 ) );
		$content = '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="' . esc_url( (string) wp_get_attachment_image_url( $id, 'large' ) ) . '" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		$post    = self::factory()->post->create( array( 'post_content' => $content ) );
		$stored  = get_post_field( 'post_content', $post, 'raw' );
		wp_set_current_user( 0 );

		$render = function ( string $accept ) use ( $post ): string {
			$_SERVER['HTTP_ACCEPT'] = $accept;
			$this->go_to( get_permalink( $post ) );
			return (string) apply_filters( 'the_content', get_post_field( 'post_content', $post, 'raw' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		};
		$modern = $render( 'image/avif,image/webp,*/*' );
		$plain  = $render( '*/*' );
		unset( $_SERVER['HTTP_ACCEPT'] );

		$this->assertStringContainsString( '<picture class="eo-picture">', $modern );
		$this->assertSame( $modern, $plain );
		$this->assertArrayNotHasKey( 'Vary', (array) apply_filters( 'wp_headers', array(), $GLOBALS['wp'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		$this->assertSame( $stored, get_post_field( 'post_content', $post, 'raw' ) );
	}

	/**
	 * A batch that keeps throwing is retried after 1, 5 and 30 minutes, then the run pauses with
	 * `repeated_errors` (the Resume banner).
	 *
	 * @covers TC-IMG-014e
	 */
	public function test_a_batch_that_keeps_failing_pauses_the_run(): void {
		$this->as_admin();
		for ( $i = 0; $i < 2; $i++ ) {
			$id = $this->upload_ok( ImageFixtures::jpeg_gps( "fail-$i.jpg", 800, 600 ) );
			delete_post_meta( $id, ImageState::META );
		}
		$bulk = $this->container()->get( BulkOptimiser::class );
		$bulk->act( 'start' );
		$this->assertSame( 'running', BulkOptimiser::state()['state'] );

		// Reading an image's state fails for the whole batch (before any image is handled).
		$boom = static function ( $value, $object_id, $key ) {
			if ( ImageState::META === $key ) {
				throw new \RuntimeException( 'Database went away' );
			}
			return $value;
		};
		add_filter( 'get_post_metadata', $boom, 10, 3 );
		$jobs = $this->container()->get( JobScheduler::class );
		foreach ( BulkOptimiser::RETRIES as $n => $delay ) {
			$jobs->unschedule_matching( BulkOptimiser::JOB, array(), 'images' );
			$bulk->run_batch( array() );
			$state = BulkOptimiser::state();
			$this->assertSame( 'running', $state['state'], "Retry $n is queued." );
			$this->assertSame( $n + 1, $state['retries'] );
			$pending = $jobs->pending( BulkOptimiser::JOB, array(), 'images' );
			$this->assertNotEmpty( $pending );
			$this->assertEqualsWithDelta( time() + $delay, reset( $pending )['timestamp'], 5 );
		}
		$jobs->unschedule_matching( BulkOptimiser::JOB, array(), 'images' );
		$bulk->run_batch( array() );
		remove_filter( 'get_post_metadata', $boom, 10 );

		$state = BulkOptimiser::state();
		$this->assertSame( 'paused', $state['state'] );
		$this->assertSame( 'repeated_errors', $state['error'] );
		$this->assertSame( 'repeated_errors', $this->call( 'GET', '/images/bulk' )->get_data()['error'] );

		$resumed = $this->call( 'POST', '/images/bulk', array( 'action' => 'resume' ) );
		$this->assertSame( 'running', $resumed->get_data()['bulk']['state'] );
		$jobs->unschedule_matching( BulkOptimiser::JOB, array(), 'images' );
		delete_option( BulkOptimiser::OPTION );
	}

	/**
	 * With Sites off, the per-site choices are left alone and nothing uses them.
	 *
	 * @covers TC-IMG-016d
	 */
	public function test_per_site_choices_wait_while_sites_is_off(): void {
		$this->as_admin();
		$mapper  = new SitePresetMapper( static fn() => null );
		$payload = array(
			'media_mode'     => 'link',
			'content_html'   => '<p>x</p>',
			'featured_image' => array(
				'mode'                 => 'link',
				'master_attachment_id' => 1,
				'url'                  => 'https://lumen.test/a.jpg',
			),
		);
		$this->assertSame( $payload, $mapper->payload( $payload, (object) array( 'site_id' => 7 ) ) );
		$this->assertSame( array(), $mapper->sites_using( array(), 'hero' ) );
		$this->assertSame( array(), $mapper->sites_by_size() );

		$presets = $this->call( 'GET', '/images/presets' )->get_data();
		foreach ( $presets as $preset ) {
			$this->assertSame( array(), $preset['sites'] ?? array(), 'No "Used by" while Sites is off.' );
		}
		$this->assertIsArray( get_option( ImagesSettings::OPTION, array() ) );
	}
}
