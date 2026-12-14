<?php
/**
 * Tasks (`eorb_tasks`, R13) and the small reads the task shape needs.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Capabilities\Lookups\TaskFacts;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Core\Locale\LocaleDefaults;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for tasks. Also answers TaskLookup for the meta capabilities (capabilities.md
 * §3). Rows are kept in a per-request cache so list visibility checks don't query each task
 * again. Run steps join the facts when the Workflows engine fills `current_run_id` (M1-T31).
 */
class TaskRepository extends Repository implements TaskLookup {

	/**
	 * Columns a write may set.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'post_id'            => '%d',
		'post_type'          => '%s',
		'title'              => '%s',
		'status'             => '%s',
		'campaign_id'        => '%d',
		'assignee_id'        => '%d',
		'created_by'         => '%d',
		'planned_at'         => '%s',
		'planned_all_day'    => '%d',
		'due_at'             => '%s',
		'current_run_id'     => '%d',
		'has_brief'          => '%d',
		'is_sent_back'       => '%d',
		'is_overdue'         => '%d',
		'origin'             => '%s',
		'template_id'        => '%d',
		'scheduled_by'       => '%d',
		'published_at'       => '%s',
		'completed_at'       => '%s',
		'reopened_at'        => '%s',
		'archived_at'        => '%s',
		'archived_reason'    => '%s',
		'locale'             => '%s',
		'translation_group'  => '%d',
		'refresh_of_task_id' => '%d',
		'ai_assisted'        => '%d',
		'ai_share'           => '%d',
		'ai_disclosure'      => '%s',
		'created_at'         => '%s',
		'updated_at'         => '%s',
	);

	/**
	 * Tasks read in this request, by ID.
	 *
	 * @var array<int, Task|null>
	 */
	private array $cache = array();

	/**
	 * Post ID => task ID (0 = no task), filled only by prime_by_posts() and emptied by any
	 * task write through this repository.
	 *
	 * @var array<int, int>
	 */
	private array $by_post = array();

	/**
	 * TaskLookup: the facts the meta capabilities read, archived tasks included.
	 *
	 * @param int $id Task ID.
	 */
	public function find( int $id ): ?TaskFacts {
		$task = $this->get( $id );

		if ( null === $task ) {
			return null;
		}

		return new TaskFacts( $task->id, $task->created_by, $task->post_id, $task->assignee_id );
	}

	/**
	 * One task, archived or not.
	 *
	 * @param int $id Task ID.
	 */
	public function get( int $id ): ?Task {
		if ( $id <= 0 ) {
			return null;
		}

		if ( ! array_key_exists( $id, $this->cache ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- per-request cache above.
			$row = $this->db->get_row(
				$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'tasks' ), $id ),
				ARRAY_A
			);

			$this->cache[ $id ] = is_array( $row ) ? Task::from_row( $row ) : null;
		}

