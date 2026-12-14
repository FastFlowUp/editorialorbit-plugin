<?php
/**
 * HEIC photos become JPEG (or WebP) on upload; the HEIC is kept as the original (EO-IMG-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use Throwable;
use WP_Image_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on `wp_handle_upload` (p5): writes `name.jpg` next to the upload with the preset's
 * quality, upright, and hands WordPress the converted file, so the attachment's MIME type is one
 * every browser shows. The HEIC path is remembered until the metadata step records it in
 * `_eorb_img.original`.
 */
final class HeicConverter {

	/**
	 * Converted file path => kept HEIC `{file, bytes}`, for this request.
	 *
	 * @var array<string, array{file: string, bytes: int}>
	 */
	private static array $originals = array();

	/**
	 * Settings reader.
	 *
	 * @var ImagesSettings
	 */
	private ImagesSettings $settings;

	/**
	 * Capability check.
	 *
	 * @var Capabilities
	 */
	private Capabilities $capabilities;

	/**
	 * `( string $path ): WP_Image_Editor|\WP_Error`, a seam for tests.
	 *
	 * @var \Closure
	 */
	private \Closure $editor_factory;

	/**
	 * Build the converter.
	 *
	 * @param ImagesSettings $settings       Settings reader.
	 * @param Capabilities   $capabilities   Capability check.
	 * @param \Closure|null  $editor_factory `( string $path ): WP_Image_Editor|\WP_Error`.
	 */
	public function __construct( ImagesSettings $settings, Capabilities $capabilities, ?\Closure $editor_factory = null ) {
		$this->settings       = $settings;
		$this->capabilities   = $capabilities;
		$this->editor_factory = $editor_factory ?? static fn( string $path ) => wp_get_image_editor( $path );
	}

	/**
	 * Add the hook.
	 */
	public function register(): void {
		add_filter( 'wp_handle_upload', array( $this, 'convert' ), 5, 2 );
	}

	/**
	 * The kept HEIC for a converted file, if any (and forget it).
	 *
	 * @param string $path Converted file path.
	 * @return array{file: string, bytes: int}|null
	 */
	public static function take_original( string $path ): ?array {
		$original = self::$originals[ $path ] ?? null;
		unset( self::$originals[ $path ] );

		return $original;
	}

	/**
	 * Target MIME and extension for HEIC photos.
	 *
	 * @return array{0: string, 1: string}
	 */
	public function target(): array {
		$settings = $this->settings->get();
		if ( 'webp' === $settings['heic_target'] && $settings['webp'] && $this->capabilities->can_write( 'webp' ) ) {
			return array( 'image/webp', 'webp' );
		}

		return array( 'image/jpeg', 'jpg' );
	}

	/**
	 * `wp_handle_upload`: convert a HEIC upload.
	 *
	 * @param mixed $upload  `{file, url, type}`.
	 * @param mixed $context `upload` or `sideload`.
	 * @return mixed
	 */
	public function convert( $upload, $context = 'upload' ) {
		unset( $context );
		if ( ! is_array( $upload ) || ! isset( $upload['file'], $upload['url'], $upload['type'] ) || isset( $upload['error'] ) ) {
			return $upload;
		}
		if ( ! in_array( $upload['type'], UploadPolicy::FORMAT_MIMES['heic'], true ) ) {
			return $upload;
		}

		$heic               = (string) $upload['file'];
		list( $mime, $ext ) = $this->target();

		$dir    = dirname( $heic );
		$target = wp_unique_filename( $dir, pathinfo( $heic, PATHINFO_FILENAME ) . '.' . $ext );
		$path   = trailingslashit( $dir ) . $target;

		try {
			$editor = ( $this->editor_factory )( $heic );
			if ( ! $editor instanceof WP_Image_Editor ) {
				return array( 'error' => __( 'Your server can\'t read HEIC photos.', 'editorialorbit' ) );
			}
			$editor->maybe_exif_rotate();
			$quality = ImagesSettings::quality( $this->settings->get()['quality'], $mime );
			if ( null !== $quality ) {
				$editor->set_quality( $quality );
			}
			$saved = $editor->save( $path, $mime );
		} catch ( Throwable $error ) {
			$saved = new \WP_Error( 'eorb_heic_failed', $error->getMessage() );
		}

		if ( is_wp_error( $saved ) || ! is_array( $saved ) ) {
			wp_delete_file( $path );
			return array( 'error' => __( 'This HEIC photo couldn\'t be converted on this server.', 'editorialorbit' ) );
		}

		$written = (string) $saved['path'];

		self::$originals[ $written ] = array(
			'file'  => wp_basename( $heic ),
			'bytes' => Encoder::bytes( $heic ),
		);

		$upload['file'] = $written;
		$upload['url']  = trailingslashit( dirname( (string) $upload['url'] ) ) . wp_basename( $written );
		$upload['type'] = $mime;

		return $upload;
	}
}
