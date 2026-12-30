<?php
/**
 * Styles and scripts of a page WordPress doesn't draw the head of.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The agent consent page and the Test sign-in window are whole documents of their own, so no
 * `wp_enqueue_scripts` or `admin_enqueue_scripts` hook runs for them. Their assets are still
 * registered with WordPress and printed by it (`wp_print_styles()`, `wp_print_scripts()`).
 */
final class StandalonePage {

	/**
	 * The tags of registered styles.
	 *
	 * @param string ...$handles Style handles.
	 */
	public static function styles( string ...$handles ): string {
		ob_start();
		wp_print_styles( $handles );

		return (string) ob_get_clean();
	}

	/**
	 * The tags of registered scripts.
	 *
	 * @param string ...$handles Script handles.
	 */
	public static function scripts( string ...$handles ): string {
		ob_start();
		wp_print_scripts( $handles );

		return (string) ob_get_clean();
	}

	/**
	 * Register a small script that has no file, once per request.
	 *
	 * @param string $handle Handle.
	 * @param string $code   JavaScript.
	 */
	public static function inline_script( string $handle, string $code ): void {
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, false, array(), EORB_VERSION, array( 'in_footer' => true ) );
			wp_add_inline_script( $handle, $code );
		}
	}

	/**
	 * Register a small style that has no file, once per request.
	 *
	 * @param string   $handle Handle.
	 * @param string   $css    CSS.
	 * @param string[] $deps   Style handles it needs.
	 */
	public static function inline_style( string $handle, string $css, array $deps = array() ): void {
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, false, $deps, EORB_VERSION );
			wp_add_inline_style( $handle, $css );
		}
	}
}