		return $this->cache[ $id ];
	}

	/**
	 * Several tasks, in the order asked (missing IDs left out).
	 *
	 * @param array<int, int> $ids Task IDs.
	 * @return list<Task>
	 */
	public function get_many( array $ids ): array {
		$missing = array_values( array_filter( $ids, fn( int $id ): bool => $id > 0 && ! array_key_exists( $id, $this->cache ) ) );

		foreach ( array_chunk( $missing, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE id IN ($placeholders)", $this->table( 'tasks' ), ...$chunk ), ARRAY_A );

			foreach ( $chunk as $id ) {
				$this->cache[ $id ] = null;
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$task                     = Task::from_row( $row );
				$this->cache[ $task->id ] = $task;
			}
		}

		$tasks = array();
		foreach ( $ids as $id ) {
			if ( isset( $this->cache[ $id ] ) ) {
				$tasks[] = $this->cache[ $id ];
			}
		}
		$this->hint_for_read( $tasks );

		return $tasks;
	}

	/**
	 * A list is about to read these tasks' runs and campaigns: let those repositories read
	 * them at once (ReadMemo hints `tasks` and `campaigns`).
	 *
	 * @param array<int, Task> $tasks Tasks.
	 */
	public function hint_for_read( array $tasks ): void {
		ReadMemo::hint( 'tasks', array_map( static fn( Task $task ): int => $task->id, $tasks ) );
		ReadMemo::hint( 'campaigns', array_filter( array_map( static fn( Task $task ): int => (int) $task->campaign_id, $tasks ) ) );
	}

	/**
	 * The task linked to a post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function find_by_post( int $post_id ): ?Task {
		if ( array_key_exists( $post_id, $this->by_post ) ) {
			return 0 === $this->by_post[ $post_id ] ? null : $this->get( $this->by_post[ $post_id ] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read.
		$id = $this->db->get_var(
			$this->db->prepare( 'SELECT id FROM %i WHERE post_id = %d', $this->table( 'tasks' ), $post_id )
		);

		return null === $id ? null : $this->get( (int) $id );
	}

	/**
	 * Read the tasks of a page of posts at once (the Posts list), so find_by_post() for those
	 * posts runs no query. Kept until the next task write through this repository.
	 *
	 * @param array<int, int> $post_ids Post IDs.
	 */
	public function prime_by_posts( array $post_ids ): void {
		$post_ids = array_values( array_filter( array_unique( array_map( 'intval', $post_ids ) ), fn( int $id ): bool => $id > 0 && ! array_key_exists( $id, $this->by_post ) ) );

		$tasks = array();
		foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE post_id IN ($placeholders)", $this->table( 'tasks' ), ...$chunk ), ARRAY_A );

			foreach ( $chunk as $post_id ) {
				$this->by_post[ $post_id ] = 0;
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$task                                  = Task::from_row( $row );
				$this->cache[ $task->id ]              = $task;
				$this->by_post[ (int) $task->post_id ] = $task->id;
				$tasks[]                               = $task;
			}
		}

		$this->hint_for_read( $tasks );
	}

	/**
	 * Insert a task and return its ID. A task without a locale gets the site's locale, whatever
	 * created it (R54d, LocaleDefaults).
	 *
	 * @param array<string, string|int|null> $data Column => value (unknown columns ignored).
	 * @throws DatabaseException When the insert fails (e.g. the post is already linked).
	 */
	public function insert( array $data ): int {
		$now  = $this->now();
		$data = LocaleDefaults::with_default( array_intersect_key( $data, self::COLUMNS ) ) + array(
			'created_at' => $now,
			'updated_at' => $now,
		);

		$data   = array_filter( $data, static fn( $value ): bool => null !== $value );
		$format = array();
		foreach ( array_keys( $data ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		$this->by_post = array();
		$suppress      = $this->db->suppress_errors( true );
		try {
			return $this->insert_row( 'tasks', $data, $format );
		} finally {
			$this->db->suppress_errors( $suppress );
		}
	}

	/**
	 * Update columns of a task (null writes NULL) and touch `updated_at`.
	 *
	 * @param int                            $id      Task ID.
	 * @param array<string, string|int|null> $changes Column => value.
	 * @throws DatabaseException When the update fails (e.g. the post is already linked).
	 */
	public function update( int $id, array $changes ): void {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		if ( ! isset( $changes['updated_at'] ) ) {
			$changes['updated_at'] = $this->now();
		}

		$format = array();
		foreach ( array_keys( $changes ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'tasks' ), $changes, array( 'id' => $id ), $format, array( '%d' ) );
		$this->db->suppress_errors( $suppress );

		unset( $this->cache[ $id ] );
		$this->by_post = array();

		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of task %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}

	/**
	 * Update a task only if nobody changed it since `$updated_at` (optimistic concurrency, in
	 * one conditional `UPDATE`): of two writes made from the same version, one returns false.
	 *
	 * @param int                            $id         Task ID.
	 * @param array<string, string|int|null> $changes    Column => value.
	 * @param string                         $updated_at The `updated_at` the change was made from.
	 * @throws DatabaseException When the update fails.
	 */
	public function update_if_unchanged( int $id, array $changes, string $updated_at ): bool {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		if ( ! isset( $changes['updated_at'] ) ) {
			$changes['updated_at'] = $this->now();
		}

		$format = array();
		foreach ( array_keys( $changes ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row conditional write.
		$result = $this->db->update(
			$this->table( 'tasks' ),
			$changes,
			array(
				'id'         => $id,
				'updated_at' => $updated_at,
			),
			$format,
			array( '%d', '%s' )
		);
		$this->db->suppress_errors( $suppress );

		unset( $this->cache[ $id ] );
		$this->by_post = array();

		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of task %d failed: %s', $id, $this->db->last_error ) ) );
		}
		if ( $result > 0 ) {
			return true;
		}

		// Nothing changed: a match that wrote the same values (same second) is not a conflict.
		$current = $this->get( $id );

		return null !== $current && $current->updated_at === $updated_at;
	}

	/**
	 * Forget cached rows (after writes made elsewhere).
	 *
	 * @param int|null $id Task ID, or null for all.
	 */
	public function forget( ?int $id = null ): void {
		$this->by_post = array();
		if ( null === $id ) {
			$this->cache = array();
			return;
		}

		unset( $this->cache[ $id ] );
	}

	/**
	 * IDs of the tasks matching a query, in its order.
	 *
	 * @param TaskQuery          $query        Filters.
	 * @param array<int, string> $status_order Status slugs in board order (for `orderby=status`).
	 * @return list<int>
	 */
	public function search_ids( TaskQuery $query, array $status_order ): array {
		$tasks = $this->table( 'tasks' );
		$where = array( $query->archived ? 't.archived_at IS NOT NULL' : 't.archived_at IS NULL' );
		$args  = array( $tasks );
		$join  = '';

		$date = 't.planned_at';
		if ( $query->scheduled_mode ) {
			$date    = 'COALESCE(t.published_at, t.planned_at)';
			$where[] = "t.status IN ('scheduled','published')";
		}
		if ( null !== $query->start ) {
			$where[] = "$date >= %s";
			$args[]  = $query->start;
		}
		if ( null !== $query->end ) {
			$where[] = "$date <= %s";
			$args[]  = $query->end;
		}
		if ( $query->unscheduled ) {
			$where[] = 't.planned_at IS NULL';
		}

		if ( array() !== $query->statuses ) {
			$parts = array();
			foreach ( $query->statuses as $status ) {
				if ( 'needs-changes' === $status ) {
					$parts[] = "(t.status = 'draft' AND t.is_sent_back = 1)";
				} elseif ( 'draft' === $status ) {
					$parts[] = "(t.status = 'draft' AND t.is_sent_back = 0)";
				} else {
					$parts[] = 't.status = %s';
					$args[]  = $status;
				}
			}
			$where[] = '(' . implode( ' OR ', $parts ) . ')';
		}

		if ( null !== $query->ids ) {
			if ( array() === $query->ids ) {
				$where[] = '1 = 0';
			} else {
				self::in( $where, $args, 't.id', $query->ids, '%d' );
			}
		}

		self::in( $where, $args, 't.post_type', $query->post_types, '%s' );
		self::in( $where, $args, 't.assignee_id', $query->assignees, '%d' );
		self::in( $where, $args, 't.created_by', $query->authors, '%d' );

		if ( array() !== $query->categories ) {
			$placeholders = implode( ',', array_fill( 0, count( $query->categories ), '%d' ) );
			$where[]      = "t.post_id IN (SELECT tr.object_id FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'category' AND tt.term_id IN ($placeholders))";
			array_push( $args, $this->db->term_relationships, $this->db->term_taxonomy, ...$query->categories );
		}

		if ( array() !== $query->campaign_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $query->campaign_ids ), '%d' ) );
			$where[]      = "(t.campaign_id IN ($placeholders) OR t.id IN (SELECT tc.task_id FROM %i tc WHERE tc.campaign_id IN ($placeholders)))";
			array_push( $args, ...$query->campaign_ids );
			$args[] = $this->table( 'task_campaigns' );
			array_push( $args, ...$query->campaign_ids );
		}

		if ( null !== $query->ai_assisted ) {
			$where[] = $query->ai_assisted ? 't.ai_assisted = 1' : 't.ai_assisted = 0';
		}
		if ( $query->overdue ) {
			$where[] = "(t.is_overdue = 1 OR (t.due_at IS NOT NULL AND t.due_at < %s AND t.status <> 'published'))";
			$args[]  = $this->now();
		}
		if ( $query->no_post ) {
			$where[] = 't.post_id IS NULL';
		}
		if ( $query->no_campaign ) {
			$where[] = 't.campaign_id IS NULL';
		}
		if ( $query->waiting ) {
			$where[] = "EXISTS (SELECT 1 FROM %i l INNER JOIN %i d ON d.id = l.linked_task_id WHERE l.task_id = t.id AND l.type = 'depends_on' AND d.status <> 'published' AND d.completed_at IS NULL AND d.archived_at IS NULL)";
			array_push( $args, $this->table( 'task_links' ), $tasks );
		}
		if ( null !== $query->assigned_to ) {
			$where[] = 't.assignee_id = %d';
			$args[]  = $query->assigned_to;
		}
		if ( null !== $query->created_by ) {
			$where[] = 't.created_by = %d';
			$args[]  = $query->created_by;
		}
		if ( null !== $query->watched_by ) {
			$where[] = "t.id IN (SELECT w.object_id FROM %i w WHERE w.object_type = 'task' AND w.user_id = %d AND w.source <> 'off')";
			array_push( $args, $this->table( 'watchers' ), $query->watched_by );
		}
		if ( null !== $query->ref_id ) {
			$where[] = 't.id = %d';
			$args[]  = $query->ref_id;
		} elseif ( '' !== $query->search ) {
			$where[] = 't.title LIKE %s';
			$args[]  = '%' . $this->db->esc_like( $query->search ) . '%';
		}

		$direction = 'DESC' === $query->order ? 'DESC' : 'ASC';
		switch ( $query->orderby ) {
			case 'title':
				$order = "t.title $direction";
				break;
			case 'post_type':
				$order = "t.post_type $direction";
				break;
			case 'due_at':
				$order = "t.due_at IS NULL, t.due_at $direction";
				break;
			case 'updated_at':
				$order = "t.updated_at $direction";
				break;
			case 'assignee':
				$join  = ' LEFT JOIN %i u ON u.ID = t.assignee_id';
				$args  = array_merge( array( $tasks, $this->db->users ), array_slice( $args, 1 ) );
				$order = "u.display_name IS NULL, u.display_name $direction";
				break;
			case 'status':
				$order = array() === $status_order
					? "t.status $direction"
					: 'FIELD(t.status, ' . implode( ',', array_fill( 0, count( $status_order ), '%s' ) ) . ") $direction";
				array_push( $args, ...$status_order );
				break;
			default:
				$order = "$date IS NULL, $date $direction";
		}

		$sql = 'SELECT t.id FROM %i t' . $join . ' WHERE ' . implode( ' AND ', $where ) . " ORDER BY $order, t.id ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- every value is a placeholder.
		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$ids = $this->db->get_col( $this->db->prepare( $sql, ...$args ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Which of the tasks the user watches, and how many watch each (`eorb_watchers`).
	 *
	 * @param array<int, int> $ids     Task IDs.
	 * @param int             $user_id User.
	 * @return array<int, array{watching: bool, count: int}>
	 */
	public function watch_state( array $ids, int $user_id ): array {
		$state = array();
		foreach ( $ids as $id ) {
			$state[ $id ] = array(
				'watching' => false,
				'count'    => 0,
			);
		}
		if ( array() === $ids ) {
			return $state;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT object_id, user_id FROM %i WHERE object_type = 'task' AND source <> 'off' AND object_id IN ($placeholders)", $this->table( 'watchers' ), ...$ids ), ARRAY_A );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id = (int) $row['object_id'];
			++$state[ $id ]['count'];
			if ( (int) $row['user_id'] === $user_id ) {
				$state[ $id ]['watching'] = true;
			}
		}

		return $state;
	}

	/**
	 * Open dependencies of each task: the tasks it depends on that aren't published, completed or
	 * archived (EO-PLAN-037, Plan rule 14).
	 *
	 * @param array<int, int> $ids Task IDs.
	 * @return array<int, list<int>>
	 */
	public function waiting_on( array $ids ): array {
		$waiting = array_fill_keys( $ids, array() );
		if ( array() === $ids ) {
			return $waiting;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT l.task_id, l.linked_task_id FROM %i l INNER JOIN %i d ON d.id = l.linked_task_id WHERE l.type = 'depends_on' AND d.status <> 'published' AND d.completed_at IS NULL AND d.archived_at IS NULL AND l.task_id IN ($placeholders) ORDER BY l.linked_task_id", $this->table( 'task_links' ), $this->table( 'tasks' ), ...$ids ), ARRAY_A );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$waiting[ (int) $row['task_id'] ][] = (int) $row['linked_task_id'];
		}

		return $waiting;
	}

	/**
	 * Add `column IN (…)` for a non-empty list.
	 *
	 * @param array                  $where  WHERE parts.
	 * @param array                  $args   Placeholder values.
	 * @param string                 $column Column.
	 * @param list<int>|list<string> $values Values.
	 * @param string                 $format `%d` or `%s`.
	 * @phpstan-param array<int, string> $where
	 * @phpstan-param array<int, mixed> $args
	 */
	private static function in( array &$where, array &$args, string $column, array $values, string $format ): void {
		if ( array() === $values ) {
			return;
		}

		$where[] = $column . ' IN (' . implode( ',', array_fill( 0, count( $values ), $format ) ) . ')';
		array_push( $args, ...$values );
	}
}
