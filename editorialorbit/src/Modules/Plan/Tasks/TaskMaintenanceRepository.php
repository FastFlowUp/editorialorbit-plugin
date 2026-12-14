<?php
/**
 * The SQL of the task backfill (R230) and the empty Add New clean-up (R231).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- maintenance reads and deletes; every value is a placeholder and IN lists are built from them.

/**
 * Posts of gated types that have no task, and Add New tasks that are still empty.
 */
class TaskMaintenanceRepository extends Repository {

	/**
	 * Activity a task gets just by being created from Add New: the task, its post link and the
	 * start of its workflow run. Anything else means someone touched it.
	 *
	 * @var list<string>
	 */
	public const CREATION_ACTIONS = array( 'task.created', 'task.post_linked', 'run.started', 'step.started' );

	/**
	 * Seconds around the task's creation in which its post and its creation activity are written.
	 */
	private const CREATION_WINDOW = 300;

	/**
	 * IDs of posts of these types, in these statuses (or any status the task rules allow when
	 * empty), that have no task, after a post ID, in ID order.
	 *
	 * @param string[] $post_types Post types.
	 * @param string[] $statuses   Only these statuses; empty for every status except NO_TASK_STATUSES.
	 * @param int      $after_id   Cursor: posts with a larger ID.
	 * @param int      $limit      Batch size.
	 * @return list<int>
	 */
	public function posts_without_task( array $post_types, array $statuses, int $after_id, int $limit ): array {
		if ( array() === $post_types ) {
			return array();
		}

		[ $where, $args ] = $this->without_task_where( $post_types, $statuses );
		$sql              = 'SELECT p.ID FROM %i p LEFT JOIN %i t ON t.post_id = p.ID WHERE ' . $where . ' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d';
		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$ids = $this->db->get_col( (string) $this->db->prepare( $sql, $this->db->posts, $this->table( 'tasks' ), ...array_merge( $args, array( $after_id, max( 1, $limit ) ) ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * How many posts of a type have no task, by status group.
	 *
	 * @param string[] $post_types Post types.
	 * @param string[] $statuses   Only these statuses; empty for every status except NO_TASK_STATUSES.
	 */
	public function count_without_task( array $post_types, array $statuses ): int {
		if ( array() === $post_types ) {
			return 0;
		}

		[ $where, $args ] = $this->without_task_where( $post_types, $statuses );
		$sql              = 'SELECT COUNT(*) FROM %i p LEFT JOIN %i t ON t.post_id = p.ID WHERE ' . $where;

		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		return (int) $this->db->get_var( (string) $this->db->prepare( $sql, $this->db->posts, $this->table( 'tasks' ), ...$args ) );
	}

	/**
	 * Add New tasks (`origin = editor`) created before `$before` that are still empty and
	 * untouched, with their draft posts (R231): no title, no content, no brief, no comments,
	 * no links, labels, fields, campaigns or dates, no activity beyond creation, and a draft
	 * post with no title, content, excerpt or featured image, unchanged since it was created.
	 *
	 * @param string   $before  UTC `Y-m-d H:i:s`: created and last changed before this.
	 * @param int      $limit   Batch size.
	 * @param int|null $task_id Only this task (the re-check before deleting).
	 * @return list<array{task_id: int, post_id: int}>
	 */
	public function empty_add_new_tasks( string $before, int $limit, ?int $task_id = null ): array {
		$actions = implode( ', ', array_fill( 0, count( self::CREATION_ACTIONS ), '%s' ) );
		$sql     = 'SELECT t.id AS task_id, t.post_id AS post_id FROM %i t'
			. ' INNER JOIN %i p ON p.ID = t.post_id'
			. ' LEFT JOIN %i c ON c.task_id = t.id'
			. " WHERE t.origin = 'editor' AND t.title = '' AND t.archived_at IS NULL"
			. ' AND t.created_at <= %s AND t.updated_at <= %s'
			. ' AND t.has_brief = 0 AND t.campaign_id IS NULL AND t.planned_at IS NULL AND t.due_at IS NULL'
			. ' AND t.template_id IS NULL AND t.refresh_of_task_id IS NULL AND t.completed_at IS NULL AND t.published_at IS NULL'
			. " AND p.post_status = 'draft' AND p.post_title = '' AND p.post_content = '' AND p.post_excerpt = ''"
			. ' AND p.post_modified_gmt <= %s'
			. ' AND p.post_modified_gmt BETWEEN DATE_SUB( t.created_at, INTERVAL %d SECOND ) AND DATE_ADD( t.created_at, INTERVAL %d SECOND )'
			. ' AND ( c.id IS NULL OR ( c.version = 1 AND c.word_count = 0 AND c.seo IS NULL AND c.featured_image_id IS NULL AND c.detached_at IS NULL ) )'
			. ' AND NOT EXISTS ( SELECT 1 FROM %i b WHERE b.task_id = t.id )'
			. ' AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.task_id = t.id )'
			. ' AND NOT EXISTS ( SELECT 1 FROM %i a WHERE a.task_id = t.id AND ( a.action NOT IN ( ' . $actions . ' ) OR a.created_at > DATE_ADD( t.created_at, INTERVAL %d SECOND ) ) )'
			. " AND NOT EXISTS ( SELECT 1 FROM %i a2 WHERE a2.object_type = 'task' AND a2.object_id = t.id AND ( a2.action NOT IN ( " . $actions . ' ) OR a2.created_at > DATE_ADD( t.created_at, INTERVAL %d SECOND ) ) )'
			. " AND NOT EXISTS ( SELECT 1 FROM %i w WHERE w.object_type = 'task' AND w.object_id = t.id AND w.source <> 'auto' )"
			. ' AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.task_id = t.id OR l.linked_task_id = t.id )'
			. " AND NOT EXISTS ( SELECT 1 FROM %i o WHERE o.object_type = 'task' AND o.object_id = t.id )"
			. " AND NOT EXISTS ( SELECT 1 FROM %i f WHERE f.object_type = 'task' AND f.object_id = t.id )"
			. ' AND NOT EXISTS ( SELECT 1 FROM %i tc WHERE tc.task_id = t.id )'
			. ' AND NOT EXISTS ( SELECT 1 FROM %i pc WHERE pc.task_id = t.id )'
			. " AND NOT EXISTS ( SELECT 1 FROM %i pm WHERE pm.post_id = p.ID AND pm.meta_key = '_thumbnail_id' )"
			. ( null === $task_id ? '' : ' AND t.id = %d' )
			. ' ORDER BY t.id ASC LIMIT %d';

		$args = array_merge(
			array( $this->table( 'tasks' ), $this->db->posts, $this->table( 'contents' ), $before, $before, $before, self::CREATION_WINDOW, self::CREATION_WINDOW ),
			array( $this->table( 'briefs' ), $this->table( 'comments' ), $this->table( 'activity' ) ),
			self::CREATION_ACTIONS,
			array( self::CREATION_WINDOW, $this->table( 'activity' ) ),
			self::CREATION_ACTIONS,
			array(
				self::CREATION_WINDOW,
				$this->table( 'watchers' ),
				$this->table( 'task_links' ),
				$this->table( 'object_terms' ),
				$this->table( 'field_values' ),
				$this->table( 'task_campaigns' ),
				$this->table( 'preview_copies' ),
				$this->db->postmeta,
			),
			null === $task_id ? array() : array( $task_id ),
			array( max( 1, $limit ) )
		);

		$rows = $this->db->get_results( (string) $this->db->prepare( $sql, ...$args ), ARRAY_A );

		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[] = array(
				'task_id' => (int) $row['task_id'],
				'post_id' => (int) $row['post_id'],
			);
		}

		return $found;
	}

	/**
	 * Delete an empty task and what was made with it: its content and versions, its workflow
	 * run, step runs and reviews, its watchers and its notifications. The activity log is
	 * append-only (data-model §3.11), so its creation entries stay.
	 *
	 * @param int $task_id Task.
	 */
	public function delete_task( int $task_id ): void {
		$this->transaction(
			function () use ( $task_id ): void {
				$this->db->query( (string) $this->db->prepare( 'DELETE r FROM %i r INNER JOIN %i s ON s.id = r.step_run_id WHERE s.task_id = %d', $this->table( 'step_reviews' ), $this->table( 'step_runs' ), $task_id ) );
				$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE task_id = %d', $this->table( 'step_runs' ), $task_id ) );
				$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE task_id = %d', $this->table( 'workflow_runs' ), $task_id ) );
				$this->db->query( (string) $this->db->prepare( 'DELETE v FROM %i v INNER JOIN %i c ON c.id = v.content_id WHERE c.task_id = %d', $this->table( 'content_versions' ), $this->table( 'contents' ), $task_id ) );
				$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE task_id = %d', $this->table( 'contents' ), $task_id ) );
				$this->db->query( (string) $this->db->prepare( "DELETE FROM %i WHERE object_type = 'task' AND object_id = %d", $this->table( 'watchers' ), $task_id ) );
				$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE task_id = %d', $this->table( 'notifications' ), $task_id ) );
				$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE id = %d', $this->table( 'tasks' ), $task_id ) );
			}
		);
	}

	/**
	 * WHERE for posts of gated types without a task.
	 *
	 * @param string[] $post_types Post types.
	 * @param string[] $statuses   Only these statuses; empty for every status except NO_TASK_STATUSES.
	 * @return array{0: string, 1: list<string>}
	 */
	private function without_task_where( array $post_types, array $statuses ): array {
		$post_types = array_values( array_map( 'strval', $post_types ) );
		$where      = 'p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $post_types ), '%s' ) ) . ' ) AND t.id IS NULL';
		$args       = $post_types;

		if ( array() === $statuses ) {
			$where .= ' AND p.post_status NOT IN ( ' . implode( ', ', array_fill( 0, count( PostLinker::NO_TASK_STATUSES ), '%s' ) ) . ' )';
			$args   = array_merge( $args, PostLinker::NO_TASK_STATUSES );
		} else {
			$statuses = array_values( array_map( 'strval', $statuses ) );
			$where   .= ' AND p.post_status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )';
			$args     = array_merge( $args, $statuses );
		}

		return array( $where, $args );
	}
}
