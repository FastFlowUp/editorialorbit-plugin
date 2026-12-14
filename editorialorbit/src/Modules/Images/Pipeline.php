<?php
/**
 * The upload pipeline: resize, strip, compress, versions and `_eorb_img` (images.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use EditorialOrbit\Core\Jobs\JobScheduler;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Works with WordPress's own image handling rather than around it: core resizes with
 * `big_image_size_threshold` (and keeps the upload as `original_image`), makes the sizes with
 * our quality (Encoder) and strips with `image_strip_meta`. On `wp_generate_attachment_metadata`
 * this class finishes the job: a second resize when width and height limits differ, lossless
 * metadata removal, lossless PNG recompression, the never-bigger rule, versions, and the record.
 *
 * @phpstan-import-type State from ImageState
 */
final class Pipeline {

	public const VERSIONS_JOB = 'eorb_img_versions';

	/**
	 * Seconds before each retry of a failed `eorb_img_versions` encode (3 retries).
	 */
	public const VERSIONS_RETRIES = array( 60, 300, 1800 );

	/**
	 * MIME types the pipeline handles; others (GIF, SVG, PDFs) are left as uploaded.
	 *
	 * @var list<string>
	 */
	public const RASTER = array( 'image/jpeg', 'image/png', 'image/webp', 'image/avif' );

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
	 * Encoder.
	 *
	 * @var Encoder
	 */
	private Encoder $encoder;

	/**
	 * Version writer.
	 *
	 * @var VersionWriter
	 */
	private VersionWriter $versions;

	/**
	 * Job scheduler, when Action Scheduler is there.
	 *
	 * @var JobScheduler|null
	 */
	private ?JobScheduler $jobs;

	/**
	 * The current run when started by Optimiser: who and whether to compress.
	 *
	 * @var array{by: string, raw: bool}|null
	 */
	private static ?array $run = null;

	/**
	 * Build the pipeline.
	 *
	 * @param ImagesSettings    $settings     Settings reader.
	 * @param Capabilities      $capabilities Capability check.
	 * @param Encoder           $encoder      Encoder.
	 * @param VersionWriter     $versions     Version writer.
	 * @param JobScheduler|null $jobs         Job scheduler.
	 */
	public function __construct( ImagesSettings $settings, Capabilities $capabilities, Encoder $encoder, VersionWriter $versions, ?JobScheduler $jobs = null ) {
		$this->settings     = $settings;
		$this->capabilities = $capabilities;
		$this->encoder      = $encoder;
		$this->versions     = $versions;
		$this->jobs         = $jobs;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'big_image_size_threshold', array( $this, 'threshold' ), 20, 3 );
		add_filter( 'image_strip_meta', array( $this, 'strip_meta' ), 20 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_metadata' ), 20, 3 );
		add_action( 'delete_attachment', array( $this, 'on_delete' ), 5 );
		add_action( self::VERSIONS_JOB, array( $this, 'run_versions_job' ) );
	}

	/**
	 * Start a run from Optimiser (bulk, Optimise again, Restore original, WP-CLI).
	 *
	 * @param string $by  `bulk`, `cli`, `upload`, `restore`.
	 * @param bool   $raw True for no compression and no resize (Restore original).
	 */
	public function begin( string $by, bool $raw ): void {
		self::$run = array(
			'by'  => $by,
			'raw' => $raw,
		);
		$this->encoder->set_no_compression( $raw );
	}

	/**
	 * End a run.
	 */
	public function end(): void {
		self::$run = null;
		$this->encoder->set_no_compression( false );
	}

	/**
	 * `big_image_size_threshold`: the larger of the two limits, or false (EO-IMG-003).
	 *
	 * @param mixed $threshold Core's threshold.
	 * @param mixed $imagesize `getimagesize()` result.
	 * @param mixed $file      File path.
	 * @return mixed
	 */
	public function threshold( $threshold, $imagesize = null, $file = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter signature.
		if ( null !== self::$run && self::$run['raw'] ) {
			return false;
		}
		// GIFs keep their animation: never resized (EO-IMG-003).
		$mime = is_array( $imagesize ) && isset( $imagesize['mime'] ) ? (string) $imagesize['mime'] : '';
		if ( 'image/gif' === $mime || ( is_string( $file ) && str_ends_with( strtolower( $file ), '.gif' ) ) ) {
			return false;
		}

		$resize = $this->settings->get()['resize'];

		return $resize['on'] ? max( $resize['max_width'], $resize['max_height'] ) : false;
	}

