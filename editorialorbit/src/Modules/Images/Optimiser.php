<?php
/**
 * Optimise one existing image again, or restore its original (EO-IMG-014, EO-IMG-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST errors) or WP-CLI.

/**
 * Re-runs the upload pipeline from the kept original (or the main file when none was kept):
 * old versions are removed first, WordPress makes the main file and sizes again with the current
 * settings, then files that are no longer used are deleted and `eorb_img_files_replaced` tells
 * Storage & CDN which ones (EO-IMG-009). Restore original runs the same path with no compression
 * and no resizing (images.md §10).
 */
final class Optimiser {

	/**
	 * Pipeline.
	 *
	 * @var Pipeline
	 */
	private Pipeline $pipeline;

	/**
	 * Activity logger.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * Build the optimiser.
	 *
	 * @param Pipeline            $pipeline Pipeline.
	 * @param ActivityLogger|null $activity Activity logger.
	 */
	public function __construct( Pipeline $pipeline, ?ActivityLogger $activity = null ) {
		$this->pipeline = $pipeline;
		$this->activity = $activity;
	}

	/**
	 * Whether WordPress kept an original for this image (the main file was changed).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function has_original( int $attachment_id ): bool {
		$original = wp_get_original_image_path( $attachment_id, true );
		$main     = get_attached_file( $attachment_id, true );

		return is_string( $original ) && '' !== $original && $original !== $main;
	}

	/**
	 * Optimise one image with the current settings. Failures are recorded (`state = failed`)
	 * and returned, never thrown.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $by            `bulk`, `cli` or `upload` (Optimise now / again).
	 * @return array{ok: bool, code: string, message: string}
	 */
	public function optimise( int $attachment_id, string $by ): array {
		$check = $this->check( $attachment_id );
		if ( null !== $check ) {
			$this->fail( $attachment_id, $check[0], $check[1] );
			return array(
				'ok'      => false,
				'code'    => $check[0],
				'message' => $check[1],
			);
		}

		try {
			$this->rebuild( $attachment_id, $by, false );
		} catch ( Throwable $error ) {
			$this->fail( $attachment_id, 'eorb_optimise_failed', $error->getMessage() );
			return array(
				'ok'      => false,
				'code'    => 'eorb_optimise_failed',
				'message' => $error->getMessage(),
			);
		}

		return array(
			'ok'      => true,
			'code'    => '',
			'message' => '',
		);
	}

	/**
	 * Restore the original: it becomes the main file, sizes and versions are made again
	 * without compression or resizing; details are still removed when that setting is on.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $user_id       Who restored.
	 * @throws RestError `409 eorb_no_original`, `500 eorb_restore_failed` (nothing changed).
	 */
	public function restore( int $attachment_id, int $user_id ): void {
		if ( ! self::has_original( $attachment_id ) ) {
			throw new RestError( 'eorb_no_original', __( 'This is the uploaded file.', 'editorialorbit' ), 409 );
		}
		$original = wp_get_original_image_path( $attachment_id, true );
		if ( ! is_string( $original ) || ! is_readable( $original ) || null === Capabilities::sniff( $original ) ) {
			throw new RestError( 'eorb_restore_failed', __( 'Couldn\'t restore the original. Nothing changed.', 'editorialorbit' ), 500 );
		}

		try {
			$this->rebuild( $attachment_id, 'restore', true );
		} catch ( Throwable $error ) {
			throw new RestError( 'eorb_restore_failed', __( 'Couldn\'t restore the original. Nothing changed.', 'editorialorbit' ), 500 );
		}

		if ( null !== $this->activity ) {
			$this->activity->log(
				'image.restored',
				'attachment',
				$attachment_id,
				array( 'actor_id' => $user_id )
			);
		}

		/**
		 * Fires after an image's original was restored (EO-IMG-015).
		 *
		 * @param int $attachment_id Attachment ID.
		 * @param int $user_id       Who restored it.
		 */
		do_action( 'eorb_img_restored', $attachment_id, $user_id );
	}

	/**
	 * Why an image can't be optimised: `[code, message]`, or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{0: string, 1: string}|null
	 */
	public function check( int $attachment_id ): ?array {
		$source = self::source( $attachment_id );
		if ( null === $source || ! is_file( $source ) ) {
			return array( 'missing', __( 'The file is missing', 'editorialorbit' ) );
		}
		$size = wp_getimagesize( $source );
		if ( ! is_array( $size ) ) {
			return array( 'unreadable', __( 'The file can\'t be read', 'editorialorbit' ) );
		}
		if ( (int) $size[0] * (int) $size[1] > Capabilities::max_pixels() ) {
			return array( 'too_large_for_memory', __( 'Too large for this server\'s memory', 'editorialorbit' ) );
		}

		return null;
	}

