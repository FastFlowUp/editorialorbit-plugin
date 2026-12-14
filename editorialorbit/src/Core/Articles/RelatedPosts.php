<?php
/**
 * Which posts are related to a post (EO-CORE-023).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Ranking (CORE rule 12): the editor's picks first, in their order; then published posts of
 * the same post type that share categories (weight 3 each) and tags (weight 2 each), plus 4
 * when "Prefer posts from the same campaign" is on and the post's task shares the campaign,
 * plus up to 1 for recency (halved at about a month old); ties go to the newer post. When too
 * few share anything, the newest posts of the same type fill the list. Never the post itself,
 * never a post that isn't public (not published, a post type that isn't public, or behind a
 * password). Results are cached as post IDs in a transient (the object cache when there is
 * one) under a version that changes when a post is published or unpublished, a published
 * post's terms change, or picks change. No outgoing requests.
 */
class RelatedPosts {

	/**
	 * Post meta: the editor's picks, a list of post IDs in order.
	 */
	public const PICKS_META = '_eorb_related_posts';

	/**
	 * Most picks per post.
	 */
	public const MAX_PICKS = 10;

	/**
	 * Option holding the cache version.
	 */
	public const VERSION_OPTION = 'eorb_related_version';

	/**
	 * Cached results live this long at most (seconds).
	 */
	private const TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Candidates scored per post.
	 */
	private const POOL = 100;

	/**
	 * Build the service.
	 *
	 * @param ArticlesSettings        $settings  Settings.
	 * @param CampaignPostsRepository $campaigns Same-campaign posts.
	 */
	public function __construct( private ArticlesSettings $settings, private CampaignPostsRepository $campaigns ) {}

	/**
	 * The related post IDs for a post, best first.
	 *
	 * @param WP_Post $post  The post being read.
	 * @param int     $count How many (1–12).
	 * @return list<int>
	 */
	public function for_post( WP_Post $post, int $count ): array {
		$count         = max( 1, min( 12, $count ) );
		$same_campaign = $this->settings->all()['related_same_campaign'];
		// One entry per post and shape; the cache version is stored in the value, so a bump
		// makes entries stale in place instead of leaving one orphan per post behind (with
		// no object cache, transients are rows in wp_options until they expire).
		$key     = 'eorb_rel_' . $post->ID . '_' . $count . '_' . ( $same_campaign ? 'c' : 'n' );
		$version = self::version();

		$cached = get_transient( $key );
		if ( is_array( $cached ) && ( $cached['v'] ?? null ) === $version && is_array( $cached['ids'] ?? null ) ) {
			$ids = array_values( array_map( 'intval', $cached['ids'] ) );
			// One query for the posts (and their terms and meta) the list will show.
			_prime_post_caches( $ids, true, true );
			$ids = array_values( array_filter( $ids, array( self::class, 'is_public_id' ) ) );
		} else {
			$ids = $this->rank( $post, $count, $same_campaign );
			set_transient(
				$key,
				array(
					'v'   => $version,
					'ids' => $ids,
				),
				self::TTL
			);
		}

		/**
		 * Filters the related posts of a post (EO-CORE-023), after ranking and the cache.
		 *
		 * @param int[]   $ids   Post IDs, best first.
		 * @param WP_Post $post  The post being read.
		 * @param int     $count How many were asked for.
		 */
		$filtered = (array) apply_filters( 'eorb_related_posts', $ids, $post, $count );

		$out = array();
		foreach ( $filtered as $id ) {
			$id = (int) $id;
			if ( $id !== $post->ID && ! in_array( $id, $out, true ) && self::is_public_id( $id ) ) {
				$out[] = $id;
			}
		}

		return array_slice( $out, 0, $count );
	}

