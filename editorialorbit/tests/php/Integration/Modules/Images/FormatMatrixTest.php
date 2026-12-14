<?php
/**
 * The format rows of the CI matrix (compatibility.md §9): CMYK, AVIF and HEIC uploads per
 * editor, and the no-AVIF job. Each test runs in the job it belongs to and skips elsewhere.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Modules\Images\Capabilities;
use EditorialOrbit\Modules\Images\ColorConverter;
use EditorialOrbit\Modules\Images\ImageState;

/**
 * Jobs: `EORB_TEST_IMAGE_EDITOR=gd|imagick`, `EORB_TEST_NO_AVIF=1` (ImagesTestCase).
 *
 * @group images
 * @covers \EditorialOrbit\Modules\Images\ColorConverter
 * @covers \EditorialOrbit\Modules\Images\Pipeline
 * @covers \EditorialOrbit\Modules\Images\HeicConverter
 */
final class FormatMatrixTest extends ImagesTestCase {

	/**
	 * The capability check this job made.
	 *
	 * @return array<string, mixed>
	 */
	private function caps(): array {
		$caps = get_transient( Capabilities::TRANSIENT );

		return is_array( $caps ) ? $caps : array();
	}

	/**
	 * Skip unless this is the Imagick job with a JPEG delegate.
	 */
	private function needs_imagick(): void {
		if ( 'imagick' !== self::job_editor() || ! class_exists( 'Imagick' ) ) {
			$this->markTestSkipped( 'Imagick job only (EORB_TEST_IMAGE_EDITOR=imagick).' );
		}
		if ( array() === \Imagick::queryFormats( 'JPEG' ) ) {
			$this->markTestSkipped( 'This ImageMagick has no JPEG delegate.' );
		}
	}

	/**
	 * The colour space of a file, read with Imagick.
	 *
	 * @param string $path File.
	 */
	private static function colorspace( string $path ): int {
		$image = new \Imagick();
		$image->pingImage( $path );
		$space = $image->getImageColorspace();
		$image->clear();

		return $space;
	}

	/**
	 * A CMYK JPEG big enough for sizes, made from the GPS fixture with Imagick.
	 *
	 * @param string $name File name.
	 */
	private static function large_cmyk( string $name ): string {
		$path  = ImageFixtures::jpeg_gps( $name, 1200, 800 );
		$image = new \Imagick( $path );
		$image->transformImageColorspace( \Imagick::COLORSPACE_CMYK );
		$image->setImageFormat( 'JPEG' );
		$image->writeImage( $path );
		$image->clear();

		return $path;
	}

	/**
	 * Imagick: a CMYK JPEG's main file, sizes and WebP versions are sRGB; the kept original
	 * stays as uploaded.
	 *
	 * @covers TC-IMG-001j
	 * @covers TC-IMG-005
	 */
	public function test_cmyk_jpeg_becomes_srgb_with_imagick(): void {
		$this->needs_imagick();
		$this->assertTrue( ColorConverter::available() );

		// The committed fixture: small, so only the main file (copied as uploaded) is converted.
		$small = ImageFixtures::committed( 'jpeg-cmyk.jpg' );
		$this->assertTrue( ColorConverter::is_cmyk( $small ) );
		$id    = $this->upload_ok( $small );
		$files = $this->files( $id );
		$this->assertSame( \Imagick::COLORSPACE_SRGB, self::colorspace( $files['main'] ) );
		$this->assertSame( 'image/jpeg', Capabilities::sniff( $files['main'] ) );

		// A large one: every size and every version too.
		$this->settings(
			array(
				'resize' => array(
					'on'         => true,
					'max_width'  => 1000,
					'max_height' => 1000,
				),
			)
		);
		$id    = $this->upload_ok( self::large_cmyk( 'cmyk-large.jpg' ) );
		$files = $this->files( $id );
		$this->assertSame( \Imagick::COLORSPACE_SRGB, self::colorspace( $files['main'] ) );
		$this->assertNotEmpty( $files['meta']['sizes'] );
		$checked = 0;
		foreach ( array_merge( array( $files['meta'] ), $files['meta']['sizes'] ) as $entry ) {
			if ( isset( $entry['file'] ) && is_file( $files['dir'] . '/' . wp_basename( (string) $entry['file'] ) ) ) {
				$this->assertNotSame( \Imagick::COLORSPACE_CMYK, self::colorspace( $files['dir'] . '/' . wp_basename( (string) $entry['file'] ) ) );
				++$checked;
			}
			foreach ( (array) ( $entry['sources'] ?? array() ) as $mime => $source ) {
				if ( 'image/jpeg' !== $mime && isset( $source['file'] ) && is_file( $files['dir'] . '/' . $source['file'] ) ) {
					$this->assertNotSame( \Imagick::COLORSPACE_CMYK, self::colorspace( $files['dir'] . '/' . $source['file'] ) );
					++$checked;
				}
			}
		}
		$this->assertGreaterThan( 2, $checked );

		if ( isset( $files['meta']['original_image'] ) ) {
			$this->assertSame( \Imagick::COLORSPACE_CMYK, self::colorspace( $files['dir'] . '/' . $files['meta']['original_image'] ), 'The kept original stays as uploaded.' );
		}
	}