	/**
	 * `image_strip_meta`: true when Remove camera and location details is on (Imagick).
	 *
	 * @param mixed $strip Core's value.
	 * @return mixed
	 */
	public function strip_meta( $strip ) {
		return $this->settings->get()['strip']['on'] ? true : $strip;
	}

	/**
	 * `wp_generate_attachment_metadata` (p20): finish the image and record `_eorb_img`.
	 *
	 * @param mixed $metadata      Metadata.
	 * @param mixed $attachment_id Attachment ID.
	 * @param mixed $context       `create` or `update`.
	 * @return mixed
	 */
	public function on_metadata( $metadata, $attachment_id, $context = 'create' ) {
		if ( ! is_array( $metadata ) || ! is_numeric( $attachment_id ) || ( 'create' !== $context && null === self::$run ) ) {
			return $metadata;
		}

		try {
			return $this->process( $metadata, (int) $attachment_id );
		} catch ( Throwable $error ) {
			ImageState::add_error( (int) $attachment_id, 'pipeline', 'eorb_pipeline_failed', $error->getMessage() );
			return $metadata;
		}
	}

	/**
	 * Finish one image.
	 *
	 * @param array<string, mixed> $metadata      Metadata from core.
	 * @param int                  $attachment_id Attachment ID.
	 * @return array<string, mixed>
	 */
	public function process( array $metadata, int $attachment_id ): array {
		$mime = (string) get_post_mime_type( $attachment_id );
		$file = get_attached_file( $attachment_id, true );
		if ( ! is_string( $file ) || '' === $file || ! isset( $metadata['file'] ) ) {
			return $metadata;
		}

		$settings = $this->settings->get();
		$raw      = null !== self::$run && self::$run['raw'];
		$state    = ImageState::blank();
		$previous = ImageState::get( $attachment_id );

		$state['preset']        = $settings['quality'];
		$state['settings_hash'] = ImagesSettings::hash( $settings );
		$state['optimised_at']  = gmdate( 'c' );
		$state['optimised_by']  = null !== self::$run ? self::$run['by'] : 'upload';
		$state['original']      = HeicConverter::take_original( $file ) ?? ( null !== $previous ? $previous['original'] : null );

		$dir = dirname( $file );

		if ( ! in_array( $mime, self::RASTER, true ) ) {
			$state['state'] = ImageState::SKIPPED;
			ImageState::save( $attachment_id, $state );
			return $metadata;
		}

		$original_path = isset( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) ? trailingslashit( $dir ) . $metadata['original_image'] : null;
		$main_path     = trailingslashit( $dir ) . wp_basename( (string) $metadata['file'] );

		if ( null !== $state['original'] ) {
			$state['before_bytes'] = $state['original']['bytes'];
		} elseif ( null !== $original_path ) {
			$state['before_bytes'] = Encoder::bytes( $original_path );
		} else {
			$state['before_bytes'] = Encoder::bytes( $main_path );
		}

		// Second resize when width and height limits differ (core's threshold is one number).
		if ( ! $raw && $settings['resize']['on'] ) {
			$metadata      = $this->fit_inside( $metadata, $attachment_id, $dir, $settings['resize']['max_width'], $settings['resize']['max_height'], $state );
			$main_path     = trailingslashit( $dir ) . wp_basename( (string) $metadata['file'] );
			$original_path = isset( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) ? trailingslashit( $dir ) . $metadata['original_image'] : null;
		}
		$state['resized'] = null !== $original_path || null !== $state['original'];

		// Never bigger: a main file (re-encoded or resized `-scaled`) that isn't smaller than the
		// upload is replaced by the upload, at the upload's dimensions (R820).
		if ( null !== $original_path && is_file( $original_path ) && Encoder::bytes( $main_path ) >= Encoder::bytes( $original_path ) ) {
			$size = wp_getimagesize( $original_path );
			wp_delete_file( $main_path );
			$metadata['file'] = _wp_relative_upload_path( $original_path );
			if ( is_array( $size ) ) {
				$metadata['width']  = (int) $size[0];
				$metadata['height'] = (int) $size[1];
			}
			unset( $metadata['original_image'] );
			update_attached_file( $attachment_id, $original_path );
			$main_path              = $original_path;
			$original_path          = null;
			$state['kept_source'][] = 'full';
			$state['resized']       = false;
		}

		// CMYK JPEGs become sRGB with Imagick (main file and sizes, so versions follow; R715).
		if ( 'image/jpeg' === $mime && ! $raw && ColorConverter::is_cmyk( $main_path ) && ColorConverter::available() ) {
			$quality = (int) apply_filters( 'wp_editor_set_quality', 82, 'image/jpeg' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			ColorConverter::to_srgb( $main_path, $quality );
			foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
				if ( is_array( $size ) && isset( $size['file'] ) ) {
					ColorConverter::to_srgb( trailingslashit( $dir ) . (string) $size['file'], $quality );
				}
			}
		}

		// Camera and location details: files copied as uploaded aren't re-encoded by core.
		if ( $settings['strip']['on'] ) {
			MetadataStripper::strip_file( $main_path );
			foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
				if ( is_array( $size ) && isset( $size['file'] ) ) {
					MetadataStripper::strip_file( trailingslashit( $dir ) . (string) $size['file'] );
				}
			}
			if ( null !== $original_path && ! $settings['strip']['keep_in_original'] ) {
				MetadataStripper::strip_file( $original_path );
			}
			$state['stripped'] = true;
		}

