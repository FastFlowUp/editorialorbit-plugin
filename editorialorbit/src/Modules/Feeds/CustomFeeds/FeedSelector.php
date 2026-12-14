<?php
/**
 * Which posts a custom feed holds (feeds.md §7.2, EO-FEED-006, EO-FEED-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Feeds\FeedRepository;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Targeted posts (a live feed target on the post's task) OR rule matches (campaign with
 * sub-campaigns, label, category, site; kinds combine with AND, values within a kind with OR),
 * published and without a password, newest `post_date_gmt` first, at most `item_count`.
 */
class FeedSelector {

	/**
	 * Build the selector.
	 *
	 * @param CustomFeedRepository     $feeds  Feeds and targets.
	 * @param FeedRepository           $repo   Lookups.
	 * @param LabelTypeRepository|null $labels Label types.
	 */
	public function __construct(
		private CustomFeedRepository $feeds,
		private FeedRepository $repo,
		private ?LabelTypeRepository $labels = null
	) {
	}

	/**
	 * The feed's posts, newest first, with how each is included.
	 *
	 * @param Feed $feed Feed.
	 * @return array<int, string> Post ID => `target` or `rule`, in feed order.
	 */
	public function select( Feed $feed ): array {
		$targeted = array();
		if ( $feed->selection['targeted'] ) {
			foreach ( $this->feeds->targeted_posts( $feed->id ) as $post_id => $target ) {
				if ( 'live' === $target['status'] ) {
					$targeted[] = $post_id;
				}
			}
		}

		$rule = $this->rule_posts( $feed );

		$candidates = array_values( array_unique( array_merge( $targeted, $rule ) ) );
		$ids        = array();
		if ( array() !== $candidates ) {
			$query = new WP_Query(
				array(
					'post_type'              => 'any',
					'post_status'            => 'publish',
					'has_password'           => false,
					'post__in'               => $candidates,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'posts_per_page'         => $feed->item_count,
					'ignore_sticky_posts'    => true,
					'no_found_rows'          => true,
					'fields'                 => 'ids',
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$ids   = self::ids( $query->posts );
		}
		$ids = array_values( array_filter( $ids, array( self::class, 'is_public_post' ) ) );

		/**
		 * Filters a custom feed's post IDs (EO-FEED-006). Unpublished posts are removed again after.
		 *
		 * @param int[] $post_ids Post IDs, newest first.
		 * @param Feed  $feed     Feed.
		 */
		$filtered = apply_filters( 'eorb_custom_feed_selection', $ids, $feed );
		if ( is_array( $filtered ) ) {
			$ids = array_values( array_filter( array_map( 'intval', $filtered ), array( self::class, 'is_public_post' ) ) );
		}

		$out = array();
		foreach ( array_slice( $ids, 0, $feed->item_count ) as $id ) {
			$out[ $id ] = in_array( $id, $targeted, true ) ? 'target' : 'rule';
		}

		return $out;
	}

	/**
	 * Whether a feed's rule matches a post (published or not: the Publish tab asks before publishing).
	 *
	 * @param Feed $feed    Feed.
	 * @param int  $post_id Post.
	 */
	public function rule_matches( Feed $feed, int $post_id ): bool {
		if ( null === $feed->selection['rule'] || $post_id <= 0 ) {
			return false;
		}

		return in_array( $post_id, $this->rule_posts( $feed, array( $post_id ), 'any' ), true );
	}

	/**
	 * Posts matching the rule.
	 *
	 * @param Feed           $feed   Feed.
	 * @param list<int>|null $within Limit to these posts.
	 * @param string         $status Post status (`publish`, or `any` for rule_matches()).
	 * @return list<int>
	 */
	public function rule_posts( Feed $feed, ?array $within = null, string $status = 'publish' ): array {
		$rule = $feed->selection['rule'];
		if ( null === $rule ) {
			return array();
		}

		$args = array(
			'post_type'              => 'any',
			'post_status'            => 'any' === $status ? array( 'publish', 'future', 'draft', 'pending', 'private' ) : 'publish',
			'has_password'           => 'publish' === $status ? false : null,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'posts_per_page'         => null === $within ? $feed->item_count : count( $within ),
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => true,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);
		if ( null === $args['has_password'] ) {
			unset( $args['has_password'] );
		}

		$in = $within;
		if ( array() !== $rule['campaign'] ) {
			$posts = $this->repo->posts_in_campaigns( $this->repo->campaign_subtree( $rule['campaign'], $rule['include_sub_campaigns'] ) );
			$in    = null === $in ? $posts : array_values( array_intersect( $in, $posts ) );
		}
		if ( array() !== $rule['site'] ) {
			$posts = $this->repo->posts_on_sites( $rule['site'] );
			$in    = null === $in ? $posts : array_values( array_intersect( $in, $posts ) );
		}
		if ( null !== $in ) {
			if ( array() === $in ) {
				return array();
			}
			$args['post__in'] = $in;
		}

		$tax = array( 'relation' => 'AND' );
		if ( array() !== $rule['category'] ) {
			$tax[] = array(
				'taxonomy'         => 'category',
				'field'            => 'term_id',
				'terms'            => $rule['category'],
				'include_children' => false,
			);
		}
		if ( array() !== $rule['label'] ) {
			$by_type = array();
			$types   = array();
			foreach ( null === $this->labels ? array() : $this->labels->all() as $type ) {
				$types[ $type->slug ] = $type->taxonomy;
			}
			foreach ( $rule['label'] as $pair ) {
				list( $type, $slug ) = explode( ':', $pair, 2 );
				if ( isset( $types[ $type ] ) ) {
					$by_type[ $types[ $type ] ][] = $slug;
				}
			}
			if ( array() === $by_type ) {
				return array();
			}
			foreach ( $by_type as $taxonomy => $slugs ) {
				$tax[] = array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => $slugs,
				);
			}
		}
		if ( count( $tax ) > 1 ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the feed's rule: term_relationships is keyed on (object_id, term_taxonomy_id) and the query is bounded by posts_per_page.
			$args['tax_query'] = $tax;
		}

		return self::ids( ( new WP_Query( $args ) )->posts );
	}

	/**
	 * Post IDs of a `fields => ids` query.
	 *
	 * @param array $posts Posts or IDs.
	 * @phpstan-param array<int|WP_Post> $posts
	 * @return list<int>
	 */
	private static function ids( array $posts ): array {
		return array_values( array_map( static fn( $post ): int => $post instanceof WP_Post ? $post->ID : (int) $post, $posts ) );
	}

	/**
	 * Published, no password, a public post type, never a preview copy.
	 *
	 * @param int $post_id Post.
	 */
	public static function is_public_post( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );

		return null !== $type && $type->public && 'attachment' !== $post->post_type;
	}
}
