<?php
/**
 * PSR-4 autoloading for the plugin's own classes at runtime.
 *
 * Composer's vendor/autoload.php is for tools and tests only: in development it
 * eagerly loads dev packages (Brain Monkey starts Patchwork, which rewrites every
 * PHP file WordPress includes). Runtime libraries load through their own loaders:
 * Action Scheduler's bootstrap file and Strauss's vendor-prefixed/autoload.php.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Bootstrap;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a namespace prefix to a source folder.
 */
final class Autoloader {

	/**
	 * Register a PSR-4 prefix.
	 *
	 * @param string $prefix    Namespace prefix with a trailing backslash, e.g. `EditorialOrbit\`.
	 * @param string $directory Folder for that prefix, with a trailing slash.
	 */
	public static function register( string $prefix, string $directory ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $prefix, $directory ): void {
				if ( 0 !== strpos( $class_name, $prefix ) ) {
					return;
				}

				$file = $directory . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

				if ( is_readable( $file ) ) {
					require $file;
				}
			}
		);
	}
}
