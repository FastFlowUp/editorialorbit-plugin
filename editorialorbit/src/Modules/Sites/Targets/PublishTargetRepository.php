<?php
/**
 * SQL for `eorb_publish_targets`.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * One row per task and site (`UNIQUE task_site`). A removed target keeps its row (status
 * `removed`, `removed_at`) so History can name it; adding the same site again revives the row.
 */
class PublishTargetRepository extends Repository {

	/**
	 * Columns a caller may write.
	 *
	 * @var list<string>
	 */
	private const COLUMNS = array( 'task_id', 'target_type', 'site_id', 'feed_id', 'overrides', 'seo_overrides', 'status', 'remote_id', 'remote_url', 'permalink', 'sync_from_master', 'drift_state', 'drift_detail', 'drift_detected_at', 'published_at', 'removed_at', 'canonical', 'scheduled_at', 'content_hash', 'last_pushed_at', 'last_error', 'locale', 'translation_group' );

	/**
	 * One target.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?PublishTarget {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'publish_targets' ), $id ), ARRAY_A );

		return is_array( $row ) ? PublishTarget::from_row( $row ) : null;
	}

	/**
	 * A task's target on one site, removed ones included.
	 *
	 * @param int $task_id Task.
	 * @param int $site_id Site.
	 */
	public function find_for_site( int $task_id, int $site_id ): ?PublishTarget {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d AND site_id = %d', $this->table( 'publish_targets' ), $task_id, $site_id ), ARRAY_A );

		return is_array( $row ) ? PublishTarget::from_row( $row ) : null;
	}

	/**
	 * A task's targets in the order they were added.
	 *
	 * @param int  $task_id         Task.
	 * @param bool $include_removed Include removed ones.
	 * @return list<PublishTarget>
	 */
	public function for_task( int $task_id, bool $include_removed = false ): array {
		// Site targets only: feed targets (`target_type = feed`, M4-T33) belong to the Feeds module.
		$sql = "SELECT * FROM %i WHERE task_id = %d AND target_type = 'site'" . ( $include_removed ? '' : " AND status <> 'removed'" ) . ' ORDER BY id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- repository; constant SQL.
		$rows = $this->db->get_results( $this->db->prepare( $sql, $this->table( 'publish_targets' ), $task_id ), ARRAY_A );

		return array_values( array_map( array( PublishTarget::class, 'from_row' ), $rows ?? array() ) );
	}

	/**
	 * Live targets of several tasks (for the Task shape's `targets`).
	 *
	 * @param array $task_ids Tasks.
	 * @phpstan-param list<int> $task_ids
	 * @return array<int, list<PublishTarget>> By task.
	 */
	public function for_tasks( array $task_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $task_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$list = implode( ',', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; integers only.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE task_id IN ({$list}) AND target_type = 'site' AND status <> 'removed' ORDER BY id", $this->table( 'publish_targets' ) ), ARRAY_A ); // @phpstan-ignore argument.type
		$by   = array();
		foreach ( $rows ?? array() as $row ) {
			$target                   = PublishTarget::from_row( $row );
			$by[ $target->task_id ][] = $target;
		}

		return $by;
	}

	/**
	 * Targets on one site, removed ones left out.
	 *
	 * @param int $site_id Site.
	 * @return list<PublishTarget>
	 */
	public function for_site( int $site_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE site_id = %d AND status <> 'removed' ORDER BY id", $this->table( 'publish_targets' ), $site_id ), ARRAY_A );

		return array_values( array_map( array( PublishTarget::class, 'from_row' ), $rows ?? array() ) );
	}

	/**
	 * Count a site's targets that have a post there (the "Posts" column, SCR-HUB-01).
	 *
	 * @return array<int, int> Site ID => count.
	 */
	public function post_counts(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$rows   = $this->db->get_results( $this->db->prepare( "SELECT site_id, COUNT(*) AS n FROM %i WHERE target_type = 'site' AND status IN ('live','out_of_sync','scheduled') GROUP BY site_id", $this->table( 'publish_targets' ) ), ARRAY_A );
		$counts = array();
		foreach ( $rows ?? array() as $row ) {
			$counts[ (int) $row['site_id'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Add a target.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return int New ID.
	 */
	public function create( array $data ): int {
		$row               = self::encode( array_intersect_key( $data, array_flip( self::COLUMNS ) ) );
		$row['created_at'] = $this->now();
		$row['updated_at'] = $this->now();

		return $this->insert_row( 'publish_targets', $row );
	}

	/**
	 * Change a target.
	 *
	 * @param int                  $id      ID.
	 * @param array<string, mixed> $changes Columns.
	 */
	public function update( int $id, array $changes ): void {
		$row = self::encode( array_intersect_key( $changes, array_flip( self::COLUMNS ) ) );
		if ( array() === $row ) {
			return;
		}
		$row['updated_at'] = $this->now();
		$this->db->update( $this->table( 'publish_targets' ), $row, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
	}

	/**
	 * Mark every live target of a site removed (the site was removed, EO-HUB-008).
	 *
	 * @param int $site_id Site.
	 * @return int How many.
	 */
	public function remove_for_site( int $site_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$done = $this->db->query( (string) $this->db->prepare( "UPDATE %i SET status = 'removed', removed_at = %s, updated_at = %s WHERE site_id = %d AND status <> 'removed'", $this->table( 'publish_targets' ), $this->now(), $this->now(), $site_id ) );

		return is_int( $done ) ? $done : 0;
	}

	/**
	 * Targets that should hold a post on the site and are on schedule (for re-checking after an
	 * approval reset or a schedule change).
	 *
	 * @param int $task_id Task.
	 * @return list<PublishTarget>
	 */
	public function scheduled_for_task( int $task_id ): array {
		return array_values( array_filter( $this->for_task( $task_id ), static fn( PublishTarget $t ): bool => PublishTarget::SCHEDULED === $t->status ) );
	}

	/**
	 * Arrays to JSON, booleans to integers.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, string|int|float|null>
	 */
	private static function encode( array $row ): array {
		foreach ( $row as $key => $value ) {
			if ( is_bool( $value ) ) {
				$row[ $key ] = $value ? 1 : 0;
			} elseif ( is_array( $value ) ) {
				$row[ $key ] = array() === $value ? null : Json::encode( $value );
			}
		}

		/**
		 * Scalars only now.
		 *
		 * @var array<string, string|int|float|null> $row
		 */
		return $row;
	}
}
