<?php
/**
 * Reads for the operations reports (EO-ANA-001, EO-ANA-015, EO-ANA-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Only EditorialOrbit tables and WordPress's own; no external call (TC-ANA-001h). Each read
 * is one statement with the filters as SQL conditions, so the query count doesn't grow with
 * the number of tasks (TC-ANA-001o).
 *
 * @phpstan-type PublishedRow array{id: int, title: string, post_id: int|null, created_at: string, planned_at: string|null, published_at: string, brief_at: string|null, steps: int, campaign_id: int|null}
 */
class OpsReportsRepository extends ReportsRepository {

	/**
	 * Tasks published in the range.
	 *
	 * @param ReportFilters $filters Filters.
	 * @return list<PublishedRow>
	 */
	public function published( ReportFilters $filters ): array {
		[ $from, $to ]    = $filters->utc_bounds();
		[ $scope, $args ] = $this->scope_sql( $filters );

		$sql = 'SELECT t.id, t.title, t.post_id, t.created_at, t.planned_at, t.published_at, t.campaign_id, b.created_at AS brief_at,'
			. ' (SELECT COUNT(*) FROM %i s WHERE s.workflow_version_id = (SELECT wr2.workflow_version_id FROM %i wr2 WHERE wr2.task_id = t.id ORDER BY wr2.id DESC LIMIT 1)) AS steps'
			. ' FROM %i t LEFT JOIN %i p ON p.ID = t.post_id LEFT JOIN %i b ON b.task_id = t.id'
			. ' WHERE t.published_at >= %s AND t.published_at < %s AND ' . $scope
			. ' ORDER BY t.published_at ASC, t.id ASC';

		$all = array_merge(
			array( $this->table( 'steps' ), $this->table( 'workflow_runs' ), $this->table( 'tasks' ), $this->db->posts, $this->table( 'briefs' ), $from, $to ),
			$args
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql, $all ), ARRAY_A ); // @phpstan-ignore argument.type

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'id'           => (int) $row['id'],
					'title'        => (string) $row['title'],
					'post_id'      => null === $row['post_id'] ? null : (int) $row['post_id'],
					'created_at'   => (string) $row['created_at'],
					'planned_at'   => null === $row['planned_at'] ? null : (string) $row['planned_at'],
					'published_at' => (string) $row['published_at'],
					'brief_at'     => null === $row['brief_at'] ? null : (string) $row['brief_at'],
					'steps'        => (int) $row['steps'],
					'campaign_id'  => null === $row['campaign_id'] ? null : (int) $row['campaign_id'],
				),
				$rows
			)
		);
	}

	/**
	 * Open tasks right now (not published, not archived), counted by status, step or assignee.
	 *
	 * @param ReportFilters $filters  Filters (the range isn't used: this is "right now").
	 * @param string        $group_by `status`, `step` or `assignee`.
	 * @return list<array{key: string, count: int}>
	 */
	public function open_counts( ReportFilters $filters, string $group_by = 'status' ): array {
		[ $scope, $args ] = $this->scope_sql( $filters );

		$key  = 't.status';
		$join = '';
		$pre  = array();
		if ( 'assignee' === $group_by ) {
			$key = 'COALESCE(t.assignee_id, 0)';
		} elseif ( 'step' === $group_by ) {
			$key  = "COALESCE(s.name, '')";
			$join = ' LEFT JOIN %i wr ON wr.id = t.current_run_id LEFT JOIN %i s ON s.id = wr.current_step_id';
			$pre  = array( $this->table( 'workflow_runs' ), $this->table( 'steps' ) );
		}

		$sql = "SELECT {$key} AS k, COUNT(*) AS n FROM %i t LEFT JOIN %i p ON p.ID = t.post_id{$join}"
			. " WHERE t.archived_at IS NULL AND t.status <> 'published' AND " . $scope . ' GROUP BY k ORDER BY n DESC';

		$all = array_merge( array( $this->table( 'tasks' ), $this->db->posts ), $pre, $args );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql, $all ), ARRAY_A ); // @phpstan-ignore argument.type

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'key'   => (string) $row['k'],
					'count' => (int) $row['n'],
				),
				$rows
			)
		);
	}

	/**
	 * Open tasks past their due date.
	 *
	 * @param ReportFilters $filters Filters.
	 */
	public function overdue_count( ReportFilters $filters ): int {
		[ $scope, $args ] = $this->scope_sql( $filters );
		$sql              = "SELECT COUNT(*) FROM %i t LEFT JOIN %i p ON p.ID = t.post_id WHERE t.archived_at IS NULL AND t.status <> 'published' AND t.is_overdue = 1 AND " . $scope;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		return (int) $this->db->get_var( $this->db->prepare( $sql, array_merge( array( $this->table( 'tasks' ), $this->db->posts ), $args ) ) ); // @phpstan-ignore argument.type
	}

	/**
	 * Open tasks due in the range (the dashboard's "due this week").
	 *
	 * @param ReportFilters $filters Range.
	 */
	public function due_count( ReportFilters $filters ): int {
		[ $from, $to ] = $filters->utc_bounds();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed count.
		return (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM %i WHERE archived_at IS NULL AND status <> 'published' AND due_at >= %s AND due_at < %s", $this->table( 'tasks' ), $from, $to ) );
	}

	/**
	 * Step runs finished in the range, for step lead time.
	 *
	 * @param ReportFilters $filters Filters.
	 * @return list<array{step_key: string, name: string, position: int, started_at: string, completed_at: string}>
	 */
	public function finished_steps( ReportFilters $filters ): array {
		[ $from, $to ]    = $filters->utc_bounds();
		[ $scope, $args ] = $this->scope_sql( $filters );

		$sql = 'SELECT s.step_key, s.name, s.position, sr.started_at, sr.completed_at FROM %i sr'
			. ' INNER JOIN %i s ON s.id = sr.step_id INNER JOIN %i t ON t.id = sr.task_id LEFT JOIN %i p ON p.ID = t.post_id'
			. " WHERE sr.status IN ('approved', 'completed', 'done') AND sr.started_at IS NOT NULL AND sr.completed_at >= %s AND sr.completed_at < %s AND " . $scope
			. ' ORDER BY s.position ASC, sr.id ASC';

		$all = array_merge( array( $this->table( 'step_runs' ), $this->table( 'steps' ), $this->table( 'tasks' ), $this->db->posts, $from, $to ), $args );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql, $all ), ARRAY_A ); // @phpstan-ignore argument.type

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'step_key'     => (string) $row['step_key'],
					'name'         => (string) $row['name'],
					'position'     => (int) $row['position'],
					'started_at'   => (string) $row['started_at'],
					'completed_at' => (string) $row['completed_at'],
				),
				$rows
			)
		);
	}

	/**
	 * Campaigns (not deleted), for campaigns by status and campaign lead time.
	 *
	 * @param array<int, int> $only Limit to these IDs (empty = all).
	 * @return list<array{id: int, title: string, status: string, created_at: string, start_date: string|null, completed_at: string|null}>
	 */
	public function campaigns( array $only = array() ): array {
		$sql  = 'SELECT id, title, status, created_at, start_date, completed_at FROM %i WHERE deleted_at IS NULL';
		$args = array( $this->table( 'campaigns' ) );
		if ( array() !== $only ) {
			$sql .= ' AND id IN (' . self::placeholders( $only ) . ')';
			$args = array_merge( $args, $only );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql . ' ORDER BY id ASC', $args ), ARRAY_A ); // @phpstan-ignore argument.type

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'id'           => (int) $row['id'],
					'title'        => (string) $row['title'],
					'status'       => (string) $row['status'],
					'created_at'   => (string) $row['created_at'],
					'start_date'   => null === $row['start_date'] ? null : (string) $row['start_date'],
					'completed_at' => null === $row['completed_at'] ? null : (string) $row['completed_at'],
				),
				$rows
			)
		);
	}

	/**
	 * Media uploads in the range, by local upload date.
	 *
	 * @param ReportFilters $filters Filters (range only).
	 * @return list<string> Upload dates (`Y-m-d`, site time).
	 */
	public function upload_days( ReportFilters $filters ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed read.
		$days = $this->db->get_col(
			$this->db->prepare(
				"SELECT DATE(post_date) FROM %i WHERE post_type = 'attachment' AND post_date >= %s AND post_date < %s",
				$this->db->posts,
				$filters->from . ' 00:00:00',
				ReportFilters::shift( $filters->to, 1 ) . ' 00:00:00'
			)
		);

		return array_values( array_map( 'strval', $days ) );
	}

	/**
	 * Page views of media (attachment pages) per day, from the Analytics sync.
	 *
	 * @param ReportFilters $filters Filters (range only).
	 * @return array<string, int> Day => views.
	 */
	public function asset_views( ReportFilters $filters ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed read.
		$rows = (array) $this->db->get_results(
			$this->db->prepare(
				"SELECT m.metric_date AS d, SUM(m.pageviews) AS v FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE p.post_type = 'attachment' AND m.source = 'ga4' AND m.metric_date BETWEEN %s AND %s GROUP BY m.metric_date",
				$this->table( 'metrics_daily' ),
				$this->db->posts,
				$filters->from,
				$filters->to
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['d'] ] = (int) $row['v'];
		}

		return $out;
	}

	/**
	 * Tasks published in the range counted per term of one label type (question chart 1).
	 *
	 * @param ReportFilters $filters  Filters.
	 * @param string        $taxonomy The label type's taxonomy.
	 * @return list<array{term_taxonomy_id: int, count: int}>
	 */
	public function produced_per_term( ReportFilters $filters, string $taxonomy ): array {
		[ $from, $to ]    = $filters->utc_bounds();
		[ $scope, $args ] = $this->scope_sql( $filters );

		$sql = 'SELECT x.term_taxonomy_id AS tt, COUNT(DISTINCT t.id) AS n FROM %i t LEFT JOIN %i p ON p.ID = t.post_id'
			. ' INNER JOIN %i x ON x.taxonomy = %s'
			. " WHERE t.published_at >= %s AND t.published_at < %s AND ( EXISTS (SELECT 1 FROM %i ot WHERE ot.object_type = 'task' AND ot.object_id = t.id AND ot.term_taxonomy_id = x.term_taxonomy_id)"
			. ' OR EXISTS (SELECT 1 FROM %i tr WHERE tr.object_id = t.post_id AND tr.term_taxonomy_id = x.term_taxonomy_id) ) AND ' . $scope
			. ' GROUP BY x.term_taxonomy_id ORDER BY n DESC';

		$all = array_merge(
			array( $this->table( 'tasks' ), $this->db->posts, $this->db->term_taxonomy, $taxonomy, $from, $to, $this->table( 'object_terms' ), $this->db->term_relationships ),
			$args
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions built with placeholders.
		$rows = (array) $this->db->get_results( $this->db->prepare( $sql, $all ), ARRAY_A ); // @phpstan-ignore argument.type

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'term_taxonomy_id' => (int) $row['tt'],
					'count'            => (int) $row['n'],
				),
				$rows
			)
		);
	}
}
