<?php
/**
 * `eorb_metrics_daily`: one row per post, day and source (analytics.md §8, EO-ANA-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * A day is written as a whole: each row is upserted (`ON DUPLICATE KEY UPDATE`, values replaced,
 * never added) and rows of posts no longer in the day are removed, so re-fetching a day never
 * adds twice (EO-ANA-005). `post_id = 0` holds the day's unmatched
 * total. No raw API rows are stored (ANA rule 4).
 *
 * @phpstan-type Metrics array{pageviews: int, users: int, engagement_seconds: int, key_events: float, sessions: int, engaged_sessions: int, clicks: int, impressions: int, position_weight: float, url_count: int}
 */
class MetricsRepository extends Repository {

	/**
	 * An empty metrics row.
	 *
	 * @return Metrics
	 */
	public static function zero(): array {
		return array(
			'pageviews'          => 0,
			'users'              => 0,
			'engagement_seconds' => 0,
			'key_events'         => 0.0,
			'sessions'           => 0,
			'engaged_sessions'   => 0,
			'clicks'             => 0,
			'impressions'        => 0,
			'position_weight'    => 0.0,
			'url_count'          => 0,
		);
	}

	/**
	 * Replace a source's rows for a day.
	 *
	 * @param string              $source `ga4` or `gsc`.
	 * @param string              $date   `Y-m-d`.
	 * @param array<int, Metrics> $rows   Post ID (0 = unmatched) => summed metrics.
	 */
	public function replace_day( string $source, string $date, array $rows ): void {
		$now = $this->now();
		foreach ( $rows as $post_id => $m ) {
			$impressions = (int) $m['impressions'];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- upsert into our own table.
			$this->db->query(
				(string) $this->db->prepare(
					'INSERT INTO %i (post_id, metric_date, source, pageviews, users, engagement_seconds, key_events, sessions, engaged_sessions, clicks, impressions, ctr, position, position_weight, url_count, synced_at)'
					. ' VALUES (%d, %s, %s, %d, %d, %d, %f, %d, %d, %d, %d, %f, %f, %d, %d, %s)'
					. ' ON DUPLICATE KEY UPDATE pageviews = VALUES(pageviews), users = VALUES(users), engagement_seconds = VALUES(engagement_seconds), key_events = VALUES(key_events),'
					. ' sessions = VALUES(sessions), engaged_sessions = VALUES(engaged_sessions), clicks = VALUES(clicks), impressions = VALUES(impressions), ctr = VALUES(ctr),'
					. ' position = VALUES(position), position_weight = VALUES(position_weight), url_count = VALUES(url_count), synced_at = VALUES(synced_at)',
					$this->table( 'metrics_daily' ),
					(int) $post_id,
					$date,
					$source,
					(int) $m['pageviews'],
					(int) $m['users'],
					(int) $m['engagement_seconds'],
					round( (float) $m['key_events'], 2 ),
					(int) $m['sessions'],
					(int) $m['engaged_sessions'],
					(int) $m['clicks'],
					$impressions,
					$impressions > 0 ? round( $m['clicks'] / $impressions, 6 ) : 0,
					$impressions > 0 ? round( $m['position_weight'] / $impressions, 3 ) : 0,
					(int) round( $m['position_weight'] ),
					max( 1, min( 65535, (int) $m['url_count'] ) ),
					$now
				)
			);
		}

		// Posts that had rows for the day before and have none now.
		$keep = array_map( 'intval', array_keys( $rows ) );
		$sql  = 'DELETE FROM %i WHERE metric_date = %s AND source = %s';
		$args = array( $this->table( 'metrics_daily' ), $date, $source );
		if ( array() !== $keep ) {
			$sql .= ' AND post_id NOT IN (' . implode( ', ', array_fill( 0, count( $keep ), '%d' ) ) . ')';
			$args = array_merge( $args, $keep );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$this->db->query( (string) $this->db->prepare( $sql, $args ) );
	}

	/**
	 * Rows stored for a source and day (tests, archive checks).
	 *
	 * @param string $source Source.
	 * @param string $date   Day.
	 * @return list<array<string, mixed>>
	 */
	public function day( string $source, string $date ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		return array_values( (array) $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE metric_date = %s AND source = %s ORDER BY post_id ASC', $this->table( 'metrics_daily' ), $date, $source ), ARRAY_A ) );
	}

	/**
	 * Earliest stored day, or null.
	 */
	public function first_day(): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed read.
		$day = $this->db->get_var( $this->db->prepare( 'SELECT MIN(metric_date) FROM %i WHERE post_id > 0', $this->table( 'metrics_daily' ) ) );

		return is_string( $day ) && '' !== $day ? $day : null;
	}

	/**
	 * Number of stored rows.
	 */
	public function count(): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- count.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i', $this->table( 'metrics_daily' ) ) );
	}

	/**
	 * Whether any metrics are stored.
	 */
	public function has_data(): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i LIMIT 1', $this->table( 'metrics_daily' ) ) );
	}
}
