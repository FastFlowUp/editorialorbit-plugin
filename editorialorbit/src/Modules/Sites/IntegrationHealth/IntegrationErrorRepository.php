<?php
/**
 * SQL for `eorb_integration_errors` (EO-HUB-015).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\IntegrationHealth;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * `group_key = sha1(code|site_id|target_id)`: a repeat of an open error adds to `occurrences`;
 * a repeat of a resolved one reopens it (data-model.md §3.39). The table is the free plugin's.
 *
 * @phpstan-type ErrorRow array{id: int, code: string, site_id: int|null, task_id: int|null, target_id: int|null, group_key: string, message: string, detail: array<string, mixed>, occurrences: int, first_at: string, last_at: string, resolved_at: string|null, resolved_by: int|null, note: string|null}
 * @phpstan-type ErrorFilters array{status?: string, site_id?: int, code?: string, from?: string, to?: string, page?: int, per_page?: int}
 */
class IntegrationErrorRepository extends Repository {

	/**
	 * The group key.
	 *
	 * @param string   $code      Code.
	 * @param int|null $site_id   Site.
	 * @param int|null $target_id Target.
	 */
	public static function group_key( string $code, ?int $site_id, ?int $target_id ): string {
		return sha1( $code . '|' . (int) $site_id . '|' . (int) $target_id );
	}

	/**
	 * Record an occurrence: insert, add to the open row, or reopen the resolved one.
	 *
	 * @param string               $code      Code.
	 * @param int|null             $site_id   Site.
	 * @param int|null             $task_id   Task.
	 * @param int|null             $target_id Target.
	 * @param string               $message   Plain message.
	 * @param array<string, mixed> $detail    Technical detail (no secrets).
	 * @return int The row ID.
	 */
	public function record( string $code, ?int $site_id, ?int $task_id, ?int $target_id, string $message, array $detail ): int {
		$key   = self::group_key( $code, $site_id, $target_id );
		$now   = $this->now();
		$table = $this->table( 'integration_errors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT id, resolved_at FROM %i WHERE group_key = %s ORDER BY id DESC LIMIT 1', $table, $key ), ARRAY_A );

		if ( is_array( $row ) ) {
			$id = (int) $row['id'];
			if ( null === $row['resolved_at'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
				$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET occurrences = occurrences + 1, last_at = %s, message = %s, detail = %s, task_id = COALESCE(NULLIF(%d, 0), task_id) WHERE id = %d', $table, $now, $message, Json::encode( $detail ), (int) $task_id, $id ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
				$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET occurrences = 1, first_at = %s, last_at = %s, message = %s, detail = %s, resolved_at = NULL, resolved_by = NULL, note = NULL WHERE id = %d', $table, $now, $now, $message, Json::encode( $detail ), $id ) );
			}

			return $id;
		}

		return $this->insert_row(
			'integration_errors',
			array(
				'code'        => substr( $code, 0, 64 ),
				'site_id'     => $site_id,
				'task_id'     => $task_id,
				'target_id'   => $target_id,
				'group_key'   => $key,
				'message'     => $message,
				'detail'      => Json::encode( $detail ),
				'occurrences' => 1,
				'first_at'    => $now,
				'last_at'     => $now,
			)
		);
	}

	/**
	 * One row.
	 *
	 * @param int $id ID.
	 * @return ErrorRow|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'integration_errors' ), $id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Mark resolved.
	 *
	 * @param int         $id      Row.
	 * @param int         $user_id Who (0 = it cleared itself).
	 * @param string|null $note    Note.
	 */
	public function resolve( int $id, int $user_id, ?string $note ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET resolved_at = %s, resolved_by = %d, note = %s WHERE id = %d', $this->table( 'integration_errors' ), $this->now(), $user_id, $note, $id ) );
	}

	/**
	 * Resolve the open rows of some codes for a site or target ("Problems clear themselves when
	 * the next update works", SCR-HUB-04).
	 *
	 * @param array    $codes     Codes.
	 * @phpstan-param list<string> $codes
	 * @param int|null $site_id   Site.
	 * @param int|null $target_id Target (null: every target of the site).
	 * @param bool     $site_only Only the site's own rows, the ones without a target (R744).
	 * @return int How many.
	 */
	public function resolve_open( array $codes, ?int $site_id, ?int $target_id = null, bool $site_only = false ): int {
		$resolved = 0;
		foreach ( $this->list_rows( array( 'status' => 'open' ), 500 ) as $row ) {
			if ( ! in_array( $row['code'], $codes, true ) || $row['site_id'] !== $site_id ) {
				continue;
			}
			if ( null !== $target_id && $row['target_id'] !== $target_id ) {
				continue;
			}
			if ( $site_only && null !== $row['target_id'] ) {
				continue;
			}
			$this->resolve( $row['id'], 0, null );
			++$resolved;
		}

		return $resolved;
	}

