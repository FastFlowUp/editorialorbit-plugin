<?php
/**
 * Uninstall: keeps data unless "Delete all data on uninstall" is on (EO-CORE-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Bootstrap;

use EditorialOrbit\Core\Database\UninstallRepository;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Runs from uninstall.php. Each site decides for itself (its own `delete_data_on_uninstall`,
 * or `EORB_DELETE_DATA_ON_UNINSTALL` for all of them); a site that keeps its data is never
 * touched. With delete-all-data a site loses its `eorb_*` tables (dropped by the Database
 * area from the schema list), options, transients, post, term and user meta, capabilities,
 * the Approver role, its jobs and its preview copies; posts keep their content and posts in
 * an EditorialOrbit status become `draft`. Network-wide data (network options, user meta not
 * tied to a site) goes only when every site with EditorialOrbit data deleted it.
 */
final class Uninstaller {

	/**
	 * The wp-config constant that overrides the setting (R28).
	 */
	public const CONSTANT = 'EORB_DELETE_DATA_ON_UNINSTALL';

	/**
	 * Preview copies deleted per query.
	 */
	private const BATCH = 100;

	/**
	 * Uninstall the plugin.
	 */
	public static function run(): void {
		$repository = new UninstallRepository();

		if ( ! is_multisite() ) {
			if ( self::delete_all_data() ) {
				self::uninstall_site( $repository );
				self::uninstall_network( $repository );
			}
			return;
		}

		$kept = false;
		foreach ( get_sites(
			array(
				'fields'                 => 'ids',
				'number'                 => 0,
				'update_site_meta_cache' => false,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			if ( self::delete_all_data() ) {
				self::uninstall_site( $repository );
			} elseif ( $repository->has_data() ) {
				$kept = true;
			}
			restore_current_blog();
		}

		if ( ! $kept ) {
			self::uninstall_network( $repository );
		}
	}

	/**
	 * Whether the current site deletes its data on uninstall: the constant when defined,
	 * otherwise the saved General setting (default off).
	 */
	public static function delete_all_data(): bool {
		if ( defined( self::CONSTANT ) ) {
			return (bool) filter_var( constant( self::CONSTANT ), FILTER_VALIDATE_BOOLEAN );
		}

		$settings = get_option( 'eorb_settings_general', array() );

		return is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );
	}

	/**
	 * Delete the current site's data.
	 *
	 * @param UninstallRepository $repository Reads and writes.
	 */
	private static function uninstall_site( UninstallRepository $repository ): void {
		global $wpdb;

		// uninstall.php loads only the autoloader: register and boot the core providers once
		// so each area can listen for eorb_uninstall and clean up.
		$plugin = Plugin::instance();
		$plugin->register_core_providers();
		$plugin->boot();

		// Preview copies go entirely; then every other post leaves its EditorialOrbit status.
		do {
			$ids   = $repository->preview_post_ids( self::BATCH );
			$found = count( $ids );
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		} while ( self::BATCH === $found );

		foreach ( $repository->reset_post_statuses() as $id ) {
			clean_post_cache( $id );
		}

		/**
		 * Fires when EditorialOrbit is uninstalled with "Delete all data" on, once per site
		 * (switched to it). Each area removes its own tables, jobs, capabilities and roles here.
		 */
		do_action( 'eorb_uninstall' );

		$repository->delete_jobs();

		foreach ( array( 'post', 'term', 'comment' ) as $type ) {
			foreach ( $repository->meta_keys( $type, array( '', '_' ) ) as $key ) {
				delete_metadata( $type, 0, $key, '', true );
			}
		}

		// User options of this site (`update_user_option()` keys start with the site's prefix).
		foreach ( $repository->meta_keys( 'user', array( $wpdb->get_blog_prefix() ) ) as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}

		// Options last: the setting that asked for all this is one of them.
		foreach ( $repository->option_names() as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * Delete data that isn't tied to one site: network options and user meta keys.
	 *
	 * @param UninstallRepository $repository Reads and writes.
	 */
	private static function uninstall_network( UninstallRepository $repository ): void {
		foreach ( $repository->network_option_names() as $name ) {
			delete_network_option( null, $name );
		}

		foreach ( $repository->meta_keys( 'user', array( '', '_' ) ) as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}

		// The EditorialOrbit admin colour scheme is gone with the plugin (EO-CORE-014).
		delete_metadata( 'user', 0, 'admin_color', 'editorialorbit', true );
	}
}
