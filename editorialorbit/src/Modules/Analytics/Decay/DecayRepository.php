<?php
/**
 * `eorb_content_decay` and the stored-metric sums the losing-traffic scan reads
 * (analytics.md §11, EO-ANA-024, EO-ANA-025).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Decay;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Reads only `eorb_metrics_daily` and `eorb_metrics_dims` (no Google request, TC-ANA-024j).
 * Statuses: `open`, `seasonal`, `dismissed`, `refresh_planned`, `recovered`.
 *
 * @phpstan-type DecayRow array{id: int, post_id: int, task_id: int|null, status: string, flagged_on: string, window_days: int, clicks_before: int, clicks_now: int, views_before: int, views_now: int, position_before: float|null, position_now: float|null, change_pct: float, seasonal: bool, queries: list<array<string, mixed>>, recovered_streak: int, refresh_task_id: int|null, dismissed_by: int|null, dismissed_until: string|null, dismiss_reason: string|null, detected_at: string, last_scan_at: string, updated_at: string}
 */
class DecayRepository extends Repository {

	public const STATUSES = array( 'open', 'seasonal', 'dismissed', 'refresh_planned', 'recovered' );

	/**
	 * Posts with metrics in a date span, published on or before a cutoff, after an ID.
	 *
	 * @param string $from   First day.
	 * @param string $to     Last day.
	 * @param string $cutoff Latest `post_date` (local) a post may have.
	 * @param int    $after  Last post ID seen.
	 * @param int    $limit  Batch size.
	 * @return list<int>
	 */
	public function candidates( string $from, string $to, string $cutoff, int $after, int $limit = 500 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT DISTINCT m.post_id FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.post_id > %d AND m.metric_date BETWEEN %s AND %s AND p.post_status = 'publish' AND p.post_date <= %s ORDER BY m.post_id ASC LIMIT %d",
				$this->table( 'metrics_daily' ),
				$this->db->posts,
				$after,
				$from,
				$to,
				$cutoff,
				$limit
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Clicks, page views and position sums per post over named windows (analytics.md §11.4).
	 *
	 * @param array<int, int>                            $ids     Posts.
	 * @param array<string, array{0: string, 1: string}> $windows Name => [from, to].
	 * @return array<int, array<string, float>> Post => `{name}_clicks`, `{name}_views`, `{name}_impressions`, `{name}_weight`, `{name}_days`.
	 */
	public function window_sums( array $ids, array $windows ): array {
		if ( array() === $ids || array() === $windows ) {
			return array();
		}
		$cols = array();
		$args = array();
		$min  = null;
		$max  = null;
		foreach ( $windows as $name => [ $from, $to ] ) {
			$name   = preg_replace( '/[^a-z_]/', '', (string) $name );
			$cols[] = "SUM(CASE WHEN source = 'gsc' AND metric_date BETWEEN %s AND %s THEN clicks ELSE 0 END) AS {$name}_clicks";
			$cols[] = "SUM(CASE WHEN source = 'ga4' AND metric_date BETWEEN %s AND %s THEN pageviews ELSE 0 END) AS {$name}_views";
			$cols[] = "SUM(CASE WHEN source = 'gsc' AND metric_date BETWEEN %s AND %s THEN impressions ELSE 0 END) AS {$name}_impressions";
			$cols[] = "SUM(CASE WHEN source = 'gsc' AND metric_date BETWEEN %s AND %s THEN position_weight ELSE 0 END) AS {$name}_weight";
			$cols[] = "COUNT(DISTINCT CASE WHEN metric_date BETWEEN %s AND %s THEN YEARWEEK(metric_date, 3) END) AS {$name}_weeks";
			for ( $i = 0; $i < 5; $i++ ) {
				$args[] = $from;
				$args[] = $to;
			}
			$min = null === $min || $from < $min ? $from : $min;
			$max = null === $max || $to > $max ? $to : $max;
		}
		$sql  = 'SELECT post_id, ' . implode( ', ', $cols ) . ' FROM %i WHERE metric_date BETWEEN %s AND %s AND post_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY post_id';
		$args = array_merge( $args, array( $this->table( 'metrics_daily' ), $min, $max ), $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- columns built with placeholders.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql, $args ), ARRAY_A ); // @phpstan-ignore argument.type
		$out  = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['post_id'];
			unset( $row['post_id'] );
			$out[ $id ] = array_map( 'floatval', $row );
		}

