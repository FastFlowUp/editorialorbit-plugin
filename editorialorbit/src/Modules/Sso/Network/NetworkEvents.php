<?php
/**
 * `sso.network_connection_changed` on the main site and every site using the network's
 * provider (EO-SSO-017, sso.md §12).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Network;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Each site's Activity log is its own table, so the row is written once per site with
 * `switch_to_blog()`. Sites that chose their own provider aren't affected and get nothing.
 */
final class NetworkEvents {

	/**
	 * Sites that use the network's provider (network mode `inherit`).
	 *
	 * @return list<int>
	 */
	public static function sites_using(): array {
		if ( ! is_multisite() ) {
			return array();
		}
		$ids = array();
		foreach ( get_sites(
			array(
				'number' => 1000,
				'fields' => 'ids',
			)
		) as $site_id ) {
			$stored = get_blog_option( (int) $site_id, SsoSettings::OPTION, array() );
			$mode   = is_array( $stored ) ? ( $stored['network_mode'] ?? 'inherit' ) : 'inherit';
			if ( 'own' !== $mode ) {
				$ids[] = (int) $site_id;
			}
		}

		return $ids;
	}

	/**
	 * Log a network connection change everywhere it matters.
	 *
	 * @param Connection $connection Connection.
	 * @param string     $change     What happened (`sso.connection_updated`, …).
	 * @param int        $actor_id   Who did it.
	 * @return int Sites logged on.
	 */
	public static function connection_changed( Connection $connection, string $change, int $actor_id ): int {
		if ( ! is_multisite() ) {
			return 0;
		}
		$container = Plugin::instance()->container();
		$logger    = $container->has( ActivityLogger::class ) ? $container->get( ActivityLogger::class ) : null;
		$log       = new SsoLog( $logger );
		$main      = get_main_site_id();
		$sites     = array_values( array_unique( array_merge( array( $main ), self::sites_using() ) ) );
		$meta      = array(
			'connection' => $connection->slug(),
			'change'     => $change,
		);
		$ref       = SsoLog::new_ref();
		foreach ( $sites as $site_id ) {
			switch_to_blog( $site_id );
			$log->log(
				'sso.network_connection_changed',
				$connection->id(),
				$meta,
				array(
					'actor_id' => $actor_id,
					'ref'      => $ref,
				)
			);
			restore_current_blog();
		}

		return count( $sites );
	}

	/**
	 * A site switched between the network's provider and its own (EO-SSO-017): logged on that
	 * site and on the network's main site.
	 *
	 * @param int    $site_id  The site.
	 * @param string $mode     `inherit` or `own`.
	 * @param int    $actor_id Who did it.
	 * @return int Sites logged on.
	 */
	public static function mode_changed( int $site_id, string $mode, int $actor_id ): int {
		if ( ! is_multisite() ) {
			return 0;
		}
		$container = Plugin::instance()->container();
		$logger    = $container->has( ActivityLogger::class ) ? $container->get( ActivityLogger::class ) : null;
		$log       = new SsoLog( $logger );
		$sites     = array_values( array_unique( array( $site_id, get_main_site_id() ) ) );
		$meta      = array(
			'change'  => 'inherit' === $mode ? 'site_uses_network' : 'site_uses_own',
			'site_id' => $site_id,
		);
		$ref       = SsoLog::new_ref();
		foreach ( $sites as $id ) {
			switch_to_blog( $id );
			$log->log(
				'sso.network_connection_changed',
				0,
				$meta,
				array(
					'actor_id' => $actor_id,
					'ref'      => $ref,
				)
			);
			restore_current_blog();
		}

		return count( $sites );
	}
}
