<?php
/**
 * Functions WordPress only loads in wp-admin.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core;

use EditorialOrbit\Tests\Unit\TestCase;

/**
 * REST requests, WP-Cron and front-end pages don't load `wp-admin/includes/`, but the integration
 * bootstrap does, so a missing `require_once` is a fatal error only on a real site.
 */
final class AdminIncludesTest extends TestCase {

	/**
	 * Functions our REST routes and jobs use, by the file that defines them.
	 */
	private const FILES = array(
		'file.php'    => array( 'download_url', 'request_filesystem_credentials', 'wp_handle_sideload', 'wp_handle_upload', 'wp_tempnam', 'WP_Filesystem' ),
		'image.php'   => array( 'wp_create_image_subsizes', 'wp_crop_image', 'wp_generate_attachment_metadata', 'wp_read_image_metadata', 'wp_update_image_subsizes' ),
		'media.php'   => array( 'media_handle_sideload', 'media_handle_upload', 'media_sideload_image' ),
		'plugin.php'  => array( 'activate_plugin', 'get_plugin_data', 'get_plugins', 'is_plugin_active', 'is_plugin_active_for_network' ),
		'upgrade.php' => array( 'dbDelta' ),
		'user.php'    => array( 'get_editable_roles', 'wp_delete_user' ),
	);

	/**
	 * A source file that calls one of them loads the file that defines it.
	 *
	 * @covers TC-WF-045
	 */
	public function test_admin_functions_are_loaded_where_they_are_called(): void {
		$missing = array();
		$root    = dirname( __DIR__, 4 ) . '/src';
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local source file.
			$calls  = self::calls( $source );
			foreach ( self::FILES as $include => $functions ) {
				$used = array_intersect( $functions, $calls );
				if ( array() !== $used && ! str_contains( $source, "'wp-admin/includes/{$include}'" ) ) {
					$missing[] = substr( $file->getPathname(), strlen( $root ) + 1 ) . ': ' . implode( ', ', $used ) . " needs {$include}";
				}
			}
		}
		sort( $missing );

		$this->assertSame( array(), $missing );
	}

	/**
	 * The plain functions a file calls (not methods, declarations or comments).
	 *
	 * @param string $source PHP source.
	 * @return array<int, string>
	 */
	private static function calls( string $source ): array {
		$tokens = array_values( array_filter( token_get_all( $source ), static fn( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) );
		$calls  = array();
		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) || '(' !== ( $tokens[ $i + 1 ] ?? null ) ) {
				continue;
			}
			$before = $tokens[ $i - 1 ] ?? null;
			if ( is_array( $before ) && in_array( $before[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW ), true ) ) {
				continue;
			}
			$calls[] = ltrim( $token[1], '\\' );
		}

		return array_unique( $calls );
	}
}
