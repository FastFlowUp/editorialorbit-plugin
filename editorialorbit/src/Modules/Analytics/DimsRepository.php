<?php
/**
 * `eorb_metrics_dims`: breakdown rows per post, day, dimension and value (EO-ANA-023).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Dimensions: `channel`, `new_vs_returning`, `scroll` (value `90`), `event` (event name),
 * `ai_source` (assistant key; `other_ai|<raw source>` for unlisted AI sources) and `query`
 * (top N Search Console queries per post per day, the rest as `(other)`). A day's rows for a
 * source and dimension are deleted and written again (TC-ANA-023c); no transaction, so a
 * write never commits a caller's open transaction.
 *
 * @phpstan-import-type Metrics from MetricsRepository
 */
class DimsRepository extends Repository {

	public const OTHER_QUERY = '(other)';

	/**
	 * Replace one dimension's rows for a day.
	 *
	 * @param string                             $source    Source.
	 * @param string                             $date      Day.
	 * @param string                             $dimension Dimension.
	 * @param array<int, array<string, Metrics>> $rows      Post ID => value => metrics.
	 */
	public function replace_day( string $source, string $date, string $dimension, array $rows ): void {
		$dimension = substr( $dimension, 0, 20 );
		$now       = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- replacing one day of our own table.
		$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE metric_date = %s AND source = %s AND dimension = %s', $this->table( 'metrics_dims' ), $date, $source, $dimension ) );
		foreach ( $rows as $post_id => $values ) {
			foreach ( $values as $value => $m ) {
				$impressions = (int) $m['impressions'];
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- upsert into our own table.
				$this->db->query(
					(string) $this->db->prepare(
						'INSERT INTO %i (post_id, metric_date, source, dimension, value, pageviews, users, engagement_seconds, key_events, sessions, engaged_sessions, clicks, impressions, ctr, position, synced_at)'
						. ' VALUES (%d, %s, %s, %s, %s, %d, %d, %d, %f, %d, %d, %d, %d, %f, %f, %s)'
						. ' ON DUPLICATE KEY UPDATE pageviews = VALUES(pageviews), users = VALUES(users), engagement_seconds = VALUES(engagement_seconds), key_events = VALUES(key_events),'
						. ' sessions = VALUES(sessions), engaged_sessions = VALUES(engaged_sessions), clicks = VALUES(clicks), impressions = VALUES(impressions), ctr = VALUES(ctr), position = VALUES(position), synced_at = VALUES(synced_at)',
						$this->table( 'metrics_dims' ),
						(int) $post_id,
						$date,
						$source,
						$dimension,
						mb_substr( (string) $value, 0, 191 ),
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
						$now
					)
				);
			}
		}
	}

	/**
	 * Rows for a dimension and day (tests).
	 *
	 * @param string $dimension Dimension.
	 * @param string $date      Day.
	 * @return list<array<string, mixed>>
	 */
	public function day( string $dimension, string $date ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		return array_values( (array) $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE dimension = %s AND metric_date = %s ORDER BY post_id ASC, value ASC', $this->table( 'metrics_dims' ), $dimension, $date ), ARRAY_A ) );
	}
}
