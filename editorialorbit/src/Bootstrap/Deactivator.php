<?php
/**
 * Deactivation: stop recurring jobs and flush rewrites. Never deletes data.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Bootstrap;

use EditorialOrbit\Modules\ConnectedSite\ConnectedSiteServiceProvider;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Runs from register_deactivation_hook().
 */
final class Deactivator {

	/**
	 * Deactivate the plugin.
	 */
	public static function deactivate(): void {
		$plugin = Plugin::instance();
		$plugin->register_core_providers();

		foreach ( $plugin->providers() as $provider ) {
			$provider->deactivate();
		}

		// A connected site tells its main site it went away (EO-HUB-007).
		ConnectedSiteServiceProvider::on_deactivate();

		flush_rewrite_rules();
	}
}
