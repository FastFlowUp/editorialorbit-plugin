<?php
/**
 * SVG attachments get their width and height from the `viewBox` (EO-IMG-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress doesn't treat SVG as an image, so themes and the media modal would show an icon.
 * These filters give an SVG attachment its real size from the `viewBox` (or `width`/`height`);
 * it never gets raster sizes or versions.
 */
final class SvgSupport {

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'metadata' ), 10, 2 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'image_src' ), 10, 3 );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'for_js' ), 10, 2 );
	}

	/**
	 * Width and height of an SVG file, or null.
	 *
	 * @param string $path File path.
	 * @return array{0: int, 1: int}|null
	 */
	public static function dimensions( string $path ): ?array {
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		if ( 1 !== preg_match( '/<svg\b[^>]*>/is', $head, $tag ) ) {
			return null;
		}

		if ( 1 === preg_match( '/viewBox\s*=\s*["\']\s*[-0-9.]+[\s,]+[-0-9.]+[\s,]+([0-9.]+)[\s,]+([0-9.]+)\s*["\']/i', $tag[0], $box ) ) {
			$w = (int) round( (float) $box[1] );
			$h = (int) round( (float) $box[2] );
			if ( $w > 0 && $h > 0 ) {
				return array( $w, $h );
			}
		}

		if ( 1 === preg_match( '/\swidth\s*=\s*["\']([0-9.]+)(px)?["\']/i', $tag[0], $wm ) && 1 === preg_match( '/\sheight\s*=\s*["\']([0-9.]+)(px)?["\']/i', $tag[0], $hm ) ) {
			return array( (int) round( (float) $wm[1] ), (int) round( (float) $hm[1] ) );
		}

		return null;
	}

	/**
	 * Whether an attachment is an SVG.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function is_svg( int $attachment_id ): bool {
		return 'image/svg+xml' === get_post_mime_type( $attachment_id );
	}

	/**
	 * `wp_generate_attachment_metadata`: width and height for SVGs.
	 *
	 * @param mixed $metadata      Metadata.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function metadata( $metadata, $attachment_id ) {
		if ( ! is_numeric( $attachment_id ) || ! self::is_svg( (int) $attachment_id ) ) {
			return $metadata;
		}
		$file = get_attached_file( (int) $attachment_id );
		$size = is_string( $file ) ? self::dimensions( $file ) : null;
		if ( null === $size ) {
			return $metadata;
		}
		$metadata           = is_array( $metadata ) ? $metadata : array();
		$metadata['width']  = $size[0];
		$metadata['height'] = $size[1];
		$metadata['file']   = _wp_relative_upload_path( (string) $file );
		$metadata['sizes']  = array();

		return $metadata;
	}

	/**
	 * `wp_get_attachment_image_src`: the file at its `viewBox` size.
	 *
	 * @param mixed $image         `[url, width, height, is_intermediate]` or false.
	 * @param mixed $attachment_id Attachment ID.
	 * @param mixed $size          Requested size.
	 * @return mixed
	 */
	public function image_src( $image, $attachment_id, $size = 'thumbnail' ) {
		if ( ! is_numeric( $attachment_id ) || ! self::is_svg( (int) $attachment_id ) ) {
			return $image;
		}
		$url  = wp_get_attachment_url( (int) $attachment_id );
		$file = get_attached_file( (int) $attachment_id );
		$dims = is_string( $file ) ? self::dimensions( $file ) : null;
		if ( false === $url || null === $dims ) {
			return $image;
		}

		list( $width, $height ) = $dims;
		if ( is_array( $size ) && isset( $size[0], $size[1] ) && (int) $size[0] > 0 ) {
			$height = (int) round( $height * ( (int) $size[0] / $width ) );
			$width  = (int) $size[0];
		}

		return array( $url, $width, $height, false );
	}

	/**
	 * `wp_prepare_attachment_for_js`: width, height and a `full` size for the media modal.
	 *
	 * @param mixed $response   Attachment data.
	 * @param mixed $attachment Attachment post.
	 * @return mixed
	 */
	public function for_js( $response, $attachment ) {
		if ( ! is_array( $response ) || ! $attachment instanceof \WP_Post || ! self::is_svg( $attachment->ID ) ) {
			return $response;
		}
		$file = get_attached_file( $attachment->ID );
		$dims = is_string( $file ) ? self::dimensions( $file ) : null;
		if ( null === $dims ) {
			return $response;
		}

		$response['width']  = $dims[0];
		$response['height'] = $dims[1];
		$response['sizes']  = array(
			'full' => array(
				'url'         => $response['url'] ?? wp_get_attachment_url( $attachment->ID ),
				'width'       => $dims[0],
				'height'      => $dims[1],
				'orientation' => $dims[1] > $dims[0] ? 'portrait' : 'landscape',
			),
		);

		return $response;
	}
}
