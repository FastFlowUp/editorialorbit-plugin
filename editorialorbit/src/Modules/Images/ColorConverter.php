<?php
/**
 * CMYK JPEGs become sRGB with Imagick (EO-IMG-005, images.md §4, M3-T49).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Browsers show CMYK JPEGs with wrong or washed-out colours (and some don't show them at all),
 * and WordPress's Imagick editor keeps the CMYK colour space in every size it makes. When the
 * site's image editor is Imagick, the pipeline converts the main file and every size of a CMYK
 * JPEG to sRGB before the versions are made, so the WebP and AVIF versions are sRGB too. The
 * CMYK colour profile no longer fits the pixels, so it is removed (an untagged JPEG is read as
 * sRGB). GD has no colour management: its sizes come out RGB anyway, and a main file GD didn't
 * re-encode stays as uploaded (R461). The kept original is never converted.
 */
final class ColorConverter {

	/**
	 * Whether the site's image editor is Imagick and it can read and write JPEG.
	 */
	public static function available(): bool {
		if ( ! class_exists( 'Imagick' ) ) {
			return false;
		}
		if ( 'imagick' !== Capabilities::chosen_editor()[0] ) {
			return false;
		}
		try {
			return array() !== \Imagick::queryFormats( 'JPEG' );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Whether a JPEG file is in the CMYK colour space.
	 *
	 * @param string $path File path.
	 */
	public static function is_cmyk( string $path ): bool {
		if ( ! class_exists( 'Imagick' ) || ! is_readable( $path ) || 'image/jpeg' !== Capabilities::sniff( $path ) ) {
			return false;
		}
		try {
			$image = new \Imagick();
			$image->pingImage( $path );
			$cmyk = \Imagick::COLORSPACE_CMYK === $image->getImageColorspace();
			$image->clear();

			return $cmyk;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Convert a CMYK JPEG to sRGB in place. Returns whether the file changed; a file that isn't
	 * CMYK, or that Imagick can't convert, is left alone (the upload never fails over it).
	 *
	 * @param string $path    JPEG path.
	 * @param int    $quality JPEG quality for the re-encode (the preset's, `wp_editor_set_quality`).
	 */
	public static function to_srgb( string $path, int $quality ): bool {
		if ( ! self::is_cmyk( $path ) || ! is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- local upload, rewritten in place.
			return false;
		}

		try {
			$image = new \Imagick( $path );
			$image->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
			// The CMYK profile no longer describes the pixels; untagged JPEGs are read as sRGB.
			$image->profileImage( 'icc', null );
			$image->setImageFormat( 'JPEG' );
			$image->setImageCompressionQuality( max( 1, min( 100, $quality ) ) );
			$blob = $image->getImageBlob();
			$image->clear();
		} catch ( Throwable $error ) {
			return false;
		}

		if ( '' === $blob ) {
			return false;
		}

		return false !== file_put_contents( $path, $blob ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- rewriting an upload in place.
	}
}
