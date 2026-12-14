<?php
/**
 * Pure parts of Image optimisation: crop boxes, quality table, metadata stripping, conflicts.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Images;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Images\Capabilities;
use EditorialOrbit\Modules\Images\ConflictDetector;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\MetadataStripper;
use EditorialOrbit\Modules\Images\Presets\CropBox;
use EditorialOrbit\Modules\Images\SvgSanitizer;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Image optimisation tests.
 *
 * @covers \EditorialOrbit\Modules\Images\Presets\CropBox
 * @covers \EditorialOrbit\Modules\Images\ImagesSettings
 * @covers \EditorialOrbit\Modules\Images\MetadataStripper
 * @covers \EditorialOrbit\Modules\Images\ConflictDetector
 */
final class ImagesUnitTest extends TestCase {

	/**
	 * Crop box is centred on the focal point and clamped.
	 *
	 * @covers TC-IMG-013d
	 */
	public function test_crop_box_is_centred_on_the_focal_point_and_clamped(): void {
		$expected = array(
			array( 0.5, 0.5, 425 ),
			array( 0.9, 0.1, 0 ),
			array( 0.0, 0.0, 0 ),
			array( 1.0, 1.0, 850 ),
		);
		foreach ( $expected as $case ) {
			$result = CropBox::compute(
				6000,
				4000,
				1200,
				630,
				array(
					'x' => $case[0],
					'y' => $case[1],
				)
			);
			$this->assertNotNull( $result );
			$this->assertSame( 6000, $result['box']['w'] );
			$this->assertSame( 3150, $result['box']['h'] );
			$this->assertSame( 0, $result['box']['x'] );
			$this->assertSame( $case[2], $result['box']['y'] );
			$this->assertSame(
				array(
					'w' => 1200,
					'h' => 630,
				),
				$result['delivered']
			);
		}
	}

	/**
	 * Without a focal point the box is WordPress centre crop.
	 *
	 * @covers TC-IMG-013e
	 */
	public function test_without_a_focal_point_the_box_is_wordpress_centre_crop(): void {
		$result = CropBox::compute( 3000, 1200, 1080, 1080, null );
		$this->assertSame(
			array(
				'x' => 900,
				'y' => 0,
				'w' => 1200,
				'h' => 1200,
			),
			$result['box']
		);
	}

