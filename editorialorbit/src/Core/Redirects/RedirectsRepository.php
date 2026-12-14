<?php
/**
 * Reads and writes `eorb_redirects` (data-model.md "Redirects table", EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only place redirect SQL is written. Every write bumps the `eorb_redirects` cache
 * group's "last changed" time, so cached lookups are dropped, and refreshes the autoloaded
 * `eorb_redirects_state` option the front end reads before it queries anything: a site with no
 * redirects switched on never runs a redirect query.
 *
 * @phpstan-type RedirectRow array{id: int, source_path: string, source_hash: string, ignore_query: bool, ignore_slash: bool, target_type: string, target_url: string, target_post_id: int|null, target_hash: string, status_code: int, enabled: bool, origin: string, note: string, target_missing: bool, hits: int, last_hit_at: string|null, created_by: int, created_at: string, updated_at: string}
 */
final class RedirectsRepository extends Repository {

	public const CACHE_GROUP  = 'eorb_redirects';
	public const STATE_OPTION = 'eorb_redirects_state';

	/**
	 * How deep in batched work (imports) this request is: the state is refreshed once at the end.
	 *
	 * @var int
	 */
	private int $batching = 0;

	/**
	 * Whether a write happened while batching.
	 *
	 * @var bool
	 */
	private bool $state_stale = false;

	/**
	 * Table name.
	 */
	private function name(): string {
		return $this->table( 'redirects' );
	}

	/**
	 * One redirect by ID.
	 *
	 * @param int $id ID.
	 * @return RedirectRow|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin reads.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->name(), $id ), ARRAY_A );

		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * Several redirects by ID, in ID order.
	 *
	 * @param array<int, int> $ids IDs.
	 * @return list<RedirectRow>
	 */
	public function find_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table; placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE id IN ({$marks}) ORDER BY id", $this->name(), ...$ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.