	/**
	 * Rank without the cache.
	 *
	 * @param WP_Post $post          The post.
	 * @param int     $count         How many.
	 * @param bool    $same_campaign Whether the same campaign counts.
	 * @return list<int>
	 */
	public function rank( WP_Post $post, int $count, bool $same_campaign = false ): array {
		$chosen = array();
		foreach ( $this->picks( $post->ID ) as $id ) {
			if ( $id !== $post->ID && self::is_public_id( $id ) ) {
				$chosen[] = $id;
			}
		}
		if ( count( $chosen ) >= $count ) {
			return array_slice( $chosen, 0, $count );
		}

		$weights = $this->weights( $post->post_type );
		$terms   = array();
		foreach ( array_keys( $weights['taxonomies'] ) as $taxonomy ) {
			$ids = self::term_ids( $post, $taxonomy );
			if ( array() !== $ids ) {
				$terms[ $taxonomy ] = $ids;
			}
		}

		$campaign = $same_campaign ? $this->campaigns->same_campaign( $post->ID ) : array();
		$exclude  = array_merge( array( $post->ID ), $chosen );
		$pool     = array();

		if ( array() !== $terms ) {
			$tax_query = array( 'relation' => 'OR' );
			foreach ( $terms as $taxonomy => $ids ) {
				$tax_query[] = array(
					'taxonomy'         => $taxonomy,
					'field'            => 'term_id',
					'terms'            => $ids,
					'include_children' => false,
				);
			}
			$pool = $this->query(
				array(
					'post_type'    => $post->post_type,
					'post__not_in' => $exclude, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- a handful of IDs; results cached.
					'tax_query'    => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- cached per post.
				)
			);
		}

		if ( array() !== $campaign ) {
			$extra = array_values( array_diff( $campaign, $exclude, array_map( static fn( WP_Post $p ): int => $p->ID, $pool ) ) );
			if ( array() !== $extra ) {
				$pool = array_merge(
					$pool,
					$this->query(
						array(
							'post_type' => $post->post_type,
							'post__in'  => array_slice( $extra, 0, self::POOL ),
						)
					)
				);
			}
		}

		$now    = time();
		$scored = array();
		foreach ( $pool as $candidate ) {
			$score = 0.0;
			foreach ( $terms as $taxonomy => $ids ) {
				$shared = count( array_intersect( $ids, self::term_ids( $candidate, $taxonomy ) ) );
				$score += $shared * $weights['taxonomies'][ $taxonomy ];
			}
			if ( in_array( $candidate->ID, $campaign, true ) ) {
				$score += $weights['campaign'];
			}
			$age_days = max( 0, $now - self::published_at( $candidate ) ) / DAY_IN_SECONDS;
			$score   += $weights['recency'] / ( 1 + $age_days / 30 );
			$scored[] = array(
				'id'    => $candidate->ID,
				'score' => $score,
				'date'  => self::published_at( $candidate ),
			);
		}

		usort(
			$scored,
			static function ( array $a, array $b ): int {
				return array( $b['score'], $b['date'], $b['id'] ) <=> array( $a['score'], $a['date'], $a['id'] );
			}
		);

		foreach ( $scored as $row ) {
			if ( count( $chosen ) >= $count ) {
				break;
			}
			$chosen[] = (int) $row['id'];
		}

		/**
		 * Filters whether the newest posts fill the list when too few posts are related.
		 *
		 * @param bool    $fill Default true.
		 * @param WP_Post $post The post.
		 */
		if ( count( $chosen ) < $count && apply_filters( 'eorb_related_posts_fill_recent', true, $post ) ) {
			$recent = $this->query(
				array(
					'post_type'      => $post->post_type,
					'post__not_in'   => array_merge( array( $post->ID ), $chosen ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- a handful of IDs; results cached.
					'posts_per_page' => $count - count( $chosen ),
				)
			);
			foreach ( $recent as $candidate ) {
				$chosen[] = $candidate->ID;
			}
		}

		return array_slice( $chosen, 0, $count );
	}

	/**
	 * The editor's picks, as stored (they may have stopped being public since).
	 *
	 * @param int $post_id Post.
	 * @return list<int>
	 */
	public function picks( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::PICKS_META, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$out = array();
		foreach ( $stored as $id ) {
			$id = is_numeric( $id ) ? (int) $id : 0;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}

		return array_slice( $out, 0, self::MAX_PICKS );
	}

	/**
	 * Save the editor's picks (already checked) and drop cached results.
	 *
	 * @param int             $post_id Post.
	 * @param array<int, int> $ids     Post IDs in order (≤ MAX_PICKS).
	 */
	public function set_picks( int $post_id, array $ids ): void {
		$ids = array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, self::MAX_PICKS );
		if ( array() === $ids ) {
			delete_post_meta( $post_id, self::PICKS_META );
		} else {
			update_post_meta( $post_id, self::PICKS_META, $ids );
		}
		self::bump();

		/**
		 * Fires after a post's related posts picks were saved (EO-CORE-023).
		 *
		 * @param int   $post_id Post.
		 * @param int[] $ids     Picked post IDs, in order.
		 */
		do_action( 'eorb_related_posts_picked', $post_id, $ids );
	}

