<?php
/**
 * Featured images in feeds: JPEG or PNG only, CDN URLs (R66, EO-WF-043, WF rule 21).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use EditorialOrbit\Core\Media\ShareImage;

defined( 'ABSPATH' ) || exit;

/**
 * The url() method answers the original-format file of a size when it is JPEG or PNG, else the share
 * image's JPEG copy (`eorb-og`). URLs come from `wp_get_attachment_image_src()`, so the Storage
 * & CDN rewrite applies (FEED rule 4). `<picture>` delivery is never used in feeds.
 *
 * @phpstan-type Image array{url: string, width: int, height: int, mime: string, length: int, alt: string}
 */
class FeedImage {

	public const HERO = 'eorb-hero';

	/**
	 * Build the helper.
	 *
	 * @param ShareImage $share Share image (JPEG fallback).
	 */
	public function __construct( private ShareImage $share ) {
	}

	/**
	 * A post's featured image for feeds, or null when it has none.
	 *
	 * @param int    $post_id Post.
	 * @param string $size    Image size (`full` by default).
	 * @return Image|null
	 */
	public function for_post( int $post_id, string $size = 'full' ): ?array {
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		if ( $attachment_id <= 0 ) {
			return null;
		}
		$image = $this->url( $attachment_id, $size );
		if ( null === $image ) {
			return null;
		}
		$image['alt'] = self::alt( $post_id, $attachment_id );

		return $image;
	}

	/**
	 * The Hero size of a post's featured image (`banner_image`), or null when that size doesn't
	 * exist for it.
	 *
	 * @param int $post_id Post.
	 */
	public function banner_url( int $post_id ): ?string {
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		if ( $attachment_id <= 0 || ! is_array( image_get_intermediate_size( $attachment_id, self::HERO ) ) ) {
			return null;
		}
		$image = $this->url( $attachment_id, self::HERO );

		return null === $image ? null : $image['url'];
	}

	/**
	 * One size of an attachment as JPEG or PNG.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $size          Size.
	 * @return array{url: string, width: int, height: int, mime: string, length: int, alt: string}|null
	 */
	public function url( int $attachment_id, string $size = 'full' ): ?array {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}
		$src = wp_get_attachment_image_src( $attachment_id, $size );
		if ( ! is_array( $src ) || empty( $src[0] ) ) {
			return null;
		}
		$url  = (string) $src[0];
		$type = wp_check_filetype( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$mime = is_string( $type['type'] ) ? $type['type'] : '';
		if ( '' === $mime ) {
			$mime = (string) get_post_mime_type( $attachment_id );
		}

		$out = array(
			'url'    => $url,
			'width'  => (int) $src[1],
			'height' => (int) $src[2],
			'mime'   => $mime,
			'length' => self::length( $attachment_id, $size ),
			'alt'    => '',
		);

		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) ) {
			$share = $this->share->for_attachment( $attachment_id );
			if ( null === $share || ! in_array( $share['mime'], array( 'image/jpeg', 'image/png' ), true ) ) {
				return null;
			}
			$out = array(
				'url'    => $share['url'],
				'width'  => $share['width'],
				'height' => $share['height'],
				'mime'   => $share['mime'],
				'length' => 0,
				'alt'    => '',
			);
		}

		return $out;
	}

	/**
	 * Alt text: the task's (`_eorb_featured_image`), else the attachment's.
	 *
	 * @param int $post_id       Post.
	 * @param int $attachment_id Attachment.
	 */
	public static function alt( int $post_id, int $attachment_id ): string {
		$texts = get_post_meta( $post_id, '_eorb_featured_image', true );
		if ( is_string( $texts ) && '' !== $texts ) {
			$decoded = json_decode( $texts, true );
			$texts   = is_array( $decoded ) ? $decoded : null;
		}
		if ( is_array( $texts ) && isset( $texts['alt'] ) && is_string( $texts['alt'] ) && '' !== trim( $texts['alt'] ) ) {
			return trim( $texts['alt'] );
		}

		return trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * File size in bytes of an attachment size (0 when unknown).
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $size          Size.
	 */
	private static function length( int $attachment_id, string $size ): int {
		$meta = wp_get_attachment_metadata( $attachment_id );
		/**
		 * Metadata written by other plugins may lack any key.
		 *
		 * @var array<string, mixed>|false $meta
		 */
		if ( is_array( $meta ) ) {
			$sizes = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array();
			$bytes = 'full' === $size ? ( $meta['filesize'] ?? 0 ) : ( $sizes[ $size ]['filesize'] ?? 0 );
			if ( is_numeric( $bytes ) && (int) $bytes > 0 ) {
				return (int) $bytes;
			}
		}
		$file = get_attached_file( $attachment_id );
		if ( 'full' === $size && is_string( $file ) && is_readable( $file ) ) {
			return (int) filesize( $file );
		}

		return 0;
	}
}
