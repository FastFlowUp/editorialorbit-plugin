<?php
/**
 * Storage for editorial statuses: the `eorb_statuses` option and status use on `eorb_tasks`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL that statuses need. Counts and moves cover archived tasks too, so deleting a
 * status never leaves a task on a status that no longer exists.
 */
class StatusRepository extends Repository {

	/**
	 * The raw stored list, or null when nothing is stored yet.
	 *
	 * @return array<mixed>|null
	 */
	public function load(): ?array {
		$raw = get_option( StatusRegistry::OPTION, null );

		return is_array( $raw ) ? $raw : null;
	}

	/**
	 * Store the list.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows `{slug, label, color, builtin, position}`.
	 */
	public function store( array $rows ): void {
		update_option( StatusRegistry::OPTION, array_values( $rows ), true );
	}

	/**
	 * Live (not archived) tasks per status; `needs-changes` counts sent-back drafts and
	 * `draft` the others.
	 *
	 * @return array<string, int>
	 */
	public function task_counts(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live counts.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT status, is_sent_back, COUNT(*) AS n FROM %i WHERE archived_at IS NULL GROUP BY status, is_sent_back',
				$this->table( 'tasks' )
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$slug = (string) $row['status'];
			if ( StatusRegistry::DRAFT === $slug && 1 === (int) $row['is_sent_back'] ) {
				$slug = StatusRegistry::NEEDS_CHANGES;
			}
			$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * IDs of every task (archived too) with the status.
	 *
	 * @param string $slug Status slug.
	 * @return list<int>
	 */
	public function task_ids_with( string $slug ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live read before a move.
		$ids = $this->db->get_col(
			$this->db->prepare( 'SELECT id FROM %i WHERE status = %s ORDER BY id', $this->table( 'tasks' ), $slug )
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * A task's linked post ID, or null.
	 *
	 * @param int $task_id Task ID.
	 */
	public function post_id_of( int $task_id ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single read.
		$post_id = $this->db->get_var(
			$this->db->prepare( 'SELECT post_id FROM %i WHERE id = %d', $this->table( 'tasks' ), $task_id )
		);

		return null === $post_id ? null : (int) $post_id;
	}

	/**
	 * Set a task's status (clears "sent back").
	 *
	 * @param int    $task_id Task ID.
	 * @param string $slug    New status.
	 */
	public function set_task_status( int $task_id, string $slug ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$this->db->update(
			$this->table( 'tasks' ),
			array(
				'status'       => $slug,
				'is_sent_back' => 0,
				'updated_at'   => $this->now(),
			),
			array( 'id' => $task_id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}
}