	/**
	 * Whether a post can be shown to anyone: published, a public post type, no password.
	 *
	 * @param int $id Post ID.
	 */
	public static function is_public_id( int $id ): bool {
		$post = $id > 0 ? get_post( $id ) : null;

		return $post instanceof WP_Post && self::is_public( $post );
	}

	/**
	 * Whether a post can be shown to anyone.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function is_public( WP_Post $post ): bool {
		return 'publish' === $post->post_status && '' === $post->post_password && 'attachment' !== $post->post_type && is_post_type_viewable( $post->post_type );
	}

	/**
	 * The cache version.
	 */
	public static function version(): int {
		return (int) get_option( self::VERSION_OPTION, 1 );
	}

	/**
	 * Drop every cached result (a new version; old transients expire on their own).
	 */
	public static function bump(): void {
		update_option( self::VERSION_OPTION, self::version() + 1, true );
	}

	/**
	 * Weights by taxonomy, the campaign bonus and recency.
	 *
	 * @param string $post_type Post type of the post being read.
	 * @return array{taxonomies: array<string, float>, campaign: float, recency: float}
	 */
	private function weights( string $post_type ): array {
		$defaults = array(
			'taxonomies' => array(
				'category' => 3.0,
				'post_tag' => 2.0,
			),
			'campaign'   => 4.0,
			'recency'    => 1.0,
		);

		/**
		 * Filters the related posts weights (EO-CORE-023): shared terms per taxonomy, the same
		 * campaign and recency.
		 *
		 * @param array  $weights   `{taxonomies: {taxonomy: weight}, campaign, recency}`.
		 * @param string $post_type Post type of the post being read.
		 */
		$weights = (array) apply_filters( 'eorb_related_posts_weights', $defaults, $post_type );

		$taxonomies = array();
		foreach ( (array) ( $weights['taxonomies'] ?? array() ) as $taxonomy => $weight ) {
			if ( is_string( $taxonomy ) && is_numeric( $weight ) && is_object_in_taxonomy( $post_type, $taxonomy ) ) {
				$taxonomies[ $taxonomy ] = (float) $weight;
			}
		}

		return array(
			'taxonomies' => $taxonomies,
			'campaign'   => is_numeric( $weights['campaign'] ?? null ) ? (float) $weights['campaign'] : 4.0,
			'recency'    => is_numeric( $weights['recency'] ?? null ) ? (float) $weights['recency'] : 1.0,
		);
	}

	/**
	 * When a post was published (Unix time). A post published straight from a draft can keep an
	 * empty `post_date_gmt`; its local `post_date` is used then.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function published_at( WP_Post $post ): int {
		if ( '' !== $post->post_date_gmt && '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
			return (int) strtotime( $post->post_date_gmt . ' UTC' );
		}

		return (int) strtotime( get_gmt_from_date( $post->post_date ) . ' UTC' );
	}

	/**
	 * A post's term IDs in one taxonomy (from the term cache WP_Query primes).
	 *
	 * @param WP_Post $post     Post.
	 * @param string  $taxonomy Taxonomy.
	 * @return list<int>
	 */
	private static function term_ids( WP_Post $post, string $taxonomy ): array {
		$terms = get_the_terms( $post, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return array();
		}

		return array_values( array_map( static fn( $term ): int => (int) $term->term_id, $terms ) );
	}

	/**
	 * Published, public posts matching the arguments, newest first.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return list<WP_Post>
	 */
	private function query( array $args ): array {
		$query = new WP_Query(
			array_merge(
				array(
					'post_status'            => 'publish',
					'has_password'           => false,
					'posts_per_page'         => self::POOL,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'ignore_sticky_posts'    => true,
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
				),
				$args
			)
		);

		return array_values( array_filter( $query->posts, static fn( $p ): bool => $p instanceof WP_Post && self::is_public( $p ) ) );
	}
}
