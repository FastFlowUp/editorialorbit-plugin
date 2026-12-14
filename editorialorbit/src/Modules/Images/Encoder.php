<?php
/**
 * Quality per preset and MIME, lossless PNG and the never-bigger rule (EO-IMG-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks `wp_editor_set_quality` so every file WordPress's image editor writes while the module
 * is on uses the preset's quality. In "no compression" mode (Restore original) it leaves the
 * editor default alone. PNGs are re-saved losslessly at zlib level 9 and kept only if smaller.
 */
final class Encoder {

	/**
	 * Settings reader.
	 *
	 * @var ImagesSettings
	 */
	private ImagesSettings $settings;

	/**
	 * When true, quality isn't changed (Restore original).
	 *
	 * @var bool
	 */
	private static bool $no_compression = false;

	/**
	 * Build the encoder.
	 *
	 * @param ImagesSettings $settings Settings reader.
	 */
	public function __construct( ImagesSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_editor_set_quality', array( $this, 'quality' ), 20, 2 );
	}

	/**
	 * Leave quality to the editor until set back (Restore original).
	 *
	 * @param bool $on Whether to skip compression.
	 */
	public function set_no_compression( bool $on ): void {
		self::$no_compression = $on;
	}

	/**
	 * Whether quality is left to the editor now.
	 */
	public function is_raw(): bool {
		return self::$no_compression;
	}

	/**
	 * `wp_editor_set_quality`.
	 *
	 * @param mixed $quality Quality.
	 * @param mixed $mime    MIME type.
	 * @return mixed
	 */
	public function quality( $quality, $mime = '' ) {
		if ( self::$no_compression || ! is_string( $mime ) ) {
			return $quality;
		}

		$preset = $this->settings->get()['quality'];
		$value  = ImagesSettings::quality( $preset, $mime );

		return null === $value ? $quality : $value;
	}

	/**
	 * Re-save a PNG at the highest zlib level; keep it only if smaller. Pixels don't change.
	 *
	 * @param string $path PNG path.
	 * @return bool Whether the file got smaller.
	 */
	public static function recompress_png( string $path ): bool {
		if ( ! function_exists( 'imagecreatefrompng' ) || 'image/png' !== Capabilities::sniff( $path ) ) {
			return false;
		}

		$before = (int) filesize( $path );
		$image  = @imagecreatefrompng( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable PNGs are skipped.
		if ( false === $image ) {
			return false;
		}
		imagesavealpha( $image, true );

		$tmp = $path . '.eorb-tmp';
		$ok  = imagepng( $image, $tmp, 9 );
		imagedestroy( $image );

		if ( ! $ok || ! is_file( $tmp ) ) {
			wp_delete_file( $tmp );
			return false;
		}

		clearstatcache( true, $tmp );
		$after = (int) filesize( $tmp );
		if ( $after > 0 && $after < $before ) {
			return rename( $tmp, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- local temp file.
		}

		wp_delete_file( $tmp );
		return false;
	}

	/**
	 * File size in bytes, 0 when missing.
	 *
	 * @param string $path Path.
	 */
	public static function bytes( string $path ): int {
		clearstatcache( true, $path );

		return is_file( $path ) ? (int) filesize( $path ) : 0;
	}
}
