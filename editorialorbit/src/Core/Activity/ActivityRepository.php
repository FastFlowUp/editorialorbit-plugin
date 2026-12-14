<?php
/**
 * Reads and appends rows of `eorb_activity`. There is no update path (EO-CORE-007); the only
 * delete is the retention clean-up of old entries (R137, `eorb_activity_prune`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for the activity log (data-model.md §3.11).
 *
 * @phpstan-type ActivityRow array{id: int, object_type: string, object_id: int, task_id: int|null, campaign_id: int|null, workflow_id: int|null, action: string, actor_id: int, actor_label: string|null, source: string, before_value: string|null, after_value: string|null, meta: string|null, source_event_id: string|null, created_at: string}
 */
class ActivityRepository extends Repository {

	/**
	 * Append one entry. Values for `before_value`, `after_value` and `meta` are already JSON.
	 *
	 * @param array<string, string|int|null> $row Column => value.
	 * @return int The new row ID.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $row ): int {
		$columns = array(
			'object_type'     => '%s',
			'object_id'       => '%d',
			'task_id'         => '%d',
			'campaign_id'     => '%d',
			'workflow_id'     => '%d',
			'action'          => '%s',
			'actor_id'        => '%d',
			'actor_label'     => '%s',
			'source'          => '%s',
			'before_value'    => '%s',
			'after_value'     => '%s',
			'meta'            => '%s',
			'source_event_id' => '%s',
			'created_at'      => '%s',
		);

		$data   = array();
		$format = array();
		foreach ( $columns as $column => $type ) {
			if ( ! array_key_exists( $column, $row ) || null === $row[ $column ] ) {
				continue; // NULL columns are left to their default (NULL).
			}
			$data[ $column ] = $row[ $column ];
			$format[]        = $type;
		}

		return $this->insert_row( 'activity', $data, $format );
	}

	/**
	 * Delete one batch of entries written before a time (retention clean-up, R137).
	 *
	 * @param string $before UTC datetime; entries with `created_at` before it go.
	 * @param int    $limit  Rows per batch.
	 * @return int Rows deleted.
	 */
	public function delete_older_than( string $before, int $limit ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batch delete; nothing to cache.
		$deleted = $this->db->query(
			(string) $this->db->prepare(
				'DELETE FROM %i WHERE created_at < %s ORDER BY id LIMIT %d',
				$this->table( 'activity' ),
				$before,
				$limit
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * The entry already written for an outside event (imports, connected sites), if any.
	 *
	 * @param string $source_event_id Event ID.
	 */
	public function find_id_by_source_event( string $source_event_id ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique-key lookup before an insert.
		$id = $this->db->get_var(
			$this->db->prepare( 'SELECT id FROM %i WHERE source_event_id = %s', $this->table( 'activity' ), $source_event_id )
		);

		return null === $id ? null : (int) $id;
	}

	/**
	 * One page of an object's entries, newest first.
	 *
	 * A task's history is every entry carrying its `task_id` (comments, steps, content…), a
	 * campaign's every entry carrying its `campaign_id`; other objects match on type and ID.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param int    $page        Page, from 1.
	 * @param int    $per_page    Entries per page.
	 * @return list<ActivityRow>
	 */
	public function for_object( string $object_type, int $object_id, int $page, int $per_page ): array {
		$table  = $this->table( 'activity' );
		$offset = max( 0, ( $page - 1 ) * $per_page );

		switch ( $object_type ) {
			case 'task':
				$sql = $this->db->prepare(
					'SELECT * FROM %i WHERE task_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
					$table,
					$object_id,
					$per_page,
					$offset
				);
				break;
			case 'campaign':
				$sql = $this->db->prepare(
					'SELECT * FROM %i WHERE campaign_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
					$table,
					$object_id,
					$per_page,
					$offset
				);
				break;
			default:
				$sql = $this->db->prepare(
					'SELECT * FROM %i WHERE object_type = %s AND object_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
					$table,
					$object_type,
					$object_id,
					$per_page,
					$offset
				);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; history must be fresh.
		$rows = $this->db->get_results( (string) $sql, ARRAY_A );

		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * How many entries an object has (same scope as for_object()).
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 */
	public function count_for_object( string $object_type, int $object_id ): int {
		$table = $this->table( 'activity' );

		switch ( $object_type ) {
			case 'task':
				$sql = $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE task_id = %d', $table, $object_id );
				break;
			case 'campaign':
				$sql = $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE campaign_id = %d', $table, $object_id );
				break;
			default:
				$sql = $this->db->prepare(
					'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d',
					$table,
					$object_type,
					$object_id
				);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return (int) $this->db->get_var( (string) $sql );
	}

	/**
	 * The task an editor document belongs to (`eorb_contents.task_id`), for `content` history.
	 *
	 * @param int $content_id Content ID.
	 */
	public function content_task_id( int $content_id ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row lookup for a permission check.
		$task_id = $this->db->get_var(
			$this->db->prepare( 'SELECT task_id FROM %i WHERE id = %d', $this->table( 'contents' ), $content_id )
		);

		return null === $task_id ? null : (int) $task_id;
	}

	/**
	 * The newest entry of an object with one of some actions (e.g. who last set a featured image).
	 *
	 * @param string   $object_type Object type.
	 * @param int      $object_id   Object ID.
	 * @param string[] $actions     Actions (at least one).
	 * @return ActivityRow|null
	 */
	public function latest_of( string $object_type, int $object_id, array $actions ): ?array {
		if ( array() === $actions ) {
			return null;
		}

		$sql = 'SELECT * FROM %i WHERE object_type = %s AND object_id = %d AND action IN (' . implode( ', ', array_fill( 0, count( $actions ), '%s' ) ) . ') ORDER BY created_at DESC, id DESC LIMIT 1';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; history must be fresh.
		$row = $this->db->get_row( (string) $this->db->prepare( $sql, $this->table( 'activity' ), $object_type, $object_id, ...$actions ), ARRAY_A );

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Whether a template row exists (deleted ones too, so their history stays readable).
	 *
	 * @param int $template_id Template ID.
	 */
	public function template_exists( int $template_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row lookup for a permission check.
		$id = $this->db->get_var(
			$this->db->prepare( 'SELECT id FROM %i WHERE id = %d', $this->table( 'templates' ), $template_id )
		);

		return null !== $id;
	}

	/**
	 * Cast a database row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return ActivityRow
	 */
	private static function hydrate( array $row ): array {
		$nullable_int    = static fn( $value ): ?int => null === $value ? null : (int) $value;
		$nullable_string = static fn( $value ): ?string => null === $value ? null : (string) $value;

		return array(
			'id'              => (int) $row['id'],
			'object_type'     => (string) $row['object_type'],
			'object_id'       => (int) $row['object_id'],
			'task_id'         => $nullable_int( $row['task_id'] ?? null ),
			'campaign_id'     => $nullable_int( $row['campaign_id'] ?? null ),
			'workflow_id'     => $nullable_int( $row['workflow_id'] ?? null ),
			'action'          => (string) $row['action'],
			'actor_id'        => (int) $row['actor_id'],
			'actor_label'     => $nullable_string( $row['actor_label'] ?? null ),
			'source'          => (string) $row['source'],
			'before_value'    => $nullable_string( $row['before_value'] ?? null ),
			'after_value'     => $nullable_string( $row['after_value'] ?? null ),
			'meta'            => $nullable_string( $row['meta'] ?? null ),
			'source_event_id' => $nullable_string( $row['source_event_id'] ?? null ),
			'created_at'      => (string) $row['created_at'],
		);
	}
}
