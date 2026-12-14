<?php
/**
 * Rows of `eorb_preview_copies` and the `eorb-preview` posts they point to (data-model.md §3.35).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Previews;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * One row per task per site (`site_id = 0` is this site, M1). The SQL of the preview copies
 * lives here only (codebase.md §4).
 *
 * @phpstan-type PreviewRow array{id: int, task_id: int, site_id: int, remote_post_id: int|null, content_hash: string|null, last_previewed_at: string, cleanup_at: string, deleted_at: string|null}
 */
class PreviewRepository extends Repository {

	/**
	 * The preview-copy post status (data-model.md §4; Uninstaller deletes posts in it).
	 */
	public const STATUS = 'eorb-preview';

	/**
	 * The row of a task on a site, deleted or not.
	 *
	 * @param int $task_id Task.
	 * @param int $site_id Site (0 = this site).
	 * @phpstan-return PreviewRow|null
	 */
	public function find( int $task_id, int $site_id = 0 ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; read after write.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d AND site_id = %d', $this->table( 'preview_copies' ), $task_id, $site_id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The row whose copy is a post on this site.
	 *
	 * @param int $post_id Copy post.
	 * @phpstan-return PreviewRow|null
	 */
	public function find_by_post( int $post_id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; read after write.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE site_id = 0 AND remote_post_id = %d AND deleted_at IS NULL', $this->table( 'preview_copies' ), $post_id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Insert or refresh the row of a task on a site (one per task per site), live again.
	 *
	 * @param int         $task_id      Task.
	 * @param int         $site_id      Site (0 = this site).
	 * @param int         $post_id      Copy post on that site.
	 * @param string|null $content_hash Content hash previewed.
	 * @param string      $now          Last preview (UTC, database format).
	 * @param string      $cleanup_at   When the copy goes (UTC, database format).
	 */
	public function save( int $task_id, int $site_id, int $post_id, ?string $content_hash, string $now, string $cleanup_at ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; one statement keeps the row unique under races.
		$this->db->query(
			(string) $this->db->prepare(
				'INSERT INTO %i (task_id, site_id, remote_post_id, content_hash, last_previewed_at, cleanup_at, deleted_at) VALUES (%d, %d, %d, %s, %s, %s, NULL)
				ON DUPLICATE KEY UPDATE remote_post_id = VALUES(remote_post_id), content_hash = VALUES(content_hash), last_previewed_at = VALUES(last_previewed_at), cleanup_at = VALUES(cleanup_at), deleted_at = NULL',
				$this->table( 'preview_copies' ),
				$task_id,
				$site_id,
				$post_id,
				(string) $content_hash,
				$now,
				$cleanup_at
			)
		);
	}

	/**
	 * Live rows of this site whose cleanup time has come.
	 *
	 * @param string $now   Now (UTC, database format).
	 * @param int    $limit Batch size.
	 * @phpstan-return list<PreviewRow>
	 */
	public function due( string $now, int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; job batch.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE site_id = 0 AND deleted_at IS NULL AND cleanup_at <= %s ORDER BY cleanup_at, id LIMIT %d', $this->table( 'preview_copies' ), $now, $limit ), ARRAY_A );

		return array_values( array_map( array( self::class, 'shape' ), $rows ?? array() ) );
	}

	/**
	 * Mark a row's copy deleted.
	 *
	 * @param int    $id  Row.
	 * @param string $now Now (UTC, database format).
	 */
	public function mark_deleted( int $id, string $now ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET deleted_at = %s WHERE id = %d', $this->table( 'preview_copies' ), $now, $id ) );
	}

	/**
	 * `eorb-preview` posts created before a time that no live row of this site points to.
	 *
	 * @param string $before Created before (UTC, database format).
	 * @param int    $limit  Batch size.
	 * @return list<int>
	 */
	public function orphan_post_ids( string $before, int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; job batch.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT p.ID FROM %i p LEFT JOIN %i c ON c.site_id = 0 AND c.remote_post_id = p.ID AND c.deleted_at IS NULL
				WHERE p.post_status = %s AND p.post_date_gmt < %s AND c.id IS NULL ORDER BY p.ID LIMIT %d',
				$this->db->posts,
				$this->table( 'preview_copies' ),
				self::STATUS,
				$before,
				$limit
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * IDs of every `eorb-preview` post on this site (for SEO plugin sitemap exclusions).
	 *
	 * @param int $limit Most to return.
	 * @return list<int>
	 */
	public function preview_post_ids( int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; sitemap builds only.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT ID FROM %i WHERE post_status = %s ORDER BY ID LIMIT %d', $this->db->posts, self::STATUS, $limit ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Typed row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @phpstan-return PreviewRow
	 */
	private static function shape( array $row ): array {
		$str = static fn( string $key ): ?string => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;

		return array(
			'id'                => (int) ( $row['id'] ?? 0 ),
			'task_id'           => (int) ( $row['task_id'] ?? 0 ),
			'site_id'           => (int) ( $row['site_id'] ?? 0 ),
			'remote_post_id'    => isset( $row['remote_post_id'] ) && is_numeric( $row['remote_post_id'] ) ? (int) $row['remote_post_id'] : null,
			'content_hash'      => $str( 'content_hash' ),
			'last_previewed_at' => (string) $str( 'last_previewed_at' ),
			'cleanup_at'        => (string) $str( 'cleanup_at' ),
			'deleted_at'        => $str( 'deleted_at' ),
		);
	}
}
