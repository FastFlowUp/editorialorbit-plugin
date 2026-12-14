<?php
/**
 * Reads behind every Google report: sums, series, groups and breakdowns over
 * `eorb_metrics_daily` and `eorb_metrics_dims` (analytics.md §10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Reports\ReportsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Rows are limited to posts the user can read (ANA rule 6): private posts only for people who
 * can read private posts or wrote them. The day's unmatched total (`post_id = 0`) counts in
 * site totals only while no content filter is set. Users are "sum of daily" figures
 * (analytics.md open question 2).
 *
 * @phpstan-type Sums array{pageviews: int, users: int, engagement_seconds: int, key_events: float, sessions: int, engaged_sessions: int, clicks: int, impressions: int, position_weight: float}
 */
class ReportsData extends ReportsRepository {

	/**
	 * Summed columns.
	 */
	private const SUMS = 'SUM(m.pageviews) AS pageviews, SUM(m.users) AS users, SUM(m.engagement_seconds) AS engagement_seconds, SUM(m.key_events) AS key_events,'
		. ' SUM(m.sessions) AS sessions, SUM(m.engaged_sessions) AS engaged_sessions, SUM(m.clicks) AS clicks, SUM(m.impressions) AS impressions';

	/**
	 * Empty sums.
	 *
	 * @return Sums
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
		);
	}

	/**
	 * Two sums added together.
	 *
	 * @param array $a Sums.
	 * @param array $b Sums.
	 * @phpstan-param Sums $a
	 * @phpstan-param Sums $b
	 * @return Sums
	 */
	public static function plus( array $a, array $b ): array {
		return array(
			'pageviews'          => $a['pageviews'] + $b['pageviews'],
			'users'              => $a['users'] + $b['users'],
			'engagement_seconds' => $a['engagement_seconds'] + $b['engagement_seconds'],
			'key_events'         => $a['key_events'] + $b['key_events'],
			'sessions'           => $a['sessions'] + $b['sessions'],
			'engaged_sessions'   => $a['engaged_sessions'] + $b['engaged_sessions'],
			'clicks'             => $a['clicks'] + $b['clicks'],
			'impressions'        => $a['impressions'] + $b['impressions'],
			'position_weight'    => $a['position_weight'] + $b['position_weight'],
		);
	}

	/**
	 * Totals over the range.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 * @param int|null      $post_id One post only.
	 * @return Sums
	 */
	public function totals( ReportFilters $filters, int $user_id, ?int $post_id = null ): array {
		$rows = $this->select( self::SUMS . ', ' . $this->weight_sql() . ' AS position_weight', $filters, $user_id, '', $post_id );

		return self::sums( $rows[0] ?? array() );
	}

	/**
	 * Sums per reporting day, oldest first.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 * @param int|null      $post_id One post only.
	 * @return array<string, Sums> Day => sums.
	 */
	public function per_day( ReportFilters $filters, int $user_id, ?int $post_id = null ): array {
		$out = array();
		foreach ( $this->select( 'm.metric_date AS d, ' . self::SUMS . ', ' . $this->weight_sql() . ' AS position_weight', $filters, $user_id, ' GROUP BY m.metric_date ORDER BY m.metric_date ASC', $post_id ) as $row ) {
			$out[ (string) $row['d'] ] = self::sums( $row );
		}

		return $out;
	}

	/**
	 * Days that have Search Console rows in the range.
	 *
	 * @param ReportFilters $filters Range.
	 * @return list<string>
	 */
	public function gsc_days( ReportFilters $filters ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$days = $this->db->get_col( $this->db->prepare( "SELECT DISTINCT metric_date FROM %i WHERE source = 'gsc' AND metric_date BETWEEN %s AND %s", $this->table( 'metrics_daily' ), $filters->from, $filters->to ) );

		return array_values( array_map( 'strval', $days ) );
	}

