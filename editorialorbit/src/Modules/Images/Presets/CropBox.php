<?php
/**
 * The crop box for a size around a focal point (images.md §5, §5.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Presets;

defined( 'ABSPATH' ) || exit;

/**
 * The one PHP source of the crop box. It follows WordPress's own `image_resize_dimensions()`
 * (never upscales; a smaller original gives a smaller box with the delivered ratio) and only
 * moves the box: centred on the focal point and clamped to the image edges. The browser port
 * (`assets/src/image-tools/cropBox.js`) is tested against the same fixtures.
 */
final class CropBox {

	/**
	 * The box `{x, y, w, h}` in original pixels, the delivered size and whether it was upscaled,
	 * or null when WordPress makes no file for this size.
	 *
	 * @param int                            $orig_w Original width.
	 * @param int                            $orig_h Original height.
	 * @param int                            $dest_w Size width.
	 * @param int                            $dest_h Size height.
	 * @param array{x: float, y: float}|null $focal Focal point as fractions, null for the centre.
	 * @return array{box: array{x: int, y: int, w: int, h: int}, delivered: array{w: int, h: int}, upscaled: bool}|null
	 */
	public static function compute( int $orig_w, int $orig_h, int $dest_w, int $dest_h, ?array $focal = null ): ?array {
		if ( $orig_w <= 0 || $orig_h <= 0 || $dest_w <= 0 || $dest_h <= 0 ) {
			return null;
		}

		$new_w = min( $dest_w, $orig_w );
		$new_h = min( $dest_h, $orig_h );

		$size_ratio = max( $new_w / $orig_w, $new_h / $orig_h );
		$crop_w     = (int) round( $new_w / $size_ratio );
		$crop_h     = (int) round( $new_h / $size_ratio );

		$fx = null === $focal ? 0.5 : max( 0.0, min( 1.0, (float) $focal['x'] ) );
		$fy = null === $focal ? 0.5 : max( 0.0, min( 1.0, (float) $focal['y'] ) );

		if ( null === $focal ) {
			// WordPress's own centre crop.
			$x = (int) floor( ( $orig_w - $crop_w ) / 2 );
			$y = (int) floor( ( $orig_h - $crop_h ) / 2 );
		} else {
			$x = (int) round( $fx * $orig_w - $crop_w / 2 );
			$y = (int) round( $fy * $orig_h - $crop_h / 2 );
			$x = max( 0, min( $orig_w - $crop_w, $x ) );
			$y = max( 0, min( $orig_h - $crop_h, $y ) );
		}

		return array(
			'box'       => array(
				'x' => $x,
				'y' => $y,
				'w' => $crop_w,
				'h' => $crop_h,
			),
			'delivered' => array(
				'w' => (int) $new_w,
				'h' => (int) $new_h,
			),
			'upscaled'  => $orig_w >= $dest_w && $orig_h >= $dest_h,
		);
	}
}
