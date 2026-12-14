<?php
/**
 * Reads and replaces the editorial tables for Backups (M8-T21, EO-CLD-030; R682).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Backups;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The editorial data a backup holds: tasks and their links, watchers and campaigns, campaigns,
 * workflows with their versions, steps and runs, briefs, comments, the editor's content and
 * versions, templates, labels and custom fields. Not WordPress posts or media (EO-CLD-030).
 *
 * A restore replaces those tables in one transaction, keeping only columns the table has now, so a
 * backup from an older schema restores into a newer one.
 */
class BackupRepository extends Repository {

	/**
	 * Tables, without `{prefix}eorb_`.
	 *
	 * @var list<string>
	 */
	public const TABLES = array(
		'tasks',
		'task_campaigns',
		'task_links',
		'watchers',
		'campaigns',
		'workflows',
		'workflow_versions',
		'steps',
		'workflow_runs',
		'step_runs',
		'step_reviews',
		'briefs',
		'comments',
		'contents',
		'content_versions',
		'templates',
		'label_types',
		'object_terms',
		'fields',
		'field_values',
	);

	/**
	 * Rows read per query.
	 */
	private const CHUNK = 2000;

	/**
	 * Every row of every editorial table.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	public function export(): array {
		$out = array();
		foreach ( self::TABLES as $table ) {
			$out[ $table ] = array();
			if ( ! $this->exists( $table ) ) {
				continue;
			}
			for ( $offset = 0; ; $offset += self::CHUNK ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup reads the live table.
				$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i LIMIT %d OFFSET %d', $this->table( $table ), self::CHUNK, $offset ), ARRAY_A );
				if ( ! is_array( $rows ) || array() === $rows ) {
					break;
				}
				array_push( $out[ $table ], ...$rows );
				if ( count( $rows ) < self::CHUNK ) {
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Rows per table now.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$out = array();
		foreach ( self::TABLES as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for the dry run.
			$out[ $table ] = $this->exists( $table ) ? (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i', $this->table( $table ) ) ) : 0;
		}

		return $out;
	}

	/**
	 * Primary keys of one table (for the dry run's "comes back" and "goes away").
	 *
	 * @param string $table Table.
	 * @return list<string>
	 */
	public function ids( string $table ): array {
		if ( ! in_array( $table, self::TABLES, true ) || ! $this->exists( $table ) || ! in_array( 'id', $this->columns( $table ), true ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ids for the dry run.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i', $this->table( $table ) ) );

		return array_map( 'strval', $ids );
	}

	/**
	 * Replace every editorial table with the backup's rows, in one transaction.
	 *
	 * @param array<string, mixed> $data Table => rows.
	 * @return array<string, int> Rows written per table.
	 * @throws DatabaseException When a write fails (nothing is changed then).
	 */
	public function replace( array $data ): array {
		return $this->transaction(
			function () use ( $data ): array {
				$written = array();
				foreach ( self::TABLES as $table ) {
					if ( ! $this->exists( $table ) ) {
						continue;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a restore replaces the table.
					if ( false === $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i', $this->table( $table ) ) ) ) {
						throw new DatabaseException( esc_html( sprintf( 'Clearing %s failed: %s', $table, $this->db->last_error ) ) );
					}
					$rows              = is_array( $data[ $table ] ?? null ) ? $data[ $table ] : array();
					$written[ $table ] = $this->insert_many( $table, $rows );
				}

				return $written;
			}
		);
	}

	/**
	 * Insert rows in batches, keeping only the table's columns.
	 *
	 * @param string       $table Table.
	 * @param array<mixed> $rows  Rows.
	 * @throws DatabaseException When a write fails.
	 */
	private function insert_many( string $table, array $rows ): int {
		$columns = $this->columns( $table );
		$count   = 0;
		foreach ( array_chunk( $rows, 200 ) as $batch ) {
			$keys = array();
			foreach ( $batch as $row ) {
				if ( is_array( $row ) ) {
					$keys = array_unique( array_merge( $keys, array_intersect( array_keys( $row ), $columns ) ) );
				}
			}
			$keys = array_values( $keys );
			if ( array() === $keys ) {
				continue;
			}
			$placeholders = array();
			$values       = array( $this->table( $table ) );
			array_push( $values, ...$keys );
			foreach ( $batch as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$cells = array();
				foreach ( $keys as $key ) {
					$value = $row[ $key ] ?? null;
					if ( null === $value ) {
						$cells[] = 'NULL';
						continue;
					}
					$cells[]  = '%s';
					$values[] = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
				}
				$placeholders[] = '(' . implode( ',', $cells ) . ')';
				++$count;
			}
			$sql = 'INSERT INTO %i (' . implode( ',', array_fill( 0, count( $keys ), '%i' ) ) . ') VALUES ' . implode( ',', $placeholders );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- every value and name is a placeholder.
			if ( false === $this->db->query( (string) $this->db->prepare( $sql, ...$values ) ) ) {
				throw new DatabaseException( esc_html( sprintf( 'Restoring %s failed: %s', $table, $this->db->last_error ) ) );
			}
		}

		return $count;
	}

	/**
	 * Column names of a table.
	 *
	 * @param string $table Table.
	 * @return list<string>
	 */
	private function columns( string $table ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table's shape now.
		$columns = $this->db->get_col( $this->db->prepare( 'SHOW COLUMNS FROM %i', $this->table( $table ) ) );

		return array_map( 'strval', $columns );
	}

	/**
	 * Whether the table exists on this site.
	 *
	 * @param string $table Table.
	 */
	private function exists( string $table ): bool {
		$name = $this->table( $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema check.
		return $name === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $name ) ) );
	}
}
