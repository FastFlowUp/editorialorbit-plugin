<?php
/**
 * `eorb_img_regenerate`: make some sizes again (focal point, new or changed size) (images.md §5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Presets;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Images\ImageRepository;
use EditorialOrbit\Modules\Images\Optimiser;
use EditorialOrbit\Modules\Images\Pipeline;
use EditorialOrbit\Modules\Images\VersionWriter;
use WP_Image_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites only the named sizes and their versions from the original file, deletes replaced
 * files and tells Storage & CDN (`eorb_img_files_replaced`). Payloads: `{attachment_id, sizes[]}`
 * for one image, or `{size, after_id, remove?}` to make (or, with `remove`, delete) one size for
 * every image, 25 per batch, self-chaining.
 */
final class Regenerator {

	public const JOB   = 'eorb_img_regenerate';
	public const BATCH = 25;

	/**
	 * Version writer.
	 *
	 * @var VersionWriter
	 */
	private VersionWriter $versions;

	/**
	 * Pipeline (for the version formats).
	 *
	 * @var Pipeline
	 */
	private Pipeline $pipeline;

	/**
	 * Settings-driven wanted formats.
	 *
	 * @var \Closure
	 */
	private \Closure $wanted;

	/**
	 * Image attachments.
	 *
	 * @var ImageRepository
	 */
	private ImageRepository $images;

	/**
	 * Job scheduler.
	 *
	 * @var JobScheduler|null
	 */
	private ?JobScheduler $jobs;

	/**
	 * Build the regenerator.
	 *
	 * @param VersionWriter     $versions Version writer.
	 * @param Pipeline          $pipeline Pipeline.
	 * @param \Closure          $wanted   `(): list<string>` version formats to make.
	 * @param ImageRepository   $images   Image attachments.
	 * @param JobScheduler|null $jobs     Job scheduler.
	 */
	public function __construct( VersionWriter $versions, Pipeline $pipeline, \Closure $wanted, ImageRepository $images, ?JobScheduler $jobs = null ) {
		$this->versions = $versions;
		$this->pipeline = $pipeline;
		$this->wanted   = $wanted;
		$this->images   = $images;
		$this->jobs     = $jobs;
	}

	/**
	 * Add the job hook.
	 */
	public function register(): void {
		add_action( self::JOB, array( $this, 'run' ) );
	}

	/**
	 * Queue sizes of one image.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $sizes         Size names.
	 * @phpstan-param list<string> $sizes
	 */
	public function queue_image( int $attachment_id, array $sizes ): void {
		$this->jobs?->schedule_single(
			time(),
			self::JOB,
			array(
				'attachment_id' => $attachment_id,
				'sizes'         => array_values( $sizes ),
			),
			'images',
			false
		);
	}

	/**
	 * Queue one size for every image (or its removal).
	 *
	 * @param string $size   Size name.
	 * @param bool   $remove Delete the size's files instead.
	 */
	public function queue_size( string $size, bool $remove = false ): void {
		$this->jobs?->schedule_single(
			time(),
			self::JOB,
			array(
				'size'     => $size,
				'after_id' => 0,
				'remove'   => $remove,
			),
			'images',
			false
		);
	}

	/**
	 * The job.
	 *
	 * @param mixed $payload Payload.
	 */
	public function run( $payload ): void {
		if ( ! is_array( $payload ) ) {
			return;
		}

		if ( isset( $payload['attachment_id'] ) ) {
			$sizes = isset( $payload['sizes'] ) && is_array( $payload['sizes'] ) ? array_map( 'strval', $payload['sizes'] ) : array();
			$this->regenerate( (int) $payload['attachment_id'], $sizes );
			return;
		}

		if ( ! isset( $payload['size'] ) || ! is_string( $payload['size'] ) ) {
			return;
		}

		$after  = (int) ( $payload['after_id'] ?? 0 );
		$remove = ! empty( $payload['remove'] );
		$ids    = $this->images->ids_after( $after, self::BATCH );
		foreach ( $ids as $id ) {
			if ( $remove ) {
				$this->remove_size( $id, $payload['size'] );
			} else {
				$this->regenerate( $id, array( $payload['size'] ) );
			}
			$after = $id;
		}

		if ( count( $ids ) === self::BATCH ) {
			$this->jobs?->schedule_single(
				time(),
				self::JOB,
				array(
					'size'     => $payload['size'],
					'after_id' => $after,
					'remove'   => $remove,
				),
				'images',
				false
			);
		}
	}

