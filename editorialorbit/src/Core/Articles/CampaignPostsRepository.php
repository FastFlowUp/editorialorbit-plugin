<?php
/**
 * The posts of the tasks in the same campaign as a post (EO-CORE-023, "same campaign").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Reads `eorb_tasks` (primary campaign, `campaign_id`) only; used when Settings › General ›
 * Related posts › "Prefer posts from the same campaign" is on. The result is cached with the
 * related posts, so the front end makes this query at most once per post and cache version.
 */
class CampaignPostsRepository extends Repository {

	/**
	 * Post IDs linked to other non-archived tasks of this post's task's campaign.
	 *
	 * @param int $post_id Post.
	 * @param int $limit   Most to return.
	 * @return list<int>
	 */
	public function same_campaign( int $post_id, int $limit = 200 ): array {
		if ( $post_id <= 0 ) {
			return array();
		}

		$table = $this->table( 'tasks' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read; cached by RelatedPosts.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT other.post_id FROM %i AS mine INNER JOIN %i AS other ON other.campaign_id = mine.campaign_id WHERE mine.post_id = %d AND mine.campaign_id IS NOT NULL AND other.post_id IS NOT NULL AND other.post_id <> %d AND other.archived_at IS NULL LIMIT %d',
				$table,
				$table,
				$post_id,
				$post_id,
				$limit
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}
}
