<?php
/**
 * Whether this site is the main site or a site connected to a main site (ADR-024, R371).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\ConnectedSite;

defined( 'ABSPATH' ) || exit;

/**
 * Option `eorb_site_mode`: `main` (the editorial screens, the default) or `connected` (this
 * site only receives content from a main site and shows Settings › Main site). The setup
 * wizard asks first ("This is the main site" / "Connect this site to a main site"); a site
 * that ran the old EditorialOrbit Connector plugin becomes `connected` on upgrade (M7-T09).
 */
final class SiteMode {

	public const OPTION = 'eorb_site_mode';

	public const MAIN = 'main';

	public const CONNECTED = 'connected';

	/**
	 * The admin page of a connected site.
	 */
	public const PAGE = 'eorb-main-site';

	/**
	 * `main` or `connected`.
	 */
	public static function get(): string {
		$mode = get_option( self::OPTION, self::MAIN );

		return self::CONNECTED === $mode ? self::CONNECTED : self::MAIN;
	}

	/**
	 * Whether this site is connected to a main site (no editorial screens).
	 */
	public static function is_connected(): bool {
		return self::CONNECTED === self::get();
	}

	/**
	 * Whether someone has chosen the mode yet (the wizard asks until they have).
	 */
	public static function chosen(): bool {
		return false !== get_option( self::OPTION, false );
	}

	/**
	 * Save the mode.
	 *
	 * @param string $mode `main` or `connected`.
	 * @return bool Whether it is a known mode (and was saved).
	 */
	public static function set( string $mode ): bool {
		if ( ! in_array( $mode, array( self::MAIN, self::CONNECTED ), true ) ) {
			return false;
		}

		update_option( self::OPTION, $mode, true );

		/**
		 * Fires after the site mode was saved.
		 *
		 * @param string $mode `main` or `connected`.
		 */
		do_action( 'eorb_site_mode_changed', $mode );

		return true;
	}

	/**
	 * Settings › Main site, the one screen of a connected site.
	 *
	 * @param array<string, string> $args More query arguments.
	 */
	public static function page_url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) );
	}
}
