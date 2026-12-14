<?php
/**
 * The upgrade from EditorialOrbit Pro and EditorialOrbit Connector to the one plugin (M7-T09).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\ConnectedSite;

defined( 'ABSPATH' ) || exit;

/**
 * EditorialOrbit now includes everything those plugins did (ADR-024, R371). When either is
 * active, it is deactivated without running its deactivation code (the Connector's would tell
 * the main site it went away), with one dismissible notice. Options, tables, keys and pairings
 * have the same `eorb_` names, so nothing moves. A site that ran only the Connector becomes a
 * connected site. Deleting the old Connector afterwards keeps the data: its uninstaller skips
 * its clean-up while EditorialOrbit Pro looks active, so during that uninstall it does.
 * Also `wp editorialorbit migrate-plugins`.
 */
final class LegacyPlugins {

	public const PRO = 'editorialorbit-pro/editorialorbit-pro.php';

	public const CONNECTOR = 'editorialorbit-connector/editorialorbit-connector.php';

	/**
	 * Option: names of the plugins turned off, until the notice is dismissed.
	 */
	public const NOTICE_OPTION = 'eorb_legacy_plugins_notice';

	/**
	 * Query argument that dismisses the notice (with a nonce).
	 */
	private const DISMISS = 'eorb_dismiss_legacy_plugins';

	/**
	 * Whether add_hooks() ran.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Plugin file => name shown in the notice.
	 *
	 * @return array<string, string>
	 */
	public static function plugins(): array {
		return array(
			self::PRO       => __( 'EditorialOrbit Pro', 'editorialorbit' ),
			self::CONNECTOR => __( 'EditorialOrbit Connector', 'editorialorbit' ),
		);
	}

	/**
	 * Hooks for wp-admin, the uninstall guard and WP-CLI.
	 */
	public static function add_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action( 'admin_init', array( self::class, 'admin_init' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'network_admin_notices', array( self::class, 'notice' ) );
		add_action( 'pre_uninstall_plugin', array( self::class, 'guard_uninstall' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'editorialorbit migrate-plugins', array( self::class, 'cli' ) );
		}
	}

	/**
	 * `plugins_loaded` (priority 4, from editorialorbit.php): while an old plugin is still active
	 * in this request, keep it from adding a second copy of what the plugin now does.
	 */
	public static function neutralise(): void {
		$pro     = 'EditorialOrbit\\Pro\\Plugin';
		$factory = array( $pro, 'instance' );
		if ( class_exists( $pro ) && is_callable( $factory ) ) {
			$instance = $factory();
			remove_action( 'eorb_register_modules', array( $instance, 'register_modules' ) );
			remove_filter( 'eorb_entitlements', array( $instance, 'filter_entitlements' ) );
			remove_action( 'plugins_loaded', array( $instance, 'check_free' ), 20 );
		}

		$registry = 'EditorialOrbit\\Connector\\Vendor\\EditorialOrbit\\ConnectorCore\\Registry';
		if ( class_exists( $registry ) ) {
			remove_action( 'plugins_loaded', array( $registry, 'boot_winner' ), 30 );
		}
	}

