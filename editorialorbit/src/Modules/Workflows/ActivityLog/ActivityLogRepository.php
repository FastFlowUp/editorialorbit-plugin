<?php
/**
 * Site-wide reads of `eorb_activity` for the Activity log (EO-WF-017).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\ActivityLog;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL of the Activity log. Read-only: the activity table is append-only (EO-CORE-007).
 *
 * Filters (all optional, combined with AND):
 * - `from`, `to`: UTC datetimes, inclusive;
 * - `actor_ids`: people (0 is EditorialOrbit itself);
 * - `actions`: exact action names;
 * - `type_actions`, `type_prefixes`: the chosen event types, as exact actions or `prefix.`
 *   (an entry matches when it matches any of them);
 * - `workflow_ids`: entries of those sets of steps, or of tasks that ran them;
 * - `campaign_ids`: entries of those campaigns, or of tasks in them;
 * - `search` (+ `search_actions`): text in the task or campaign title or the actor's label,
 *   or one of the actions whose label matches.
 *
 * @phpstan-type LogFilters array{from?: string|null, to?: string|null, actor_ids?: list<int>, actions?: list<string>, type_actions?: list<string>, type_prefixes?: list<string>, workflow_ids?: list<int>, campaign_ids?: list<int>, search?: string|null, search_actions?: list<string>, sources?: list<string>}
 * @phpstan-type LogRow array{id: int, object_type: string, object_id: int, task_id: int|null, campaign_id: int|null, workflow_id: int|null, action: string, actor_id: int, actor_label: string|null, source: string, before_value: string|null, after_value: string|null, meta: string|null, source_event_id: string|null, created_at: string, task_title: string|null, campaign_title: string|null}
 */
class ActivityLogRepository extends Repository {