	/**
	 * The file the image is made from: the kept original, or the main file.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function source( int $attachment_id ): ?string {
		$original = wp_get_original_image_path( $attachment_id, true );
		if ( is_string( $original ) && '' !== $original && is_file( $original ) ) {
			return $original;
		}
		$file = get_attached_file( $attachment_id, true );

		return is_string( $file ) && '' !== $file ? $file : null;
	}

	/**
	 * Make the main file, sizes and versions again from the source.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $by            Who.
	 * @param bool   $raw           No compression and no resizing.
	 * @throws \RuntimeException When WordPress couldn't make the image.
	 */
	private function rebuild( int $attachment_id, string $by, bool $raw ): void {
		$source = self::source( $attachment_id );
		$old    = wp_get_attachment_metadata( $attachment_id, true );
		$main   = get_attached_file( $attachment_id, true );
		if ( null === $source || ! is_array( $old ) || ! is_string( $main ) ) {
			throw new \RuntimeException( 'missing' );
		}
		$dir = dirname( $main );

		// Old files are set aside (not deleted) until the new ones exist, so a failure changes nothing.
		$old_paths = array_values( array_diff( self::paths( $old, $dir ), array( $source ) ) );
		$aside     = array();
		foreach ( $old_paths as $path ) {
			if ( is_file( $path ) && rename( $path, $path . '.eorb-old' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- local files of this attachment.
				$aside[] = $path;
			}
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		update_attached_file( $attachment_id, $source );

		$this->pipeline->begin( $by, $raw );
		try {
			$new = wp_generate_attachment_metadata( $attachment_id, $source );
		} catch ( \Throwable $error ) {
			$new = null;
		} finally {
			$this->pipeline->end();
		}

		if ( ! is_array( $new ) || ! isset( $new['file'] ) ) {
			foreach ( $aside as $path ) {
				rename( $path . '.eorb-old', $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- putting the old files back.
			}
			update_attached_file( $attachment_id, $main );
			wp_update_attachment_metadata( $attachment_id, $old );
			throw new \RuntimeException( 'not_made' );
		}
		wp_update_attachment_metadata( $attachment_id, $new );

		$kept     = self::paths( $new, $dir );
		$replaced = array();
		foreach ( $aside as $path ) {
			wp_delete_file( $path . '.eorb-old' );
			if ( ! in_array( $path, $kept, true ) ) {
				$replaced[] = $path;
			}
		}

		/**
		 * Fires after an image was made again and its old files deleted locally, with their paths,
		 * so Storage & CDN removes them from storage too (EO-IMG-009).
		 *
		 * @param int          $attachment_id Attachment ID.
		 * @param array $paths         Files that were replaced.
	 * @phpstan-param list<string> $paths
		 */
		do_action( 'eorb_img_files_replaced', $attachment_id, array_values( $replaced ) );
	}

	/**
	 * Every file of an image: main, original, sizes and versions.
	 *
	 * @param array<string, mixed> $metadata Metadata.
	 * @param string               $dir      Folder.
	 * @return list<string>
	 */
	public static function paths( array $metadata, string $dir ): array {
		$paths = array();
		if ( isset( $metadata['file'] ) ) {
			$paths[] = trailingslashit( $dir ) . wp_basename( (string) $metadata['file'] );
		}
		if ( ! empty( $metadata['original_image'] ) ) {
			$paths[] = trailingslashit( $dir ) . wp_basename( (string) $metadata['original_image'] );
		}
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) ) {
				$paths[] = trailingslashit( $dir ) . wp_basename( (string) $size['file'] );
			}
		}

		return array_values( array_unique( array_merge( $paths, VersionWriter::version_paths( $metadata, $dir ) ) ) );
	}

	/**
	 * Record a failure.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $code          Code.
	 * @param string $message       Message.
	 */
	private function fail( int $attachment_id, string $code, string $message ): void {
		$state                 = ImageState::get( $attachment_id ) ?? ImageState::blank();
		$state['state']        = ImageState::FAILED;
		$state['errors']       = array(
			array(
				'step'    => 'optimise',
				'code'    => $code,
				'message' => $message,
			),
		);
		$state['optimised_at'] = gmdate( 'c' );
		ImageState::save( $attachment_id, $state );
	}
}
