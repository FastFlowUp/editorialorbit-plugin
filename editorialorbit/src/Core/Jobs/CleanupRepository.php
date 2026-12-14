<?php
/**
 * SQL for the daily cleanup (`eorb_cleanup`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Jobs;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Batched deletes and look-ups; the job decides what is old.
 */
class CleanupRepository extends Repository {

	/**
	 * Delete up to `$limit` read notifications created before a time.
	 *
	 * @param string $before UTC datetime.
	 * @param int    $limit  Rows per batch.
	 * @return int Rows deleted.
	 */
	public function delete_read_notifications( string $before, int $limit ): int {
		$table = $this->table( 'notifications' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batch delete; nothing to cache.
		$deleted = $this->db->query(
			(string) $this->db->prepare(
				'DELETE FROM %i WHERE read_at IS NOT NULL AND created_at < %s ORDER BY id LIMIT %d',
				$table,
				$before,
				$limit
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Exports whose time is up and whose file is still recorded.
	 *
	 * @param string $now   UTC datetime.
	 * @param int    $limit Rows per batch.
	 * @return array<int, array{id: int, file_path: string}>
	 */
	public function expired_export_files( string $now, int $limit ): array {
		$table = $this->table( 'exports' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- daily job; nothing to cache.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT id, file_path FROM %i WHERE expires_at IS NOT NULL AND expires_at <= %s AND file_path IS NOT NULL ORDER BY id LIMIT %d',
				$table,
				$now,
				$limit
			),
			ARRAY_A
		);

		$files = array();

		foreach ( (array) $rows as $row ) {
			$files[] = array(
				'id'        => (int) $row['id'],
				'file_path' => (string) $row['file_path'],
			);
		}

		return $files;
	}

	/**
	 * Forget an export's file once it is deleted. The row stays for the export history.
	 *
	 * @param int $export_id Export ID.
	 */
	public function clear_export_file( int $export_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$this->db->update( $this->table( 'exports' ), array( 'file_path' => null ), array( 'id' => $export_id ), null, array( '%d' ) );
	}
}
