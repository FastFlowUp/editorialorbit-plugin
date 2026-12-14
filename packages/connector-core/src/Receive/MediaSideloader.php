<?php
/**
 * Brings images from the main site into the site's Media Library (EO-HUB-002, R66).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Receive;

use EditorialOrbit\ConnectorCore\Http\UrlGuard;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * `sideload()`: reuse the attachment with the same SHA-256 (post meta `_eorb_hub_media_sha256`)
 * or download the URL (UrlGuard, then `download_url`, which uses `wp_safe_remote_get`), check its
 * size (`eorb_hub_media_max_bytes`, default `wp_max_upload_size()`) and SHA-256, and import it with
 * `media_handle_sideload` (WordPress's own type checks). Alt text and caption are written only when
 * the attachment has none of its own.
 *
 * `linked()` (`media_mode: link`): one attachment per SHA-256 with no local file: post meta
 * `_eorb_linked_url`, `_wp_attachment_metadata` with width, height and `sources`;
 * `wp_get_attachment_url` and `image_downsize` return the CDN address, so `_thumbnail_id` always
 * points at a real attachment (connector-protocol.md §6).
 *
 * Attachments created for a preview copy are marked `_eorb_preview_only` and deleted with it,
 * unless a real publication reused them since.
 */
final class MediaSideloader {

	public const META_SHA256       = '_eorb_hub_media_sha256';
	public const META_LINKED_URL   = '_eorb_linked_url';
	public const META_PREVIEW_ONLY = '_eorb_preview_only';

	/**
	 * Redirects followed when downloading a file (each one checked, R701).
	 */
	public const MAX_REDIRECTS = 3;

	/**
	 * Hook the linked-attachment filters.
	 */
	public function register(): void {
		add_filter( 'wp_get_attachment_url', array( $this, 'linked_url' ), 10, 2 );
		add_filter( 'image_downsize', array( $this, 'linked_downsize' ), 10, 3 );
	}