	/**
	 * Make some sizes of one image again from its original.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $sizes         Size names (registered).
	 * @phpstan-param list<string> $sizes
	 * @return bool Whether anything was made.
	 */
	public function regenerate( int $attachment_id, array $sizes ): bool {
		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		$main     = get_attached_file( $attachment_id, true );
		$source   = Optimiser::source( $attachment_id );
		if ( ! is_array( $metadata ) || ! is_string( $main ) || null === $source || ! is_file( $source ) ) {
			return false;
		}
		if ( ! in_array( get_post_mime_type( $attachment_id ), Pipeline::RASTER, true ) ) {
			return false;
		}

		$registered = wp_get_registered_image_subsizes();
		$dir        = dirname( $main );
		$replaced   = array();
		$made       = false;

		FocalCrop::use_point( FocalCrop::get( $attachment_id ) );
		$this->pipeline->begin( 'upload', false );
		try {
			foreach ( $sizes as $name ) {
				if ( ! isset( $registered[ $name ] ) ) {
					continue;
				}

				$old = $metadata['sizes'][ $name ] ?? null;
				if ( is_array( $old ) ) {
					$one = array(
						'file'  => $metadata['file'] ?? '',
						'sizes' => array( $name => $old ),
					);
					foreach ( VersionWriter::version_paths( $one, $dir ) as $version ) {
						if ( is_file( $version ) ) {
							wp_delete_file( $version );
							$replaced[] = $version;
						}
					}
				}

				$editor = wp_get_image_editor( $source );
				if ( ! $editor instanceof WP_Image_Editor ) {
					continue;
				}
				$editor->maybe_exif_rotate();
				if ( ! method_exists( $editor, 'make_subsize' ) ) {
					continue;
				}
				$new = $editor->make_subsize( $registered[ $name ] );
				if ( is_wp_error( $new ) || ! is_array( $new ) ) {
					continue;
				}
				unset( $new['path'] );

				if ( is_array( $old ) && isset( $old['file'] ) && $old['file'] !== $new['file'] && ! self::shared( $metadata, $name, (string) $old['file'] ) ) {
					$path = trailingslashit( $dir ) . (string) $old['file'];
					if ( is_file( $path ) ) {
						wp_delete_file( $path );
						$replaced[] = $path;
					}
				}

				$metadata['sizes'][ $name ] = $new;
				$result                     = $this->versions->write( $metadata, $dir, ( $this->wanted )(), $name );
				$metadata                   = $result['metadata'];
				$made                       = true;
			}
		} finally {
			$this->pipeline->end();
			FocalCrop::use_point( null );
		}

		if ( $made ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
			/** This action is documented in src/Modules/Images/Optimiser.php */
			do_action( 'eorb_img_files_replaced', $attachment_id, array_values( array_unique( $replaced ) ) );
			/** This action is documented in src/Modules/Images/Pipeline.php */
			do_action( 'eorb_img_versions_complete', $attachment_id );
		}

		return $made;
	}

	/**
	 * Delete one size of one image with its versions.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $name          Size name.
	 */
	public function remove_size( int $attachment_id, string $name ): void {
		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		$main     = get_attached_file( $attachment_id, true );
		if ( ! is_array( $metadata ) || ! is_string( $main ) || ! isset( $metadata['sizes'][ $name ] ) ) {
			return;
		}
		$dir  = dirname( $main );
		$size = $metadata['sizes'][ $name ];
		unset( $metadata['sizes'][ $name ] );

		$gone = VersionWriter::version_paths(
			array(
				'file'  => $metadata['file'],
				'sizes' => array( $name => $size ),
			),
			$dir
		);
		if ( is_array( $size ) && isset( $size['file'] ) && ! self::shared( $metadata, '', (string) $size['file'] ) ) {
			$gone[] = trailingslashit( $dir ) . (string) $size['file'];
		}

		$deleted = array();
		foreach ( $gone as $path ) {
			if ( is_file( $path ) && wp_delete_file_from_directory( $path, $dir ) ) {
				$deleted[] = $path;
			}
		}

		wp_update_attachment_metadata( $attachment_id, $metadata );
		/** This action is documented in src/Modules/Images/Optimiser.php */
		do_action( 'eorb_img_files_replaced', $attachment_id, $deleted );
	}

	/**
	 * Whether another size uses a file.
	 *
	 * @param array<string, mixed> $metadata Metadata.
	 * @param string               $name     Size to ignore.
	 * @param string               $file     File name.
	 */
	private static function shared( array $metadata, string $name, string $file ): bool {
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $other => $size ) {
			if ( (string) $other !== $name && is_array( $size ) && ( $size['file'] ?? '' ) === $file ) {
				return true;
			}
		}

		return false;
	}
}
