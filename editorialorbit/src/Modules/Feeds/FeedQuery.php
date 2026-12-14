<?php
/**
 * The site JSON Feed's query: parse the filters and build the WP_Query arguments (feeds.md §2–3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Filters accept slugs and IDs only; anything else is ignored (FEED rule 2). Filters combine with
 * AND; within one label type, values are OR. Unknown slugs or IDs give an empty item list.
 * Only published, non-password-protected posts of public post types are ever returned.
 *
 * @phpstan-type Filters array{category: list<string>, label: array<string, list<string>>, campaign: int|null, paged: int}
 */
class FeedQuery {

	/**
	 * Build the query.
	 *
	 * @param FeedsSettings            $settings Settings.
	 * @param FeedRepository           $repo     Lookups.
	 * @param LabelTypeRepository|null $labels   Label types (null when Core labels aren't loaded).
	 */
	public function __construct(
		private FeedsSettings $settings,
		private FeedRepository $repo,
		private ?LabelTypeRepository $labels = null
	) {
	}

	/**
	 * Parse request parameters into clean filters.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return Filters
	 */
	public function parse( array $params ): array {
		$filters = array(
			'category' => array(),
			'label'    => array(),
			'campaign' => null,
			'paged'    => 1,
		);

		foreach ( self::values( $params['category'] ?? null ) as $slug ) {
			$slug = sanitize_title( $slug );
			if ( '' !== $slug ) {
				$filters['category'][] = $slug;
			}
		}
		$filters['category'] = array_values( array_unique( $filters['category'] ) );

		$public = $this->public_label_types();
		foreach ( self::values( $params['label'] ?? null ) as $pair ) {
			if ( 1 !== substr_count( $pair, ':' ) ) {
				continue;
			}
			list( $type, $slug ) = explode( ':', $pair );
			$type                = sanitize_key( $type );
			$slug                = sanitize_title( $slug );
			if ( '' === $slug || ! isset( $public[ $type ] ) ) {
				continue;
			}
			$filters['label'][ $type ][] = $slug;
		}
		foreach ( $filters['label'] as $type => $slugs ) {
			$filters['label'][ $type ] = array_values( array_unique( $slugs ) );
		}
		ksort( $filters['label'] );

		$campaign = $params['campaign'] ?? null;
		if ( is_scalar( $campaign ) && 1 === preg_match( '/^[1-9]\d{0,18}$/', (string) $campaign ) && $this->settings->expose_campaigns() && $this->repo->has_table( 'campaigns' ) ) {
			$filters['campaign'] = (int) $campaign;
		}

		$paged = $params['paged'] ?? null;
		if ( is_scalar( $paged ) && 1 === preg_match( '/^[1-9]\d{0,5}$/', (string) $paged ) ) {
			$filters['paged'] = (int) $paged;
		}

		return $filters;
	}

	/**
	 * The query string that identifies the filters (sorted, for the ETag and `feed_url`).
	 *
	 * @param array $filters Filters.
	 * @phpstan-param Filters $filters
	 * @return array<string, string>
	 */
	public static function query_vars( array $filters ): array {
		$out = array();
		if ( array() !== $filters['category'] ) {
			$out['category'] = implode( ',', $filters['category'] );
		}
		if ( array() !== $filters['label'] ) {
			$pairs = array();
			foreach ( $filters['label'] as $type => $slugs ) {
				foreach ( $slugs as $slug ) {
					$pairs[] = $type . ':' . $slug;
				}
			}
			$out['label'] = implode( ',', $pairs );
		}
		if ( null !== $filters['campaign'] ) {
			$out['campaign'] = (string) $filters['campaign'];
		}

		return $out;
	}

