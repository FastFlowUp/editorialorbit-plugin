<?php
/**
 * The few reads the feeds need outside WP_Query: tasks, campaigns and feed targets.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only lookups by post: a post's task, its campaigns, a campaign's subtree, and the
 * posts behind publish targets. Every method answers empty when the table isn't there (the
 * Plan or Sites module never installed), so the feeds work on any site.
 */
class FeedRepository extends Repository {

	/**
	 * Tables known to exist, by short name.
	 *
	 * @var array<string, bool>
	 */
	private array $exists = array();

	/**
	 * Whether a table exists (cached for the request).
	 *
	 * @param string $name Table name without the `{prefix}eorb_` part.
	 */
	public function has_table( string $name ): bool {
		$table = $this->table( $name );
		if ( ! array_key_exists( $table, $this->exists ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one schema check per request.
			$this->exists[ $table ] = $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );
		}

		return $this->exists[ $table ];
	}

	/**
	 * Campaign IDs plus their live descendants.
	 *
	 * @param array $campaign_ids Campaigns.
	 * @phpstan-param list<int> $campaign_ids
	 * @param bool  $descendants  Include sub-campaigns.
	 * @return list<int>
	 */
	public function campaign_subtree( array $campaign_ids, bool $descendants = true ): array {
		$campaign_ids = array_values( array_filter( array_map( 'intval', $campaign_ids ) ) );
		if ( array() === $campaign_ids || ! $this->has_table( 'campaigns' ) ) {
			return array();
		}

		$out = array();
		foreach ( $campaign_ids as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row by primary key.
			$path = $this->db->get_var( $this->db->prepare( 'SELECT path FROM %i WHERE id = %d AND deleted_at IS NULL', $this->table( 'campaigns' ), $id ) );
			if ( null === $path ) {
				continue;
			}
			$out[] = $id;
			if ( $descendants ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- subtree read on the path index.
				$ids = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i WHERE deleted_at IS NULL AND path LIKE %s AND id <> %d', $this->table( 'campaigns' ), $this->db->esc_like( (string) $path ) . '%', $id ) );
				$out = array_merge( $out, array_map( 'intval', $ids ) );
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Posts whose task has one of these campaigns as primary or linked campaign.
	 *
	 * @param array $campaign_ids Campaigns (already expanded).
	 * @phpstan-param list<int> $campaign_ids
	 * @return list<int>
	 */
	public function posts_in_campaigns( array $campaign_ids ): array {
		$campaign_ids = array_values( array_filter( array_map( 'intval', $campaign_ids ) ) );
		if ( array() === $campaign_ids || ! $this->has_table( 'tasks' ) ) {
			return array();
		}
		$in = implode( ',', $campaign_ids );

		$linked = $this->has_table( 'task_campaigns' )
			? $this->db->prepare( ' OR id IN (SELECT task_id FROM %i WHERE campaign_id IN (' . $in . '))', $this->table( 'task_campaigns' ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only. // @phpstan-ignore argument.type
			: '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- integers only; $linked is prepared above.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT post_id FROM %i WHERE post_id IS NOT NULL AND (campaign_id IN (' . $in . ')' . $linked . ')', $this->table( 'tasks' ) ) ); // @phpstan-ignore argument.type

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * A post's task: `{id, campaign_id, post_type}` or null.
	 *
	 * @param int $post_id Post.
	 * @return array{id: int, campaign_id: int|null}|null
	 */
	public function task_for_post( int $post_id ): ?array {
		if ( ! $this->has_table( 'tasks' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT id, campaign_id FROM %i WHERE post_id = %d', $this->table( 'tasks' ), $post_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'          => (int) $row['id'],
			'campaign_id' => null === $row['campaign_id'] ? null : (int) $row['campaign_id'],
		);
	}

	/**
	 * A post's task ID and title-less reference data for many posts at once.
	 *
	 * @param array $post_ids Posts.
	 * @phpstan-param list<int> $post_ids
	 * @return array<int, int> Post ID => task ID.
	 */
	public function tasks_for_posts( array $post_ids ): array {
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( array() === $post_ids || ! $this->has_table( 'tasks' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, post_id FROM %i WHERE post_id IN (' . implode( ',', $post_ids ) . ')', $this->table( 'tasks' ) ), ARRAY_A ); // @phpstan-ignore argument.type
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['post_id'] ] = (int) $row['id'];
		}

		return $out;
	}

	/**
	 * A campaign's ID and title, or null when it's gone.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{id: int, title: string}|null
	 */
	public function campaign( int $campaign_id ): ?array {
		if ( $campaign_id <= 0 || ! $this->has_table( 'campaigns' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row by primary key.
		$title = $this->db->get_var( $this->db->prepare( 'SELECT title FROM %i WHERE id = %d AND deleted_at IS NULL', $this->table( 'campaigns' ), $campaign_id ) );

		return null === $title ? null : array(
			'id'    => $campaign_id,
			'title' => (string) $title,
		);
	}

	/**
	 * Posts whose task has a live publish target on one of these sites.
	 *
	 * @param array $site_ids Sites.
	 * @phpstan-param list<int> $site_ids
	 * @return list<int>
	 */
	public function posts_on_sites( array $site_ids ): array {
		$site_ids = array_values( array_filter( array_map( 'intval', $site_ids ) ) );
		if ( array() === $site_ids || ! $this->has_table( 'publish_targets' ) || ! $this->has_table( 'tasks' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		$ids = $this->db->get_col( $this->db->prepare( "SELECT DISTINCT t.post_id FROM %i t INNER JOIN %i p ON p.task_id = t.id WHERE t.post_id IS NOT NULL AND p.target_type = 'site' AND p.status = 'live' AND p.site_id IN (" . implode( ',', $site_ids ) . ')', $this->table( 'tasks' ), $this->table( 'publish_targets' ) ) ); // @phpstan-ignore argument.type

		return array_values( array_map( 'intval', $ids ) );
	}
}
