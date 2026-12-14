<?php
/**
 * Another image optimiser is active (images.md §9, EO-IMG-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

defined( 'ABSPATH' ) || exit;

/**
 * Detects ShortPixel, Imagify, Smush and EWWW by constant, class or main file. Developers add
 * others through `eorb_img_conflicting_plugins` (name => constant, class, plugin file or callable).
 */
final class ConflictDetector {

	/**
	 * Built-in plugins and how each is detected.
	 *
	 * @return array<string, list<string>> name => constants, classes or `dir/file.php` plugin files.
	 */
	public static function known(): array {
		return array(
			'ShortPixel Image Optimiser' => array( 'SHORTPIXEL_IMAGE_OPTIMISER_VERSION', 'shortpixel-image-optimiser/wp-shortpixel.php' ),
			'Imagify'                    => array( 'IMAGIFY_VERSION', 'imagify/imagify.php' ),
			'Smush'                      => array( 'WP_Smush', 'wp-smushit/wp-smush.php', 'wp-smush-pro/wp-smush.php' ),
			'EWWW Image Optimizer'       => array( 'EWWW_IMAGE_OPTIMIZER_VERSION', 'ewww-image-optimizer/ewww-image-optimizer.php' ),
		);
	}

	/**
	 * The name of the first active conflicting plugin, or null.
	 */
	public static function active(): ?string {
		$plugins = self::known();

		/**
		 * Filters the image optimisers Image optimisation refuses to run beside (EO-IMG-008).
		 *
		 * Each entry is name => a detection: a constant name, a class name, a plugin main file
		 * (`dir/file.php`), a callable returning bool, or a list of these.
		 *
		 * @param array<string, mixed> $plugins Plugins.
		 */
		$plugins = apply_filters( 'eorb_img_conflicting_plugins', $plugins );

		if ( ! is_array( $plugins ) ) {
			return null;
		}

		foreach ( $plugins as $name => $detections ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			$list = is_array( $detections ) && ! is_callable( $detections ) ? $detections : array( $detections );
			foreach ( $list as $detection ) {
				if ( self::matches( $detection ) ) {
					return $name;
				}
			}
		}

		return null;
	}

	/**
	 * Whether one detection says the plugin is active.
	 *
	 * @param mixed $detection Constant, class, plugin file or callable.
	 */
	private static function matches( $detection ): bool {
		if ( is_callable( $detection ) && ! is_string( $detection ) ) {
			return (bool) $detection();
		}
		if ( ! is_string( $detection ) || '' === $detection ) {
			return false;
		}
		if ( str_ends_with( $detection, '.php' ) ) {
			return self::plugin_active( $detection );
		}

		return defined( $detection ) || class_exists( $detection, false );
	}

	/**
	 * Whether a plugin main file is active on this site or network.
	 *
	 * @param string $file `dir/file.php`.
	 */
	private static function plugin_active( string $file ): bool {
		$active = (array) get_option( 'active_plugins', array() );
		if ( in_array( $file, $active, true ) ) {
			return true;
		}

		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			return isset( $network[ $file ] );
		}

		return false;
	}
}
