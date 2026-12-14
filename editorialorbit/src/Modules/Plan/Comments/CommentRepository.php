<?php
/**
 * Storage for editorial comments (`eorb_comments`, data-model.md §3.10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Comments;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only place comment SQL is written. Deleting is soft (`deleted_at`, `deleted_by`): the row
 * stays for the approval record and the history (EO-WF-007 "removed from view").
 *
 * @phpstan-type ThreadFilters array{tag?: string|null, anchored?: bool|null, resolved?: bool|null}
 */
class CommentRepository extends Repository {

	/**
	 * Columns that may be written, with their `$wpdb` formats.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'object_type'  => '%s',
		'object_id'    => '%d',
		'task_id'      => '%d',
		'parent_id'    => '%d',
		'author_id'    => '%d',
		'author_label' => '%s',
		'body'         => '%s',
		'kind'         => '%s',
		'tag'          => '%s',
		'mentions'     => '%s',
		'anchor'       => '%s',
		'resolved_at'  => '%s',
		'resolved_by'  => '%d',
		'edited_at'    => '%s',
		'deleted_at'   => '%s',
		'deleted_by'   => '%d',
		'origin'       => '%s',
		'created_at'   => '%s',
	);

	/**
	 * One comment, deleted or not.
	 *
	 * @param int $id Comment ID.
	 */
	public function find( int $id ): ?Comment {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- primary key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'comments' ), $id ), ARRAY_A );

		return is_array( $row ) ? Comment::from_row( $row ) : null;
	}

	/**
	 * Insert a comment and return its ID. `created_at` defaults to now.
	 *
	 * @param array<string, string|int|null> $data Column => value (unknown columns ignored).
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $data ): int {
		$data = array_intersect_key( $data, self::COLUMNS ) + array( 'created_at' => $this->now() );
		$data = array_filter( $data, static fn( $value ): bool => null !== $value );

		$format = array();
		foreach ( array_keys( $data ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		return $this->insert_row( 'comments', $data, $format );
	}

	/**
	 * Update columns of a comment (null writes NULL).
	 *
	 * @param int                            $id      Comment ID.
	 * @param array<string, string|int|null> $changes Column => value.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $changes ): void {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		if ( array() === $changes ) {
			return;
		}

		$format = array();
		foreach ( array_keys( $changes ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'comments' ), $changes, array( 'id' => $id ), $format, array( '%d' ) );

		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of comment %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}

	/**
	 * The thread list query: top-level comments of an object, deleted ones left out unless they
	 * still have visible replies. Placeholders, in order: table, object type, object ID, table,
	 * tag filter on (0/1), tag, anchored (-1 any, 1 yes, 0 no), resolved (same).
	 */
	private const THREAD_WHERE = 'c.object_type = %s AND c.object_id = %d AND c.parent_id IS NULL'
		. ' AND ( c.deleted_at IS NULL OR EXISTS ( SELECT 1 FROM %i r WHERE r.parent_id = c.id AND r.deleted_at IS NULL ) )'
		. ' AND ( %d = 0 OR c.tag = %s )'
		. ' AND ( %d = -1 OR %d = ( c.anchor IS NOT NULL ) )'
		. ' AND ( %d = -1 OR %d = ( c.resolved_at IS NOT NULL ) )';

	/**
	 * Top-level comments of an object, oldest first. Deleted ones are left out unless they still
	 * have visible replies (then the thread keeps its place).
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param array  $filters     `tag`, `anchored`, `resolved` (null = any).
	 * @param int    $limit       Page size.
	 * @param int    $offset      Rows to skip.
	 * @phpstan-param ThreadFilters $filters
	 * @return list<Comment>
	 */
	public function threads( string $object_type, int $object_id, array $filters, int $limit, int $offset ): array {
		$args   = $this->thread_args( $object_type, $object_id, $filters );
		$args[] = max( 1, $limit );
		$args[] = max( 0, $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders listed on THREAD_WHERE.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT c.* FROM %i c WHERE ' . self::THREAD_WHERE . ' ORDER BY c.created_at ASC, c.id ASC LIMIT %d OFFSET %d', ...$args ), ARRAY_A );

		return self::to_comments( $rows );
	}

	/**
	 * How many threads threads() would list over all pages.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param array  $filters     As threads().
	 * @phpstan-param ThreadFilters $filters
	 */
	public function count_threads( string $object_type, int $object_id, array $filters ): int {
		$args = $this->thread_args( $object_type, $object_id, $filters );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders listed on THREAD_WHERE.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i c WHERE ' . self::THREAD_WHERE, ...$args ) );
	}

	/**
	 * Visible replies to the given top-level comments, oldest first.
	 *
	 * @param array<int, int> $parent_ids Top-level comment IDs.
	 * @return list<Comment>
	 */
	public function replies( array $parent_ids ): array {
		$parent_ids = array_values( array_filter( array_map( 'intval', $parent_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $parent_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE parent_id IN ($placeholders) AND deleted_at IS NULL ORDER BY created_at ASC, id ASC", $this->table( 'comments' ), ...$parent_ids ), ARRAY_A );

		return self::to_comments( $rows );
	}

	/**
	 * Visible comments (replies included) of an object.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 */
	public function count_visible( string $object_type, int $object_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- count read.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d AND deleted_at IS NULL', $this->table( 'comments' ), $object_type, $object_id ) );
	}

	/**
	 * Arguments for THREAD_WHERE (table name first, for the FROM).
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param array  $filters     Filters.
	 * @phpstan-param ThreadFilters $filters
	 * @return list<string|int>
	 */
	private function thread_args( string $object_type, int $object_id, array $filters ): array {
		$table = $this->table( 'comments' );
		$tri   = static fn( ?bool $value ): int => null === $value ? -1 : (int) $value;

		$anchored = $tri( $filters['anchored'] ?? null );
		$resolved = $tri( $filters['resolved'] ?? null );

		return array(
			$table,
			$object_type,
			$object_id,
			$table,
			isset( $filters['tag'] ) ? 1 : 0,
			(string) ( $filters['tag'] ?? '' ),
			$anchored,
			$anchored,
			$resolved,
			$resolved,
		);
	}

	/**
	 * Rows to comments.
	 *
	 * @param mixed $rows `get_results()` output.
	 * @return list<Comment>
	 */
	private static function to_comments( $rows ): array {
		$comments = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$comments[] = Comment::from_row( $row );
			}
		}

		return $comments;
	}
}