	/**
	 * `admin_init`: retire the old plugins for someone who may.
	 */
	public static function admin_init(): void {
		if ( current_user_can( 'activate_plugins' ) ) {
			self::migrate();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		if ( isset( $_GET[ self::DISMISS ] ) && current_user_can( 'activate_plugins' ) ) {
			check_admin_referer( self::DISMISS );
			delete_option( self::NOTICE_OPTION );
		}
	}

	/**
	 * Deactivate the old plugins that are active here (and network-wide).
	 *
	 * @return array<string, string> Plugin file => name, of those turned off.
	 */
	public static function migrate(): array {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$done = array();
		foreach ( self::plugins() as $file => $name ) {
			$network = is_multisite() && is_plugin_active_for_network( $file );
			if ( ! $network && ! is_plugin_active( $file ) ) {
				continue;
			}
			// Silent: the old Connector's deactivation hook would tell the main site it went away.
			deactivate_plugins( $file, true, $network );
			$done[ $file ] = $name;
		}

		if ( array() === $done ) {
			return $done;
		}

		if ( ! SiteMode::chosen() ) {
			SiteMode::set( isset( $done[ self::CONNECTOR ] ) && ! isset( $done[ self::PRO ] ) ? SiteMode::CONNECTED : SiteMode::MAIN );
		}

		$shown = get_option( self::NOTICE_OPTION, array() );
		update_option( self::NOTICE_OPTION, array_values( array_unique( array_merge( is_array( $shown ) ? $shown : array(), array_values( $done ) ) ) ), false );

		/**
		 * Fires after old EditorialOrbit plugins were turned off (M7-T09).
		 *
		 * @param array<string, string> $done Plugin file => name.
		 */
		do_action( 'eorb_legacy_plugins_retired', $done );

		return $done;
	}

	/**
	 * `admin_notices`: one dismissible notice per retired plugin.
	 */
	public static function notice(): void {
		$names = get_option( self::NOTICE_OPTION, array() );
		if ( ! is_array( $names ) || array() === $names || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$dismiss = wp_nonce_url( add_query_arg( self::DISMISS, '1' ), self::DISMISS );
		foreach ( $names as $name ) {
			printf(
				'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a> · <a href="%4$s">%5$s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: an old plugin's name, e.g. EditorialOrbit Pro. */
						__( 'EditorialOrbit now includes everything; you can delete %s.', 'editorialorbit' ),
						(string) $name
					)
				),
				esc_url( self_admin_url( 'plugins.php?plugin_status=inactive' ) ),
				esc_html__( 'Open Plugins', 'editorialorbit' ),
				esc_url( $dismiss ),
				esc_html__( 'Dismiss', 'editorialorbit' )
			);
		}
	}

	/**
	 * `pre_uninstall_plugin`: deleting the old Connector must not delete the pairing or the posts'
	 * links to the main site, which this plugin now uses. Its uninstaller (already installed, so it
	 * can't change) skips its clean-up when EditorialOrbit Pro is active; for that request only, it
	 * looks active.
	 *
	 * @param mixed $plugin Plugin file being uninstalled.
	 */
	public static function guard_uninstall( $plugin ): void {
		if ( self::CONNECTOR !== $plugin ) {
			return;
		}

		add_filter(
			'option_active_plugins',
			static function ( $active ) {
				$active = is_array( $active ) ? $active : array();
				if ( ! in_array( self::PRO, $active, true ) ) {
					$active[] = self::PRO;
				}

				return $active;
			}
		);
	}

	/**
	 * Turn off EditorialOrbit Pro and EditorialOrbit Connector; EditorialOrbit includes both.
	 *
	 * Data stays: options, tables, keys and pairings keep their names. A site that ran only the
	 * Connector becomes a connected site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit migrate-plugins
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags (none).
	 */
	public static function cli( array $args = array(), array $assoc_args = array() ): void {
		unset( $args, $assoc_args );

		$done = self::migrate();
		if ( array() === $done ) {
			\WP_CLI::success( __( 'Nothing to do: EditorialOrbit Pro and EditorialOrbit Connector aren\'t active.', 'editorialorbit' ) );
			return;
		}

		foreach ( $done as $name ) {
			/* translators: %s: an old plugin's name. */
			\WP_CLI::log( sprintf( __( 'Turned off %s.', 'editorialorbit' ), $name ) );
		}
		/* translators: %s: main or connected. */
		\WP_CLI::success( sprintf( __( 'Done. This site is the %s site; your data is kept.', 'editorialorbit' ), SiteMode::is_connected() ? __( 'connected', 'editorialorbit' ) : __( 'main', 'editorialorbit' ) ) );
	}
}