	/**
	 * Sums per post, ordered.
	 *
	 * @param ReportFilters   $filters Filters.
	 * @param int             $user_id Reader.
	 * @param string          $orderby A sum column or `position`, `ctr`, `avg_engagement`.
	 * @param string          $order   `asc` or `desc`.
	 * @param int             $limit   Rows.
	 * @param int             $offset  Offset.
	 * @param array<int, int> $only    Limit to these posts.
	 * @return list<array{post_id: int, sums: Sums}>
	 */
	public function by_post( ReportFilters $filters, int $user_id, string $orderby = 'pageviews', string $order = 'desc', int $limit = 10, int $offset = 0, array $only = array() ): array {
		$sort = self::order_sql( $orderby, $order );
		$tail = ' GROUP BY m.post_id ORDER BY ' . $sort . ', m.post_id ASC LIMIT ' . max( 1, min( 1000, $limit ) ) . ' OFFSET ' . max( 0, $offset );
		$out  = array();
		foreach ( $this->select( 'm.post_id AS pid, ' . self::SUMS . ', ' . $this->weight_sql() . ' AS position_weight', $filters, $user_id, $tail, null, true, $only ) as $row ) {
			$out[] = array(
				'post_id' => (int) $row['pid'],
				'sums'    => self::sums( $row ),
			);
		}

		return $out;
	}

	/**
	 * Page views and clicks per post per day, for sparklines and row trends.
	 *
	 * @param ReportFilters   $filters Filters.
	 * @param int             $user_id Reader.
	 * @param array<int, int> $ids     Posts.
	 * @return array<int, array<string, array{pageviews: int, clicks: int}>> Post => day => values.
	 */
	public function per_post_day( ReportFilters $filters, int $user_id, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( $this->select( 'm.post_id AS pid, m.metric_date AS d, SUM(m.pageviews) AS pageviews, SUM(m.clicks) AS clicks', $filters, $user_id, ' GROUP BY m.post_id, m.metric_date', null, true, array_values( $ids ) ) as $row ) {
			$out[ (int) $row['pid'] ][ (string) $row['d'] ] = array(
				'pageviews' => (int) $row['pageviews'],
				'clicks'    => (int) $row['clicks'],
			);
		}

		return $out;
	}

	/**
	 * Number of posts with metrics in the range.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 */
	public function count_posts( ReportFilters $filters, int $user_id ): int {
		$rows = $this->select( 'COUNT(DISTINCT m.post_id) AS n', $filters, $user_id, '', null, true );

		return (int) ( $rows[0]['n'] ?? 0 );
	}

	/**
	 * Sums grouped by campaign, label term, author or workflow.
	 *
	 * @param ReportFilters $filters  Filters.
	 * @param int           $user_id  Reader.
	 * @param string        $group_by `campaign`, `label`, `author` or `workflow`.
	 * @param string        $taxonomy Label taxonomy (for `label`).
	 * @return list<array{group_id: int, sums: Sums}>
	 */
	public function grouped( ReportFilters $filters, int $user_id, string $group_by, string $taxonomy = '' ): array {
		$join = '';
		$pre  = array();
		switch ( $group_by ) {
			case 'campaign':
				$key = 'COALESCE(t.campaign_id, 0)';
				break;
			case 'author':
				$key = 'COALESCE(p.post_author, 0)';
				break;
			case 'workflow':
				$key  = 'COALESCE(gw.workflow_id, 0)';
				$join = ' LEFT JOIN %i gw ON gw.id = (SELECT MAX(gw2.id) FROM %i gw2 WHERE gw2.task_id = t.id)';
				$pre  = array( $this->table( 'workflow_runs' ), $this->table( 'workflow_runs' ) );
				break;
			default:
				$key  = 'gx.term_taxonomy_id';
				$join = ' INNER JOIN %i gx ON gx.taxonomy = %s AND ( EXISTS (SELECT 1 FROM %i gtr WHERE gtr.object_id = m.post_id AND gtr.term_taxonomy_id = gx.term_taxonomy_id)'
					. " OR EXISTS (SELECT 1 FROM %i got WHERE got.object_type = 'task' AND got.object_id = t.id AND got.term_taxonomy_id = gx.term_taxonomy_id) )";
				$pre  = array( $this->db->term_taxonomy, $taxonomy, $this->db->term_relationships, $this->table( 'object_terms' ) );
		}

		$out = array();
		foreach ( $this->select( $key . ' AS gid, ' . self::SUMS . ', ' . $this->weight_sql() . ' AS position_weight', $filters, $user_id, ' GROUP BY gid ORDER BY pageviews DESC', null, true, array(), $join, $pre ) as $row ) {
			$out[] = array(
				'group_id' => (int) $row['gid'],
				'sums'     => self::sums( $row ),
			);
		}

		return $out;
	}

