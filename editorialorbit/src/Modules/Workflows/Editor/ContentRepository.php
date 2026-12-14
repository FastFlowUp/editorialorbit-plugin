<?php
/**
 * Storage for editor content (`eorb_contents`, data-model.md §3.29).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only place content SQL is written. One row per task (`UNIQUE task_id`). Saves are
 * optimistic: save() writes only when the stored `version` is still the expected one and
 * raises it by one in the same statement, so two editors can't overwrite each other silently.
 */
class ContentRepository extends Repository {

	/**
	 * Columns that may be written, with their `$wpdb` formats.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'task_id'                => '%d',
		'post_id'                => '%d',
		'doc'                    => '%s',
		'schema_version'         => '%d',
		'version'                => '%d',
		'content_hash'           => '%s',
		'seo'                    => '%s',
		'analysis'               => '%s',
		'featured_image_id'      => '%d',
		'featured_image_alt'     => '%s',
		'featured_image_caption' => '%s',
		'featured_image_source'  => '%s',
		'word_count'             => '%d',
		'open_suggestions'       => '%d',
		'sync_state'             => '%s',
		'sync_error'             => '%s',
		'synced_at'              => '%s',
		'synced_hash'            => '%s',
		'detached_at'            => '%s',
		'detached_by'            => '%d',
		'detach_reason'          => '%s',
		'editing_user_id'        => '%d',
		'editing_at'             => '%s',
		'locale'                 => '%s',
		'translation_group'      => '%d',
		'hold_sync'              => '%d',
		'updated_by'             => '%d',
		'created_at'             => '%s',
		'updated_at'             => '%s',
	);

	/**
	 * The content of a task.
	 *
	 * @param int $task_id Task ID.
	 */
	public function find_by_task( int $task_id ): ?Content {
		if ( $task_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read; content changes on every save.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d', $this->table( 'contents' ), $task_id ), ARRAY_A );

		return is_array( $row ) ? Content::from_row( $row ) : null;
	}

	/**
	 * Tasks whose content is in a sync state and not detached (`wp editorialorbit content sync
	 * --all-errors`), oldest task first.
	 *
	 * @param string $state `ok`, `pending` or `error`.
	 * @param int    $limit Most IDs returned.
	 * @return list<int>
	 */
	public function task_ids_in_sync_state( string $state, int $limit = 1000 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed (sync_state) maintenance read.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT task_id FROM %i WHERE sync_state = %s AND detached_at IS NULL ORDER BY task_id LIMIT %d', $this->table( 'contents' ), $state, max( 1, $limit ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * One content row.
	 *
	 * @param int $id Content ID.
	 */
	public function find( int $id ): ?Content {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- primary key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'contents' ), $id ), ARRAY_A );

