<?php
/**
 * Rows of `eorb_exports` (data-model.md §3.28).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Exports;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for exports. A row is `queued` while the job writes it (batch by batch), then
 * `done` with its file, or `failed` with an error. Rows stay after the file expires so the
 * export history can show them.
 *
 * @phpstan-type ExportRow array{id: int, user_id: int, type: string, name: string, params: string|null, status: string, file_path: string|null, row_count: int, error: string|null, created_at: string, finished_at: string|null, expires_at: string|null}
 */
class ExportRepository extends Repository {

	public const STATUS_QUEUED = 'queued';
	public const STATUS_DONE   = 'done';
	public const STATUS_FAILED = 'failed';

	/**
	 * Add a queued export.
	 *
	 * @param int    $user_id User who asked for it.
	 * @param string $type    Export type, e.g. `activity_log`.
	 * @param string $name    Name shown in the export history.
	 * @param string $params  Parameters, as JSON.
	 * @return int The export ID.
	 * @throws DatabaseException When the insert fails.
	 */
	public function create( int $user_id, string $type, string $name, string $params ): int {
		return $this->insert_row(
			'exports',
			array(
				'user_id'    => $user_id,
				'type'       => $type,
				'name'       => $name,
				'params'     => $params,
				'status'     => self::STATUS_QUEUED,
				'created_at' => $this->now(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * One export, or null.
	 *
	 * @param int $id Export ID.
	 * @return ExportRow|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the status changes between polls.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'exports' ), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Record a written batch: the running row count, the file and the cursor (in `params`).
	 *
	 * @param int    $id        Export ID.
	 * @param int    $row_count Rows written so far.
	 * @param string $file_path File name inside the exports folder.
	 * @param string $params    Parameters with the cursor, as JSON.
	 */
	public function save_progress( int $id, int $row_count, string $file_path, string $params ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$this->db->update(
			$this->table( 'exports' ),
			array(
				'row_count' => $row_count,
				'file_path' => $file_path,
				'params'    => $params,
			),
			array( 'id' => $id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Mark an export done with its final file.
	 *
	 * @param int    $id         Export ID.
	 * @param string $file_path  File name inside the exports folder.
	 * @param int    $row_count  Rows in the file (without the header).
	 * @param string $expires_at UTC datetime when the file is deleted.
	 */
	public function finish( int $id, string $file_path, int $row_count, string $expires_at ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$this->db->update(
			$this->table( 'exports' ),
			array(
				'status'      => self::STATUS_DONE,
				'file_path'   => $file_path,
				'row_count'   => $row_count,
				'finished_at' => $this->now(),
				'expires_at'  => $expires_at,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Mark an export failed.
	 *
	 * @param int    $id    Export ID.
	 * @param string $error What went wrong, in plain words.
	 */
	public function fail( int $id, string $error ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$this->db->update(
			$this->table( 'exports' ),
			array(
				'status'      => self::STATUS_FAILED,
				'error'       => $error,
				'file_path'   => null,
				'finished_at' => $this->now(),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Cast a database row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return ExportRow
	 */
	private static function hydrate( array $row ): array {
		$nullable = static fn( $value ): ?string => null === $value ? null : (string) $value;

		return array(
			'id'          => (int) $row['id'],
			'user_id'     => (int) $row['user_id'],
			'type'        => (string) $row['type'],
			'name'        => (string) $row['name'],
			'params'      => $nullable( $row['params'] ?? null ),
			'status'      => (string) $row['status'],
			'file_path'   => $nullable( $row['file_path'] ?? null ),
			'row_count'   => (int) $row['row_count'],
			'error'       => $nullable( $row['error'] ?? null ),
			'created_at'  => (string) $row['created_at'],
			'finished_at' => $nullable( $row['finished_at'] ?? null ),
			'expires_at'  => $nullable( $row['expires_at'] ?? null ),
		);
	}
}
