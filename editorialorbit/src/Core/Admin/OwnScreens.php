<?php
/**
 * Where EditorialOrbit may show itself in wp-admin (Guideline 11; R1002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Notices and admin bar items stay on EditorialOrbit's own screens (`admin.php?page=eorb-…`). A
 * notice that belongs to one WordPress screen as well names it (Users, Media…).
 */
final class OwnScreens {

	/**
	 * Whether this request shows an EditorialOrbit screen.
	 */
	public static function current(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return is_admin() && str_starts_with( $page, 'eorb-' );
	}

	/**
	 * Whether this is one of our screens, or one of the WordPress screens named.
	 *
	 * @param string ...$screen_ids Screen IDs (`users`, `upload`, `dashboard`…).
	 */
	public static function current_or( string ...$screen_ids ): bool {
		if ( self::current() ) {
			return true;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return null !== $screen && in_array( $screen->id, $screen_ids, true );
	}
}
