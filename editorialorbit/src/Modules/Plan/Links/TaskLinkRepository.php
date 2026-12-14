<?php
/**
 * Storage for Depends on and Related links between tasks (`eorb_task_links`, EO-PLAN-037).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Links;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * `type` is `depends_on` (task_id depends on linked_task_id) or `related` (stored once, shown on
 * both tasks). "Blocks" is the reverse view of `depends_on` (data-model.md §3.32).
 *
 * @phpstan-type LinkRow array{id: int, task_id: int, linked_task_id: int, type: string, created_by: int, created_at: string}
 */
class TaskLinkRepository extends Repository {

	public const DEPENDS_ON = 'depends_on';
	public const RELATED    = 'related';

	/**
	 * One link.
	 *
	 * @param int $id Link ID.
	 * @return LinkRow|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'task_links' ), $id ), ARRAY_A );

		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * Every link that touches a task, on either side, oldest first.
	 *
	 * @param int $task_id Task ID.
	 * @return list<LinkRow>
	 */
	public function for_task( int $task_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d OR linked_task_id = %d ORDER BY id', $this->table( 'task_links' ), $task_id, $task_id ), ARRAY_A );

		return array_values( array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Whether a link already exists. `related` matches in either direction.
	 *
	 * @param int    $task_id        Task.
	 * @param int    $linked_task_id Linked task.
	 * @param string $type           `depends_on` or `related`.
	 */
	public function exists( int $task_id, int $linked_task_id, string $type ): bool {
		if ( self::RELATED === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
			$found = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE type = %s AND ((task_id = %d AND linked_task_id = %d) OR (task_id = %d AND linked_task_id = %d)) LIMIT 1', $this->table( 'task_links' ), $type, $task_id, $linked_task_id, $linked_task_id, $task_id ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
			$found = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE type = %s AND task_id = %d AND linked_task_id = %d LIMIT 1', $this->table( 'task_links' ), $type, $task_id, $linked_task_id ) );
		}

		return null !== $found;
	}

	/**
	 * The tasks each of the given tasks depends on (`depends_on` edges, for the cycle check).
	 *
	 * @param array<int, int> $task_ids Task IDs.
	 * @return list<int>
	 */
	public function depends_on_of( array $task_ids ): array {
		if ( array() === $task_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $task_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		$ids = $this->db->get_col( $this->db->prepare( "SELECT DISTINCT linked_task_id FROM %i WHERE type = 'depends_on' AND task_id IN ($placeholders)", $this->table( 'task_links' ), ...array_values( $task_ids ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Add a link.
	 *
	 * @param int    $task_id        Task.
	 * @param int    $linked_task_id Linked task.
	 * @param string $type           `depends_on` or `related`.
	 * @param int    $created_by     User.
	 * @return int Link ID.
	 */
	public function insert( int $task_id, int $linked_task_id, string $type, int $created_by ): int {
		return $this->insert_row(
			'task_links',
			array(
				'task_id'        => $task_id,
				'linked_task_id' => $linked_task_id,
				'type'           => $type,
				'created_by'     => $created_by,
				'created_at'     => $this->now(),
			),
			array( '%d', '%d', '%s', '%d', '%s' )
		);
	}

	/**
	 * Remove a link.
	 *
	 * @param int $id Link ID.
	 */
	public function delete( int $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository write.
		return (bool) $this->db->delete( $this->table( 'task_links' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Typed row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return LinkRow
	 */
	private static function row( array $row ): array {
		return array(
			'id'             => (int) $row['id'],
			'task_id'        => (int) $row['task_id'],
			'linked_task_id' => (int) $row['linked_task_id'],
			'type'           => (string) $row['type'],
			'created_by'     => (int) $row['created_by'],
			'created_at'     => (string) $row['created_at'],
		);
	}
}
