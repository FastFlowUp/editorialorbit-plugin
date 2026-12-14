<?php
/**
 * Storage for import runs (`eorb_import_runs`, data-model.md §3.26).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Runs are written by the REST upload, WP-CLI and the `eorb_import_run` job.
 */
class ImportRunRepository extends Repository {

	/**
	 * Columns a caller may write, with their formats.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'status'          => '%s',
		'dry_run'         => '%d',
		'overwrite'       => '%d',
		'keep_bundle'     => '%d',
		'run_as_user_id'  => '%d',
		'created_by'      => '%d',
		'origin'          => '%s',
		'bundle_path'     => '%s',
		'bundle_size'     => '%d',
		'bundle_sha256'   => '%s',
		'chunks_expected' => '%d',
		'chunks_received' => '%d',
		'schema_version'  => '%s',
		'source_platform' => '%s',
		'source_tenant'   => '%s',
		'progress'        => '%s',
		'checkpoint'      => '%s',
		'totals'          => '%s',
		'report_path'     => '%s',
		'error'           => '%s',
		'started_at'      => '%s',
		'finished_at'     => '%s',
	);

	/**
	 * Columns stored as JSON.
	 */
	private const JSON_COLUMNS = array( 'progress', 'checkpoint', 'totals' );

	/**
	 * One run.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?ImportRun {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current (polled).
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'import_runs' ), $id ), ARRAY_A );

		return is_array( $row ) ? ImportRun::from_row( $row ) : null;
	}

	/**
	 * Runs, newest first.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Offset.
	 * @return list<ImportRun>
	 */
	public function latest( int $limit, int $offset = 0 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin list, must be current.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $this->table( 'import_runs' ), max( 1, $limit ), max( 0, $offset ) ), ARRAY_A );

		return array_values( array_map( array( ImportRun::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * How many runs there are.
	 */
	public function count(): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin list.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i', $this->table( 'import_runs' ) ) );
	}

	/**
	 * The latest unfinished WP-CLI run of a bundle, to resume (EO-IMP-004).
	 *
	 * @param string $sha256 Bundle sha256.
	 * @param bool   $dry_run Test run.
	 */
	public function resumable( string $sha256, bool $dry_run ): ?ImportRun {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM %i WHERE bundle_sha256 = %s AND origin = 'cli' AND dry_run = %d AND status IN ('validating','validated','importing') ORDER BY id DESC LIMIT 1", $this->table( 'import_runs' ), $sha256, $dry_run ? 1 : 0 ), ARRAY_A );

		return is_array( $row ) ? ImportRun::from_row( $row ) : null;
	}

	/**
	 * Finished runs whose bundle is still on disk, finished before a time (cleanup).
	 *
	 * @param string $before UTC date.
	 * @return list<ImportRun>
	 */
	public function stale_bundles( string $before ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cleanup.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE bundle_path IS NOT NULL AND keep_bundle = 0 AND status IN ('done','failed','cancelled') AND finished_at IS NOT NULL AND finished_at < %s LIMIT 100", $this->table( 'import_runs' ), $before ), ARRAY_A );

		return array_values( array_map( array( ImportRun::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Add a run.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $data ): int {
		$now  = $this->now();
		$row  = $this->encode( $data );
		$row += array(
			'created_at' => $now,
			'updated_at' => $now,
		);

		return $this->insert_row( 'import_runs', $row );
	}

	/**
	 * Change a run (null writes NULL) and touch `updated_at`.
	 *
	 * @param int                  $id      Run.
	 * @param array<string, mixed> $changes Column => value.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $changes ): void {
		$row               = $this->encode( $changes );
		$row['updated_at'] = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'import_runs' ), $row, array( 'id' => $id ), null, array( '%d' ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Import run update failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Change the status only when it is still one of `$from` (a cancel can't be overwritten).
	 *
	 * @param int                  $id      Run.
	 * @param string[]             $from    Allowed current statuses.
	 * @param array<string, mixed> $changes Column => value, `status` included.
	 * @return bool Whether the row changed.
	 */
	public function update_if( int $id, array $from, array $changes ): bool {
		$row               = $this->encode( $changes );
		$row['updated_at'] = $this->now();

		$sets   = array();
		$values = array( $this->table( 'import_runs' ) );
		foreach ( $row as $column => $value ) {
			if ( null === $value ) {
				$sets[] = '`' . $column . '` = NULL';
				continue;
			}
			$sets[]   = '`' . $column . '` = ' . ( self::COLUMNS[ $column ] ?? '%s' );
			$values[] = $value;
		}
		$values[] = $id;
		foreach ( $from as $status ) {
			$values[] = $status;
		}

		$sql = 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d AND status IN (' . implode( ',', array_fill( 0, count( $from ), '%s' ) ) . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- column names come from COLUMNS; values are placeholders.
		$result = $this->db->query( (string) $this->db->prepare( $sql, ...$values ) ); // @phpstan-ignore argument.type

		return is_int( $result ) && $result > 0;
	}

	/**
	 * Delete a run row.
	 *
	 * @param int $id Run.
	 */
	public function delete( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$this->db->delete( $this->table( 'import_runs' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Keep known columns and encode the JSON ones.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return array<string, mixed>
	 */
	private function encode( array $data ): array {
		$row = array_intersect_key( $data, self::COLUMNS );
		foreach ( self::JSON_COLUMNS as $column ) {
			if ( array_key_exists( $column, $row ) && null !== $row[ $column ] && ! is_string( $row[ $column ] ) ) {
				$row[ $column ] = Json::encode( $row[ $column ] );
			}
		}
		foreach ( array( 'dry_run', 'overwrite', 'keep_bundle' ) as $flag ) {
			if ( array_key_exists( $flag, $row ) ) {
				$row[ $flag ] = empty( $row[ $flag ] ) ? 0 : 1;
			}
		}

		return $row;
	}
}