	/**
	 * Import (or reuse) a file.
	 *
	 * @param array<string, mixed> $media        `{url, sha256?, filename?, alt?, caption?}`.
	 * @param int                  $parent_id    Post the attachment belongs to.
	 * @param bool                 $preview_only Created for a preview copy.
	 * @return array{attachment_id: int, url: string, reused: bool}|WP_Error
	 */
	public function sideload( array $media, int $parent_id = 0, bool $preview_only = false ): array|WP_Error {
		$url    = is_string( $media['url'] ?? null ) ? $media['url'] : '';
		$sha256 = is_string( $media['sha256'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $media['sha256'] ) ? $media['sha256'] : '';

		if ( '' !== $sha256 ) {
			$existing = $this->find( $sha256, false );
			if ( $existing > 0 ) {
				$this->adopt( $existing, $preview_only );
				$this->describe( $existing, $media );
				return array(
					'attachment_id' => $existing,
					'url'           => (string) wp_get_attachment_url( $existing ),
					'reused'        => true,
				);
			}
		}

		if ( ! UrlGuard::allows( $url ) ) {
			return new WP_Error( 'eorb_media_url_refused', __( 'This file address is not allowed.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		self::load_admin_includes();

		$tmp = self::download( $url );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$size = (int) filesize( $tmp );
		/**
		 * Filters the largest file the connector downloads, in bytes.
		 *
		 * @param int $bytes `wp_max_upload_size()`.
		 */
		$max = (int) apply_filters( 'eorb_hub_media_max_bytes', wp_max_upload_size() );
		if ( $max > 0 && $size > $max ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'eorb_media_too_large', __( 'The file is larger than this site allows.', 'editorialorbit' ), array( 'status' => 413 ) );
		}

		$actual = (string) hash_file( 'sha256', $tmp );
		if ( '' !== $sha256 && ! hash_equals( $sha256, $actual ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'eorb_media_checksum', __( "The file doesn't match its checksum.", 'editorialorbit' ), array( 'status' => 422 ) );
		}

		$name = is_string( $media['filename'] ?? null ) && '' !== $media['filename'] ? $media['filename'] : (string) wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$name = sanitize_file_name( '' === $name ? 'image' : $name );

		$id = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $tmp,
			),
			$parent_id
		);
		if ( is_wp_error( $id ) ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return new WP_Error( 'eorb_media_failed', $id->get_error_message(), array( 'status' => 422 ) );
		}

		update_post_meta( $id, self::META_SHA256, $actual );
		if ( $preview_only ) {
			update_post_meta( $id, self::META_PREVIEW_ONLY, '1' );
		}
		$this->describe( $id, $media );

		return array(
			'attachment_id' => $id,
			'url'           => (string) wp_get_attachment_url( $id ),
			'reused'        => false,
		);
	}

	/**
	 * Download a file to a temporary path. Redirects are followed by hand, at most 3, and every
	 * hop is checked by UrlGuard first; the connection is pinned to the address UrlGuard checked,
	 * so neither a redirect nor a DNS answer that changes after the check can reach a private or
	 * link-local address such as 169.254.169.254 (R701). `download_url()` followed redirects
	 * that only WordPress's narrower list checked.
	 *
	 * @param string $url Address.
	 * @return string|WP_Error Temporary file.
	 */
	private static function download( string $url ): string|WP_Error {
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			if ( ! UrlGuard::allows( $url ) ) {
				return new WP_Error( 'eorb_media_url_refused', __( 'This file address is not allowed.', 'editorialorbit' ), array( 'status' => 400 ) );
			}
			$tmp = wp_tempnam( (string) wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			if ( '' === $tmp ) {
				return new WP_Error( 'eorb_media_failed', __( 'Could not create a temporary file.', 'editorialorbit' ), array( 'status' => 502 ) );
			}
			$unpin    = UrlGuard::pin( $url );
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'stream'      => true,
					'filename'    => $tmp,
				)
			);
			$unpin();
			if ( is_wp_error( $response ) ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'eorb_media_failed', $response->get_error_message(), array( 'status' => 502 ) );
			}
			$status   = (int) wp_remote_retrieve_response_code( $response );
			$location = wp_remote_retrieve_header( $response, 'location' );
			$location = is_array( $location ) ? (string) reset( $location ) : $location; // Several Location headers: follow the first.
			if ( $status >= 300 && $status < 400 && '' !== $location ) {
				wp_delete_file( $tmp );
				$url = \WP_Http::make_absolute_url( $location, $url );
				continue;
			}
			if ( $status < 200 || $status >= 300 ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'eorb_media_failed', sprintf( 'The file address answered %d.', $status ), array( 'status' => 502 ) );
			}

			return $tmp;
		}

		return new WP_Error( 'eorb_media_url_refused', __( 'This file address is not allowed.', 'editorialorbit' ), array( 'status' => 400 ) );
	}

	/**
	 * A linked attachment (no local file) for an image, created once per SHA-256 (or URL).
	 *
	 * @param array<string, mixed> $image        Payload image block.
	 * @param bool                 $preview_only Created for a preview copy.
	 * @return int|WP_Error Attachment ID.
	 */
	public function linked( array $image, bool $preview_only = false ): int|WP_Error {
		$url = is_string( $image['url'] ?? null ) ? $image['url'] : '';
		if ( 1 !== preg_match( '#^https?://#i', $url ) ) {
			return new WP_Error( 'eorb_media_url_refused', __( 'This file address is not allowed.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		$sha256 = is_string( $image['sha256'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $image['sha256'] ) ? $image['sha256'] : hash( 'sha256', 'url|' . $url );
		$id     = $this->find( $sha256, true );

		$metadata = array(
			'width'  => is_int( $image['width'] ?? null ) ? $image['width'] : 0,
			'height' => is_int( $image['height'] ?? null ) ? $image['height'] : 0,
			'file'   => wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
			'sizes'  => array(),
		);
		if ( is_array( $image['sources'] ?? null ) ) {
			$metadata['sources'] = array_values( array_filter( $image['sources'], 'is_array' ) );
		}

		if ( 0 === $id ) {
			$id = wp_insert_attachment(
				array(
					'post_title'     => sanitize_text_field( is_string( $image['alt'] ?? null ) && '' !== $image['alt'] ? $image['alt'] : $metadata['file'] ),
					'post_mime_type' => is_string( $image['mime'] ?? null ) ? sanitize_mime_type( $image['mime'] ) : 'image/jpeg',
					'post_status'    => 'inherit',
					'guid'           => esc_url_raw( $url ),
				),
				false,
				0,
				true
			);
			if ( is_wp_error( $id ) ) {
				return new WP_Error( 'eorb_media_failed', $id->get_error_message(), array( 'status' => 422 ) );
			}
			update_post_meta( $id, self::META_SHA256, $sha256 );
			if ( $preview_only ) {
				update_post_meta( $id, self::META_PREVIEW_ONLY, '1' );
			}
		} else {
			$this->adopt( $id, $preview_only );
		}

		update_post_meta( $id, self::META_LINKED_URL, esc_url_raw( $url ) );
		wp_update_attachment_metadata( $id, $metadata );
		$this->describe( $id, $image );

		return $id;
	}

	/**
	 * `wp_get_attachment_url`: a linked attachment's CDN address.
	 *
	 * @param mixed $url           URL so far.
	 * @param mixed $attachment_id Attachment.
	 * @return mixed
	 */
	public function linked_url( $url, $attachment_id = 0 ) {
		$linked = is_numeric( $attachment_id ) ? get_post_meta( (int) $attachment_id, self::META_LINKED_URL, true ) : '';

		return is_string( $linked ) && '' !== $linked ? $linked : $url;
	}

	/**
	 * `image_downsize`: a linked attachment has no sizes; every size is the CDN image.
	 *
	 * @param mixed $downsize      Short-circuit value.
	 * @param mixed $attachment_id Attachment.
	 * @param mixed $size          Size.
	 * @return mixed
	 */
	public function linked_downsize( $downsize, $attachment_id = 0, $size = 'full' ) {
		unset( $size );
		$linked = is_numeric( $attachment_id ) ? get_post_meta( (int) $attachment_id, self::META_LINKED_URL, true ) : '';
		if ( ! is_string( $linked ) || '' === $linked ) {
			return $downsize;
		}
		$meta = wp_get_attachment_metadata( (int) $attachment_id );
		$meta = is_array( $meta ) ? $meta : array();

		return array( $linked, (int) ( $meta['width'] ?? 0 ), (int) ( $meta['height'] ?? 0 ), false );
	}

	/**
	 * Delete the preview-only attachments of a post.
	 *
	 * @param int $post_id Preview copy.
	 * @return int How many were deleted.
	 */
	public function delete_preview_only( int $post_id ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'post_parent'    => $post_id,
				'fields'         => 'ids',
				'posts_per_page' => 100,
				'meta_key'       => self::META_PREVIEW_ONLY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- at most a few rows per copy.
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
			)
		);

		$thumbnail = (int) get_post_thumbnail_id( $post_id );
		if ( $thumbnail > 0 && '1' === get_post_meta( $thumbnail, self::META_PREVIEW_ONLY, true ) ) {
			$ids[] = $thumbnail;
		}

		$deleted = 0;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( wp_delete_attachment( $id, true ) instanceof WP_Post ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * An attachment with this SHA-256, or 0.
	 *
	 * @param string $sha256 Hash.
	 * @param bool   $linked Look for a linked attachment instead of a file.
	 */
	public function find( string $sha256, bool $linked ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_key'       => self::META_SHA256, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the dedupe key (data-model.md §6).
				'meta_value'     => $sha256, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
			)
		);

		foreach ( $ids as $id ) {
			$is_linked = '' !== (string) get_post_meta( (int) $id, self::META_LINKED_URL, true );
			if ( $is_linked === $linked ) {
				return (int) $id;
			}
		}

		return 0;
	}

	/**
	 * A real publication uses an attachment: it is no longer preview-only.
	 *
	 * @param int  $id           Attachment.
	 * @param bool $preview_only Whether the user is a preview.
	 */
	private function adopt( int $id, bool $preview_only ): void {
		if ( ! $preview_only ) {
			delete_post_meta( $id, self::META_PREVIEW_ONLY );
		}
	}

	/**
	 * Write alt text and caption when the attachment has none.
	 *
	 * @param int                  $id    Attachment.
	 * @param array<string, mixed> $media Payload.
	 */
	private function describe( int $id, array $media ): void {
		if ( is_string( $media['alt'] ?? null ) && '' !== $media['alt'] && '' === (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $media['alt'] ) );
		}
		$attachment = get_post( $id );
		if ( is_string( $media['caption'] ?? null ) && '' !== $media['caption'] && $attachment instanceof WP_Post && '' === $attachment->post_excerpt ) {
			wp_update_post(
				array(
					'ID'           => $id,
					'post_excerpt' => sanitize_textarea_field( $media['caption'] ),
				)
			);
		}
	}

	/**
	 * `download_url` and `media_handle_sideload` live in wp-admin includes.
	 */
	private static function load_admin_includes(): void {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		if ( ! function_exists( 'wp_read_image_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
	}
}
