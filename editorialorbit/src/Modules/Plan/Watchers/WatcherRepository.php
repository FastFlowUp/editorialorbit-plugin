<?php
/**
 * Storage for watchers of tasks and campaigns (`eorb_watchers`, EO-PLAN-036).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Watchers;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * One row per object and user. `source` is `manual`, `auto` (creator, assignee, @mention) or
 * `off`: a user who stops watching keeps an `off` row so auto-watch never re-adds them
 * (data-model.md §3.31).
 */
class WatcherRepository extends Repository {

	public const SOURCE_MANUAL = 'manual';
	public const SOURCE_AUTO   = 'auto';
	public const SOURCE_OFF    = 'off';

	/**
	 * The user's row source for an object, or null when there is no row.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param int    $user_id     User.
	 */
	public function source( string $object_type, int $object_id, int $user_id ): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		$source = $this->db->get_var( $this->db->prepare( 'SELECT source FROM %i WHERE object_type = %s AND object_id = %d AND user_id = %d', $this->table( 'watchers' ), $object_type, $object_id, $user_id ) );

		return is_string( $source ) ? $source : null;
	}

	/**
	 * Write the user's row with a source, keeping the first `created_at`.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param int    $user_id     User.
	 * @param string $source      `manual`, `auto` or `off`.
	 */
	public function set( string $object_type, int $object_id, int $user_id, string $source ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository write.
		$this->db->query( (string) $this->db->prepare( 'INSERT INTO %i (object_type, object_id, user_id, source, created_at) VALUES (%s, %d, %d, %s, %s) ON DUPLICATE KEY UPDATE source = VALUES(source)', $this->table( 'watchers' ), $object_type, $object_id, $user_id, $source, $this->now() ) );
	}

	/**
	 * Add an `auto` row unless the user already has one (watching or `off`).
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param int    $user_id     User.
	 * @return bool Whether a row was added.
	 */
	public function add_auto( string $object_type, int $object_id, int $user_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository write.
		$added = $this->db->query( (string) $this->db->prepare( 'INSERT IGNORE INTO %i (object_type, object_id, user_id, source, created_at) VALUES (%s, %d, %d, %s, %s)', $this->table( 'watchers' ), $object_type, $object_id, $user_id, self::SOURCE_AUTO, $this->now() ) );

		return is_int( $added ) && $added > 0;
	}

	/**
	 * How many people watch an object.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 */
	public function count( string $object_type, int $object_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d AND source <> %s', $this->table( 'watchers' ), $object_type, $object_id, self::SOURCE_OFF ) );
	}

	/**
	 * The people watching an object, oldest first: user ID => source (`manual` or `auto`).
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @return array<int, string>
	 */
	public function watchers( string $object_type, int $object_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT user_id, source FROM %i WHERE object_type = %s AND object_id = %d AND source <> %s ORDER BY created_at, user_id', $this->table( 'watchers' ), $object_type, $object_id, self::SOURCE_OFF ), ARRAY_A );

		$watchers = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$watchers[ (int) $row['user_id'] ] = (string) $row['source'];
		}

		return $watchers;
	}
}