	/**
	 * A page of rows, newest first.
	 *
	 * @param array $filters Filters.
	 * @param int   $limit   Hard cap when no paging is given.
	 * @phpstan-param ErrorFilters $filters
	 * @return list<ErrorRow>
	 */
	public function list_rows( array $filters, int $limit = 0 ): array {
		[ $where, $args ] = $this->where( $filters );
		$per_page         = $limit > 0 ? $limit : max( 1, min( 100, (int) ( $filters['per_page'] ?? 50 ) ) );
		$offset           = $limit > 0 ? 0 : ( max( 1, (int) ( $filters['page'] ?? 1 ) ) - 1 ) * $per_page;
		$args[]           = $per_page;
		$args[]           = $offset;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- repository; placeholders only.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE ' . $where . ' ORDER BY last_at DESC, id DESC LIMIT %d OFFSET %d', ...$args ), ARRAY_A ); // @phpstan-ignore argument.type

		return array_values( array_map( array( self::class, 'shape' ), $rows ?? array() ) );
	}

	/**
	 * How many rows match.
	 *
	 * @param array $filters Filters.
	 * @phpstan-param ErrorFilters $filters
	 */
	public function count_rows( array $filters ): int {
		[ $where, $args ] = $this->where( $filters );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- repository; placeholders only.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $where, ...$args ) ); // @phpstan-ignore argument.type
	}

	/**
	 * Open rows, by site.
	 *
	 * @return array<int, int> Site ID => open count.
	 */
	public function open_by_site(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$rows   = $this->db->get_results( $this->db->prepare( 'SELECT site_id, COUNT(*) AS n FROM %i WHERE resolved_at IS NULL GROUP BY site_id', $this->table( 'integration_errors' ) ), ARRAY_A );
		$counts = array();
		foreach ( $rows ?? array() as $row ) {
			$counts[ (int) $row['site_id'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * WHERE clause and its arguments (the table first).
	 *
	 * @param array $filters Filters.
	 * @phpstan-param ErrorFilters $filters
	 * @return array{0: string, 1: list<string|int>}
	 */
	private function where( array $filters ): array {
		$where = array( 'resolved' === ( $filters['status'] ?? 'open' ) ? 'resolved_at IS NOT NULL' : ( 'all' === ( $filters['status'] ?? '' ) ? '1=1' : 'resolved_at IS NULL' ) );
		$args  = array( $this->table( 'integration_errors' ) );
		if ( ! empty( $filters['site_id'] ) ) {
			$where[] = 'site_id = %d';
			$args[]  = (int) $filters['site_id'];
		}
		if ( ! empty( $filters['code'] ) ) {
			$where[] = 'code = %s';
			$args[]  = (string) $filters['code'];
		}
		if ( ! empty( $filters['from'] ) ) {
			$where[] = 'last_at >= %s';
			$args[]  = (string) $filters['from'];
		}
		if ( ! empty( $filters['to'] ) ) {
			$where[] = 'first_at <= %s';
			$args[]  = (string) $filters['to'];
		}

		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * Typed row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return ErrorRow
	 */
	private static function shape( array $row ): array {
		$detail = Json::decode_or( is_string( $row['detail'] ?? null ) ? $row['detail'] : null, array() );
		$int    = static fn( string $key ): ?int => isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : null;

		return array(
			'id'          => (int) $row['id'],
			'code'        => (string) $row['code'],
			'site_id'     => $int( 'site_id' ),
			'task_id'     => $int( 'task_id' ),
			'target_id'   => $int( 'target_id' ),
			'group_key'   => (string) $row['group_key'],
			'message'     => (string) $row['message'],
			'detail'      => is_array( $detail ) ? $detail : array(),
			'occurrences' => (int) $row['occurrences'],
			'first_at'    => (string) $row['first_at'],
			'last_at'     => (string) $row['last_at'],
			'resolved_at' => isset( $row['resolved_at'] ) ? (string) $row['resolved_at'] : null,
			'resolved_by' => $int( 'resolved_by' ),
			'note'        => isset( $row['note'] ) ? (string) $row['note'] : null,
		);
	}
}
