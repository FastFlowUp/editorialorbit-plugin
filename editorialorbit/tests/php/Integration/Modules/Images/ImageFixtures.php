<?php
/**
 * Test images made on the fly (images.md §11 fixtures), so no binary files sit in the repo.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

/**
 * JPEGs with GPS EXIF and an orientation, PNGs with and without alpha, an animated GIF and a
 * WebP, written with GD into a temporary folder.
 */
final class ImageFixtures {

	/**
	 * A noisy picture (so compression has something to do).
	 *
	 * @param int  $w     Width.
	 * @param int  $h     Height.
	 * @param bool $alpha Transparent corner.
	 * @return \GdImage
	 */
	private static function canvas( int $w, int $h, bool $alpha = false ) {
		$im = imagecreatetruecolor( $w, $h );
		if ( $alpha ) {
			imagealphablending( $im, false );
			imagesavealpha( $im, true );
		}
		mt_srand( 42 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- a fixed seed keeps fixture images the same on every run.
		for ( $y = 0; $y < $h; $y += 8 ) {
			for ( $x = 0; $x < $w; $x += 8 ) {
				$color = imagecolorallocatealpha( $im, ( $x * 255 / $w ) % 256, ( $y * 255 / $h ) % 256, mt_rand( 0, 255 ), $alpha && $x < $w / 4 && $y < $h / 4 ? 127 : 0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- seeded above, so repeatable.
				imagefilledrectangle( $im, $x, $y, $x + 7, $y + 7, $color );
			}
		}

		return $im;
	}

	/**
	 * A temporary path.
	 *
	 * @param string $name File name.
	 */
	public static function path( string $name ): string {
		$dir = trailingslashit( get_temp_dir() ) . 'eorb-img-fixtures';
		wp_mkdir_p( $dir );

		return $dir . '/' . $name;
	}

	/**
	 * A JPEG with camera details and GPS (EXIF), optionally with an orientation tag.
	 *
	 * @param string $name        File name.
	 * @param int    $w           Width.
	 * @param int    $h           Height.
	 * @param int    $orientation EXIF orientation.
	 * @param int    $quality     JPEG quality.
	 */
	public static function jpeg_gps( string $name, int $w, int $h, int $orientation = 1, int $quality = 95 ): string {
		$path = self::path( $name );
		$im   = self::canvas( $w, $h );
		imagejpeg( $im, $path, $quality );
		imagedestroy( $im );

		$bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$exif  = self::exif_segment( $orientation );
		file_put_contents( $path, substr( $bytes, 0, 2 ) . $exif . substr( $bytes, 2 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		return $path;
	}

	/**
	 * An APP1 EXIF segment: Make "TestCam", Orientation and a GPS IFD with a latitude ref.
	 *
	 * @param int $orientation Orientation.
	 */
	public static function exif_segment( int $orientation ): string {
		$make = "TestCam\0";
		// IFD0 at 8: 3 entries (Make, Orientation, GPS pointer).
		$ifd0_offset = 8;
		$ifd0_size   = 2 + 3 * 12 + 4;
		$make_offset = $ifd0_offset + $ifd0_size;
		$gps_offset  = $make_offset + strlen( $make );

		$tiff  = 'II' . pack( 'v', 42 ) . pack( 'V', $ifd0_offset );
		$tiff .= pack( 'v', 3 );
		$tiff .= pack( 'v', 0x010F ) . pack( 'v', 2 ) . pack( 'V', strlen( $make ) ) . pack( 'V', $make_offset );
		$tiff .= pack( 'v', 0x0112 ) . pack( 'v', 3 ) . pack( 'V', 1 ) . pack( 'v', $orientation ) . pack( 'v', 0 );
		$tiff .= pack( 'v', 0x8825 ) . pack( 'v', 4 ) . pack( 'V', 1 ) . pack( 'V', $gps_offset );
		$tiff .= pack( 'V', 0 );
		$tiff .= $make;
		// GPS IFD: GPSLatitudeRef "N".
		$tiff .= pack( 'v', 1 );
		$tiff .= pack( 'v', 0x0001 ) . pack( 'v', 2 ) . pack( 'V', 2 ) . "N\0\0\0";
		$tiff .= pack( 'V', 0 );

		$body = "Exif\0\0" . $tiff;

		return "\xFF\xE1" . pack( 'n', strlen( $body ) + 2 ) . $body;
	}

	/**
	 * A PNG.
	 *
	 * @param string $name  File name.
	 * @param int    $w     Width.
	 * @param int    $h     Height.
	 * @param bool   $alpha With transparency.
	 */
	public static function png( string $name, int $w, int $h, bool $alpha = false ): string {
		$path = self::path( $name );
		$im   = self::canvas( $w, $h, $alpha );
		imagepng( $im, $path, 0 );
		imagedestroy( $im );

		return $path;
	}

	/**
	 * A copy of a committed fixture from `tests/fixtures/images/` (the formats GD can't make:
	 * `jpeg-cmyk.jpg`, `avif.avif`, `heic.heic`; and the SVGs), so a test may change it.
	 *
	 * @param string $file File name in tests/fixtures/images.
	 */
	public static function committed( string $file ): string {
		$source = dirname( __DIR__, 4 ) . '/fixtures/images/' . $file;
		$path   = self::path( $file );
		copy( $source, $path );

		return $path;
	}

	/**
	 * A WebP.
	 *
	 * @param string $name File name.
	 * @param int    $w    Width.
	 * @param int    $h    Height.
	 */
	public static function webp( string $name, int $w, int $h ): string {
		$path = self::path( $name );
		$im   = self::canvas( $w, $h );
		imagewebp( $im, $path, 95 );
		imagedestroy( $im );

		return $path;
	}

	/**
	 * A two-frame animated GIF (hand-written GIF89a with a NETSCAPE loop).
	 *
	 * @param string $name File name.
	 * @param int    $w    Width.
	 * @param int    $h    Height.
	 */
	public static function gif_anim( string $name, int $w, int $h ): string {
		$frame = static function ( int $color ) use ( $w, $h ): string {
			// One-colour frame: LZW with minimum code size 2; codes clear(4), index, …, end(5).
			$pixels = $w * $h;
			$bits   = '';
			$codes  = array( 4 );
			// Emit a clear code every 2 pixels to keep the code size at 3 bits.
			for ( $i = 0; $i < $pixels; $i++ ) {
				$codes[] = $color;
				if ( 1 === $i % 2 ) {
					$codes[] = 4;
				}
			}
			$codes[] = 5;
			$buffer  = 0;
			$count   = 0;
			$data    = '';
			foreach ( $codes as $code ) {
				$buffer |= $code << $count;
				$count  += 3;
				while ( $count >= 8 ) {
					$data    .= chr( $buffer & 0xFF );
					$buffer >>= 8;
					$count   -= 8;
				}
			}
			if ( $count > 0 ) {
				$data .= chr( $buffer & 0xFF );
			}
			$blocks = '';
			foreach ( str_split( $data, 255 ) as $chunk ) {
				$blocks .= chr( strlen( $chunk ) ) . $chunk;
			}

			return "\x21\xF9\x04\x00\x0A\x00\x00\x00" // Graphic control: 0.1 s.
				. "\x2C" . pack( 'vvvv', 0, 0, $w, $h ) . "\x00"
				. "\x02" . $blocks . "\x00";
		};

		$gif  = 'GIF89a' . pack( 'vv', $w, $h ) . "\x81\x00\x00";
		$gif .= "\xFF\x00\x00\x00\x00\xFF\x00\x00\x00\x00\x00\x00"; // 4-colour table: red, blue, black, black.
		$gif .= "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
		$gif .= $frame( 0 ) . $frame( 1 ) . "\x3B";

		$path = self::path( $name );
		file_put_contents( $path, $gif ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		return $path;
	}

	/**
	 * Whether a JPEG file still has GPS data.
	 *
	 * @param string $path File.
	 */
	public static function has_gps( string $path ): bool {
		$exif = @exif_read_data( $path, 'GPS' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- no EXIF warns.

		return is_array( $exif ) && array() !== array_filter( array_keys( $exif ), static fn( $key ): bool => str_starts_with( (string) $key, 'GPS' ) );
	}

	/**
	 * Whether a file has any EXIF.
	 *
	 * @param string $path File.
	 */
	public static function has_exif( string $path ): bool {
		$exif = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- no EXIF warns.

		return is_array( $exif ) && ( isset( $exif['Make'] ) || isset( $exif['GPSLatitudeRef'] ) );
	}
}