		return is_array( $row ) ? Content::from_row( $row ) : null;
	}

	/**
	 * Create the row of a task unless it exists (a concurrent create is ignored), and return it.
	 *
	 * @param array<string, string|int|null> $data Column => value; `task_id` required.
	 * @throws DatabaseException When the row can't be written or read back.
	 */
	public function create( array $data ): Content {
		$task_id = (int) ( $data['task_id'] ?? 0 );
		$now     = $this->now();
		$data    = array_intersect_key( $data, self::COLUMNS ) + array(
			'created_at' => $now,
			'updated_at' => $now,
		);
		$data    = array_filter( $data, static fn( $value ): bool => null !== $value );

		$columns      = array();
		$placeholders = array();
		$values       = array( $this->table( 'contents' ) );
		foreach ( $data as $column => $value ) {
			$columns[]      = $column;
			$placeholders[] = self::COLUMNS[ $column ];
			$values[]       = $value;
		}

		$sql = 'INSERT IGNORE INTO %i (' . implode( ', ', array_map( static fn( string $column ): string => '`' . $column . '`', $columns ) ) . ') VALUES (' . implode( ', ', $placeholders ) . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- column names come from COLUMNS; values are placeholders.
		$result = $this->db->query( (string) $this->db->prepare( $sql, ...$values ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Insert into contents failed: %s', $this->db->last_error ) ) );
		}

		$content = $this->find_by_task( $task_id );
		if ( null === $content ) {
			throw new DatabaseException( esc_html( sprintf( 'Content of task %d could not be read back.', $task_id ) ) );
		}

		return $content;
	}

	/**
	 * Save new content when the stored version is still `$expected_version`, raising the
	 * version by one. Returns false when someone else saved first.
	 *
	 * @param int                            $id               Content ID.
	 * @param int                            $expected_version Version the editor started from.
	 * @param array<string, string|int|null> $changes          Column => value (`version` is set here).
	 * @throws DatabaseException When the update fails.
	 */
	public function save( int $id, int $expected_version, array $changes ): bool {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		unset( $changes['version'] );
		$changes['updated_at'] = $changes['updated_at'] ?? $this->now();

		$sets   = array();
		$values = array( $this->table( 'contents' ) );
		foreach ( $changes as $column => $value ) {
			if ( null === $value ) {
				$sets[] = '`' . $column . '` = NULL';
				continue;
			}
			$sets[]   = '`' . $column . '` = ' . self::COLUMNS[ $column ];
			$values[] = $value;
		}
		$sets[]   = '`version` = `version` + 1';
		$values[] = $id;
		$values[] = $expected_version;

		$sql = 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d AND version = %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- column names come from COLUMNS; values are placeholders.
		$result = $this->db->query( (string) $this->db->prepare( $sql, ...$values ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Save of content %d failed: %s', $id, $this->db->last_error ) ) );
		}

		return 1 === (int) $result;
	}

	/**
	 * Write the soft edit lock (`editing_*`, EO-WF-024) for a user in one statement: only when
	 * nobody holds it, the user already holds it, or the last heartbeat is older than
	 * `$stale_before`; `$force` (take over) writes it whoever holds it. Neither `version` nor
	 * `updated_at` changes. Read the row back to see who holds the lock.
	 *
	 * @param int    $id           Content ID.
	 * @param int    $user_id      User.
	 * @param string $now          Heartbeat time (UTC database date).
	 * @param string $stale_before Heartbeats before this have expired (UTC database date).
	 * @param bool   $force        Take the lock from whoever holds it.
	 * @throws DatabaseException When the update fails.
	 */
	public function claim_lock( int $id, int $user_id, string $now, string $stale_before, bool $force ): void {
		$table = $this->table( 'contents' );
		if ( $force ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row lock write.
			$result = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET editing_user_id = %d, editing_at = %s WHERE id = %d', $table, $user_id, $now, $id ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row conditional lock write.
			$result = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET editing_user_id = %d, editing_at = %s WHERE id = %d AND ( editing_user_id IS NULL OR editing_user_id = %d OR editing_at IS NULL OR editing_at < %s )', $table, $user_id, $now, $id, $user_id, $stale_before ) );
		}
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Edit lock of content %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}

	/**
	 * Clear the soft edit lock if this user holds it.
	 *
	 * @param int $id      Content ID.
	 * @param int $user_id User.
	 * @return bool Whether a lock was cleared.
	 * @throws DatabaseException When the update fails.
	 */
	public function release_lock( int $id, int $user_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row conditional lock write.
		$result = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET editing_user_id = NULL, editing_at = NULL WHERE id = %d AND editing_user_id = %d', $this->table( 'contents' ), $id, $user_id ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Edit lock release of content %d failed: %s', $id, $this->db->last_error ) ) );
		}

		return (int) $result > 0;
	}

	/**
	 * Update columns that don't change the content (sync state, post ID). Null writes NULL.
	 *
	 * @param int                            $id      Content ID.
	 * @param array<string, string|int|null> $changes Column => value.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $changes ): void {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		unset( $changes['version'] );
		if ( array() === $changes ) {
			return;
		}

		$format = array();
		foreach ( array_keys( $changes ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'contents' ), $changes, array( 'id' => $id ), $format, array( '%d' ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of content %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}
}