	/**
	 * One page of matching entries, newest first.
	 *
	 * @param array $filters  Filters.
	 * @param int   $limit    Entries per page.
	 * @param int   $offset   Entries to skip.
	 * @phpstan-param LogFilters $filters
	 * @return list<LogRow>
	 */
	public function search( array $filters, int $limit, int $offset = 0 ): array {
		list( $where, $values ) = $this->where( $filters );

		$sql = 'SELECT a.*, t.title AS task_title, c.title AS campaign_title FROM %i a'
			. ' LEFT JOIN %i t ON t.id = a.task_id'
			. ' LEFT JOIN %i c ON c.id = a.campaign_id'
			. ' WHERE ' . $where
			. ' ORDER BY a.created_at DESC, a.id DESC LIMIT %d OFFSET %d';

		$args = array_merge( array( $this->table( 'activity' ), $this->table( 'tasks' ), $this->table( 'campaigns' ) ), $values, array( max( 1, $limit ), max( 0, $offset ) ) );

		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$prepared = $this->db->prepare( $sql, $args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; the log must be fresh.
		$rows = $this->db->get_results( (string) $prepared, ARRAY_A );

		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Matching entries strictly older than a cursor (created_at, id), newest first: the
	 * export's batches, which stay correct while new entries arrive.
	 *
	 * @param array  $filters    Filters.
	 * @param string $created_at Cursor time (UTC), or '' for the first batch.
	 * @param int    $id         Cursor ID.
	 * @param int    $limit      Batch size.
	 * @phpstan-param LogFilters $filters
	 * @return list<LogRow>
	 */
	public function search_before( array $filters, string $created_at, int $id, int $limit ): array {
		list( $where, $values ) = $this->where( $filters );

		if ( '' !== $created_at ) {
			$where   .= ' AND ( a.created_at < %s OR ( a.created_at = %s AND a.id < %d ) )';
			$values[] = $created_at;
			$values[] = $created_at;
			$values[] = $id;
		}

		$sql = 'SELECT a.*, t.title AS task_title, c.title AS campaign_title FROM %i a'
			. ' LEFT JOIN %i t ON t.id = a.task_id'
			. ' LEFT JOIN %i c ON c.id = a.campaign_id'
			. ' WHERE ' . $where
			. ' ORDER BY a.created_at DESC, a.id DESC LIMIT %d';

		$args = array_merge( array( $this->table( 'activity' ), $this->table( 'tasks' ), $this->table( 'campaigns' ) ), $values, array( max( 1, $limit ) ) );

		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$prepared = $this->db->prepare( $sql, $args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; a background export.
		$rows = $this->db->get_results( (string) $prepared, ARRAY_A );

		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * How many entries match.
	 *
	 * @param array $filters Filters.
	 * @phpstan-param LogFilters $filters
	 */
	public function count( array $filters ): int {
		list( $where, $values ) = $this->where( $filters );

		$sql = 'SELECT COUNT(*) FROM %i a'
			. ' LEFT JOIN %i t ON t.id = a.task_id'
			. ' LEFT JOIN %i c ON c.id = a.campaign_id'
			. ' WHERE ' . $where;

		$args = array_merge( array( $this->table( 'activity' ), $this->table( 'tasks' ), $this->table( 'campaigns' ) ), $values );

		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$prepared = $this->db->prepare( $sql, $args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return (int) $this->db->get_var( (string) $prepared );
	}

	/**
	 * The people who appear in the log, with the label stored for those who don't exist any
	 * more, for the "Anyone" filter.
	 *
	 * @param int $limit Most people.
	 * @return list<array{actor_id: int, actor_label: string|null}>
	 */
	public function actors( int $limit = 200 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- filter options; uses the actor_id index.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT actor_id, MAX(actor_label) AS actor_label FROM %i GROUP BY actor_id ORDER BY MAX(id) DESC LIMIT %d',
				$this->table( 'activity' ),
				$limit
			),
			ARRAY_A
		);

		$actors = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$actors[] = array(
				'actor_id'    => (int) $row['actor_id'],
				'actor_label' => null === $row['actor_label'] ? null : (string) $row['actor_label'],
			);
		}

		return $actors;
	}

	/**
	 * Every set of steps (including turned-off ones), for the workflow filter.
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public function workflows(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- filter options.
		$rows = $this->db->get_results(
			$this->db->prepare( 'SELECT id, name FROM %i ORDER BY name ASC LIMIT 200', $this->table( 'workflows' ) ),
			ARRAY_A
		);

		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list[] = array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			);
		}

		return $list;
	}

	/**
	 * Campaigns by title, for the campaign filter.
	 *
	 * @return list<array{id: int, title: string}>
	 */
	public function campaigns(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- filter options.
		$rows = $this->db->get_results(
			$this->db->prepare( 'SELECT id, title FROM %i ORDER BY title ASC LIMIT 200', $this->table( 'campaigns' ) ),
			ARRAY_A
		);

		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list[] = array(
				'id'    => (int) $row['id'],
				'title' => (string) $row['title'],
			);
		}

		return $list;
	}

	/**
	 * The WHERE clause and its values.
	 *
	 * @param array $filters Filters.
	 * @phpstan-param LogFilters $filters
	 * @return array{0: string, 1: list<string|int>}
	 */
	private function where( array $filters ): array {
		$clauses = array( '1=1' );
		$values  = array();

		if ( ! empty( $filters['from'] ) ) {
			$clauses[] = 'a.created_at >= %s';
			$values[]  = $filters['from'];
		}
		if ( ! empty( $filters['to'] ) ) {
			$clauses[] = 'a.created_at <= %s';
			$values[]  = $filters['to'];
		}

		if ( ! empty( $filters['actor_ids'] ) ) {
			$clauses[] = 'a.actor_id IN (' . self::placeholders( $filters['actor_ids'], '%d' ) . ')';
			$values    = array_merge( $values, $filters['actor_ids'] );
		}

		if ( ! empty( $filters['sources'] ) ) {
			$clauses[] = 'a.source IN (' . self::placeholders( $filters['sources'], '%s' ) . ')';
			$values    = array_merge( $values, $filters['sources'] );
		}

		if ( ! empty( $filters['actions'] ) ) {
			$clauses[] = 'a.action IN (' . self::placeholders( $filters['actions'], '%s' ) . ')';
			$values    = array_merge( $values, $filters['actions'] );
		}

		$type_actions  = $filters['type_actions'] ?? array();
		$type_prefixes = $filters['type_prefixes'] ?? array();
		if ( array() !== $type_actions || array() !== $type_prefixes ) {
			$any = array();
			if ( array() !== $type_actions ) {
				$any[]  = 'a.action IN (' . self::placeholders( $type_actions, '%s' ) . ')';
				$values = array_merge( $values, $type_actions );
			}
			foreach ( $type_prefixes as $prefix ) {
				$any[]    = 'a.action LIKE %s';
				$values[] = $this->db->esc_like( $prefix . '.' ) . '%';
			}
			$clauses[] = '( ' . implode( ' OR ', $any ) . ' )';
		}

		if ( ! empty( $filters['workflow_ids'] ) ) {
			$in        = self::placeholders( $filters['workflow_ids'], '%d' );
			$clauses[] = '( a.workflow_id IN (' . $in . ') OR a.task_id IN ( SELECT r.task_id FROM %i r WHERE r.workflow_id IN (' . $in . ') ) )';
			$values    = array_merge( $values, $filters['workflow_ids'], array( $this->table( 'workflow_runs' ) ), $filters['workflow_ids'] );
		}

		if ( ! empty( $filters['campaign_ids'] ) ) {
			$in        = self::placeholders( $filters['campaign_ids'], '%d' );
			$clauses[] = '( a.campaign_id IN (' . $in . ') OR t.campaign_id IN (' . $in . ') )';
			$values    = array_merge( $values, $filters['campaign_ids'], $filters['campaign_ids'] );
		}

		$search = isset( $filters['search'] ) ? trim( (string) $filters['search'] ) : '';
		if ( '' !== $search ) {
			$like      = '%' . $this->db->esc_like( $search ) . '%';
			$any       = array( 't.title LIKE %s', 'c.title LIKE %s', 'a.actor_label LIKE %s' );
			$values    = array_merge( $values, array( $like, $like, $like ) );
			$by_action = $filters['search_actions'] ?? array();
			if ( array() !== $by_action ) {
				$any[]  = 'a.action IN (' . self::placeholders( $by_action, '%s' ) . ')';
				$values = array_merge( $values, $by_action );
			}
			$clauses[] = '( ' . implode( ' OR ', $any ) . ' )';
		}

		return array( implode( ' AND ', $clauses ), $values );
	}

	/**
	 * `%d, %d, %d` for a list.
	 *
	 * @param array<int, mixed> $values      Values.
	 * @param string            $placeholder `%d` or `%s`.
	 */
	private static function placeholders( array $values, string $placeholder ): string {
		return implode( ', ', array_fill( 0, count( $values ), $placeholder ) );
	}

	/**
	 * Cast a database row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return LogRow
	 */
	private static function hydrate( array $row ): array {
		$nullable_int    = static fn( $value ): ?int => null === $value ? null : (int) $value;
		$nullable_string = static fn( $value ): ?string => null === $value ? null : (string) $value;

		return array(
			'id'              => (int) $row['id'],
			'object_type'     => (string) $row['object_type'],
			'object_id'       => (int) $row['object_id'],
			'task_id'         => $nullable_int( $row['task_id'] ?? null ),
			'campaign_id'     => $nullable_int( $row['campaign_id'] ?? null ),
			'workflow_id'     => $nullable_int( $row['workflow_id'] ?? null ),
			'action'          => (string) $row['action'],
			'actor_id'        => (int) $row['actor_id'],
			'actor_label'     => $nullable_string( $row['actor_label'] ?? null ),
			'source'          => (string) $row['source'],
			'before_value'    => $nullable_string( $row['before_value'] ?? null ),
			'after_value'     => $nullable_string( $row['after_value'] ?? null ),
			'meta'            => $nullable_string( $row['meta'] ?? null ),
			'source_event_id' => $nullable_string( $row['source_event_id'] ?? null ),
			'created_at'      => (string) $row['created_at'],
			'task_title'      => $nullable_string( $row['task_title'] ?? null ),
			'campaign_title'  => $nullable_string( $row['campaign_title'] ?? null ),
		);
	}
}
