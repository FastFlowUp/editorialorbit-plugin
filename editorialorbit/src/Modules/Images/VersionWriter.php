<?php
/**
 * WebP and AVIF versions of every size (images.md §4, §7; EO-IMG-006, EO-IMG-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use Throwable;
use WP_Image_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Writes versions next to WordPress's own files (`photo-1024x683.webp`) and records them in
 * attachment metadata `sources` (`{mime: {file, filesize}}`, the Modern Image Formats shape).
 * A version is kept only when it is smaller than its source (an AVIF only when smaller than the
 * WebP version too). Failures are returned as errors; the upload never fails because of them.
 *
 * @phpstan-type ImgError array{step: string, code: string, message: string}
 */
final class VersionWriter {

	/**
	 * Format key => MIME and extension.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	public const TARGETS = array(
		'webp' => array( 'image/webp', 'webp' ),
		'avif' => array( 'image/avif', 'avif' ),
		'jpeg' => array( 'image/jpeg', 'jpg' ),
	);

	/**
	 * Encoder (quality mode).
	 *
	 * @var Encoder
	 */
	private Encoder $encoder;

	/**
	 * Settings reader.
	 *
	 * @var ImagesSettings
	 */
	private ImagesSettings $settings;

	/**
	 * Build the writer.
	 *
	 * @param ImagesSettings $settings Settings reader.
	 * @param Encoder        $encoder  Encoder.
	 */
	public function __construct( ImagesSettings $settings, Encoder $encoder ) {
		$this->settings = $settings;
		$this->encoder  = $encoder;
	}