	/**
	 * GD: no conversion (GD has no colour management); the upload still works.
	 *
	 * @covers TC-IMG-001i
	 * @covers TC-IMG-005
	 */
	public function test_cmyk_conversion_is_imagick_only(): void {
		if ( 'gd' !== self::job_editor() ) {
			$this->markTestSkipped( 'GD job only.' );
		}
		$this->assertFalse( ColorConverter::available() );
		$id = $this->upload_ok( ImageFixtures::committed( 'jpeg-cmyk.jpg' ) );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
	}

	/**
	 * An AVIF upload is read, gets no WebP version and is never bigger.
	 *
	 * @covers TC-IMG-001q
	 * @covers TC-IMG-001r
	 */
	public function test_avif_upload(): void {
		$caps = $this->caps();
		if ( empty( $caps['formats']['avif']['read'] ) ) {
			$this->markTestSkipped( 'This job can\'t read AVIF (no-AVIF job).' );
		}
		$fixture = ImageFixtures::committed( 'avif.avif' );
		$id      = $this->upload_ok( $fixture );
		$files   = $this->files( $id );

		$this->assertSame( 'image/avif', get_post_mime_type( $id ) );
		$this->assertSame( 'image/avif', Capabilities::sniff( $files['main'] ) );
		$this->assertArrayNotHasKey( 'image/webp', (array) ( $files['meta']['sources'] ?? array() ) );
		$this->assertLessThanOrEqual( (int) filesize( $fixture ), (int) filesize( $files['main'] ) );
	}

	/**
	 * HEIC: GD can't read it; Imagick with libheif converts it to JPEG and keeps the HEIC.
	 *
	 * @covers TC-IMG-001s
	 * @covers TC-IMG-001t
	 */
	public function test_heic_per_editor(): void {
		$caps = $this->caps();
		if ( 'gd' === self::job_editor() ) {
			$this->assertFalse( (bool) ( $caps['formats']['heic']['read'] ?? false ), 'GD never reads HEIC.' );
			return;
		}
		if ( empty( $caps['formats']['heic']['read'] ) ) {
			$this->markTestSkipped( 'This ImageMagick has no HEIC delegate (libheif).' );
		}

		$this->settings(
			array(
				'formats' => array(
					'jpeg' => true,
					'png'  => true,
					'webp' => true,
					'gif'  => true,
					'heic' => true,
				),
			)
		);
		$id    = $this->upload_ok( ImageFixtures::committed( 'heic.heic' ) );
		$files = $this->files( $id );
		$state = ImageState::get( $id );

		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
		$this->assertSame( 'image/jpeg', Capabilities::sniff( $files['main'] ) );
		$this->assertNotNull( $state['original'] ?? null );
		$this->assertStringEndsWith( '.heic', (string) $state['original']['file'] );
	}

	/**
	 * HEIC with **Main format for HEIC photos** WebP (Imagick with libheif and the WebP delegate):
	 * converted to WebP, HEIC kept as the original.
	 *
	 * @covers TC-IMG-002d
	 */
	public function test_heic_becomes_webp_when_chosen(): void {
		$caps = $this->caps();
		if ( 'gd' === self::job_editor() || empty( $caps['formats']['heic']['read'] ) || empty( $caps['formats']['webp']['write'] ) ) {
			$this->markTestSkipped( 'Imagick job with libheif and the WebP delegate only.' );
		}

		$this->settings(
			array(
				'formats'     => array(
					'jpeg' => true,
					'png'  => true,
					'webp' => true,
					'gif'  => true,
					'heic' => true,
				),
				'webp'        => true,
				'heic_target' => 'webp',
			)
		);
		$id    = $this->upload_ok( ImageFixtures::committed( 'heic.heic' ) );
		$files = $this->files( $id );
		$state = ImageState::get( $id );

		$this->assertSame( 'image/webp', get_post_mime_type( $id ) );
		$this->assertSame( 'image/webp', Capabilities::sniff( $files['main'] ) );
		$this->assertStringEndsWith( '.webp', $files['main'] );
		$this->assertStringEndsWith( '.heic', (string) ( $state['original']['file'] ?? '' ) );
	}

	/**
	 * No-AVIF job: AVIF write is "No" on the editor; uploads get WebP only.
	 *
	 * @covers TC-IMG-001w
	 */
	public function test_no_avif_job(): void {
		$flag = (string) getenv( 'EORB_TEST_NO_AVIF' );
		if ( '' === $flag || '0' === $flag ) {
			$this->markTestSkipped( 'No-AVIF job only (EORB_TEST_NO_AVIF=1).' );
		}
		$caps = $this->caps();
		$this->assertFalse( (bool) ( $caps['formats']['avif']['write'] ?? true ) );

		$this->settings( array( 'avif' => true ) );
		$id    = $this->upload_ok( ImageFixtures::jpeg_gps( 'no-avif.jpg', 1600, 1000 ) );
		$files = $this->files( $id );
		$this->assertNotContains( 'avif', ImageState::get( $id )['formats'] ?? array() );
		foreach ( (array) glob( $files['dir'] . '/no-avif*' ) as $file ) {
			$this->assertStringEndsNotWith( '.avif', (string) $file );
		}
	}
}