		return array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The redirect with this source hash, switched on or not.
	 *
	 * @param string $hash `source_hash`.
	 * @return RedirectRow|null
	 */
	public function find_by_hash( string $hash ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE source_hash = %s', $this->name(), $hash ), ARRAY_A );

		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * Switched-on redirects whose source hash is one of these; cached per hash set until the
	 * next write. The front end's only query.
	 *
	 * @param array<int, string> $hashes Up to four hashes.
	 * @return list<RedirectRow>
	 */
	public function lookup( array $hashes ): array {
		$hashes = array_values( array_unique( $hashes ) );
		if ( array() === $hashes ) {
			return array();
		}
		$key    = 'lookup:' . md5( implode( ',', $hashes ) ) . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$cached = wp_cache_get( $key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- cached above; placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE enabled = 1 AND source_hash IN ({$marks})", $this->name(), ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$rows = array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() );

		wp_cache_set( $key, $rows, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return $rows;
	}

	/**
	 * A page of redirects for the list.
	 *
	 * @param array{search?: string, status?: string, type?: string, origin?: string} $filters  Filters.
	 * @param int                                                                     $page     Page, from 1.
	 * @param int                                                                     $per_page Rows per page.
	 * @param string                                                                  $orderby  `created_at`, `hits`, `last_hit_at` or `source`.
	 * @param string                                                                  $order    `asc` or `desc`.
	 * @return array{items: list<RedirectRow>, total: int}
	 */
	public function search( array $filters, int $page, int $per_page, string $orderby = 'created_at', string $order = 'desc' ): array {
		list( $where, $args ) = $this->where( $filters );

		switch ( $orderby ) {
			case 'hits':
				$column = 'hits';
				break;
			case 'last_hit_at':
				$column = 'last_hit_at';
				break;
			case 'source':
				$column = 'source_path';
				break;
			default:
				$column = 'created_at';
		}
		$direction = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';
		$offset    = max( 0, ( $page - 1 ) * $per_page );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table; WHERE built from fixed fragments and placeholders, ORDER BY from an allow-list.
		$total = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $this->name(), ...$args ) );
		$rows  = $this->db->get_results(
			$this->db->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY {$column} {$direction}, id {$direction} LIMIT %d OFFSET %d", $this->name(), ...array_merge( $args, array( $per_page, $offset ) ) ),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'items' => array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * The WHERE clause of a list.
	 *
	 * @param array{search?: string, status?: string, type?: string, origin?: string} $filters Filters.
	 * @return array{0: literal-string, 1: list<string|int>}
	 */
	private function where( array $filters ): array {
		$where = array( '1=1' );
		$args  = array();

		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $this->db->esc_like( $search ) . '%';
			$where[] = '(source_path LIKE %s OR target_url LIKE %s OR note LIKE %s)';
			array_push( $args, $like, $like, $like );
		}

		switch ( $filters['status'] ?? '' ) {
			case 'enabled':
				$where[] = 'enabled = 1';
				break;
			case 'disabled':
				$where[] = 'enabled = 0';
				break;
			case 'attention':
				$where[] = 'target_missing = 1';
				break;
		}

		$type = (int) ( $filters['type'] ?? 0 );
		if ( in_array( $type, Redirect::STATUS_CODES, true ) ) {
			$where[] = 'status_code = %d';
			$args[]  = $type;
		}

		$origin = (string) ( $filters['origin'] ?? '' );
		if ( 'auto' === $origin ) {
			$where[] = "origin = 'auto'";
		} elseif ( 'manual' === $origin ) {
			$where[] = "origin <> 'auto'";
		}

		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * Every redirect, in batches, for the CSV export and the CLI list.
	 *
	 * @param int $after_id Last ID of the previous batch.
	 * @param int $limit    Batch size.
	 * @return list<RedirectRow>
	 */
	public function batch( int $after_id, int $limit = 500 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, export.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id LIMIT %d', $this->name(), $after_id, $limit ), ARRAY_A );

		return array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Counts for the screen: all, switched on, needing attention.
	 *
	 * @return array{all: int, enabled: int, attention: int}
	 */
	public function counts(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT COUNT(*) AS total, COALESCE(SUM(enabled), 0) AS enabled, COALESCE(SUM(target_missing), 0) AS attention FROM %i', $this->name() ), ARRAY_A );

		return array(
			'all'       => (int) ( $row['total'] ?? 0 ),
			'enabled'   => (int) ( $row['enabled'] ?? 0 ),
			'attention' => (int) ( $row['attention'] ?? 0 ),
		);
	}

	/**
	 * Add a redirect.
	 *
	 * @param array<string, string|int|null> $data Columns.
	 * @return int The ID.
	 */
	public function insert( array $data ): int {
		$now  = $this->now();
		$data = array_merge(
			array(
				'created_at' => $now,
				'updated_at' => $now,
			),
			$data
		);
		$id   = $this->insert_row( 'redirects', $data );
		$this->changed();

		return $id;
	}

	/**
	 * Change a redirect.
	 *
	 * @param int                            $id   ID.
	 * @param array<string, string|int|null> $data Columns.
	 */
	public function update( int $id, array $data ): void {
		$data['updated_at'] = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$this->db->update( $this->name(), $data, array( 'id' => $id ) );
		$this->changed();
	}

	/**
	 * Delete redirects.
	 *
	 * @param array<int, int> $ids IDs.
	 * @return int Rows deleted.
	 */
	public function delete( array $ids ): int {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return 0;
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table; placeholders built above.
		$deleted = (int) $this->db->query( (string) $this->db->prepare( "DELETE FROM %i WHERE id IN ({$marks})", $this->name(), ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$this->changed();

		return $deleted;
	}

	/**
	 * Switch redirects on or off.
	 *
	 * @param array<int, int> $ids     IDs.
	 * @param bool            $enabled On or off.
	 * @return int Rows changed.
	 */
	public function set_enabled( array $ids, bool $enabled ): int {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return 0;
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table; placeholders built above.
		$changed = (int) $this->db->query( (string) $this->db->prepare( "UPDATE %i SET enabled = %d, updated_at = %s WHERE id IN ({$marks}) AND enabled <> %d", $this->name(), ...array_merge( array( $enabled ? 1 : 0, $this->now() ), $ids, array( $enabled ? 1 : 0 ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$this->changed();

		return $changed;
	}

	/**
	 * Count one use of a redirect. Not a cache-busting write: the hit count isn't part of a
	 * lookup.
	 *
	 * @param int $id ID.
	 */
	public function record_hit( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, one counter.
		$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET hits = hits + 1, last_hit_at = %s WHERE id = %d', $this->name(), $this->now(), $id ) );
	}

	/**
	 * Redirects whose address target is one of these keys (chains, EO-CORE-022).
	 *
	 * @param array<int, string> $hashes `target_hash` values.
	 * @return list<RedirectRow>
	 */
	public function pointing_at( array $hashes ): array {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table; placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE target_hash IN ({$marks}) LIMIT 1000", $this->name(), ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.

		return array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Redirects whose target is this post.
	 *
	 * @param int $post_id Post ID.
	 * @return list<RedirectRow>
	 */
	public function for_post( int $post_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE target_post_id = %d LIMIT 1000', $this->name(), $post_id ), ARRAY_A );

		return array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Flag (or clear) "Target not found" on every redirect to this post.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $missing Whether the post is gone.
	 * @return int Rows changed.
	 */
	public function flag_post_target( int $post_id, bool $missing ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$changed = (int) $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET target_missing = %d, updated_at = %s WHERE target_post_id = %d AND target_missing <> %d', $this->name(), $missing ? 1 : 0, $this->now(), $post_id, $missing ? 1 : 0 ) );
		if ( $changed > 0 ) {
			$this->changed();
		}

		return $changed;
	}

	/**
	 * Drop cached lookups and refresh the autoloaded state the front end reads first.
	 */
	public function changed(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );
		if ( $this->batching > 0 ) {
			$this->state_stale = true;
			return;
		}
		$this->refresh_state();
	}

	/**
	 * Run many writes (an import) and refresh the state once afterwards instead of after every
	 * row: a count of the table and an option write per row made a 5,000-row import slow.
	 * Cached lookups are still dropped after every write.
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public function deferring_state( callable $work ) {
		++$this->batching;
		try {
			return $work();
		} finally {
			--$this->batching;
			if ( 0 === $this->batching && $this->state_stale ) {
				$this->state_stale = false;
				$this->refresh_state();
			}
		}
	}

	/**
	 * Store how many redirects are switched on, in the autoloaded state the front end reads.
	 */
	private function refresh_state(): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the result is stored in an option.
		$enabled = (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled = 1', $this->name() ) );
		$state   = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) || ( $state['enabled'] ?? null ) !== $enabled ) {
			update_option( self::STATE_OPTION, array( 'enabled' => $enabled ), true );
		}
	}

	/**
	 * Whether any redirect is switched on (no query: the autoloaded state).
	 */
	public static function any_enabled(): bool {
		$state = get_option( self::STATE_OPTION );

		return is_array( $state ) && (int) ( $state['enabled'] ?? 0 ) > 0;
	}

	/**
	 * A database row as typed values.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return RedirectRow
	 */
	public static function row( array $row ): array {
		return array(
			'id'             => (int) $row['id'],
			'source_path'    => (string) $row['source_path'],
			'source_hash'    => (string) $row['source_hash'],
			'ignore_query'   => (bool) (int) $row['ignore_query'],
			'ignore_slash'   => (bool) (int) $row['ignore_slash'],
			'target_type'    => (string) $row['target_type'],
			'target_url'     => (string) $row['target_url'],
			'target_post_id' => null === $row['target_post_id'] ? null : (int) $row['target_post_id'],
			'target_hash'    => (string) $row['target_hash'],
			'status_code'    => (int) $row['status_code'],
			'enabled'        => (bool) (int) $row['enabled'],
			'origin'         => (string) $row['origin'],
			'note'           => (string) $row['note'],
			'target_missing' => (bool) (int) $row['target_missing'],
			'hits'           => (int) $row['hits'],
			'last_hit_at'    => null === $row['last_hit_at'] ? null : (string) $row['last_hit_at'],
			'created_by'     => (int) $row['created_by'],
			'created_at'     => (string) $row['created_at'],
			'updated_at'     => (string) $row['updated_at'],
		);
	}
}
