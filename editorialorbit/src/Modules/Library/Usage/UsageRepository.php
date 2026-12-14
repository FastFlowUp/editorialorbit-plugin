<?php
/**
 * `eorb_asset_usage` (data-model.md §3.20): which posts use which attachments, and how.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Usage;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the repository owns this table.

/**
 * Rebuilds one post's rows in a transaction and keeps `usage_count` / `last_used_at` in
 * `eorb_assets_meta` up to date (jobs.md `eorb_usage_index_post`).
 */
class UsageRepository extends Repository {

	/**
	 * Replace a post's usage rows.
	 *
	 * @param int                $post_id Post.
	 * @param array<int, string> $uses    Attachment ID => context (one context per attachment and post).
	 * @return list<int> Attachments whose counters changed.
	 */
	public function replace_for_post( int $post_id, array $uses ): array {
		// Not in a transaction: a nested START TRANSACTION would commit the caller's (rows are
		// keyed by attachment, post and context, so a rerun repairs a half-finished one).
		return ( function () use ( $post_id, $uses ): array {
				$table  = $this->table( 'asset_usage' );
				$now    = $this->now();
				$before = array_map( 'intval', $this->db->get_col( $this->db->prepare( 'SELECT attachment_id FROM %i WHERE post_id = %d', $table, $post_id ) ) );
				$first  = array();
			foreach ( (array) $this->db->get_results( $this->db->prepare( 'SELECT attachment_id, context, first_seen_at FROM %i WHERE post_id = %d', $table, $post_id ), ARRAY_A ) as $row ) {
				$first[ $row['attachment_id'] . ':' . $row['context'] ] = (string) $row['first_seen_at'];
			}

				$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE post_id = %d', $table, $post_id ) );
			foreach ( $uses as $attachment_id => $context ) {
				$this->db->insert(
					$table,
					array(
						'attachment_id' => (int) $attachment_id,
						'post_id'       => $post_id,
						'context'       => substr( $context, 0, 20 ),
						'first_seen_at' => $first[ $attachment_id . ':' . $context ] ?? $now,
						'last_seen_at'  => $now,
					),
					array( '%d', '%d', '%s', '%s', '%s' )
				);
			}

				$touched = array_values( array_unique( array_merge( $before, array_map( 'intval', array_keys( $uses ) ) ) ) );
				$this->refresh_counters( $touched );

				return $touched;
		} )();
	}

	/**
	 * Remove a post's rows (post deleted).
	 *
	 * @param int $post_id Post.
	 */
	public function delete_for_post( int $post_id ): void {
		$this->replace_for_post( $post_id, array() );
	}

	/**
	 * Posts that use an attachment: `[{post_id, context}]`.
	 *
	 * @param int $attachment_id Attachment.
	 * @return list<array{post_id: int, context: string}>
	 */
	public function posts_using( int $attachment_id ): array {
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT post_id, context FROM %i WHERE attachment_id = %d ORDER BY last_seen_at DESC, post_id DESC', $this->table( 'asset_usage' ), $attachment_id ), ARRAY_A );

		return array_map(
			static fn( $row ): array => array(
				'post_id' => (int) $row['post_id'],
				'context' => (string) $row['context'],
			),
			(array) $rows
		);
	}

	/**
	 * Every row of a post: attachment ID => context.
	 *
	 * @param int $post_id Post.
	 * @return array<int, string>
	 */
	public function for_post( int $post_id ): array {
		$out = array();
		foreach ( (array) $this->db->get_results( $this->db->prepare( 'SELECT attachment_id, context FROM %i WHERE post_id = %d', $this->table( 'asset_usage' ), $post_id ), ARRAY_A ) as $row ) {
			$out[ (int) $row['attachment_id'] ] = (string) $row['context'];
		}

		return $out;
	}

	/**
	 * Move every use of some attachments to another (duplicate merge).
	 *
	 * @param array<int, int> $from Attachments merged away.
	 * @param int             $to   Kept attachment.
	 */
	public function repoint( array $from, int $to ): void {
		$table = $this->table( 'asset_usage' );
		foreach ( $from as $id ) {
			$this->db->query( (string) $this->db->prepare( 'UPDATE IGNORE %i SET attachment_id = %d WHERE attachment_id = %d', $table, $to, $id ) );
			$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE attachment_id = %d', $table, $id ) );
		}
		$this->refresh_counters( array_merge( $from, array( $to ) ) );
	}

	/**
	 * Post IDs after a cursor for the scan batch: posts of public types, not revisions.
	 *
	 * @param array<int, string> $post_types Post types.
	 * @param int                $after_id   Cursor.
	 * @param int                $limit      Batch.
	 * @return list<int>
	 */
	public function posts_after( array $post_types, int $after_id, int $limit ): array {
		if ( array() === $post_types ) {
			return array();
		}
		$holders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$ids     = $this->db->get_col(
			$this->db->prepare(
				// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
				"SELECT ID FROM {$this->db->posts} WHERE post_type IN ($holders) AND post_status NOT IN ('auto-draft','trash','inherit') AND ID > %d ORDER BY ID LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table and placeholders.
				array_merge( $post_types, array( $after_id, $limit ) )
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Recompute `usage_count` and `last_used_at` for attachments.
	 *
	 * @param array<int, int> $ids Attachments.
	 */
	public function refresh_counters( array $ids ): void {
		$usage = $this->table( 'asset_usage' );
		$meta  = $this->table( 'assets_meta' );
		$now   = $this->now();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			$row  = $this->db->get_row( $this->db->prepare( 'SELECT COUNT(DISTINCT post_id) AS uses, MAX(last_seen_at) AS last_used FROM %i WHERE attachment_id = %d', $usage, $id ), ARRAY_A );
			$uses = (int) ( $row['uses'] ?? 0 );
			$last = $row['last_used'] ?? null;
			if ( null === $last ) {
				$this->db->query( (string) $this->db->prepare( 'INSERT INTO %i (attachment_id, usage_count, updated_at) VALUES (%d, %d, %s) ON DUPLICATE KEY UPDATE usage_count = VALUES(usage_count), updated_at = VALUES(updated_at)', $meta, $id, $uses, $now ) );
				continue;
			}
			$this->db->query( (string) $this->db->prepare( 'INSERT INTO %i (attachment_id, usage_count, last_used_at, updated_at) VALUES (%d, %d, %s, %s) ON DUPLICATE KEY UPDATE usage_count = VALUES(usage_count), last_used_at = VALUES(last_used_at), updated_at = VALUES(updated_at)', $meta, $id, $uses, (string) $last, $now ) );
		}
	}
}
// phpcs:enable
