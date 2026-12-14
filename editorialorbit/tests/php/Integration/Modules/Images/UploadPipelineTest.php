<?php
/**
 * The upload pipeline on this server's editor: resize, strip, compress, versions (images.md §4).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Modules\Images\Capabilities;
use EditorialOrbit\Modules\Images\ImageState;

/**
 * Image optimisation tests.
 *
 * @covers \EditorialOrbit\Modules\Images\Pipeline
 * @covers \EditorialOrbit\Modules\Images\VersionWriter
 * @covers \EditorialOrbit\Modules\Images\MetadataStripper
 */
final class UploadPipelineTest extends ImagesTestCase {

	/**
	 * Large jpeg is resized stripped and gets webp versions.
	 *
	 * @covers TC-IMG-001
	 * @covers TC-IMG-001i
	 * @covers TC-IMG-003
	 * @covers TC-IMG-005
	 * @covers TC-IMG-005b
	 * @covers TC-IMG-006
	 */
	public function test_large_jpeg_is_resized_stripped_and_gets_webp_versions(): void {
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'photo-gps.jpg', 3000, 2000 ) );
		$files = $this->files( $id );
		$meta  = $files['meta'];

		// Z: fits inside 2560 × 2560 with its proportions; the upload is kept as the original.
		$this->assertSame( 2560, $meta['width'] );
		$this->assertSame( 1707, $meta['height'] );
		$this->assertStringContainsString( '-scaled', $meta['file'] );
		$this->assertSame( 'photo-gps.jpg', $meta['original_image'] );

		// M: no GPS or camera details in the main file, sizes or the kept original.
		$this->assertFalse( ImageFixtures::has_exif( $files['main'] ) );
		$this->assertFalse( ImageFixtures::has_gps( $files['dir'] . '/photo-gps.jpg' ) );
		foreach ( $meta['sizes'] as $size ) {
			$this->assertFalse( ImageFixtures::has_exif( $files['dir'] . '/' . $size['file'] ) );
		}

		// V: a WebP version of the main file and of every size, each smaller than its source.
		$this->assertArrayHasKey( 'image/webp', $meta['sources'] );
		$this->assertSame( 'image/webp', Capabilities::sniff( $files['dir'] . '/' . $meta['sources']['image/webp']['file'] ) );
		foreach ( $meta['sizes'] as $name => $size ) {
			$this->assertArrayHasKey( 'image/webp', $size['sources'], (string) $name );
			$webp = $size['sources']['image/webp'];
			$this->assertLessThan( filesize( $files['dir'] . '/' . $size['file'] ), $webp['filesize'] );
			$this->assertSame( pathinfo( $size['file'], PATHINFO_FILENAME ) . '.webp', $webp['file'] );
		}

		// State.
		$state = ImageState::get( $id );
		$this->assertNotNull( $state );
		$this->assertSame( ImageState::OPTIMISED, $state['state'] );
		$this->assertSame( 'balanced', $state['preset'] );
		$this->assertTrue( $state['resized'] );
		$this->assertContains( 'webp', $state['formats'] );
		$this->assertGreaterThan( $state['after_bytes'], $state['before_bytes'] );
		$this->assertSame( $state['before_bytes'] - $state['after_bytes'], $state['saved_bytes'] );
	}

	/**
	 * Keep details in the original.
	 *
	 * @covers TC-IMG-005b
	 */
	public function test_keep_details_in_the_original(): void {
		$this->settings(
			array(
				'strip' => array(
					'on'               => true,
					'keep_in_original' => true,
				),
			)
		);
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'archive.jpg', 3000, 2000 ) );
		$files = $this->files( $id );

		$this->assertTrue( ImageFixtures::has_gps( $files['dir'] . '/archive.jpg' ) );
		$this->assertFalse( ImageFixtures::has_exif( $files['main'] ) );
	}

	/**
	 * Small jpeg is not resized but loses gps.
	 *
	 * @covers TC-IMG-003b
	 * @covers TC-IMG-005
	 */
	public function test_small_jpeg_is_not_resized_but_loses_gps(): void {
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'small.jpg', 1200, 800 ) );
		$files = $this->files( $id );

		$this->assertSame( 1200, $files['meta']['width'] );
		$this->assertArrayNotHasKey( 'original_image', $files['meta'] );
		$this->assertStringNotContainsString( '-scaled', $files['main'] );
		$this->assertFalse( ImageFixtures::has_gps( $files['main'] ) );
		$this->assertFalse( ImageFixtures::has_exif( $files['main'] ) );
	}

	/**
	 * Rotated jpeg is upright without an orientation tag.
	 *
	 * @covers TC-IMG-005
	 */
	public function test_rotated_jpeg_is_upright_without_an_orientation_tag(): void {
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'rot6.jpg', 1200, 800, 6 ) );
		$files = $this->files( $id );

		// Core applies the orientation to the pixels (a -rotated main file), then we strip the rest.
		$this->assertSame( 800, $files['meta']['width'] );
		$this->assertSame( 1200, $files['meta']['height'] );
		$exif = @exif_read_data( $files['main'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- no EXIF warns.
		$this->assertTrue( ! is_array( $exif ) || (int) ( $exif['Orientation'] ?? 1 ) === 1 );
		$this->assertFalse( ImageFixtures::has_gps( $files['main'] ) );
	}

	/**
	 * Unequal limits resize the main file again.
	 *
	 * @covers TC-IMG-003c
	 */
	public function test_unequal_limits_resize_the_main_file_again(): void {
		$this->settings(
			array(
				'resize' => array(
					'on'         => true,
					'max_width'  => 3000,
					'max_height' => 1000,
				),
			)
		);
		$this->assertSame( 3000, apply_filters( 'big_image_size_threshold', 2560, array( 1, 1 ), '', 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.

		$id   = $this->upload_ok( ImageFixtures::jpeg_gps( 'wide.jpg', 2400, 1600 ) );
		$meta = $this->files( $id )['meta'];

		$this->assertLessThanOrEqual( 3000, $meta['width'] );
		$this->assertSame( 1000, $meta['height'] );
		$this->assertSame( 'wide.jpg', $meta['original_image'] );

		$this->settings(
			array(
				'resize' => array(
					'on'         => false,
					'max_width'  => 3000,
					'max_height' => 1000,
				),
			)
		);
		$this->assertFalse( apply_filters( 'big_image_size_threshold', 2560, array( 1, 1 ), '', 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	/**
	 * Animated gif is left as uploaded (in the GD job and, as TC-IMG-001n, the Imagick job).
	 *
	 * @covers TC-IMG-001m
	 * @covers TC-IMG-001n
	 * @covers TC-IMG-003d
	 */
	public function test_animated_gif_is_left_as_uploaded(): void {
		$this->settings(
			array(
				'resize' => array(
					'on'         => true,
					'max_width'  => 640,
					'max_height' => 640,
				),
			)
		);
		$source = ImageFixtures::gif_anim( 'anim.gif', 700, 700 );
		$hash   = hash_file( 'sha256', $source );
		$id     = $this->upload_ok( $source );
		$files  = $this->files( $id );

		$this->assertSame( $hash, hash_file( 'sha256', $files['main'] ) );
		$this->assertArrayNotHasKey( 'sources', $files['meta'] );
		$this->assertSame( ImageState::SKIPPED, ImageState::get( $id )['state'] ?? null );
	}

	/**
	 * Png with alpha gets a webp that keeps transparency.
	 *
	 * @covers TC-IMG-001k
	 * @covers TC-IMG-001l
	 */
	public function test_png_with_alpha_gets_a_webp_that_keeps_transparency(): void {
		$caps = get_transient( Capabilities::TRANSIENT );
		if ( empty( $caps['formats']['webp']['write'] ) ) {
			$this->markTestSkipped( 'This editor writes no WebP (Imagick without the WebP delegate).' );
		}
		$id    = $this->upload_ok( ImageFixtures::png( 'alpha.png', 800, 600, true ) );
		$files = $this->files( $id );
		$webp  = $files['dir'] . '/' . $files['meta']['sources']['image/webp']['file'];

		$im = imagecreatefromwebp( $webp );
		$this->assertNotFalse( $im );
		$alpha = ( imagecolorat( $im, 5, 5 ) >> 24 ) & 0x7F;
		$this->assertSame( 127, $alpha );

		// Lossless: the PNG's pixels are unchanged.
		$png = imagecreatefrompng( $files['main'] );
		$this->assertSame( imagecolorat( $png, 400, 300 ), imagecolorat( imagecreatefrompng( ImageFixtures::path( 'alpha.png' ) ), 400, 300 ) );
	}

	/**
	 * Webp upload is not converted unless a jpeg copy is wanted.
	 *
	 * @covers TC-IMG-001o
	 * @covers TC-IMG-001p
	 * @covers TC-IMG-006d
	 */
	public function test_webp_upload_is_not_converted_unless_a_jpeg_copy_is_wanted(): void {
		$caps = get_transient( Capabilities::TRANSIENT );
		if ( empty( $caps['formats']['webp']['write'] ) ) {
			$this->markTestSkipped( 'This editor writes no WebP (Imagick without the WebP delegate).' );
		}
		$id   = $this->upload_ok( ImageFixtures::webp( 'pic.webp', 1600, 1000 ) );
		$meta = $this->files( $id )['meta'];
		$this->assertSame( 'image/webp', get_post_mime_type( $id ) );
		$this->assertArrayNotHasKey( 'image/jpeg', $meta['sources'] ?? array() );

		$this->settings( array( 'webp_keep_jpeg' => true ) );
		$id2   = $this->upload_ok( ImageFixtures::webp( 'pic2.webp', 1600, 1000 ) );
		$meta  = $this->files( $id2 )['meta'];
		$found = false;
		foreach ( $meta['sizes'] as $size ) {
			$found = $found || isset( $size['sources']['image/jpeg'] );
		}
		$this->assertTrue( $found || isset( $meta['sources']['image/jpeg'] ) );
	}

	/**
	 * Deleting an image deletes its versions.
	 *
	 * @covers TC-IMG-006c
	 */
	public function test_deleting_an_image_deletes_its_versions(): void {
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'gone.jpg', 1600, 1000 ) );
		$files = $this->files( $id );
		$webp  = $files['dir'] . '/' . $files['meta']['sources']['image/webp']['file'];
		$this->assertFileExists( $webp );

		$deleted = array();
		add_action(
			'eorb_img_versions_deleted',
			static function ( $attachment, $paths ) use ( &$deleted ): void {
				$deleted = array_merge( $deleted, $paths );
			},
			10,
			2
		);
		wp_delete_attachment( $id, true );
		$this->attachments = array();

		$this->assertFileDoesNotExist( $webp );
		$this->assertContains( $webp, $deleted );
	}

	/**
	 * A failed webp encode never fails the upload.
	 *
	 * @covers TC-IMG-006e
	 */
	public function test_a_failed_webp_encode_never_fails_the_upload(): void {
		// Force every WebP encode to fail.
		add_filter(
			'eorb_img_quality',
			static function ( $quality, $mime ) {
				if ( 'image/webp' === $mime ) {
					throw new \RuntimeException( 'no webp today' );
				}
				return $quality;
			},
			10,
			2
		);

		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'nowebp.jpg', 1600, 1000 ) );
		$state = ImageState::get( $id );
		$this->assertNotNull( $state );
		$this->assertNotEmpty( $state['errors'] );
		$this->assertSame( 'webp', $state['errors'][0]['step'] );
		$this->assertArrayNotHasKey( 'image/webp', $this->files( $id )['meta']['sources'] ?? array() );
	}

	/**
	 * An existing webp name is not overwritten.
	 *
	 * @covers TC-IMG-006f
	 */
	public function test_an_existing_webp_name_is_not_overwritten(): void {
		$dir   = wp_upload_dir()['path'];
		$taken = $dir . '/clash.webp';
		file_put_contents( $taken, 'not ours' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test.

		$id   = $this->upload_ok( ImageFixtures::jpeg_gps( 'clash.jpg', 1200, 800 ) );
		$meta = $this->files( $id )['meta'];
		$this->assertSame( 'not ours', file_get_contents( $taken ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test.
		$this->assertNotSame( 'clash.webp', $meta['sources']['image/webp']['file'] );
		unlink( $taken ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test.
	}

	/**
	 * Changing the preset leaves existing images alone.
	 *
	 * @covers TC-IMG-004d
	 */
	public function test_changing_the_preset_leaves_existing_images_alone(): void {
		$id     = $this->upload_ok( ImageFixtures::jpeg_gps( 'before.jpg', 1600, 1000 ) );
		$before = ImageState::get( $id );
		$hash   = hash_file( 'sha256', $this->files( $id )['main'] );

		$this->settings( array( 'quality' => 'smallest' ) );
		$new = $this->upload_ok( ImageFixtures::jpeg_gps( 'after.jpg', 1600, 1000 ) );

		$this->assertSame( 'smallest', ImageState::get( $new )['preset'] ?? null );
		$this->assertSame( 'balanced', ImageState::get( $id )['preset'] ?? null );
		$this->assertSame( $hash, hash_file( 'sha256', $this->files( $id )['main'] ) );
		$this->assertNotSame( $before['settings_hash'] ?? '', ImageState::get( $new )['settings_hash'] ?? '' );
	}

	/**
	 * Strip off keeps details.
	 *
	 * @covers TC-IMG-005d
	 */
	public function test_strip_off_keeps_details(): void {
		$this->settings(
			array(
				'strip' => array(
					'on'               => false,
					'keep_in_original' => false,
				),
			)
		);
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'keep.jpg', 1200, 800 ) );
		$this->assertTrue( ImageFixtures::has_gps( $this->files( $id )['main'] ) );
	}

	/**
	 * Change the cached capability result.
	 *
	 * @param callable $change `( array $caps ): array`.
	 */
	private function caps( callable $change ): void {
		$caps = get_transient( Capabilities::TRANSIENT );
		set_transient( Capabilities::TRANSIENT, $change( $caps ), DAY_IN_SECONDS );
	}

	/**
	 * AVIF versions are made next to WebP when on, and kept only when smaller.
	 *
	 * @covers TC-IMG-010
	 * @covers TC-IMG-001q
	 */
	public function test_avif_versions_when_the_server_writes_avif(): void {
		$caps = get_transient( Capabilities::TRANSIENT );
		if ( empty( $caps['formats']['avif']['write'] ) ) {
			$this->markTestSkipped( 'This job has no AVIF encoder (the no-AVIF job covers TC-IMG-001w).' );
		}
		$this->caps(
			static function ( $c ) {
				$c['formats']['avif']['slow'] = false;
				return $c;
			}
		);
		$this->settings( array( 'avif' => true ) );
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'avif.jpg', 1600, 1000 ) );
		$files = $this->files( $id );
		$made  = 0;
		foreach ( array_merge( array( $files['meta'] ), $files['meta']['sizes'] ) as $entry ) {
			$sources = $entry['sources'] ?? array();
			if ( isset( $sources['image/avif'] ) ) {
				++$made;
				$this->assertSame( 'image/avif', Capabilities::sniff( $files['dir'] . '/' . $sources['image/avif']['file'] ) );
				$this->assertLessThan( $sources['image/webp']['filesize'] ?? PHP_INT_MAX, $sources['image/avif']['filesize'] );
			}
		}
		$this->assertGreaterThan( 0, $made );
	}

	/**
	 * Slow AVIF is made in the background; the job is idempotent.
	 *
	 * @covers TC-IMG-010c
	 */
	public function test_slow_avif_is_made_by_the_versions_job(): void {
		$caps = get_transient( Capabilities::TRANSIENT );
		if ( empty( $caps['formats']['avif']['write'] ) ) {
			$this->markTestSkipped( 'This job has no AVIF encoder.' );
		}
		$this->caps(
			static function ( $c ) {
				$c['formats']['avif']['slow'] = true;
				return $c;
			}
		);
		$this->settings( array( 'avif' => true ) );
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'slow.jpg', 1600, 1000 ) );
		$this->assertSame( array( 'webp' ), ImageState::get( $id )['formats'] ?? null );

		$pipeline = $this->container()->get( \EditorialOrbit\Modules\Images\Pipeline::class );
		$pipeline->run_versions_job(
			array(
				'attachment_id' => $id,
				'formats'       => array( 'avif' ),
			)
		);
		$this->assertContains( 'avif', ImageState::get( $id )['formats'] ?? array() );

		$before = wp_get_attachment_metadata( $id );
		$pipeline->run_versions_job(
			array(
				'attachment_id' => $id,
				'formats'       => array( 'avif' ),
			)
		);
		$this->assertSame( $before, wp_get_attachment_metadata( $id ) );
	}

	/**
	 * A slow AVIF encode that keeps failing is tried 3 more times (1, 5 and 30 minutes later), then
	 * recorded; the image keeps working with WebP.
	 *
	 * @covers TC-IMG-010d
	 */
	public function test_a_failing_versions_job_is_retried_three_times_then_recorded(): void {
		$this->caps(
			static function ( $c ) {
				$c['formats']['avif']['write'] = true;
				$c['formats']['avif']['slow']  = true;
				return $c;
			}
		);
		$this->settings(
			array(
				'webp' => true,
				'avif' => true,
			)
		);
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'timeout.jpg', 1600, 1000 ) );
		$this->assertSame( array( 'webp' ), ImageState::get( $id )['formats'] ?? null );

		$pipeline = $this->container()->get( \EditorialOrbit\Modules\Images\Pipeline::class );
		$jobs     = $this->container()->get( \EditorialOrbit\Core\Jobs\JobScheduler::class );
		$jobs->unschedule_matching( \EditorialOrbit\Modules\Images\Pipeline::VERSIONS_JOB, array( 'attachment_id' => $id ), 'images' );

		// Every encode fails (no editor answers), as a timed-out encode does.
		$none    = static fn() => array();
		add_filter( 'wp_image_editors', $none, 99 );
		$payload = array(
			'attachment_id' => $id,
			'formats'       => array( 'avif' ),
		);
		foreach ( \EditorialOrbit\Modules\Images\Pipeline::VERSIONS_RETRIES as $n => $delay ) {
			$pipeline->run_versions_job( $payload );
			$pending = $jobs->pending( \EditorialOrbit\Modules\Images\Pipeline::VERSIONS_JOB, array( 'attachment_id' => $id ), 'images' );
			$this->assertCount( 1, $pending, "Retry $n is queued." );
			$next = reset( $pending );
			$this->assertSame( $n + 1, $next['payload']['attempt'] );
			$this->assertEqualsWithDelta( time() + $delay, $next['timestamp'], 5 );
			$this->assertSame( array(), ImageState::get( $id )['errors'] ?? array(), 'Nothing recorded while retries are left.' );
			$jobs->unschedule_matching( \EditorialOrbit\Modules\Images\Pipeline::VERSIONS_JOB, array( 'attachment_id' => $id ), 'images' );
			$payload = $next['payload'];
		}
		$pipeline->run_versions_job( $payload );
		remove_filter( 'wp_image_editors', $none, 99 );

		$this->assertSame( array(), $jobs->pending( \EditorialOrbit\Modules\Images\Pipeline::VERSIONS_JOB, array( 'attachment_id' => $id ), 'images' ), 'No fourth retry.' );
		$state = ImageState::get( $id );
		$this->assertNotEmpty( $state['errors'] );
		$this->assertSame( array( 'webp' ), $state['formats'] );
		$this->assertStringContainsString( 'type="image/webp"', (string) ( new \EditorialOrbit\Modules\Images\Delivery\PictureFilter( $this->container()->get( \EditorialOrbit\Modules\Images\ImagesSettings::class ) ) )->filter( wp_get_attachment_image( $id, 'large' ), $id, 'attachment' ) );
	}

	/**
	 * A server that can't write WebP gets no WebP versions and the upload still works.
	 *
	 * @covers TC-IMG-006b
	 * @covers TC-IMG-001w
	 */
	public function test_no_webp_when_the_server_cant_write_it(): void {
		$this->caps(
			static function ( $c ) {
				$c['formats']['webp']['write'] = false;
				$c['formats']['avif']['write'] = false;
				return $c;
			}
		);
		$this->settings( array( 'avif' => true ) );
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'nowrite.jpg', 1600, 1000 ) );
		$this->assertSame( array(), ImageState::get( $id )['formats'] ?? null );
		$this->assertArrayNotHasKey( 'image/webp', $this->files( $id )['meta']['sources'] ?? array() );
	}
}
