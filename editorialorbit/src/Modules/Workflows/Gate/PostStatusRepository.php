<?php
/**
 * The one raw post status write the gate needs (hooks.md §3.2, safety net).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Gate;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * `wp_publish_post()` writes `post_status` with `$wpdb->update`; the revert must do the same so
 * no other `wp_insert_post` listeners run a second time.
 */
class PostStatusRepository extends Repository {

	/**
	 * Put a post back to a status and clean its cache.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Status to restore.
	 */
	public function restore( int $post_id, string $status ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- revert of a refused raw publish.
		$this->db->update( $this->db->posts, array( 'post_status' => $status ), array( 'ID' => $post_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $post_id );
	}
}
