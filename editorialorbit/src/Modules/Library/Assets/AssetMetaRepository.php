<?php
/**
 * `eorb_assets_meta`: one row per attachment with Library and Storage state (data-model.md §3.17).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Assets;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the repository is the only place this table is read and written.

/**
 * Library owns this repository; Storage & CDN (which depends on Library) uses it for the offload
 * columns (M3 open question 1, R451). Rows are created on first write; a missing row reads as
 * the column defaults.
 *
 * @phpstan-type AssetRow array<string, string|int|null>
 */
class AssetMetaRepository extends Repository {

	/**
	 * Rights types (EO-LIB-005).
	 */
	public const RIGHTS = array( 'owned', 'licensed', 'cc', 'editorial', 'unknown' );

	/**
	 * Columns the media query filters read.
	 */
	private const QUERY_COLUMNS = array( 'archived_at', 'expires_on', 'missing_labels', 'rights_type' );

	/**
	 * Integer columns.
	 */
	private const INTS = array( 'attachment_id', 'local_present', 'attempts', 'archived_by', 'missing_labels', 'usage_count' );

	/**
	 * One row, or null.
	 *
	 * @param int $attachment_id Attachment.
	 * @return AssetRow|null
	 */
	public function find( int $attachment_id ): ?array {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE attachment_id = %d', $this->table( 'assets_meta' ), $attachment_id ), ARRAY_A );

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Rows for many attachments, keyed by attachment ID.
	 *
	 * @param array<int, int> $ids Attachments.
	 * @return array<int, AssetRow>
	 */
	public function find_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE attachment_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
				array_merge( array( $this->table( 'assets_meta' ) ), $ids )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$row                                  = self::hydrate( (array) $row );
			$out[ (int) $row['attachment_id'] ] = $row;
		}

