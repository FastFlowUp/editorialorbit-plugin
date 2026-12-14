<?php
/**
 * Custom field values on tasks and campaigns (`eorb_field_values`).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for field values. `value` is the stored text (JSON for multi-select);
 * `value_index` is a short normalised copy for filtering (data-model.md §3.16). Since
 * EO-SET-019 (R890) only campaigns and tasks without a linked post keep rows here; a linked
 * task's values are custom fields on its post.
 */
class FieldValueRepository extends Repository {

	/**
	 * Most distinct values offered as filter options for a text field.
	 */
	public const DISTINCT_LIMIT = 100;

	/**
	 * Stored values of objects, by object ID then field ID.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int[]  $object_ids  Object IDs.
	 * @return array<int, array<int, string>>
	 */
	public function for_objects( string $object_type, array $object_ids ): array {
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $object_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $object_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read for one page of objects.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT object_id, field_id, value FROM %i WHERE object_type = %s AND object_id IN ($placeholders)",
				$this->table( 'field_values' ),
				$object_type,
				...$object_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['object_id'] ][ (int) $row['field_id'] ] = (string) ( $row['value'] ?? '' );
			}
		}

		return $out;
	}

	/**
	 * Write one value (insert or replace).
	 *
	 * @param int    $field_id    Field ID.
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param string $value       Stored text.
	 * @param string $index       Normalised copy for filtering.
	 * @param int    $user_id     Who wrote it.
	 * @throws DatabaseException When the write fails.
	 */
	public function put( int $field_id, string $object_type, int $object_id, string $value, string $index, int $user_id ): void {
		$sql = $this->db->prepare(
			'INSERT INTO %i (field_id, object_type, object_id, value, value_index, updated_by, updated_at) VALUES (%d, %s, %d, %s, %s, %d, %s)
				ON DUPLICATE KEY UPDATE value = VALUES(value), value_index = VALUES(value_index), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
			$this->table( 'field_values' ),
			$field_id,
			$object_type,
			$object_id,
			$value,
			mb_substr( $index, 0, 191 ),
			$user_id,
			$this->now()
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$result = is_string( $sql ) ? $this->db->query( $sql ) : false;
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Field value write failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Remove one value.
	 *
	 * @param int    $field_id    Field ID.
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 */
	public function remove( int $field_id, string $object_type, int $object_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$this->db->delete(
			$this->table( 'field_values' ),
			array(
				'field_id'    => $field_id,
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%d', '%s', '%d' )
		);
	}

	/**
	 * Remove every value of a field (the field was deleted).
	 *
	 * @param int $field_id Field ID.
	 */
	public function remove_field( int $field_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$this->db->delete( $this->table( 'field_values' ), array( 'field_id' => $field_id ), array( '%d' ) );
	}

	/**
	 * Remove every value of an object (a campaign was deleted).
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 */
	public function remove_object( string $object_type, int $object_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$this->db->delete(
			$this->table( 'field_values' ),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * How many objects have a value, by field ID.
	 *
	 * @return array<int, int>
	 */
	public function counts(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- settings screen only.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT field_id, COUNT(*) AS n FROM %i GROUP BY field_id', $this->table( 'field_values' ) ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['field_id'] ] = (int) $row['n'];
			}
		}

		return $out;
	}

	/**
	 * Distinct indexed values of a field, most used first (filter options for text fields).
	 *
	 * @param int $field_id Field ID.
	 * @return list<string>
	 */
	public function distinct( int $field_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- filter options.
		$values = $this->db->get_col(
			$this->db->prepare(
				"SELECT value_index FROM %i WHERE field_id = %d AND object_type = 'task' AND value_index IS NOT NULL AND value_index <> '' GROUP BY value_index ORDER BY COUNT(*) DESC, value_index ASC LIMIT %d",
				$this->table( 'field_values' ),
				$field_id,
				self::DISTINCT_LIMIT
			)
		);

		return array_values( array_map( 'strval', $values ) );
	}

	/**
	 * Objects whose value of a field matches any of the conditions.
	 *
	 * Conditions: `['equals' => string]` on `value_index`, `['contains' => string]` for one
	 * element of a JSON list, `['from' => ?, 'to' => ?, 'numeric' => bool]` for ranges.
	 *
	 * @param string                           $object_type `task` or `campaign`.
	 * @param int                              $field_id    Field ID.
	 * @param list<array<string, string|bool>> $conditions  Conditions, joined with OR.
	 * @return list<int>
	 */
	public function matching_ids( string $object_type, int $field_id, array $conditions ): array {
		$where = array();
		$args  = array();
		foreach ( $conditions as $condition ) {
			if ( isset( $condition['equals'] ) ) {
				$where[] = 'value_index = %s';
				$args[]  = (string) $condition['equals'];
			} elseif ( isset( $condition['contains'] ) ) {
				$where[] = 'value LIKE %s';
				$args[]  = '%' . $this->db->esc_like( (string) $condition['contains'] ) . '%';
			} elseif ( isset( $condition['from'] ) || isset( $condition['to'] ) ) {
				$column = empty( $condition['numeric'] ) ? 'value_index' : 'CAST(value_index AS DECIMAL(20,6))';
				$parts  = array();
				if ( isset( $condition['from'] ) ) {
					$parts[] = $column . ( empty( $condition['numeric'] ) ? ' >= %s' : ' >= %f' );
					$args[]  = empty( $condition['numeric'] ) ? (string) $condition['from'] : (float) $condition['from'];
				}
				if ( isset( $condition['to'] ) ) {
					$parts[] = $column . ( empty( $condition['numeric'] ) ? ' <= %s' : ' <= %f' );
					$args[]  = empty( $condition['numeric'] ) ? (string) $condition['to'] : (float) $condition['to'];
				}
				$where[] = '(' . implode( ' AND ', $parts ) . ')';
			}
		}
		if ( array() === $where ) {
			return array();
		}

		$sql = 'SELECT DISTINCT object_id FROM %i WHERE field_id = %d AND object_type = %s AND (' . implode( ' OR ', $where ) . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions are fixed fragments with placeholders.
		$ids = $this->db->get_col( $this->db->prepare( $sql, $this->table( 'field_values' ), $field_id, $object_type, ...$args ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Task rows whose task has a linked post (left to move to post meta, FieldValueMover),
	 * after a row ID, oldest first.
	 *
	 * @param int $after_id Last row ID handled.
	 * @param int $limit    Most rows.
	 * @return list<array{id: int, field_id: int, task_id: int, post_id: int, value: string}>
	 */
	public function linked_task_rows( int $after_id, int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- background job, one batch.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT v.id, v.field_id, v.object_id, v.value, t.post_id FROM %i v INNER JOIN %i t ON t.id = v.object_id
				WHERE v.object_type = 'task' AND t.post_id IS NOT NULL AND t.post_id > 0 AND v.id > %d ORDER BY v.id ASC LIMIT %d",
				$this->table( 'field_values' ),
				$this->table( 'tasks' ),
				$after_id,
				max( 1, $limit )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[] = array(
					'id'       => (int) $row['id'],
					'field_id' => (int) $row['field_id'],
					'task_id'  => (int) $row['object_id'],
					'post_id'  => (int) $row['post_id'],
					'value'    => (string) ( $row['value'] ?? '' ),
				);
			}
		}

		return $out;
	}

	/**
	 * How many task rows have a linked post, after a row ID.
	 *
	 * @param int $after_id Last row ID handled.
	 */
	public function count_linked_task_rows( int $after_id = 0 ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- background job and Site Health.
		return (int) $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i v INNER JOIN %i t ON t.id = v.object_id WHERE v.object_type = 'task' AND t.post_id IS NOT NULL AND t.post_id > 0 AND v.id > %d",
				$this->table( 'field_values' ),
				$this->table( 'tasks' ),
				$after_id
			)
		);
	}
}
