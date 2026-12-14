<?php
/**
 * The no-AVIF job's Imagick editor (compatibility.md §9, R715).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

/**
 * WordPress's Imagick editor answering as a host without an AV1 encoder does: AVIF is neither read nor
 * written. Loaded only through `wp_image_editors` (after core loaded the parent class).
 */
final class NoAvifImagickEditor extends \WP_Image_Editor_Imagick {

	/**
	 * No AVIF.
	 *
	 * @param string $mime_type MIME type.
	 */
	public static function supports_mime_type( $mime_type ) {
		return 'image/avif' === $mime_type ? false : parent::supports_mime_type( $mime_type );
	}
}