		// Lossless PNG at zlib level 9, kept only when smaller.
		if ( 'image/png' === $mime && ! $raw ) {
			Encoder::recompress_png( $main_path );
			foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
				if ( is_array( $size ) && isset( $size['file'] ) ) {
					Encoder::recompress_png( trailingslashit( $dir ) . (string) $size['file'] );
				}
			}
		}

		// Sizes that came out bigger than the main file are dropped (never worse than the upload).
		$main_bytes = Encoder::bytes( $main_path );
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $name => $size ) {
			if ( ! is_array( $size ) || ! isset( $size['file'] ) ) {
				continue;
			}
			$size_path  = trailingslashit( $dir ) . (string) $size['file'];
			$size_bytes = Encoder::bytes( $size_path );
			if ( $size_bytes > 0 && $main_bytes > 0 && $size_bytes > $main_bytes && ( $size['mime-type'] ?? $mime ) === $mime ) {
				if ( ! self::file_used_elsewhere( $metadata, (string) $name, (string) $size['file'] ) ) {
					wp_delete_file( $size_path );
				}
				unset( $metadata['sizes'][ $name ] );
				$state['kept_source'][] = (string) $name;
				continue;
			}
			$metadata['sizes'][ $name ]['filesize'] = $size_bytes;
		}
		$metadata['filesize'] = $main_bytes;

		// Versions.
		$wanted = $this->wanted_formats( $settings );
		$queued = array();
		if ( in_array( 'avif', $wanted, true ) && $this->capabilities->avif_slow() && null === self::$run ) {
			$wanted   = array_values( array_diff( $wanted, array( 'avif' ) ) );
			$queued[] = 'avif';
		}
		$result   = $this->versions->write( $metadata, $dir, $wanted );
		$metadata = $result['metadata'];
		foreach ( $result['errors'] as $error ) {
			$state['errors'][] = $error;
		}
		$state['formats'] = self::formats_in( $metadata );

		$state['after_bytes'] = $main_bytes;
		$state['saved_bytes'] = max( 0, $state['before_bytes'] - $state['after_bytes'] );
		$state['state']       = $raw ? ImageState::RESTORED : ImageState::OPTIMISED;
		$state['kept_source'] = array_values( array_unique( $state['kept_source'] ) );

		ImageState::save( $attachment_id, $state );

		if ( array() !== $queued && null !== $this->jobs ) {
			$this->jobs->schedule_single(
				time(),
				self::VERSIONS_JOB,
				array(
					'attachment_id' => $attachment_id,
					'formats'       => $queued,
				),
				'images',
				false
			);
		}

		/**
		 * Fires after an image was optimised (EO-IMG-004, EO-IMG-014).
		 *
		 * @param int   $attachment_id Attachment ID.
		 * @param array $result        `_eorb_img`.
		 */
		do_action( 'eorb_img_optimised', $attachment_id, $state );

		if ( array() === $queued ) {
			/**
			 * Fires when every version of an image exists, so Storage & CDN can move them all
			 * (EO-IMG-009). Runs after the metadata step; with slow AVIF, after `eorb_img_versions`.
			 *
			 * @param int $attachment_id Attachment ID.
			 */
			do_action( 'eorb_img_versions_complete', $attachment_id );
		}

		return $metadata;
	}

	/**
	 * The version formats to make with these settings on this server.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return list<string>
	 */
	public function wanted_formats( array $settings ): array {
		$wanted = array();
		if ( ! empty( $settings['webp'] ) && $this->capabilities->can_write( 'webp' ) ) {
			$wanted[] = 'webp';
		}
		if ( ! empty( $settings['avif'] ) && $this->capabilities->can_write( 'avif' ) ) {
			$wanted[] = 'avif';
		}
		if ( ! empty( $settings['webp_keep_jpeg'] ) && $this->capabilities->can_write( 'jpeg' ) ) {
			$wanted[] = 'jpeg';
		}

		return $wanted;
	}

	/**
	 * Version format keys present in metadata (`webp`, `avif`).
	 *
	 * @param array<string, mixed> $metadata Metadata.
	 * @return list<string>
	 */
	public static function formats_in( array $metadata ): array {
		$mimes = array_keys( (array) ( $metadata['sources'] ?? array() ) );
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) ) {
				$mimes = array_merge( $mimes, array_keys( (array) ( $size['sources'] ?? array() ) ) );
			}
		}
		$main    = (string) ( $metadata['mime_type'] ?? '' );
		$formats = array();
		foreach ( array_unique( $mimes ) as $mime ) {
			if ( 'image/webp' === $mime && 'image/webp' !== $main ) {
				$formats[] = 'webp';
			} elseif ( 'image/avif' === $mime && 'image/avif' !== $main ) {
				$formats[] = 'avif';
			}
		}
		sort( $formats );

		return array_values( array_unique( $formats ) );
	}

	/**
	 * Scale the main file again when one side is still over its own limit.
	 *
	 * @param array<string, mixed> $metadata      Metadata.
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $dir           Folder.
	 * @param int                  $max_w         Largest width.
	 * @param int                  $max_h         Largest height.
	 * @param array                $state         State (errors are added).
	 * @phpstan-param State $state
	 * @return array<string, mixed>
	 */
	private function fit_inside( array $metadata, int $attachment_id, string $dir, int $max_w, int $max_h, array &$state ): array {
		$width  = (int) ( $metadata['width'] ?? 0 );
		$height = (int) ( $metadata['height'] ?? 0 );
		if ( ( $width <= $max_w && $height <= $max_h ) || $width <= 0 || $height <= 0 ) {
			return $metadata;
		}

		$main   = trailingslashit( $dir ) . wp_basename( (string) $metadata['file'] );
		$editor = wp_get_image_editor( $main );
		if ( is_wp_error( $editor ) ) {
			$state['errors'][] = array(
				'step'    => 'resize',
				'code'    => (string) $editor->get_error_code(),
				'message' => $editor->get_error_message(),
			);
			return $metadata;
		}

		$resized = $editor->resize( $max_w, $max_h, false );
		if ( is_wp_error( $resized ) ) {
			return $metadata;
		}

		$has_original = isset( $metadata['original_image'] );
		if ( $has_original ) {
			$target = $main;
		} else {
			$info   = pathinfo( $main );
			$target = trailingslashit( $dir ) . wp_unique_filename( $dir, $info['filename'] . '-scaled.' . ( $info['extension'] ?? 'jpg' ) );
		}

		$saved = $editor->save( $target );
		if ( is_wp_error( $saved ) || ! is_array( $saved ) ) {
			return $metadata;
		}

		if ( ! $has_original ) {
			$metadata['original_image'] = wp_basename( $main );
			update_attached_file( $attachment_id, (string) $saved['path'] );
		}
		$metadata['file']   = _wp_relative_upload_path( (string) $saved['path'] );
		$metadata['width']  = (int) $saved['width'];
		$metadata['height'] = (int) $saved['height'];

		return $metadata;
	}

	/**
	 * Whether another size uses the same file.
	 *
	 * @param array<string, mixed> $metadata Metadata.
	 * @param string               $name     Size being dropped.
	 * @param string               $file     File name.
	 */
	private static function file_used_elsewhere( array $metadata, string $name, string $file ): bool {
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $other => $size ) {
			if ( (string) $other !== $name && is_array( $size ) && ( $size['file'] ?? '' ) === $file ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `delete_attachment`: delete every version and the kept HEIC; tell Storage which files.
	 *
	 * @param mixed $attachment_id Attachment ID.
	 */
	public function on_delete( $attachment_id ): void {
		if ( ! is_numeric( $attachment_id ) ) {
			return;
		}
		$deleted = VersionWriter::delete_versions( (int) $attachment_id );

		/**
		 * Fires after an image's versions were deleted locally, with their paths (EO-IMG-006, EO-IMG-009).
		 *
		 * @param int          $attachment_id Attachment ID.
		 * @param array $paths         Deleted files.
	 * @phpstan-param list<string> $paths
		 */
		do_action( 'eorb_img_versions_deleted', (int) $attachment_id, $deleted );
	}

	/**
	 * `eorb_img_versions` `{attachment_id, formats[], attempt?}`: make versions in the background
	 * (slow AVIF). Exits at once when every format is already there. A failed encode is tried
	 * again up to 3 times (after 1, 5 and 30 minutes); then the failure is recorded in
	 * `_eorb_img.errors[]` and the image keeps its other versions.
	 *
	 * @param mixed $payload Payload.
	 */
	public function run_versions_job( $payload ): void {
		$id      = is_array( $payload ) && isset( $payload['attachment_id'] ) ? (int) $payload['attachment_id'] : 0;
		$formats = is_array( $payload ) && isset( $payload['formats'] ) && is_array( $payload['formats'] ) ? array_values( array_intersect( array( 'webp', 'avif', 'jpeg' ), array_map( 'strval', $payload['formats'] ) ) ) : array();
		$file    = $id > 0 ? get_attached_file( $id, true ) : false;
		$meta    = $id > 0 ? wp_get_attachment_metadata( $id, true ) : false;

		if ( ! is_string( $file ) || ! is_array( $meta ) || array() === $formats ) {
			return;
		}

		$present = self::formats_in( $meta );
		if ( array() === array_diff( $formats, $present ) ) {
			return;
		}

		$this->begin( 'upload', false );
		try {
			$result = $this->versions->write( $meta, dirname( $file ), $formats );
		} finally {
			$this->end();
		}

		wp_update_attachment_metadata( $id, $result['metadata'] );

		$attempt = is_array( $payload ) && isset( $payload['attempt'] ) ? max( 0, (int) $payload['attempt'] ) : 0;
		$retry   = array() !== $result['errors'] && $attempt < count( self::VERSIONS_RETRIES ) && null !== $this->jobs;

		$state            = ImageState::get( $id ) ?? ImageState::blank();
		$state['formats'] = self::formats_in( $result['metadata'] );
		if ( ! $retry ) {
			foreach ( $result['errors'] as $error ) {
				$state['errors'][] = $error;
			}
		}
		ImageState::save( $id, $state );

		if ( $retry && null !== $this->jobs ) {
			$this->jobs->schedule_single(
				time() + self::VERSIONS_RETRIES[ $attempt ],
				self::VERSIONS_JOB,
				array(
					'attachment_id' => $id,
					'formats'       => array_values( array_diff( $formats, self::formats_in( $result['metadata'] ) ) ),
					'attempt'       => $attempt + 1,
				),
				'images',
				false
			);
			return;
		}
		if ( array() !== $result['errors'] ) {
			return;
		}

		/** This action is documented in src/Modules/Images/Pipeline.php */
		do_action( 'eorb_img_versions_complete', $id );
	}
}