	/**
	 * Formats to make for a source MIME, from the wanted list.
	 *
	 * @param string $mime   Source MIME.
	 * @param array  $wanted Wanted format keys (`webp`, `avif`, `jpeg`).
	 * @phpstan-param list<string> $wanted
	 * @return list<string>
	 */
	public static function formats_for( string $mime, array $wanted ): array {
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/png':
				return array_values( array_intersect( array( 'webp', 'avif' ), $wanted ) );
			case 'image/webp':
				return array_values( array_intersect( array( 'jpeg' ), $wanted ) );
			default:
				return array();
		}
	}

	/**
	 * Make versions for the main file and every size. Existing versions of a format are left alone.
	 *
	 * @param array<string, mixed> $metadata Attachment metadata.
	 * @param string               $dir      Folder of the files.
	 * @param array                $wanted   Format keys to make.
	 * @phpstan-param list<string> $wanted
	 * @param string|null          $only     Only this size name (`full` for the main file), or null for all.
	 * @return array{metadata: array<string, mixed>, made: list<string>, errors: list<ImgError>}
	 */
	public function write( array $metadata, string $dir, array $wanted, ?string $only = null ): array {
		$made   = array();
		$errors = array();

		$entries = array();
		if ( isset( $metadata['file'] ) && is_string( $metadata['file'] ) ) {
			$entries['full'] = array(
				'file' => wp_basename( $metadata['file'] ),
				'mime' => (string) ( $metadata['mime_type'] ?? wp_check_filetype( $metadata['file'] )['type'] ),
			);
		}
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $name => $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) ) {
				$entries[ (string) $name ] = array(
					'file' => (string) $size['file'],
					'mime' => (string) ( $size['mime-type'] ?? wp_check_filetype( (string) $size['file'] )['type'] ),
				);
			}
		}

		foreach ( $entries as $name => $entry ) {
			if ( null !== $only && $only !== $name ) {
				continue;
			}

			$formats = self::formats_for( $entry['mime'], $wanted );
			$sources = 'full' === $name ? ( $metadata['sources'] ?? array() ) : ( $metadata['sizes'][ $name ]['sources'] ?? array() );
			$sources = is_array( $sources ) ? $sources : array();

			$source_path  = trailingslashit( $dir ) . $entry['file'];
			$source_bytes = Encoder::bytes( $source_path );
			if ( 0 === $source_bytes ) {
				continue;
			}
			$sources[ $entry['mime'] ] = array(
				'file'     => $entry['file'],
				'filesize' => $source_bytes,
			);

			foreach ( $formats as $format ) {
				list( $mime, $ext ) = self::TARGETS[ $format ];
				if ( isset( $sources[ $mime ] ) && is_file( trailingslashit( $dir ) . $sources[ $mime ]['file'] ) ) {
					continue;
				}

				$limit = $source_bytes;
				if ( 'avif' === $format && isset( $sources['image/webp']['filesize'] ) ) {
					$limit = min( $limit, (int) $sources['image/webp']['filesize'] );
				}

				$result = $this->encode( $source_path, $dir, $mime, $ext, $limit );
				if ( isset( $result['error'] ) ) {
					$errors[] = array(
						'step'    => $format,
						'code'    => $result['error'][0],
						'message' => $result['error'][1],
					);
					continue;
				}
				if ( null !== $result['file'] ) {
					$sources[ $mime ] = array(
						'file'     => $result['file'],
						'filesize' => $result['bytes'],
					);
					$made[]           = $format;
				}
			}

			if ( 'full' === $name ) {
				$metadata['sources'] = $sources;
			} else {
				$metadata['sizes'][ $name ]['sources'] = $sources;
			}
		}

		return array(
			'metadata' => $metadata,
			'made'     => array_values( array_unique( $made ) ),
			'errors'   => $errors,
		);
	}

	/**
	 * Encode one file to one format; keep it only when smaller than `$limit` bytes.
	 *
	 * @param string $source Source path.
	 * @param string $dir    Folder.
	 * @param string $mime   Target MIME.
	 * @param string $ext    Target extension.
	 * @param int    $limit  Bytes the version must be under.
	 * @return array{file: string|null, bytes: int, error?: array{0: string, 1: string}}
	 */
	private function encode( string $source, string $dir, string $mime, string $ext, int $limit ): array {
		$base   = pathinfo( $source, PATHINFO_FILENAME );
		$target = $base . '.' . $ext;
		if ( file_exists( trailingslashit( $dir ) . $target ) ) {
			$target = wp_unique_filename( $dir, $target );
		}
		$path = trailingslashit( $dir ) . $target;

		try {
			$editor = wp_get_image_editor( $source );
			if ( is_wp_error( $editor ) ) {
				return array(
					'file'  => null,
					'bytes' => 0,
					'error' => array( (string) $editor->get_error_code(), $editor->get_error_message() ),
				);
			}
			/**
			 * The editor.
			 *
			 * @var WP_Image_Editor $editor
			 */
			$quality = ImagesSettings::quality( $this->settings->get()['quality'], $mime );
			if ( null !== $quality && ! $this->encoder->is_raw() ) {
				$editor->set_quality( $quality );
			}
			$saved = $editor->save( $path, $mime );
		} catch ( Throwable $error ) {
			wp_delete_file( $path );
			return array(
				'file'  => null,
				'bytes' => 0,
				'error' => array( 'eorb_encode_failed', $error->getMessage() ),
			);
		}

		if ( is_wp_error( $saved ) ) {
			wp_delete_file( $path );
			return array(
				'file'  => null,
				'bytes' => 0,
				'error' => array( (string) $saved->get_error_code(), $saved->get_error_message() ),
			);
		}

		$written = (string) $saved['path'];
		if ( Capabilities::sniff( $written ) !== $mime ) {
			wp_delete_file( $written );
			return array(
				'file'  => null,
				'bytes' => 0,
				'error' => array( 'eorb_encode_wrong_format', __( 'The server wrote a different format.', 'editorialorbit' ) ),
			);
		}

		MetadataStripper::strip_file( $written );
		$bytes = Encoder::bytes( $written );
		if ( $bytes <= 0 || $bytes >= $limit ) {
			wp_delete_file( $written );
			return array(
				'file'  => null,
				'bytes' => 0,
			);
		}

		return array(
			'file'  => wp_basename( $written ),
			'bytes' => $bytes,
		);
	}

	/**
	 * Every version file (not WordPress's own files) recorded in metadata, as paths.
	 *
	 * @param array<string, mixed> $metadata Attachment metadata.
	 * @param string               $dir      Folder of the files.
	 * @return list<string>
	 */
	public static function version_paths( array $metadata, string $dir ): array {
		$own = array();
		if ( isset( $metadata['file'] ) && is_string( $metadata['file'] ) ) {
			$own[] = wp_basename( $metadata['file'] );
		}
		if ( isset( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) ) {
			$own[] = $metadata['original_image'];
		}

		$lists = array( $metadata['sources'] ?? array() );
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) ) {
				if ( isset( $size['file'] ) ) {
					$own[] = (string) $size['file'];
				}
				$lists[] = $size['sources'] ?? array();
			}
		}

		$paths = array();
		foreach ( $lists as $sources ) {
			foreach ( (array) $sources as $source ) {
				if ( is_array( $source ) && isset( $source['file'] ) && ! in_array( (string) $source['file'], $own, true ) ) {
					$paths[] = trailingslashit( $dir ) . wp_basename( (string) $source['file'] );
				}
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * `delete_attachment`: remove every version and the kept HEIC original.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return list<string> Deleted paths.
	 */
	public static function delete_versions( int $attachment_id ): array {
		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		$file     = get_attached_file( $attachment_id, true );
		if ( ! is_array( $metadata ) || ! is_string( $file ) || '' === $file ) {
			return array();
		}

		$dir   = dirname( $file );
		$paths = self::version_paths( $metadata, $dir );

		$state = ImageState::get( $attachment_id );
		if ( null !== $state && null !== $state['original'] ) {
			$paths[] = trailingslashit( $dir ) . wp_basename( $state['original']['file'] );
		}

		$deleted = array();
		foreach ( array_unique( $paths ) as $path ) {
			if ( is_file( $path ) && wp_delete_file_from_directory( $path, $dir ) ) {
				$deleted[] = $path;
			}
		}

		return $deleted;
	}
}
