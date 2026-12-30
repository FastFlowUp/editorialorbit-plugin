<?php
/**
 * Where files this plugin adds to the Media Library itself are kept.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media;

defined( 'ABSPATH' ) || exit;

/**
 * `uploads/editorialorbit/media/{Y}/{m}/`: imported files and edited versions of images. Uploads
 * people make go through WordPress (`wp_handle_upload()`, `media_handle_sideload()`) and stay in
 * its own folders. The folder is public, as every Media Library file is.
 */
final class MediaFolder {

	public const FOLDER = 'editorialorbit/media';

	/**
	 * A sibling folder of the private ones: `uploads/editorialorbit/` was closed as a whole
	 * before 1.0.0, so this one says it is open.
	 */
	private const HTACCESS = "# EditorialOrbit Media Library files are public.\n<IfModule mod_authz_core.c>\n\tRequire all granted\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tAllow from all\n</IfModule>\n";

	/**
	 * The folder for a month, created when missing.
	 *
	 * @param int|null $time Unix time (now when null).
	 * @return array{path: string, url: string}|null Null when uploads can't be written.
	 */
	public static function open( ?int $time = null ): ?array {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$month = gmdate( '/Y/m', $time ?? time() );
		$root  = untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::FOLDER;
		if ( ! wp_mkdir_p( $root . $month ) ) {
			return null;
		}
		foreach ( array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => self::HTACCESS,
		) as $name => $body ) {
			if ( ! file_exists( $root . '/' . $name ) ) {
				file_put_contents( $root . '/' . $name, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a guard file in our own uploads folder.
			}
		}

		return array(
			'path' => $root . $month,
			'url'  => untrailingslashit( (string) $uploads['baseurl'] ) . '/' . self::FOLDER . $month,
		);
	}
}
