<?php
/**
 * Connected-site mode and the upgrade from the old Pro and Connector plugins (M7-T08, M7-T09).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\ConnectedSite;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Sites\Destination\DestinationSide;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Connector;

defined( 'ABSPATH' ) || exit;

/**
 * Loads with Core, in both modes. On a connected site (`eorb_site_mode = connected`) every
 * module is off (ModuleLoader), the EditorialOrbit menu holds only Main site (MainSiteScreen),
 * and connector-core boots as this site's receiving side, the same code a main site uses when
 * it is itself a destination (DestinationSide; no Registry: one plugin, one copy). The wire
 * protocol is unchanged (R313–R315). In both modes it retires the old plugins (LegacyPlugins).
 */
final class ConnectedSiteServiceProvider implements ServiceProvider {

	/**
	 * The receiving side's recurring jobs.
	 */
	public const JOBS = array( 'eorb_preview_sweep', 'eorb_hub_webhook_deliver', 'eorb_hub_structure_changed' );

	/**
	 * Nothing to bind: the mode is an option, the screen is built on `admin_menu`.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		unset( $container );
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		LegacyPlugins::add_hooks();

		if ( ! SiteMode::is_connected() ) {
			return;
		}

		DestinationSide::boot();
		add_action( 'eorb_uninstall', array( self::class, 'on_uninstall' ) );
		add_action( 'eorb_instance_marked', array( self::class, 'on_instance_marked' ) );

		$screen = new MainSiteScreen();
		add_action( 'admin_menu', array( $screen, 'register' ) );
		if ( defined( 'EORB_FILE' ) ) {
			add_filter( 'plugin_action_links_' . plugin_basename( (string) EORB_FILE ), array( $screen, 'action_links' ) );
		}
	}

	/**
	 * Nothing to set up on activation (the Activator retires the old plugins).
	 */
	public function activate(): void {}

	/**
	 * Nothing here: the plugin's Deactivator calls on_deactivate() (this provider loads with
	 * Core, so no module switch turns it off).
	 */
	public function deactivate(): void {}

	/**
	 * Deactivation of a connected site: tell the main site (best effort, 5 s) and stop the
	 * receiving side's jobs. The pairing and the posts stay, so activating again carries on
	 * (EO-HUB-007, TC-HUB-007d).
	 */
	public static function on_deactivate(): void {
		if ( ! SiteMode::is_connected() ) {
			return;
		}

		$connector = Connector::instance();
		if ( null !== $connector && $connector->settings->is_paired() ) {
			$connector->webhooks->send_now(
				'health.changed',
				array(
					'health' => array(
						'reachable' => false,
						'status'    => 'deactivated',
					),
				)
			);
		}

		foreach ( self::JOBS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * `eorb_instance_marked` on a connected site: "This is a copy" forgets the main site here, so
	 * the copy can't receive or send with the original's keys (instances.md §10, R586). The
	 * main site keeps trusting the original; nothing is sent to it.
	 *
	 * @param mixed $role `copy` or `moved`.
	 */
	public static function on_instance_marked( $role ): void {
		if ( 'copy' !== $role ) {
			return;
		}
		$connector = Connector::instance();
		if ( null !== $connector && null !== $connector->settings->pairing() ) {
			$connector->settings->delete_pairing();
		}
		foreach ( self::JOBS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * `eorb_uninstall` on a connected site: tell the main site this site is gone (best effort).
	 * The uninstaller then removes the connection's options and post meta with the rest.
	 */
	public static function on_uninstall(): void {
		$connector = Connector::instance();
		if ( null !== $connector && null !== $connector->settings->pairing() ) {
			$connector->pairing->revoke( 'uninstall' );
		}

		foreach ( self::JOBS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
}
