<?php
/**
 * The image social networks show for a post: always JPEG or PNG (R66, EO-WF-042).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Works with Image optimisation off. For an attachment it answers the share size (the
 * `eorb-social` size when it exists, else `large`, else the full image) in its own format when
 * that is JPEG or PNG; when the file is only AVIF or WebP it makes one JPEG copy at quality 82
 * next to the original (`{name}-eorb-og.jpg`), remembers it in the attachment's post meta
 * `_eorb_og_jpeg` and answers that. Filter `eorb_share_image_url`.
 *
 * @phpstan-type Share array{url: string, width: int, height: int, mime: string, path: string}
 */
class ShareImage {

	public const META    = '_eorb_og_jpeg';
	public const QUALITY = 82;

	/**
	 * Sizes tried in order before the full image.
	 */
	private const SIZES = array( 'eorb-social', 'large' );

	/**
	 * The share image of an attachment, or null when it isn't an image.
	 *
	 * @param int $attachment_id Attachment.
	 * @return Share|null
	 */
	public function for_attachment( int $attachment_id ): ?array {
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}

		/**
		 * Filters the sizes tried, in order, before the full image (Image optimisation puts the
		 * size marked "Social share image" first, EO-IMG-012).
		 *
		 * @param list<string> $sizes         Size names.
		 * @param int          $attachment_id Attachment.
		 */
		$sizes = apply_filters( 'eorb_share_image_sizes', self::SIZES, $attachment_id );

		$base  = (string) ( wp_get_upload_dir()['basedir'] ?? '' );
		$share = null;
		foreach ( (array) $sizes as $size ) {
			$found = image_get_intermediate_size( $attachment_id, $size );
			if ( is_array( $found ) && ! empty( $found['url'] ) ) {
				$share = array(
					'url'    => (string) $found['url'],
					'width'  => (int) $found['width'],
					'height' => (int) $found['height'],
					'mime'   => (string) wp_check_filetype( $found['file'] )['type'],
					'path'   => '' === $base || empty( $found['path'] ) ? '' : path_join( $base, (string) $found['path'] ),
				);
				break;
			}
		}
		if ( null === $share ) {
			$full = wp_get_attachment_image_src( $attachment_id, 'full' );
			if ( ! is_array( $full ) ) {
				return null;
			}
			$share = array(
				'url'    => (string) $full[0],
				'width'  => (int) $full[1],
				'height' => (int) $full[2],
				'mime'   => (string) get_post_mime_type( $attachment_id ),
				'path'   => (string) get_attached_file( $attachment_id ),
			);
		}

		if ( ! in_array( $share['mime'], array( 'image/jpeg', 'image/png' ), true ) ) {
			$share = $this->jpeg_copy( $attachment_id ) ?? $share;
		}

		/**
		 * Filters the share image of an attachment (Open Graph and X).
		 *
		 * @param string $url           Address of a JPEG or PNG.
		 * @param int    $attachment_id Attachment.
		 */
		$url = apply_filters( 'eorb_share_image_url', $share['url'], $attachment_id );
		if ( is_string( $url ) && '' !== $url ) {
			$share['url'] = $url;
		}

		return $share;
	}

	/**
	 * The one JPEG copy of an AVIF or WebP image, made on first use.
	 *
	 * @param int $attachment_id Attachment.
	 * @return Share|null
	 */
	private function jpeg_copy( int $attachment_id ): ?array {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file || ! is_readable( $file ) ) {
			return null;
		}

		$target = (string) preg_replace( '/\.[^.\/]+$/', '', $file ) . '-eorb-og.jpg';
		$stored = get_post_meta( $attachment_id, self::META, true );
		if ( is_array( $stored ) && is_readable( $target ) ) {
			return $this->shape( $target, (int) ( $stored['width'] ?? 0 ), (int) ( $stored['height'] ?? 0 ) );
		}

		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return null;
		}
		$editor->set_quality( self::QUALITY );
		$editor->resize( 1200, 1200, false );
		$saved = $editor->save( $target, 'image/jpeg' );
		if ( is_wp_error( $saved ) || ! is_array( $saved ) ) {
			return null;
		}

		update_post_meta(
			$attachment_id,
			self::META,
			array(
				'file'   => wp_basename( $target ),
				'width'  => (int) $saved['width'],
				'height' => (int) $saved['height'],
			)
		);

		return $this->shape( $target, (int) $saved['width'], (int) $saved['height'] );
	}

	/**
	 * The share shape of a file in the uploads folder.
	 *
	 * @param string $path   File.
	 * @param int    $width  Width.
	 * @param int    $height Height.
	 * @return Share|null
	 */
	private function shape( string $path, int $width, int $height ): ?array {
		$uploads = wp_get_upload_dir();
		$base    = (string) ( $uploads['basedir'] ?? '' );
		if ( '' === $base || ! str_starts_with( $path, $base ) ) {
			return null;
		}

		return array(
			'url'    => (string) $uploads['baseurl'] . substr( $path, strlen( $base ) ),
			'width'  => $width,
			'height' => $height,
			'mime'   => 'image/jpeg',
			'path'   => $path,
		);
	}
}
