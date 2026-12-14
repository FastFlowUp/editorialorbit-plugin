<?php
/**
 * Rows for the CSV report builder, one entity at a time, in ID order (EO-ANA-021).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Reports\ReportsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Batches by ID after a cursor. Tasks and posts use the shared report filters; the range
 * applies to the entity's main date (tasks: created; campaigns: created; posts: published;
 * assets: uploaded; activity: logged).
 */
class BuilderRepository extends ReportsRepository {

	/**
	 * A batch of an entity's rows.
	 *
	 * @param string        $entity  `tasks`, `campaigns`, `posts`, `assets` or `activity`.
	 * @param ReportFilters $filters Filters.
	 * @param int           $after   Last ID of the previous batch.
	 * @param int           $limit   Rows.
	 * @return list<array<string, mixed>>
	 */
	public function batch( string $entity, ReportFilters $filters, int $after, int $limit ): array {
		[ $from, $to ] = $filters->utc_bounds();
		$limit         = max( 1, min( 500, $limit ) );

		switch ( $entity ) {
			case 'tasks':
				[ $scope, $args ] = $this->scope_sql( $filters );
				$sql              = 'SELECT t.*, p.post_author FROM %i t LEFT JOIN %i p ON p.ID = t.post_id WHERE t.id > %d AND t.created_at >= %s AND t.created_at < %s AND t.archived_at IS NULL AND ' . $scope . ' ORDER BY t.id ASC LIMIT %d';
				$all              = array_merge( array( $this->table( 'tasks' ), $this->db->posts, $after, $from, $to ), $args, array( $limit ) );
				break;
			case 'campaigns':
				$campaigns = $this->campaign_scope( $filters->campaigns, $filters->include_sub_campaigns );
				$sql       = 'SELECT c.*, (SELECT COUNT(*) FROM %i ct WHERE ct.campaign_id = c.id) AS task_count FROM %i c WHERE c.id > %d AND c.deleted_at IS NULL AND c.created_at >= %s AND c.created_at < %s';
				$all       = array( $this->table( 'tasks' ), $this->table( 'campaigns' ), $after, $from, $to );
				if ( array() !== $campaigns ) {
					$sql .= ' AND c.id IN (' . self::placeholders( $campaigns ) . ')';
					$all  = array_merge( $all, $campaigns );
				}
				$sql  .= ' ORDER BY c.id ASC LIMIT %d';
				$all[] = $limit;
				break;
			case 'posts':
				[ $scope, $args ] = $this->scope_sql( $filters );
				$sql              = "SELECT p.ID AS id, p.post_title, p.post_type, p.post_status, p.post_author, p.post_date, t.id AS task_id FROM %i p LEFT JOIN %i t ON t.post_id = p.ID WHERE p.ID > %d AND p.post_status IN ('publish', 'private') AND p.post_type NOT IN ('attachment', 'revision', 'nav_menu_item')"
					. ' AND ( ( p.post_date >= %s AND p.post_date < %s ) OR EXISTS (SELECT 1 FROM %i md WHERE md.post_id = p.ID AND md.metric_date BETWEEN %s AND %s) ) AND ' . $scope . ' ORDER BY p.ID ASC LIMIT %d';
				// Published in the range, or read or found in it: older posts with numbers count too (R667).
				$all = array_merge( array( $this->db->posts, $this->table( 'tasks' ), $after, $filters->from . ' 00:00:00', ReportFilters::shift( $filters->to, 1 ) . ' 00:00:00', $this->table( 'metrics_daily' ), $filters->from, $filters->to ), $args, array( $limit ) );
				break;
			case 'assets':
				$sql = "SELECT ID AS id, post_title, post_mime_type, post_author, post_date, guid FROM %i WHERE ID > %d AND post_type = 'attachment' AND post_date >= %s AND post_date < %s ORDER BY ID ASC LIMIT %d";
				$all = array( $this->db->posts, $after, $filters->from . ' 00:00:00', ReportFilters::shift( $filters->to, 1 ) . ' 00:00:00', $limit );
				break;
			default:
				$sql = 'SELECT id, created_at, actor_id, actor_label, action, object_type, object_id, task_id, campaign_id, source FROM %i WHERE id > %d AND created_at >= %s AND created_at < %s ORDER BY id ASC LIMIT %d';
				$all = array( $this->table( 'activity' ), $after, $from, $to, $limit );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		return array_values( (array) $this->db->get_results( $this->db->prepare( $sql, $all ), ARRAY_A ) ); // @phpstan-ignore argument.type
	}

	/**
	 * Range metrics of posts: post ID => sums.
	 *
	 * @param ReportFilters   $filters Range.
	 * @param array<int, int> $ids     Posts.
	 * @return array<int, array<string, int|float>>
	 */
	public function post_metrics( ReportFilters $filters, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$sql = 'SELECT post_id, SUM(pageviews) AS pageviews, SUM(users) AS users, SUM(engagement_seconds) AS engagement_seconds, SUM(key_events) AS key_events,'
			. ' SUM(sessions) AS sessions, SUM(engaged_sessions) AS engaged_sessions, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(position_weight) AS position_weight'
			. ' FROM %i WHERE metric_date BETWEEN %s AND %s AND post_id IN (' . self::placeholders( $ids ) . ') GROUP BY post_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql, array_merge( array( $this->table( 'metrics_daily' ), $filters->from, $filters->to ), array_values( $ids ) ) ), ARRAY_A ); // @phpstan-ignore argument.type
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['post_id'] ] = array_map( 'floatval', $row );
		}

		return $out;
	}
}
