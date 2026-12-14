<?php
/**
 * Carry the focal point into an edited version (EO-WF-046, images.md §5.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Presets;

use EditorialOrbit\Core\Media\ImageVersionService;

defined( 'ABSPATH' ) || exit;

/**
 * On `eorb_image_version_created` the original's `_eorb_focal_point` goes through the same
 * steps as the pixels (turned clockwise, then mirrored, then cropped; resizing keeps fractions)
 * into the new version's fractions, or the centre when the crop left it out. The new version's
 * crop sizes are then made again around it (`eorb_img_regenerate`).
 */
final class FocalCarry {

	/**
	 * Build it.
	 *
	 * @param Regenerator $regenerator Remakes the crop sizes.
	 */
	public function __construct( private Regenerator $regenerator ) {}

	/**
	 * Add the hook.
	 */
	public function register(): void {
		add_action( 'eorb_image_version_created', array( $this, 'carry' ), 10, 3 );
	}

	/**
	 * `eorb_image_version_created`.
	 *
	 * @param mixed $new_id      New version.
	 * @param mixed $original_id Original.
	 * @param mixed $ops         `crop`, `rotate`, `flip`, `resize`, `preset`.
	 */
	public function carry( $new_id, $original_id, $ops ): void {
		if ( ! is_numeric( $new_id ) || ! is_numeric( $original_id ) || ! is_array( $ops ) ) {
			return;
		}
		$focal = FocalCrop::get( (int) $original_id );
		if ( null === $focal ) {
			return;
		}
		$file = ImageVersionService::source_file( (int) $original_id );
		if ( '' === $file ) {
			return;
		}
		list( $width, $height ) = ImageVersionService::source_size( (int) $original_id, $file );

		$point = self::map( $focal, $width, $height, $ops );
		FocalCrop::save( (int) $new_id, $point['x'], $point['y'] );
		$this->regenerator->queue_image( (int) $new_id, array_keys( PresetRegistry::crop_sizes() ) );
	}

	/**
	 * Map a focal point through turn, mirror and crop.
	 *
	 * @param array{x: float, y: float} $focal  Point as fractions of the original.
	 * @param int                       $width  Original width (as the editor sees it).
	 * @param int                       $height Original height.
	 * @param array<string, mixed>      $ops    `rotate` (clockwise degrees), `flip {h, v}`, `crop {x, y, w, h}`.
	 * @return array{x: float, y: float}
	 */
	public static function map( array $focal, int $width, int $height, array $ops ): array {
		$x      = (float) $focal['x'];
		$y      = (float) $focal['y'];
		$rotate = (int) ( $ops['rotate'] ?? 0 );
		switch ( ( ( $rotate % 360 ) + 360 ) % 360 ) {
			case 90:
				list( $x, $y ) = array( 1 - $y, $x );
				break;
			case 180:
				list( $x, $y ) = array( 1 - $x, 1 - $y );
				break;
			case 270:
				list( $x, $y ) = array( $y, 1 - $x );
				break;
		}
		$flip = is_array( $ops['flip'] ?? null ) ? $ops['flip'] : array();
		if ( ! empty( $flip['h'] ) ) {
			$x = 1 - $x;
		}
		if ( ! empty( $flip['v'] ) ) {
			$y = 1 - $y;
		}

		$on_side = 90 === $rotate % 180 || -90 === $rotate % 180;
		$space_w = $on_side ? $height : $width;
		$space_h = $on_side ? $width : $height;
		$crop    = is_array( $ops['crop'] ?? null ) ? $ops['crop'] : array();
		$cw      = (int) ( $crop['w'] ?? $space_w );
		$ch      = (int) ( $crop['h'] ?? $space_h );
		if ( $cw <= 0 || $ch <= 0 ) {
			return self::centre();
		}
		$px = $x * $space_w - (int) ( $crop['x'] ?? 0 );
		$py = $y * $space_h - (int) ( $crop['y'] ?? 0 );
		if ( $px < 0 || $py < 0 || $px > $cw || $py > $ch ) {
			return self::centre();
		}

		return array(
			'x' => round( $px / $cw, 4 ),
			'y' => round( $py / $ch, 4 ),
		);
	}

	/**
	 * The centre.
	 *
	 * @return array{x: float, y: float}
	 */
	private static function centre(): array {
		return array(
			'x' => 0.5,
			'y' => 0.5,
		);
	}
}
