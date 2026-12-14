<?php
/**
 * Activation: install what every provider needs, on every site when network-activated.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Bootstrap;

use EditorialOrbit\Core\Jobs\NetworkMigrateJob;
use EditorialOrbit\Core\Onboarding\OnboardingService;
use EditorialOrbit\Modules\ConnectedSite\LegacyPlugins;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Runs from register_activation_hook().
 */
final class Activator {

	/**
	 * Activate the plugin.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		if ( ! Requirements::met() ) {
			wp_die(
				esc_html( implode( ' ', Requirements::failures() ) ),
				esc_html__( 'EditorialOrbit could not be activated', 'editorialorbit' ),
				array( 'back_link' => true )
			);
		}

		// EditorialOrbit Pro and EditorialOrbit Connector are part of this plugin now (M7-T09).
		LegacyPlugins::migrate();

		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}
			// Every site is migrated: no network pass is needed for this version.
			$container = Plugin::instance()->container();
			if ( $container->has( NetworkMigrateJob::class ) ) {
				$container->get( NetworkMigrateJob::class )->mark_done();
			}
			return;
		}

		self::activate_site();

		// The next admin page an administrator opens is the setup wizard, once (EO-CORE-012); a
		// site that ran the old Connector is already a connected site and has no wizard.
		if ( ! SiteMode::is_connected() ) {
			OnboardingService::remember_activation( (bool) $network_wide );
		}
	}

	/**
	 * Install everything on the current site. Safe to run again.
	 */
	public static function activate_site(): void {
		$plugin = Plugin::instance();
		$plugin->register_core_providers();

		foreach ( $plugin->providers() as $provider ) {
			$provider->activate();
		}

		/**
		 * Fires after EditorialOrbit installed itself on the current site.
		 */
		do_action( 'eorb_activated' );
	}
}
