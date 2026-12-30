<?php
/**
 * Files with checksums (importer-bundle.md §2.5, EO-IMP-007, M2-T13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Media\MediaFolder;
use EditorialOrbit\Modules\Import\AssetMetaRepository;
use EditorialOrbit\Modules\Import\ImportContext;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Each file is copied into the Media Library and its sha256 recomputed after the copy; a
 * mismatch isn't attached and is listed as failed ("checksum mismatch"). A file whose sha256
 * was imported before (`eorb_assets_meta.sha256`) reuses that attachment. Title, alt text,
 * caption, description, labels, rights and the `eorb_folder` path are set (folders are stored
 * even while the Library module is off, R440). Storage & CDN offloads new attachments through
 * its own `add_attachment` hooks when it is on.
 */
final class AssetsImporter extends AbstractImporter {

	/**
	 * Folder taxonomy (Library, M3).
	 */
	public const FOLDER_TAXONOMY = 'eorb_folder';

	/**
	 * Build it.
	 *
	 * @param AssetMetaRepository $meta Checksums and rights.
	 */
	public function __construct( private AssetMetaRepository $meta ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'assets';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		$post = get_post( $local_id );

		return $post instanceof WP_Post && 'attachment' === $post->post_type;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$post = get_post( $local_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		return array(
			'title'   => $post->post_title,
			'caption' => $post->post_excerpt,
			'alt'     => (string) get_post_meta( $local_id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$this->guard(
			$context,
			$record,
			$file,
			function () use ( $record, $context ): void {
				$decision = $this->decide( $record, $context );
				$action   = $decision['action'];
				$id       = $decision['local_id'];
				$sha256   = strtolower( (string) ( $record['file']['sha256'] ?? '' ) );

				if ( self::CREATE === $action ) {
					$reused = '' === $sha256 ? null : $this->meta->attachment_by_sha256( $sha256 );
					if ( null !== $reused ) {
						$id = $reused;
						$context->report->asset( 'reused' );
						$context->report->asset( 'verified' );
					} else {
						$id = $this->copy( $record, $context );
						$context->report->asset( 'verified' );
					}
					$this->describe( $id, $record, $context );
				} elseif ( self::UPDATE === $action && null !== $id ) {
					$this->describe( $id, $record, $context );
				} elseif ( self::CONFLICT === $action && null !== $id ) {
					$this->conflicted( $context, $record, $id );
				}

				if ( null === $id ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The file could not be saved.', 'editorialorbit' ) );
				}

				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->remember( $context, $record, 'attachment', $id, $decision['source_hash'] );
				}
				$this->counted( $context, $action );
			}
		);
	}

	/**
	 * Copy the file into `uploads/editorialorbit/media/` and create the attachment.
	 *
	 * @param array<string, mixed> $record  Asset record.
	 * @param ImportContext        $context Run.
	 * @throws ImportFailure On a missing file, a checksum mismatch or a refused type.
	 */
	private function copy( array $record, ImportContext $context ): int {
		$file   = is_array( $record['file'] ?? null ) ? $record['file'] : array();
		$source = $context->bundle->path( (string) ( $file['path'] ?? '' ) );
		if ( null === $source || ! is_file( $source ) ) {
			$context->report->asset( 'checksum_failed' );
			throw new ImportFailure( 'eorb_asset_missing', __( 'The file is missing from the bundle.', 'editorialorbit' ) );
		}

		$name  = sanitize_file_name( (string) ( $file['filename'] ?? basename( $source ) ) );
		$check = wp_check_filetype( $name );
		if ( false === $check['ext'] || false === $check['type'] ) {
			throw new ImportFailure( 'eorb_asset_type', __( 'This type of file isn\'t allowed on this site.', 'editorialorbit' ) );
		}

		$folder = MediaFolder::open( self::utc( $record['created_at'] ?? null ) ? (int) strtotime( (string) $record['created_at'] ) : null );
		if ( null === $folder ) {
			throw new ImportFailure( 'eorb_asset_copy', __( 'The file couldn\'t be copied into the Media Library.', 'editorialorbit' ) );
		}
		$target = $folder['path'] . '/' . wp_unique_filename( $folder['path'], $name );
		if ( ! copy( $source, $target ) ) {
			throw new ImportFailure( 'eorb_asset_copy', __( 'The file couldn\'t be copied into the Media Library.', 'editorialorbit' ) );
		}

		$sha256 = strtolower( (string) ( $file['sha256'] ?? '' ) );
		$actual = hash_file( 'sha256', $target );
		if ( false === $actual || ! hash_equals( $sha256, $actual ) ) {
			wp_delete_file( $target );
			$context->report->asset( 'checksum_failed' );
			throw new ImportFailure( 'checksum_mismatch', __( 'checksum mismatch', 'editorialorbit' ) );
		}

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => (string) $check['type'],
				'post_title'     => sanitize_text_field( (string) ( $record['title'] ?? '' ) ),
				'post_status'    => 'inherit',
				'post_author'    => $context->run_as(),
				'guid'           => $folder['url'] . '/' . basename( $target ),
			),
			$target,
			0,
			true
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $target );
			throw new ImportFailure( 'eorb_asset_copy', $id->get_error_message() );
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$metadata = @wp_generate_attachment_metadata( (int) $id, $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken image must not stop the import.
		if ( is_array( $metadata ) ) {
			wp_update_attachment_metadata( (int) $id, $metadata );
		}

		$this->meta->put( (int) $id, $sha256, is_array( $record['rights'] ?? null ) ? $record['rights'] : array() );

		return (int) $id;
	}

	/**
	 * Title, alt, caption, description, folder and labels.
	 *
	 * @param int                  $id      Attachment.
	 * @param array<string, mixed> $record  Asset record.
	 * @param ImportContext        $context Run.
	 */
	private function describe( int $id, array $record, ImportContext $context ): void {
		$changes = array( 'ID' => $id );
		if ( isset( $record['title'] ) && '' !== trim( (string) $record['title'] ) ) {
			$changes['post_title'] = sanitize_text_field( (string) $record['title'] );
		}
		if ( isset( $record['caption'] ) && is_string( $record['caption'] ) ) {
			$changes['post_excerpt'] = wp_kses_post( $record['caption'] );
		}
		if ( isset( $record['description'] ) && is_string( $record['description'] ) ) {
			$changes['post_content'] = wp_kses_post( $record['description'] );
		}
		if ( count( $changes ) > 1 ) {
			wp_update_post( $changes );
		}
		if ( isset( $record['alt'] ) && is_string( $record['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $record['alt'] ) );
		}
		if ( is_array( $record['rights'] ?? null ) && array() !== array_filter( $record['rights'] ) ) {
			$this->meta->put( $id, strtolower( (string) ( $record['file']['sha256'] ?? '' ) ), $record['rights'] );
		}

		$this->folder( $id, array_values( array_filter( (array) ( $record['folder_path'] ?? array() ), 'is_string' ) ) );
		LabelWriter::write( is_array( $record['labels'] ?? null ) ? $record['labels'] : array(), 'attachment', $id, null, $context );
	}

	/**
	 * Put the attachment in its folder, creating the folder path.
	 *
	 * @param int      $id   Attachment.
	 * @param string[] $path Folder names, outermost first.
	 */
	private function folder( int $id, array $path ): void {
		if ( array() === $path || ! taxonomy_exists( self::FOLDER_TAXONOMY ) ) {
			return;
		}
		$parent = 0;
		foreach ( $path as $name ) {
			$name = sanitize_text_field( $name );
			if ( '' === $name ) {
				continue;
			}
			$found = get_terms(
				array(
					'taxonomy'   => self::FOLDER_TAXONOMY,
					'name'       => $name,
					'parent'     => $parent,
					'hide_empty' => false,
					'number'     => 1,
				)
			);
			if ( is_array( $found ) && isset( $found[0] ) && $found[0] instanceof WP_Term ) {
				$parent = (int) $found[0]->term_id;
				continue;
			}
			$created = wp_insert_term(
				$name,
				self::FOLDER_TAXONOMY,
				array(
					'parent' => $parent,
					'slug'   => sanitize_title( $name ) . ( $parent > 0 ? '-' . $parent : '' ),
				)
			);
			if ( is_wp_error( $created ) ) {
				return;
			}
			$parent = (int) $created['term_id'];
		}
		if ( $parent > 0 ) {
			wp_set_object_terms( $id, array( $parent ), self::FOLDER_TAXONOMY, false );
		}
	}

	/**
	 * Old URL → new URL of every imported asset (content URL replacement).
	 *
	 * @param ImportContext $context Run.
	 * @return array<string, array{url: string, id: int}>
	 */
	public static function url_map( ImportContext $context ): array {
		$map = array();
		foreach ( $context->bundle->records( 'assets' ) as $record ) {
			$id = $context->local( 'assets', (string) ( $record['source_id'] ?? '' ) );
			if ( null === $id ) {
				continue;
			}
			$url = wp_get_attachment_url( $id );
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}
			foreach ( (array) ( $record['source_urls'] ?? array() ) as $old ) {
				if ( is_string( $old ) && '' !== $old ) {
					$map[ $old ] = array(
						'url' => $url,
						'id'  => $id,
					);
				}
			}
		}
		uksort( $map, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		return $map;
	}

	/**
	 * Replace CMP asset URLs in HTML with the new attachment URLs and add `wp-image-{id}`
	 * classes to their images.
	 *
	 * @param string                                     $html HTML.
	 * @param array<string, array{url: string, id: int}> $map  From url_map().
	 */
	public static function replace_urls( string $html, array $map ): string {
		if ( array() === $map || '' === $html ) {
			return $html;
		}
		$ids = array();
		foreach ( $map as $old => $new ) {
			if ( str_contains( $html, $old ) ) {
				$html               = str_replace( $old, $new['url'], $html );
				$ids[ $new['url'] ] = $new['id'];
			}
		}
		if ( array() === $ids ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( array $found ) use ( $ids ): string {
				$tag = $found[0];
				foreach ( $ids as $url => $id ) {
					if ( ! str_contains( $tag, $url ) || str_contains( $tag, 'wp-image-' . $id ) ) {
						continue;
					}
					if ( 1 === preg_match( '/\bclass\s*=\s*"([^"]*)"/i', $tag ) ) {
						return (string) preg_replace( '/\bclass\s*=\s*"([^"]*)"/i', 'class="$1 wp-image-' . $id . '"', $tag, 1 );
					}
					return (string) preg_replace( '/^<img\b/i', '<img class="wp-image-' . $id . '"', $tag, 1 );
				}
				return $tag;
			},
			$html
		);
	}
}