		return $out;
	}

	/**
	 * Search queries that lost the most clicks between two windows (top 5, `(other)` left out).
	 *
	 * @param int                         $post_id Post.
	 * @param array{0: string, 1: string} $before  Before window.
	 * @param array{0: string, 1: string} $now     Now window.
	 * @return list<array{q: string, clicks_before: int, clicks_now: int, position_before: float|null, position_now: float|null}>
	 */
	public function lost_queries( int $post_id, array $before, array $now ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$rows = (array) $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM (SELECT value,
					SUM(CASE WHEN metric_date BETWEEN %s AND %s THEN clicks ELSE 0 END) AS cb,
					SUM(CASE WHEN metric_date BETWEEN %s AND %s THEN clicks ELSE 0 END) AS cn,
					SUM(CASE WHEN metric_date BETWEEN %s AND %s THEN position * impressions ELSE 0 END) / NULLIF(SUM(CASE WHEN metric_date BETWEEN %s AND %s THEN impressions ELSE 0 END), 0) AS pb,
					SUM(CASE WHEN metric_date BETWEEN %s AND %s THEN position * impressions ELSE 0 END) / NULLIF(SUM(CASE WHEN metric_date BETWEEN %s AND %s THEN impressions ELSE 0 END), 0) AS pn
				FROM %i WHERE post_id = %d AND dimension = 'query' AND value <> '(other)' AND metric_date BETWEEN %s AND %s
				GROUP BY value) q WHERE q.cb > q.cn ORDER BY (q.cb - q.cn) DESC, q.value ASC LIMIT 5",
				$before[0],
				$before[1],
				$now[0],
				$now[1],
				$before[0],
				$before[1],
				$before[0],
				$before[1],
				$now[0],
				$now[1],
				$now[0],
				$now[1],
				$this->table( 'metrics_dims' ),
				$post_id,
				$before[0],
				$now[1]
			),
			ARRAY_A
		);

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'q'               => (string) $row['value'],
					'clicks_before'   => (int) $row['cb'],
					'clicks_now'      => (int) $row['cn'],
					'position_before' => null === $row['pb'] ? null : round( (float) $row['pb'], 1 ),
					'position_now'    => null === $row['pn'] ? null : round( (float) $row['pn'], 1 ),
				),
				$rows
			)
		);
	}

	/**
	 * The post's current row (any status except `recovered`), newest first.
	 *
	 * @param int $post_id Post.
	 * @return DecayRow|null
	 */
	public function active_for( int $post_id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM %i WHERE post_id = %d AND status <> 'recovered' ORDER BY id DESC LIMIT 1", $this->table( 'content_decay' ), $post_id ), ARRAY_A );

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * One row.
	 *
	 * @param int $id ID.
	 * @return DecayRow|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- primary key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'content_decay' ), $id ), ARRAY_A );

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Insert a row.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	public function insert( array $data ): int {
		$now = $this->now();
		if ( isset( $data['queries'] ) && is_array( $data['queries'] ) ) {
			$data['queries'] = Json::encode( $data['queries'] );
		}

		return $this->insert_row(
			'content_decay',
			$data + array(
				'detected_at'  => $now,
				'last_scan_at' => $now,
				'updated_at'   => $now,
			)
		);
	}

	/**
	 * Update a row.
	 *
	 * @param int                  $id      ID.
	 * @param array<string, mixed> $changes Columns.
	 */
	public function update( int $id, array $changes ): void {
		if ( isset( $changes['queries'] ) && is_array( $changes['queries'] ) ) {
			$changes['queries'] = Json::encode( $changes['queries'] );
		}
		$changes['updated_at'] = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update by primary key.
		$this->db->update( $this->table( 'content_decay' ), $changes, array( 'id' => $id ) );
	}

	/**
	 * Rows for the list, biggest drop first.
	 *
	 * @param string          $status    Status filter.
	 * @param array<int, int> $post_ids  Limit to these posts (null = all).
	 * @param string          $orderby   `change`, `clicks` or `views`.
	 * @param int             $limit     Rows.
	 * @param int             $offset    Offset.
	 * @return list<DecayRow>
	 */
	public function list( string $status, ?array $post_ids, string $orderby = 'change', int $limit = 25, int $offset = 0 ): array {
		$where = 'status = %s';
		$args  = array( $this->table( 'content_decay' ), 'seasonal' === $status ? 'seasonal' : $status );
		if ( 'seasonal' === $status ) {
			$where = '(status = %s OR (status = %s AND seasonal = 1))';
			$args  = array( $this->table( 'content_decay' ), 'seasonal', 'open' );
		}
		if ( null !== $post_ids ) {
			if ( array() === $post_ids ) {
				return array();
			}
			$where .= ' AND post_id IN (' . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . ')';
			$args   = array_merge( $args, $post_ids );
		}
		$order = array(
			'change' => 'change_pct ASC',
			'clicks' => '(clicks_before - clicks_now) DESC',
			'views'  => '(views_before - views_now) DESC',
		)[ $orderby ] ?? 'change_pct ASC';
		$args  = array_merge( $args, array( max( 1, min( 500, $limit ) ), max( 0, $offset ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$rows = (array) $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE ' . $where . ' ORDER BY ' . $order . ', id ASC LIMIT %d OFFSET %d', $args ), ARRAY_A );

		return array_values( array_map( array( self::class, 'hydrate' ), $rows ) );
	}

	/**
	 * Row count per status.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small grouped read.
		$rows = (array) $this->db->get_results( $this->db->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $this->table( 'content_decay' ) ), ARRAY_A );
		$out  = array_fill_keys( self::STATUSES, 0 );
		foreach ( $rows as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}

		return $out;
	}

	/**
	 * Earliest day of stored metrics, or null.
	 */
	public function first_day(): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed read.
		$day = $this->db->get_var( $this->db->prepare( 'SELECT MIN(metric_date) FROM %i WHERE post_id > 0', $this->table( 'metrics_daily' ) ) );

		return is_string( $day ) && '' !== $day ? $day : null;
	}

	/**
	 * A row from the database.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return DecayRow
	 */
	public static function hydrate( array $row ): array {
		$queries = Json::decode_or( is_string( $row['queries'] ?? null ) ? $row['queries'] : null, array() );

		return array(
			'id'               => (int) $row['id'],
			'post_id'          => (int) $row['post_id'],
			'task_id'          => null === $row['task_id'] ? null : (int) $row['task_id'],
			'status'           => (string) $row['status'],
			'flagged_on'       => (string) $row['flagged_on'],
			'window_days'      => (int) $row['window_days'],
			'clicks_before'    => (int) $row['clicks_before'],
			'clicks_now'       => (int) $row['clicks_now'],
			'views_before'     => (int) $row['views_before'],
			'views_now'        => (int) $row['views_now'],
			'position_before'  => null === $row['position_before'] ? null : (float) $row['position_before'],
			'position_now'     => null === $row['position_now'] ? null : (float) $row['position_now'],
			'change_pct'       => (float) $row['change_pct'],
			'seasonal'         => (bool) (int) $row['seasonal'],
			'queries'          => is_array( $queries ) ? array_values( $queries ) : array(),
			'recovered_streak' => (int) $row['recovered_streak'],
			'refresh_task_id'  => null === $row['refresh_task_id'] ? null : (int) $row['refresh_task_id'],
			'dismissed_by'     => null === $row['dismissed_by'] ? null : (int) $row['dismissed_by'],
			'dismissed_until'  => null === $row['dismissed_until'] ? null : (string) $row['dismissed_until'],
			'dismiss_reason'   => null === $row['dismiss_reason'] ? null : (string) $row['dismiss_reason'],
			'detected_at'      => (string) $row['detected_at'],
			'last_scan_at'     => (string) $row['last_scan_at'],
			'updated_at'       => (string) $row['updated_at'],
		);
	}
}
