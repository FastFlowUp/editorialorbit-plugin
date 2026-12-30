<?php
/**
 * Which admin screen and view the address asks for.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The address arguments that choose a screen, sanitised as keys. Classes that only need to know
 * "which screen is this" take this list, never the whole query string.
 */
final class ScreenQuery {

	private const NAMES = array( 'page', 'tab', 'view', 'campaign' );

	/**
	 * The current request's screen arguments; one that is missing is left out.
	 *
	 * @return array<string, string>
	 */
	public static function current(): array {
		$out = array();
		foreach ( self::NAMES as $name ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading which screen this is; nothing changes.
			if ( isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ) {
				$out[ $name ] = sanitize_key( wp_unslash( $_GET[ $name ] ) );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		return $out;
	}
}