	/**
	 * The shared fixture table: the browser port must give the same boxes (images.md §5.1).
	 *
	 * @covers TC-IMG-013d
	 */
	public function test_crop_boxes_match_the_shared_fixture_table(): void {
		$table = json_decode( (string) file_get_contents( dirname( __DIR__, 5 ) . '/tests/fixtures/crop-boxes.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fixture.
		$this->assertGreaterThanOrEqual( 40, count( $table['cases'] ) );
		foreach ( $table['cases'] as $case ) {
			$this->assertSame(
				$case['expect'],
				CropBox::compute( $case['orig'][0], $case['orig'][1], $case['dest'][0], $case['dest'][1], $case['focal'] ),
				(string) json_encode( $case ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test fixture, no WordPress JSON needed.
			);
		}
	}

	/**
	 * Quality per preset and format.
	 *
	 * @covers TC-IMG-004
	 */
	public function test_quality_per_preset_and_format(): void {
		Filters\expectApplied( 'eorb_img_quality' )->andReturnFirstArg();
		$table = array(
			'balanced' => array( 82, 80, 60 ),
			'high'     => array( 90, 88, 72 ),
			'smallest' => array( 70, 65, 45 ),
		);
		foreach ( $table as $preset => $values ) {
			$this->assertSame( $values[0], ImagesSettings::quality( $preset, 'image/jpeg' ) );
			$this->assertSame( $values[1], ImagesSettings::quality( $preset, 'image/webp' ) );
			$this->assertSame( $values[2], ImagesSettings::quality( $preset, 'image/avif' ) );
			$this->assertNull( ImagesSettings::quality( $preset, 'image/png' ) );
		}
	}

	/**
	 * Jpeg metadata is removed and orientation kept.
	 *
	 * @covers TC-IMG-005
	 */
	public function test_jpeg_metadata_is_removed_and_orientation_kept(): void {
		$jpeg = "\xFF\xD8"
			. "\xFF\xE0" . pack( 'n', 16 ) . "JFIF\0\x01\x01\0\0\x01\0\x01\0\0"
			. self::exif( 6 )
			. "\xFF\xED" . pack( 'n', 8 ) . 'Photo!'
			. "\xFF\xE2" . pack( 'n', 8 ) . 'ICC_P!'
			. "\xFF\xDA" . pack( 'n', 4 ) . "\0\0" . 'DATA' . "\xFF\xD9";

		$out = MetadataStripper::strip_jpeg( $jpeg );
		$this->assertNotNull( $out );
		$this->assertStringNotContainsString( 'TestCam', $out );
		$this->assertStringNotContainsString( 'Photo', $out );
		$this->assertStringContainsString( 'ICC_P', $out );
		$this->assertStringContainsString( 'DATA', $out );
		// Only the orientation is left in a minimal EXIF block.
		$pos = strpos( $out, "Exif\0\0" );
		$this->assertNotFalse( $pos );
		$this->assertSame( 6, MetadataStripper::jpeg_orientation( substr( $out, $pos + 6 ) ) );
	}

	/**
	 * Png text chunks are removed.
	 *
	 * @covers TC-IMG-001k
	 */
	public function test_png_text_chunks_are_removed(): void {
		$chunk = static fn( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		$png   = "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', str_repeat( "\0", 13 ) ) . $chunk( 'tEXt', "Camera\0X" ) . $chunk( 'iCCP', 'sRGB' ) . $chunk( 'IDAT', 'xx' ) . $chunk( 'IEND', '' );
		$out   = (string) MetadataStripper::strip_png( $png );

		$this->assertStringNotContainsString( 'tEXt', $out );
		$this->assertStringContainsString( 'iCCP', $out );
		$this->assertStringEndsWith( 'IEND' . pack( 'N', crc32( 'IEND' ) ), $out );
	}

	/**
	 * Webp exif and xmp chunks are removed.
	 *
	 * @covers TC-IMG-001o
	 */
	public function test_webp_exif_and_xmp_chunks_are_removed(): void {
		$chunk = static fn( string $type, string $data ): string => $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
		$body  = $chunk( 'VP8X', "\x0C\0\0\0\0\0\0\0\0\0" ) . $chunk( 'VP8 ', 'img' ) . $chunk( 'EXIF', 'cam' ) . $chunk( 'XMP ', 'xmp' );
		$webp  = 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
		$out   = (string) MetadataStripper::strip_webp( $webp );

		$this->assertStringNotContainsString( 'EXIF', $out );
		$this->assertStringNotContainsString( 'XMP ', $out );
		$this->assertSame( 0, ord( $out[20] ) & 0x0C );
		$this->assertSame( strlen( $out ) - 8, unpack( 'V', substr( $out, 4, 4 ) )[1] );
	}

	/**
	 * Conflicting plugins are detected and extendable.
	 *
	 * @covers TC-IMG-008d
	 */
	public function test_conflicting_plugins_are_detected_and_extendable(): void {
		Functions\when( 'get_option' )->justReturn( array( 'imagify/imagify.php' ) );
		Functions\when( 'is_multisite' )->justReturn( false );
		Filters\expectApplied( 'eorb_img_conflicting_plugins' )->andReturnFirstArg();
		$this->assertSame( 'Imagify', ConflictDetector::active() );
	}

	/**
	 * A filtered plugin is detected and none means null.
	 *
	 * @covers TC-IMG-008d
	 */
	public function test_a_filtered_plugin_is_detected_and_none_means_null(): void {
		Functions\when( 'get_option' )->justReturn( array( 'my-optimiser/my-optimiser.php' ) );
		Functions\when( 'is_multisite' )->justReturn( false );
		Filters\expectApplied( 'eorb_img_conflicting_plugins' )->andReturnUsing(
			static fn( $plugins ) => $plugins + array( 'My optimiser' => 'my-optimiser/my-optimiser.php' )
		);
		$this->assertSame( 'My optimiser', ConflictDetector::active() );
	}

	/**
	 * Nothing active is null.
	 *
	 * @covers TC-IMG-008d
	 */
	public function test_nothing_active_is_null(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_multisite' )->justReturn( false );
		Filters\expectApplied( 'eorb_img_conflicting_plugins' )->andReturnFirstArg();
		$this->assertNull( ConflictDetector::active() );
	}

	/**
	 * Formats are told apart by their magic bytes.
	 *
	 * @covers TC-IMG-001c
	 */
	public function test_formats_are_told_apart_by_their_magic_bytes(): void {
		$this->assertSame( 'image/webp', Capabilities::sniff_bytes( 'RIFF' . "\0\0\0\0" . 'WEBPVP8 ' ) );
		$this->assertSame( 'image/avif', Capabilities::sniff_bytes( "\0\0\0\x1C" . 'ftypavif' . "\0\0\0\0" ) );
		$this->assertSame( 'image/heic', Capabilities::sniff_bytes( "\0\0\0\x18" . 'ftypheic' . "\0\0\0\0" ) );
		$this->assertSame( 'image/heic', Capabilities::sniff_bytes( "\0\0\0\x18" . 'ftypmif1' . "\0\0\0\0" ) );
		$this->assertSame( 'image/png', Capabilities::sniff_bytes( "\x89PNG\r\n\x1a\n" ) );
		$this->assertNull( Capabilities::sniff_bytes( '<?php echo 1;' ) );
	}

	/**
	 * External css references are neutralised.
	 *
	 * @covers TC-IMG-011
	 */
	public function test_external_css_references_are_neutralised(): void {
		$css = SvgSanitizer::clean_css( '@import url(x.css); a{fill:url(https://e.example/x.png)} b{fill:url(#g)} c{background:url("data:image/png;base64,AA")}' );
		$this->assertStringNotContainsString( '@import', $css );
		$this->assertStringNotContainsString( 'e.example', $css );
		$this->assertStringContainsString( 'url(#g)', $css );
		$this->assertStringContainsString( 'data:image/png', $css );
	}

	/**
	 * The SVG sanitiser is the prefixed GPL-2.0-or-later library (R64f, R460).
	 *
	 * @covers TC-IMG-011h
	 */
	public function test_svg_sanitiser_is_the_prefixed_gpl_library(): void {
		$root   = dirname( __DIR__, 5 );
		$source = (string) file_get_contents( $root . '/src/Modules/Images/SvgSanitizer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test.
		$this->assertStringContainsString( 'use EditorialOrbit\\Vendor\\enshrined\\svgSanitize\\Sanitizer;', $source );

		$lock  = json_decode( (string) file_get_contents( $root . '/composer.lock' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test.
		$found = array_values( array_filter( $lock['packages'], static fn( $p ) => 'enshrined/svg-sanitize' === $p['name'] ) );
		$this->assertCount( 1, $found );
		$this->assertSame( array( 'GPL-2.0-or-later' ), $found[0]['license'] );

		$readme = (string) file_get_contents( $root . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test.
		$this->assertStringContainsString( 'svg-sanitize', $readme );

		$prefixed = $root . '/vendor-prefixed/enshrined/svg-sanitize/src/Sanitizer.php';
		if ( is_file( $prefixed ) ) {
			$this->assertStringContainsString( 'namespace EditorialOrbit\\Vendor\\enshrined\\svgSanitize;', (string) file_get_contents( $prefixed ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test.
		}
	}

	/**
	 * An EXIF APP1 with Make and an orientation.
	 *
	 * @param int $orientation Orientation.
	 */
	private static function exif( int $orientation ): string {
		$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 2 )
			. pack( 'v', 0x010F ) . pack( 'v', 2 ) . pack( 'V', 8 ) . pack( 'V', 38 )
			. pack( 'v', 0x0112 ) . pack( 'v', 3 ) . pack( 'V', 1 ) . pack( 'v', $orientation ) . pack( 'v', 0 )
			. pack( 'V', 0 ) . "TestCam\0";
		$body = "Exif\0\0" . $tiff;

		return "\xFF\xE1" . pack( 'n', strlen( $body ) + 2 ) . $body;
	}
}