	/**
	 * Breakdown rows of one dimension, summed by value (or by post, or by day and value).
	 *
	 * @param ReportFilters $filters   Filters.
	 * @param int           $user_id   Reader.
	 * @param string        $dimension Dimension.
	 * @param string        $by        `value`, `post`, `post_value` or `day_value`.
	 * @param int|null      $post_id   One post only.
	 * @param string|null   $value     One value only.
	 * @param int           $limit     Rows (0 = all).
	 * @return list<array{value: string, post_id: int, day: string, sums: Sums}>
	 */
	public function dims( ReportFilters $filters, int $user_id, string $dimension, string $by = 'value', ?int $post_id = null, ?string $value = null, int $limit = 0 ): array {
		$group = array(
			'value'      => 'd.value',
			'post'       => 'd.post_id',
			'post_value' => 'd.post_id, d.value',
			'day_value'  => 'd.metric_date, d.value',
		)[ $by ] ?? 'd.value';

		[ $scope, $args ] = $this->scope_sql( $filters );
		[ $read, $rargs ] = $this->readable_sql( $user_id );

		$sql  = 'SELECT d.value AS v, d.post_id AS pid, d.metric_date AS day,'
			. ' SUM(d.pageviews) AS pageviews, SUM(d.users) AS users, SUM(d.engagement_seconds) AS engagement_seconds, SUM(d.key_events) AS key_events,'
			. ' SUM(d.sessions) AS sessions, SUM(d.engaged_sessions) AS engaged_sessions, SUM(d.clicks) AS clicks, SUM(d.impressions) AS impressions,'
			. ' SUM(d.position * d.impressions) AS position_weight'
			. ' FROM %i d LEFT JOIN %i p ON p.ID = d.post_id LEFT JOIN %i t ON t.post_id = d.post_id'
			. ' WHERE d.dimension = %s AND d.metric_date BETWEEN %s AND %s AND ' . $read;
		$all  = array_merge( array( $this->table( 'metrics_dims' ), $this->db->posts, $this->table( 'tasks' ), $dimension, $filters->from, $filters->to ), $rargs );
		$post = in_array( $by, array( 'post', 'post_value' ), true ) || $filters->has_filters() || null !== $post_id;
		if ( $post ) {
			$sql .= ' AND d.post_id > 0';
		}
		if ( $filters->has_filters() ) {
			$sql .= ' AND ' . str_replace( 'm.post_id', 'd.post_id', $scope );
			$all  = array_merge( $all, $args );
		}
		if ( null !== $post_id ) {
			$sql  .= ' AND d.post_id = %d';
			$all[] = $post_id;
		}
		if ( null !== $value ) {
			$sql  .= ' AND d.value = %s';
			$all[] = $value;
		}
		$sql .= ' GROUP BY ' . $group . ' ORDER BY ' . ( 'day_value' === $by ? 'd.metric_date ASC, ' : '' ) . 'clicks DESC, pageviews DESC, sessions DESC';
		if ( $limit > 0 ) {
			$sql .= ' LIMIT ' . min( 1000, $limit );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql, $all ), ARRAY_A ); // @phpstan-ignore argument.type
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'value'   => (string) $row['v'],
				'post_id' => (int) $row['pid'],
				'day'     => (string) $row['day'],
				'sums'    => self::sums( $row ),
			);
		}

		return $out;
	}

	/**
	 * A campaign's title or a workflow's name.
	 *
	 * @param string $kind `campaign` or `workflow`.
	 * @param int    $id   ID.
	 */
	public function name_of( string $kind, int $id ): string {
		$table = 'campaign' === $kind ? 'campaigns' : 'workflows';
		$col   = 'campaign' === $kind ? 'title' : 'name';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row by primary key.
		$name = $this->db->get_var( $this->db->prepare( 'SELECT %i FROM %i WHERE id = %d', $col, $this->table( $table ), $id ) );

		return is_string( $name ) ? $name : '';
	}

	/**
	 * The SELECT over `eorb_metrics_daily` with the range, scope and read rules.
	 *
	 * @param string            $columns    Columns.
	 * @param ReportFilters     $filters    Filters.
	 * @param int               $user_id    Reader.
	 * @param string            $tail       GROUP/ORDER/LIMIT.
	 * @param int|null          $post_id    One post.
	 * @param bool              $posts_only Leave out the unmatched total.
	 * @param array<int, int>   $only     Only these posts.
	 * @param string            $join       Extra joins (with placeholders).
	 * @param array<int, mixed> $join_args Their arguments.
	 * @return list<array<string, mixed>>
	 */
	private function select( string $columns, ReportFilters $filters, int $user_id, string $tail = '', ?int $post_id = null, bool $posts_only = false, array $only = array(), string $join = '', array $join_args = array() ): array {
		[ $scope, $args ] = $this->scope_sql( $filters );
		[ $read, $rargs ] = $this->readable_sql( $user_id );

		$sql = 'SELECT ' . $columns . ' FROM %i m LEFT JOIN %i p ON p.ID = m.post_id LEFT JOIN %i t ON t.post_id = m.post_id' . $join
			. ' WHERE m.metric_date BETWEEN %s AND %s AND ' . $read;
		$all = array_merge( array( $this->table( 'metrics_daily' ), $this->db->posts, $this->table( 'tasks' ) ), $join_args, array( $filters->from, $filters->to ), $rargs );

		if ( ( $posts_only || $filters->has_filters() || null !== $post_id ) && 0 !== $post_id ) {
			$sql .= ' AND m.post_id > 0';
		}
		if ( $filters->has_filters() ) {
			$sql .= ' AND ' . $scope;
			$all  = array_merge( $all, $args );
		}
		if ( null !== $post_id ) {
			$sql  .= ' AND m.post_id = %d';
			$all[] = $post_id;
		}
		if ( array() !== $only ) {
			$sql .= ' AND m.post_id IN (' . self::placeholders( $only ) . ')';
			$all  = array_merge( $all, $only );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		return array_values( (array) $this->db->get_results( $this->db->prepare( $sql . $tail, $all ), ARRAY_A ) ); // @phpstan-ignore argument.type
	}

	/**
	 * Posts the reader may see (ANA rule 6): the unmatched total, public statuses, and private
	 * posts only with `read_private_posts` or as their author.
	 *
	 * @param int $user_id Reader.
	 * @return array{0: string, 1: list<int>}
	 */
	private function readable_sql( int $user_id ): array {
		if ( user_can( $user_id, 'read_private_posts' ) ) {
			return array( '1=1', array() );
		}

		return array( "(p.ID IS NULL OR p.post_status <> 'private' OR p.post_author = %d)", array( $user_id ) );
	}

	/**
	 * Impression-weighted position sum.
	 */
	private function weight_sql(): string {
		return 'SUM(m.position_weight)';
	}

	/**
	 * A safe ORDER BY for an allowed sort key.
	 *
	 * @param string $orderby Key.
	 * @param string $order   Direction.
	 */
	private static function order_sql( string $orderby, string $order ): string {
		$dir = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';
		$map = array(
			'pageviews'      => 'pageviews',
			'users'          => 'users',
			'key_events'     => 'key_events',
			'clicks'         => 'clicks',
			'impressions'    => 'impressions',
			'sessions'       => 'sessions',
			'avg_engagement' => 'SUM(m.engagement_seconds) / NULLIF(SUM(m.users), 0)',
			'ctr'            => 'SUM(m.clicks) / NULLIF(SUM(m.impressions), 0)',
			'position'       => 'SUM(m.position_weight) / NULLIF(SUM(m.impressions), 0)',
		);

		return ( $map[ $orderby ] ?? 'pageviews' ) . ' ' . $dir;
	}

	/**
	 * Sums from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Sums
	 */
	private static function sums( array $row ): array {
		return array(
			'pageviews'          => (int) ( $row['pageviews'] ?? 0 ),
			'users'              => (int) ( $row['users'] ?? 0 ),
			'engagement_seconds' => (int) ( $row['engagement_seconds'] ?? 0 ),
			'key_events'         => round( (float) ( $row['key_events'] ?? 0 ), 2 ),
			'sessions'           => (int) ( $row['sessions'] ?? 0 ),
			'engaged_sessions'   => (int) ( $row['engaged_sessions'] ?? 0 ),
			'clicks'             => (int) ( $row['clicks'] ?? 0 ),
			'impressions'        => (int) ( $row['impressions'] ?? 0 ),
			'position_weight'    => (float) ( $row['position_weight'] ?? 0 ),
		);
	}
}