		return $out;
	}

	/**
	 * Insert or update columns of one row.
	 *
	 * @param int                                  $attachment_id Attachment.
	 * @param array<string, string|int|float|null> $fields        Column => value.
	 */
	public function upsert( int $attachment_id, array $fields ): void {
		$fields['updated_at'] = $this->now();
		unset( $fields['attachment_id'] );

		$columns = array_keys( $fields );
		$values  = array_values( $fields );
		$holders = array();
		foreach ( $values as $value ) {
			$holders[] = null === $value ? 'NULL' : ( is_int( $value ) ? '%d' : '%s' );
		}
		$values = array_values( array_filter( $values, static fn( $value ): bool => null !== $value ) );

		$updates = implode( ', ', array_map( static fn( string $column ): string => "`$column` = VALUES(`$column`)", $columns ) );
		$sql     = 'INSERT INTO %i (attachment_id, `' . implode( '`, `', $columns ) . '`) VALUES (%d, ' . implode( ', ', $holders ) . ') ON DUPLICATE KEY UPDATE ' . $updates;

		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$this->db->query( (string) $this->db->prepare( $sql, array_merge( array( $this->table( 'assets_meta' ), $attachment_id ), $values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- column names come from our own code; values are placeholders.

		// Media queries filtered by these columns are cached by core under `posts` last_changed.
		if ( array() !== array_intersect( $columns, self::QUERY_COLUMNS ) ) {
			wp_cache_set_last_changed( 'posts' );
		}
	}

	/**
	 * Update a column on many rows that exist (creates none).
	 *
	 * @param array<int, int>                            $ids    Attachments.
	 * @param array<string, string|int|float|null> $fields Column => value.
	 */
	public function upsert_many( array $ids, array $fields ): void {
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$this->upsert( $id, $fields );
		}
	}

	/**
	 * Delete a row (attachment deleted).
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function delete( int $attachment_id ): void {
		$this->db->delete( $this->table( 'assets_meta' ), array( 'attachment_id' => $attachment_id ), array( '%d' ) );
	}

	/**
	 * Attachments sharing a hash, by hash (EO-LIB-006). Trashed attachments are left out.
	 *
	 * @param int $page     Page.
	 * @param int $per_page Groups per page.
	 * @return array{groups: array<string, list<int>>, total: int}
	 */
	public function duplicate_groups( int $page, int $per_page ): array {
		$meta  = $this->table( 'assets_meta' );
		$posts = $this->db->posts;
		$from  = "FROM %i m INNER JOIN %i p ON p.ID = m.attachment_id AND p.post_type = 'attachment' AND p.post_status <> 'trash' WHERE m.sha256 IS NOT NULL";

		$total  = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM (SELECT m.sha256 $from GROUP BY m.sha256 HAVING COUNT(*) > 1) d", $meta, $posts ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $from is a fixed string with placeholders.
		$hashes = $this->db->get_col( $this->db->prepare( "SELECT m.sha256 $from GROUP BY m.sha256 HAVING COUNT(*) > 1 ORDER BY MAX(m.attachment_id) DESC LIMIT %d OFFSET %d", $meta, $posts, $per_page, max( 0, ( $page - 1 ) * $per_page ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.

		$groups = array();
		foreach ( $hashes as $hash ) {
			$groups[ (string) $hash ] = $this->with_hash( (string) $hash );
		}

		return array(
			'groups' => $groups,
			'total'  => $total,
		);
	}

	/**
	 * Live attachments with a hash, oldest first.
	 *
	 * @param string $sha256  Hash.
	 * @param int    $exclude Attachment to leave out.
	 * @return list<int>
	 */
	public function with_hash( string $sha256, int $exclude = 0 ): array {
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT m.attachment_id FROM %i m INNER JOIN %i p ON p.ID = m.attachment_id AND p.post_type = 'attachment' AND p.post_status <> 'trash' WHERE m.sha256 = %s AND m.attachment_id <> %d ORDER BY m.attachment_id",
				$this->table( 'assets_meta' ),
				$this->db->posts,
				$sha256,
				$exclude
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Attachments without a hash after an ID (EO-LIB-006 batch).
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Batch size.
	 * @return list<int>
	 */
	public function unhashed_after( int $after_id, int $limit ): array {
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT p.ID FROM %i p LEFT JOIN %i m ON m.attachment_id = p.ID WHERE p.post_type = 'attachment' AND p.ID > %d AND m.sha256 IS NULL ORDER BY p.ID LIMIT %d",
				$this->db->posts,
				$this->table( 'assets_meta' ),
				$after_id,
				$limit
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Counts for the hashing banner: `{hashed, total}`.
	 *
	 * @return array{hashed: int, total: int}
	 */
	public function hash_progress(): array {
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT COUNT(*) AS total, SUM(m.sha256 IS NOT NULL) AS hashed FROM %i p LEFT JOIN %i m ON m.attachment_id = p.ID WHERE p.post_type = 'attachment'",
				$this->db->posts,
				$this->table( 'assets_meta' )
			),
			ARRAY_A
		);

		return array(
			'hashed' => (int) ( $row['hashed'] ?? 0 ),
			'total'  => (int) ( $row['total'] ?? 0 ),
		);
	}

	/**
	 * Assets whose rights expire between two dates and weren't notified yet (EO-LIB-005).
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return list<AssetRow>
	 */
	public function expiring_unnotified( string $from, string $to ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE expires_on IS NOT NULL AND expires_on BETWEEN %s AND %s AND expiry_notified_at IS NULL ORDER BY expires_on, attachment_id',
				$this->table( 'assets_meta' ),
				$from,
				$to
			),
			ARRAY_A
		);

		return array_map( static fn( $row ): array => self::hydrate( (array) $row ), (array) $rows );
	}

	/**
	 * Status shortcut counts: `{expiring, expired, archived}` (SCR-LIB-01).
	 *
	 * @param string $today       Today (Y-m-d, site time).
	 * @param string $expiring_to Last day of "expiring soon".
	 * @return array{expiring: int, expired: int, archived: int}
	 */
	public function status_counts( string $today, string $expiring_to ): array {
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT SUM(m.expires_on >= %s AND m.expires_on <= %s) AS expiring, SUM(m.expires_on < %s) AS expired, SUM(m.archived_at IS NOT NULL) AS archived FROM %i m INNER JOIN %i p ON p.ID = m.attachment_id AND p.post_type = 'attachment' AND p.post_status <> 'trash'",
				$today,
				$expiring_to,
				$today,
				$this->table( 'assets_meta' ),
				$this->db->posts
			),
			ARRAY_A
		);

		return array(
			'expiring' => (int) ( $row['expiring'] ?? 0 ),
			'expired'  => (int) ( $row['expired'] ?? 0 ),
			'archived' => (int) ( $row['archived'] ?? 0 ),
		);
	}

	/**
	 * SQL clauses that filter an attachment query by Library state (`posts_clauses`).
	 *
	 * @param array<string, mixed> $filter `archived` (exclude|only|any), `expiry` (expired|expiring|none), `missing_labels` (bool), `rights` (type), `today`, `expiring_to`.
	 * @return array{join: string, where: string}
	 */
	public function query_clauses( array $filter ): array {
		$alias = 'eorb_am';
		$join  = ' LEFT JOIN ' . esc_sql( $this->table( 'assets_meta' ) ) . " AS $alias ON $alias.attachment_id = {$this->db->posts}.ID";
		$where = '';

		$archived = $filter['archived'] ?? 'exclude';
		if ( 'only' === $archived ) {
			$where .= " AND $alias.archived_at IS NOT NULL";
		} elseif ( 'exclude' === $archived ) {
			$where .= " AND $alias.archived_at IS NULL";
		}

		$today = is_string( $filter['today'] ?? null ) ? $filter['today'] : gmdate( 'Y-m-d' );
		$to    = is_string( $filter['expiring_to'] ?? null ) ? $filter['expiring_to'] : $today;
		switch ( $filter['expiry'] ?? '' ) {
			case 'expired':
				$where .= $this->db->prepare( " AND $alias.expires_on < %s", $today ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed alias.
				break;
			case 'expiring':
				$where .= $this->db->prepare( " AND $alias.expires_on >= %s AND $alias.expires_on <= %s", $today, $to ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed alias.
				break;
			case 'none':
				$where .= " AND $alias.expires_on IS NULL";
				break;
		}

		if ( ! empty( $filter['missing_labels'] ) ) {
			$where .= " AND $alias.missing_labels = 1";
		}

		if ( is_string( $filter['rights'] ?? null ) && in_array( $filter['rights'], self::RIGHTS, true ) ) {
			$where .= $this->db->prepare( " AND $alias.rights_type = %s", $filter['rights'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed alias.
		}

		return array(
			'join'  => $join,
			'where' => $where,
		);
	}

	/**
	 * Usage report rows (EO-LIB-008): live attachments with their counters.
	 *
	 * @param array<string, mixed> $filter `unused_before` (UTC datetime), `folder_ids` (array<int, int>|null), `expired_before` (date|null), `orderby`, `order`, `after_id` (export cursor).
	 * @param int                  $limit  Rows.
	 * @param int                  $offset Offset.
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function usage_report( array $filter, int $limit, int $offset ): array {
		$meta   = $this->table( 'assets_meta' );
		$tr     = $this->db->term_relationships;
		$tt     = $this->db->term_taxonomy;
		$terms  = $this->db->terms;
		$where  = "p.post_type = 'attachment' AND p.post_status <> 'trash'";
		$params = array();

		if ( is_string( $filter['unused_before'] ?? null ) ) {
			$where   .= ' AND (m.last_used_at IS NULL OR m.last_used_at < %s)';
			$params[] = $filter['unused_before'];
		}
		if ( is_array( $filter['folder_ids'] ?? null ) ) {
			$folders = array_map( 'intval', $filter['folder_ids'] );
			$where  .= array() === $folders ? ' AND ft.term_id IS NULL' : ' AND ft.term_id IN (' . implode( ',', $folders ) . ')';
		}
		if ( is_string( $filter['expired_before'] ?? null ) ) {
			$where   .= ' AND m.expires_on < %s';
			$params[] = $filter['expired_before'];
		}
		if ( isset( $filter['after_id'] ) ) {
			$where   .= ' AND p.ID > %d';
			$params[] = (int) $filter['after_id'];
		}

		$columns = array(
			'use_count'    => 'use_count',
			'last_used_at' => 'm.last_used_at',
			'folder'       => 'folder',
			'rights'       => 'm.rights_type',
			'expires_on'   => 'm.expires_on',
			'title'        => 'p.post_title',
			'id'           => 'p.ID',
		);
		$orderby = $columns[ is_string( $filter['orderby'] ?? null ) ? $filter['orderby'] : 'id' ] ?? 'p.ID';
		$order   = 'asc' === strtolower( (string) ( $filter['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';
		if ( isset( $filter['after_id'] ) ) {
			$orderby = 'p.ID';
			$order   = 'ASC';
		}

		$from = "FROM {$this->db->posts} p LEFT JOIN %i m ON m.attachment_id = p.ID LEFT JOIN (SELECT tr.object_id, t.term_id, t.name FROM $tr tr INNER JOIN $tt tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'eorb_folder' INNER JOIN $terms t ON t.term_id = tt.term_id) ft ON ft.object_id = p.ID WHERE $where";

		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$total = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) $from", array_merge( array( $meta ), $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table names and fixed clauses; values are placeholders.
		$rows  = $this->db->get_results(
			$this->db->prepare(
				// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
				"SELECT p.ID AS attachment_id, p.post_title AS title, COALESCE(m.usage_count, 0) AS use_count, m.last_used_at, ft.name AS folder, ft.term_id AS folder_id, m.rights_type, m.expires_on $from ORDER BY $orderby $order, p.ID $order LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above; ORDER BY from an allow-list.
				array_merge( array( $meta ), $params, array( $limit, $offset ) )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$row   = (array) $row;
			$out[] = array(
				'attachment_id' => (int) $row['attachment_id'],
				'title'         => (string) $row['title'],
				'use_count'     => (int) $row['use_count'],
				'last_used_at'  => null === $row['last_used_at'] ? null : (string) $row['last_used_at'],
				'folder'        => null === $row['folder'] ? null : (string) $row['folder'],
				'folder_id'     => null === $row['folder_id'] ? 0 : (int) $row['folder_id'],
				'rights_type'   => null === $row['rights_type'] ? null : (string) $row['rights_type'],
				'expires_on'    => null === $row['expires_on'] ? null : (string) $row['expires_on'],
			);
		}

		return array(
			'rows'  => $out,
			'total' => $total,
		);
	}

	/**
	 * Attachment IDs by `_wp_attached_file` (CDN rewrite of content HTML).
	 *
	 * @param array<int, string> $files Uploads-relative paths.
	 * @return array<string, int>
	 */
	public function ids_by_attached_files( array $files ): array {
		$files = array_values( array_unique( array_filter( $files ) ) );
		if ( array() === $files ) {
			return array();
		}
		$rows = $this->db->get_results(
			$this->db->prepare(
				// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
				"SELECT post_id, meta_value FROM {$this->db->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (" . implode( ',', array_fill( 0, count( $files ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- core table; placeholders built above.
				$files
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['meta_value'] ] = (int) $row['post_id'];
		}

		return $out;
	}

	/**
	 * Offloaded attachments whose local copy was removed (R16, EO-STO-009).
	 */
	public function count_local_only(): int {
		return (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM %i WHERE offload_state = 'offloaded' AND local_present = 0", $this->table( 'assets_meta' ) ) );
	}

	/**
	 * Storage totals: `{attachments, offloaded, failed, local_only}`.
	 *
	 * @return array{attachments: int, offloaded: int, failed: int, local_only: int}
	 */
	public function storage_totals(): array {
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT COUNT(*) AS attachments, SUM(m.offload_state = 'offloaded') AS offloaded, SUM(m.offload_state = 'failed') AS failed, SUM(m.offload_state = 'offloaded' AND m.local_present = 0) AS local_only FROM %i p LEFT JOIN %i m ON m.attachment_id = p.ID WHERE p.post_type = 'attachment' AND p.post_status <> 'trash'",
				$this->db->posts,
				$this->table( 'assets_meta' )
			),
			ARRAY_A
		);

		return array(
			'attachments' => (int) ( $row['attachments'] ?? 0 ),
			'offloaded'   => (int) ( $row['offloaded'] ?? 0 ),
			'failed'      => (int) ( $row['failed'] ?? 0 ),
			'local_only'  => (int) ( $row['local_only'] ?? 0 ),
		);
	}

	/**
	 * Attachments to offload after an ID: no row, `none` or `failed` (EO-STO-006).
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Batch.
	 * @return list<int>
	 */
	public function offload_candidates_after( int $after_id, int $limit ): array {
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT p.ID FROM %i p LEFT JOIN %i m ON m.attachment_id = p.ID WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d AND (m.attachment_id IS NULL OR m.offload_state IN ('none','failed')) ORDER BY p.ID LIMIT %d",
				$this->db->posts,
				$this->table( 'assets_meta' ),
				$after_id,
				$limit
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Count of what the bulk job still has to do.
	 */
	public function count_offload_candidates(): int {
		return (int) $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i p LEFT JOIN %i m ON m.attachment_id = p.ID WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND (m.attachment_id IS NULL OR m.offload_state IN ('none','failed'))",
				$this->db->posts,
				$this->table( 'assets_meta' )
			)
		);
	}

	/**
	 * Local-only attachments after an ID (copy back).
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Batch.
	 * @return list<int>
	 */
	public function local_only_after( int $after_id, int $limit ): array {
		$ids = $this->db->get_col( $this->db->prepare( "SELECT attachment_id FROM %i WHERE offload_state = 'offloaded' AND local_present = 0 AND attachment_id > %d ORDER BY attachment_id LIMIT %d", $this->table( 'assets_meta' ), $after_id, $limit ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * Attachments in a state (e.g. `paused`, `queued`).
	 *
	 * @param string $state Offload state.
	 * @param int    $limit Rows.
	 * @return list<int>
	 */
	public function in_state( string $state, int $limit = 500 ): array {
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT attachment_id FROM %i WHERE offload_state = %s ORDER BY attachment_id LIMIT %d', $this->table( 'assets_meta' ), $state, $limit ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * Offload errors (EO-STO-008): failed after every retry.
	 *
	 * @param int $min_attempts Attempts that make it an error.
	 * @param int $limit        Rows.
	 * @param int $offset       Offset.
	 * @return array{rows: list<AssetRow>, total: int}
	 */
	public function errors( int $min_attempts, int $limit, int $offset ): array {
		$table = $this->table( 'assets_meta' );
		$total = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM %i WHERE offload_state = 'failed' AND attempts >= %d", $table, $min_attempts ) );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE offload_state = 'failed' AND attempts >= %d ORDER BY error_at DESC, attachment_id DESC LIMIT %d OFFSET %d", $table, $min_attempts, $limit, $offset ), ARRAY_A );

		return array(
			'rows'  => array_map( static fn( $row ): array => self::hydrate( (array) $row ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Errors not yet in a digest; marks them notified.
	 *
	 * @param int $min_attempts Attempts that make it an error.
	 * @return list<AssetRow>
	 */
	public function take_unnotified_errors( int $min_attempts ): array {
		$table = $this->table( 'assets_meta' );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE offload_state = 'failed' AND attempts >= %d AND error_notified_at IS NULL ORDER BY attachment_id", $table, $min_attempts ), ARRAY_A );
		$rows  = array_map( static fn( $row ): array => self::hydrate( (array) $row ), (array) $rows );
		if ( array() !== $rows ) {
			$ids = array_map( static fn( array $row ): int => (int) $row['attachment_id'], $rows );
			// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
			$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET error_notified_at = %s WHERE attachment_id IN (' . implode( ',', $ids ) . ')', $table, $this->now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.
		}

		return $rows;
	}

	/**
	 * Cast integer columns.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return AssetRow
	 */
	private static function hydrate( array $row ): array {
		$out = array();
		foreach ( $row as $key => $value ) {
			$out[ (string) $key ] = null === $value ? null : ( in_array( $key, self::INTS, true ) ? (int) $value : (string) $value );
		}

		return $out;
	}
}
// phpcs:enable
