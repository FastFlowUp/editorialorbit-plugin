<?php
/**
 * The no-AVIF job's GD editor (compatibility.md §9, R715).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

/**
 * WordPress's GD editor answering as a host without imageavif does: AVIF is neither read nor
 * written. Loaded only through `wp_image_editors` (after core loaded the parent class).
 */
final class NoAvifGdEditor extends \WP_Image_Editor_GD {

	/**
	 * No AVIF.
	 *
	 * @param string $mime_type MIME type.
	 */
	public static function supports_mime_type( $mime_type ) {
		return 'image/avif' === $mime_type ? false : parent::supports_mime_type( $mime_type );
	}
}