	/**
	 * The WP_Query arguments for a page of the feed.
	 *
	 * @param array                $filters Filters.
	 * @phpstan-param Filters $filters
	 * @param array<string, mixed> $context Main-query vars to keep (`category_name`, `tag`).
	 * @return array<string, mixed>
	 */
	public function args( array $filters, array $context = array() ): array {
		$per_page = max( 1, (int) get_option( 'posts_per_rss', 10 ) );
		$args     = array(
			'post_type'           => $this->settings->post_types(),
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => $per_page,
			'paged'               => $filters['paged'],
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => false,
			'perm'                => 'readable',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one NOT EXISTS clause: a LEFT JOIN on postmeta's post_id and meta_key indexes, one page of posts_per_rss rows.
			'meta_query'          => array(
				array(
					'key'     => '_eorb_feed_exclude',
					'compare' => 'NOT EXISTS',
				),
			),
		);

		$tax = array( 'relation' => 'AND' );
		if ( array() !== $filters['category'] ) {
			$tax[] = array(
				'taxonomy' => 'category',
				'field'    => 'slug',
				'terms'    => $filters['category'],
			);
		}
		$public = $this->public_label_types();
		foreach ( $filters['label'] as $type => $slugs ) {
			if ( ! isset( $public[ $type ] ) ) {
				continue;
			}
			$tax[] = array(
				'taxonomy' => $public[ $type ]->taxonomy,
				'field'    => 'slug',
				'terms'    => $slugs,
			);
		}
		if ( count( $tax ) > 1 ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the feed's filters: term_relationships is keyed on (object_id, term_taxonomy_id); one page of posts_per_rss rows.
			$args['tax_query'] = $tax;
		}

		foreach ( array( 'category_name', 'tag' ) as $var ) {
			if ( isset( $context[ $var ] ) && is_string( $context[ $var ] ) && '' !== $context[ $var ] ) {
				$args[ $var ] = $context[ $var ];
			}
		}

		if ( null !== $filters['campaign'] ) {
			$posts            = $this->repo->posts_in_campaigns( $this->repo->campaign_subtree( array( $filters['campaign'] ) ) );
			$args['post__in'] = array() === $posts ? array( 0 ) : $posts;
		}

		/**
		 * Filters the site JSON Feed's WP_Query arguments (EO-FEED-001, EO-FEED-002).
		 *
		 * @param array $args    WP_Query arguments.
		 * @param array $filters The parsed filters.
		 */
		$filtered = apply_filters( 'eorb_feed_query_args', $args, $filters );
		/**
		 * A callback may return anything.
		 *
		 * @var mixed $filtered
		 */
		$args = is_array( $filtered ) ? $filtered : $args;

		// Never widened by a filter: published, no password.
		$args['post_status']  = 'publish';
		$args['has_password'] = false;

		return $args;
	}

	/**
	 * The newest `post_modified_gmt` among every post the filters match (not only this page),
	 * or null when nothing matches. One small query on IDs.
	 *
	 * @param array<string, mixed> $args WP_Query arguments from args().
	 */
	public function newest_modified( array $args ): ?string {
		$probe = array_merge(
			$args,
			array(
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'paged'                  => 1,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$ids   = ( new WP_Query( $probe ) )->posts;
		$first = array() === $ids ? 0 : reset( $ids );
		$id    = $first instanceof WP_Post ? $first->ID : (int) $first;
		$post  = $id > 0 ? get_post( $id ) : null;

		return null === $post ? null : (string) $post->post_modified_gmt;
	}

	/**
	 * Public label types by slug.
	 *
	 * @return array<string, LabelType>
	 */
	private function public_label_types(): array {
		if ( null === $this->labels ) {
			return array();
		}
		$out = array();
		foreach ( $this->labels->all() as $type ) {
			if ( $type->is_public && '' !== $type->taxonomy ) {
				$out[ $type->slug ] = $type;
			}
		}

		return $out;
	}

	/**
	 * A parameter as a flat list of strings: repeated (`x[]=`) or comma separated.
	 *
	 * @param mixed $raw Raw value.
	 * @return list<string>
	 */
	private static function values( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array( $raw );
		$out = array();
		foreach ( $raw as $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}
			foreach ( explode( ',', wp_unslash( $value ) ) as $part ) {
				$part = trim( $part );
				if ( '' !== $part && strlen( $part ) <= 200 ) {
					$out[] = $part;
				}
			}
		}

		return $out;
	}
}
