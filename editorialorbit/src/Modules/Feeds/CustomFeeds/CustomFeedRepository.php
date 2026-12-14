<?php
/**
 * `eorb_feeds` storage (data-model.md §3.40) and the feed rows of `eorb_publish_targets`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Soft delete keeps the row (and its slug) so its URLs answer `410 Gone`. Every save bumps
 * `settings_version`, which is part of the ETag.
 */
class CustomFeedRepository extends Repository {

	/**
	 * Whether `eorb_publish_targets` exists (the Sites module installed it).
	 *
	 * @var bool|null
	 */
	private ?bool $targets_table = null;

	/**
	 * One feed, soft-deleted included.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?Feed {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- primary key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'feeds' ), $id ), ARRAY_A );

		return is_array( $row ) ? Feed::from_row( $row ) : null;
	}

	/**
	 * One feed by slug, soft-deleted included.
	 *
	 * @param string $slug Slug.
	 */
	public function find_by_slug( string $slug ): ?Feed {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE slug = %s', $this->table( 'feeds' ), $slug ), ARRAY_A );

		return is_array( $row ) ? Feed::from_row( $row ) : null;
	}

	/**
	 * Live feeds, newest change first.
	 *
	 * @param string $search Name or slug contains.
	 * @param int    $page   Page (1-based).
	 * @param int    $per    Per page.
	 * @return array{feeds: list<Feed>, total: int}
	 */
	public function list( string $search = '', int $page = 1, int $per = 100 ): array {
		$where = 'deleted_at IS NULL';
		$args  = array( $this->table( 'feeds' ) );
		if ( '' !== $search ) {
			$like   = '%' . $this->db->esc_like( $search ) . '%';
			$where .= ' AND (name LIKE %s OR slug LIKE %s)';
			$args[] = $like;
			$args[] = $like;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds placeholders only.
		$total  = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $args ) );
		$args[] = $per;
		$args[] = max( 0, ( $page - 1 ) * $per );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds placeholders only.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A );

		return array(
			'feeds' => array_values( array_map( array( Feed::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) ),
			'total' => $total,
		);
	}

	/**
	 * IDs of every live feed.
	 *
	 * @return list<int>
	 */
	public function live_ids(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i WHERE deleted_at IS NULL', $this->table( 'feeds' ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Whether a slug is used by any feed (soft-deleted ones keep theirs).
	 *
	 * @param string $slug       Slug.
	 * @param int    $except_id  Feed to ignore.
	 */
	public function slug_taken( string $slug, int $except_id = 0 ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE slug = %s AND id <> %d', $this->table( 'feeds' ), $slug, $except_id ) );
	}

	/**
	 * Insert a feed.
	 *
	 * @param array<string, mixed> $data Columns (selection and extensions as arrays).
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $data ): int {
		$now = $this->now();

		return $this->insert_row(
			'feeds',
			self::encode( $data ) + array(
				'settings_version' => 1,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
	}

	/**
	 * Change a feed and bump its settings version.
	 *
	 * @param int                  $id   ID.
	 * @param array<string, mixed> $data Columns.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $data ): void {
		$data = self::encode( $data );
		$sets = array();
		$args = array( $this->table( 'feeds' ) );
		foreach ( $data as $column => $value ) {
			if ( null === $value ) {
				$sets[] = '%i = NULL';
				$args[] = $column;
				continue;
			}
			$sets[] = '%i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		$sets[] = 'settings_version = settings_version + 1';
		$sets[] = 'updated_at = %s';
		$args[] = $this->now();
		$args[] = $id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- every value is a placeholder.
		$result = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d', $args ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of feed %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}

	/**
	 * Soft-delete a feed.
	 *
	 * @param int $id ID.
	 */
	public function soft_delete( int $id ): void {
		$this->update( $id, array( 'deleted_at' => $this->now() ) );
	}

	/**
	 * Whether the publish targets table exists.
	 */
	public function has_targets(): bool {
		if ( null === $this->targets_table ) {
			$table = $this->table( 'publish_targets' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one schema check per request.
			$this->targets_table = $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );
		}

		return $this->targets_table;
	}

	/**
	 * Posts targeted at a feed: `post_id => target status` for live and scheduled targets.
	 *
	 * @param int $feed_id Feed.
	 * @return array<int, array{target_id: int, status: string, task_id: int}>
	 */
	public function targeted_posts( int $feed_id ): array {
		if ( ! $this->has_targets() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read (feed_status).
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT p.id AS target_id, p.status, p.task_id, t.post_id FROM %i p INNER JOIN %i t ON t.id = p.task_id WHERE p.target_type = 'feed' AND p.feed_id = %d AND p.status IN ('live', 'scheduled') AND t.post_id IS NOT NULL",
				$this->table( 'publish_targets' ),
				$this->table( 'tasks' ),
				$feed_id
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['post_id'] ] = array(
				'target_id' => (int) $row['target_id'],
				'status'    => (string) $row['status'],
				'task_id'   => (int) $row['task_id'],
			);
		}

		return $out;
	}

	/**
	 * Feed targets of one task (removed ones included).
	 *
	 * @param int $task_id Task.
	 * @return list<array<string, mixed>>
	 */
	public function targets_for_task( int $task_id ): array {
		if ( ! $this->has_targets() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE task_id = %d AND target_type = 'feed' ORDER BY id ASC", $this->table( 'publish_targets' ), $task_id ), ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * One feed target row.
	 *
	 * @param int $task_id Task.
	 * @param int $feed_id Feed.
	 * @return array<string, mixed>|null
	 */
	public function target( int $task_id, int $feed_id ): ?array {
		if ( ! $this->has_targets() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read (task_feed).
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM %i WHERE task_id = %d AND feed_id = %d AND target_type = 'feed'", $this->table( 'publish_targets' ), $task_id, $feed_id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Add a feed target.
	 *
	 * @param int    $task_id Task.
	 * @param int    $feed_id Feed.
	 * @param string $status  `live` or `scheduled`.
	 * @throws DatabaseException When the insert fails.
	 */
	public function add_target( int $task_id, int $feed_id, string $status ): int {
		$now = $this->now();

		return $this->insert_row(
			'publish_targets',
			array(
				'task_id'      => $task_id,
				'target_type'  => 'feed',
				'feed_id'      => $feed_id,
				'status'       => $status,
				'published_at' => 'live' === $status ? $now : null,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
	}

	/**
	 * Change a feed target's status.
	 *
	 * @param int    $target_id Target.
	 * @param string $status    `live`, `scheduled` or `removed`.
	 */
	public function set_target_status( int $target_id, string $status ): void {
		$now     = $this->now();
		$changes = array(
			'status'     => $status,
			'updated_at' => $now,
			'removed_at' => 'removed' === $status ? $now : null,
		);
		if ( 'live' === $status ) {
			$changes['published_at'] = $now;
		}
		$this->db->update( $this->table( 'publish_targets' ), $changes, array( 'id' => $target_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- primary key write.
	}

	/**
	 * Scheduled feed targets of a task's post.
	 *
	 * @param int $post_id Post.
	 * @return list<array{id: int, feed_id: int, task_id: int}>
	 */
	public function scheduled_for_post( int $post_id ): array {
		if ( ! $this->has_targets() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT p.id, p.feed_id, p.task_id FROM %i p INNER JOIN %i t ON t.id = p.task_id WHERE t.post_id = %d AND p.target_type = 'feed' AND p.status = 'scheduled'", $this->table( 'publish_targets' ), $this->table( 'tasks' ), $post_id ), ARRAY_A );

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'id'      => (int) $row['id'],
					'feed_id' => (int) $row['feed_id'],
					'task_id' => (int) $row['task_id'],
				),
				is_array( $rows ) ? $rows : array()
			)
		);
	}

	/**
	 * Every scheduled feed target whose post is published (to promote after publishing resumes).
	 *
	 * @return list<array{id: int, feed_id: int, task_id: int}>
	 */
	public function scheduled_with_published_post(): array {
		if ( ! $this->has_targets() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small set.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT p.id, p.feed_id, p.task_id FROM %i p INNER JOIN %i t ON t.id = p.task_id INNER JOIN %i w ON w.ID = t.post_id WHERE p.target_type = 'feed' AND p.status = 'scheduled' AND w.post_status = 'publish'", $this->table( 'publish_targets' ), $this->table( 'tasks' ), $this->db->posts ), ARRAY_A );

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'id'      => (int) $row['id'],
					'feed_id' => (int) $row['feed_id'],
					'task_id' => (int) $row['task_id'],
				),
				is_array( $rows ) ? $rows : array()
			)
		);
	}

	/**
	 * Mark every target of a feed removed; returns how many were live or scheduled.
	 *
	 * @param int $feed_id Feed.
	 */
	public function remove_targets_of_feed( int $feed_id ): int {
		if ( ! $this->has_targets() ) {
			return 0;
		}
		$now = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed write (feed_status).
		$count = $this->db->query( (string) $this->db->prepare( "UPDATE %i SET status = 'removed', removed_at = %s, updated_at = %s WHERE target_type = 'feed' AND feed_id = %d AND status <> 'removed'", $this->table( 'publish_targets' ), $now, $now, $feed_id ) );

		return (int) $count;
	}

	/**
	 * Count of live or scheduled targets per feed.
	 *
	 * @return array<int, int>
	 */
	public function target_counts(): array {
		if ( ! $this->has_targets() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- grouped count.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT feed_id, COUNT(*) AS n FROM %i WHERE target_type = 'feed' AND status IN ('live', 'scheduled') GROUP BY feed_id", $this->table( 'publish_targets' ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['feed_id'] ] = (int) $row['n'];
		}

		return $out;
	}

	/**
	 * JSON-encode the array columns.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return array<string, string|int|null>
	 */
	private static function encode( array $data ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = 'formats' === $key ? implode( ',', $value ) : Json::encode( $value );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? 1 : 0;
			}
			$out[ $key ] = null === $value || is_int( $value ) ? $value : (string) $value;
		}

		return $out;
	}
}
