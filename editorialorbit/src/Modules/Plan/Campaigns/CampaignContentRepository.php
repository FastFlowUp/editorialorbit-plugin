<?php
/**
 * Reads for the campaign Content tab (EO-PLAN-031, M1-T106): the editor content of tasks
 * (`eorb_contents`) and the files of tasks and campaigns (`eorb_attachments`).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only, batched: one query for every task's article and one for every file, whatever the
 * number of tasks (a campaign page can show hundreds).
 *
 * @phpstan-type ArticleRow array{task_id: int, post_id: int|null, word_count: int, featured_image_id: int|null, updated_at: string}
 * @phpstan-type FileRow array{id: int, object_type: string, object_id: int, attachment_id: int, kind: string, created_at: string}
 */
class CampaignContentRepository extends Repository {

	/**
	 * Most IDs in one `IN ()` list.
	 */
	private const CHUNK = 500;

	/**
	 * The editor content of tasks, by task ID (tasks without content are left out).
	 *
	 * @param int[] $task_ids Task IDs.
	 * @return array<int, ArticleRow>
	 */
	public function articles( array $task_ids ): array {
		$out = array();
		foreach ( array_chunk( self::clean_ids( $task_ids ), self::CHUNK ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT task_id, post_id, word_count, featured_image_id, updated_at FROM %i WHERE task_id IN ($placeholders)";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above; read once per request.
			$rows = $this->db->get_results( $this->db->prepare( $sql, array_merge( array( $this->table( 'contents' ) ), $chunk ) ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$task_id         = (int) $row['task_id'];
				$out[ $task_id ] = array(
					'task_id'           => $task_id,
					'post_id'           => isset( $row['post_id'] ) && (int) $row['post_id'] > 0 ? (int) $row['post_id'] : null,
					'word_count'        => (int) $row['word_count'],
					'featured_image_id' => isset( $row['featured_image_id'] ) && (int) $row['featured_image_id'] > 0 ? (int) $row['featured_image_id'] : null,
					'updated_at'        => (string) $row['updated_at'],
				);
			}
		}

		return $out;
	}

	/**
	 * The files of objects (`task` or `campaign`), newest first.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int[]  $object_ids  Object IDs.
	 * @return list<FileRow>
	 */
	public function files( string $object_type, array $object_ids ): array {
		$out = array();
		foreach ( array_chunk( self::clean_ids( $object_ids ), self::CHUNK ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT id, object_type, object_id, attachment_id, kind, created_at FROM %i WHERE object_type = %s AND object_id IN ($placeholders) ORDER BY created_at DESC, id DESC";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above; read once per request.
			$rows = $this->db->get_results( $this->db->prepare( $sql, array_merge( array( $this->table( 'attachments' ), $object_type ), $chunk ) ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$out[] = array(
					'id'            => (int) $row['id'],
					'object_type'   => (string) $row['object_type'],
					'object_id'     => (int) $row['object_id'],
					'attachment_id' => (int) $row['attachment_id'],
					'kind'          => (string) $row['kind'],
					'created_at'    => (string) $row['created_at'],
				);
			}
		}

		return $out;
	}

	/**
	 * Positive unique integers.
	 *
	 * @param array<mixed> $ids IDs.
	 * @return list<int>
	 */
	private static function clean_ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}
}
