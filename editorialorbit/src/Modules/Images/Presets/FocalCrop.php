<?php
/**
 * Crops keep the focal point in view (images.md §5, EO-IMG-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Presets;

defined( 'ABSPATH' ) || exit;

/**
 * `image_resize_dimensions` doesn't say which attachment is being cut, so the focal point is
 * picked up on `intermediate_image_sizes_advanced` (right before core makes an upload's sizes)
 * and set directly by the regenerate job. Without a focal point core's centre crop is used.
 */
final class FocalCrop {

	public const META = '_eorb_focal_point';

	/**
	 * Focal point for the image being cut now, or null.
	 *
	 * @var array{x: float, y: float}|null
	 */
	private static ?array $current = null;

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'intermediate_image_sizes_advanced', array( $this, 'pick_up' ), 10, 3 );
		add_filter( 'image_resize_dimensions', array( $this, 'dimensions' ), 10, 6 );
	}

	/**
	 * Use this focal point (null clears it) until set again.
	 *
	 * @param array{x: float, y: float}|null $focal Focal point.
	 */
	public static function use_point( ?array $focal ): void {
		self::$current = $focal;
	}

	/**
	 * An attachment's focal point, or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{x: float, y: float}|null
	 */
	public static function get( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, self::META, true );
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) || ! isset( $raw['x'], $raw['y'] ) || ! is_numeric( $raw['x'] ) || ! is_numeric( $raw['y'] ) ) {
			return null;
		}

		return array(
			'x' => max( 0.0, min( 1.0, (float) $raw['x'] ) ),
			'y' => max( 0.0, min( 1.0, (float) $raw['y'] ) ),
		);
	}

	/**
	 * Save a focal point, 4 decimals.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param float $x             0–1 across.
	 * @param float $y             0–1 down.
	 * @return array{x: float, y: float}
	 */
	public static function save( int $attachment_id, float $x, float $y ): array {
		$point = array(
			'x' => round( max( 0.0, min( 1.0, $x ) ), 4 ),
			'y' => round( max( 0.0, min( 1.0, $y ) ), 4 ),
		);
		update_post_meta( $attachment_id, self::META, wp_slash( (string) wp_json_encode( $point ) ) );

		return $point;
	}

	/**
	 * `intermediate_image_sizes_advanced`: remember the focal point of the upload being cut.
	 *
	 * @param mixed $sizes         Sizes.
	 * @param mixed $metadata      Metadata.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function pick_up( $sizes, $metadata = array(), $attachment_id = 0 ) {
		self::$current = is_numeric( $attachment_id ) && (int) $attachment_id > 0 ? self::get( (int) $attachment_id ) : null;

		return $sizes;
	}

	/**
	 * `image_resize_dimensions`: the crop box around the focal point.
	 *
	 * @param mixed $payload Null or an earlier filter's answer.
	 * @param mixed $orig_w  Original width.
	 * @param mixed $orig_h  Original height.
	 * @param mixed $dest_w  Size width.
	 * @param mixed $dest_h  Size height.
	 * @param mixed $crop    Crop flag.
	 * @return mixed
	 */
	public function dimensions( $payload, $orig_w, $orig_h, $dest_w, $dest_h, $crop ) {
		if ( null !== $payload || null === self::$current || empty( $crop ) || is_array( $crop ) ) {
			return $payload;
		}
		$orig_w = (int) $orig_w;
		$orig_h = (int) $orig_h;
		$dest_w = (int) $dest_w;
		$dest_h = (int) $dest_h;

		// Sizes with one open side (0) aren't crops; core handles them.
		if ( $dest_w <= 0 || $dest_h <= 0 ) {
			return $payload;
		}

		$result = CropBox::compute( $orig_w, $orig_h, $dest_w, $dest_h, self::$current );
		if ( null === $result ) {
			return $payload;
		}

		$new_w = $result['delivered']['w'];
		$new_h = $result['delivered']['h'];

		// Same rule as core: nothing to do when the image is already that size or smaller.
		if ( $new_w >= $orig_w && $new_h >= $orig_h && $dest_w !== $orig_w && $dest_h !== $orig_h ) {
			return false;
		}

		$box = $result['box'];

		return array( 0, 0, $box['x'], $box['y'], $new_w, $new_h, $box['w'], $box['h'] );
	}
}
