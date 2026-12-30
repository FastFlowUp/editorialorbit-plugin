<?php
/**
 * The site JSON Feed 1.1 at `/feed/json` (feeds.md §1–6, EO-FEED-001…004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Registered with `add_feed( 'json' )`. Builds the response as data first (headers, 304 check),
 * then sends it. The 304 path runs one small query and builds no items. No outgoing requests.
 *
 * @phpstan-import-type Filters from FeedQuery
 */
class JsonFeed {

	public const FEED         = 'json';
	public const VERSION      = 'https://jsonfeed.org/version/1.1';
	public const CONTENT_TYPE = 'application/feed+json; charset=UTF-8';

	/**
	 * Build the feed.
	 *
	 * @param FeedsSettings $settings  Settings.
	 * @param FeedQuery     $query     Query builder.
	 * @param FeedItems     $items     Item reader.
	 * @param Extension     $extension `_editorialorbit`.
	 */
	public function __construct(
		private FeedsSettings $settings,
		private FeedQuery $query,
		private FeedItems $items,
		private Extension $extension
	) {
	}

	/**
	 * `do_feed_json`: answer the current request.
	 */
	public function render(): void {
		global $wp_query;

		$context = $wp_query instanceof WP_Query ? self::context( $wp_query ) : array();

		$params = array();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a public, read-only feed; FeedQuery::parse() accepts slugs and IDs only.
		foreach ( array( 'category', 'label' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$params[ $key ] = map_deep( wp_unslash( $_GET[ $key ] ), 'sanitize_text_field' );
			}
		}
		foreach ( array( 'campaign', 'paged' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$params[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$response = $this->build( $params, FeedResponse::request_headers(), $context );
		$response->send();
	}

	/**
	 * The category or tag of a `/category/{slug}/feed/json` or `/tag/{slug}/feed/json` request.
	 *
	 * @param WP_Query $query The main query.
	 * @return array<string, string>
	 */
	public static function context( WP_Query $query ): array {
		$term = $query->get_queried_object();
		if ( $term instanceof \WP_Term && $query->is_category() ) {
			return array( 'category_name' => $term->slug );
		}
		if ( $term instanceof \WP_Term && $query->is_tag() ) {
			return array( 'tag' => $term->slug );
		}

		return array();
	}

	/**
	 * Build the response for a set of query parameters and request headers.
	 *
	 * @param array<string, mixed>  $params  Query parameters.
	 * @param array<string, string> $request Request headers, lower-case names.
	 * @param array<string, string> $context Main-query vars (`category_name`, `tag`).
	 */
	public function build( array $params, array $request = array(), array $context = array() ): FeedResponse {
		$filters = $this->query->parse( $params );
		$args    = $this->query->args( $filters, $context );

		$newest        = $this->query->newest_modified( $args );
		$last_modified = FeedItems::http_date( $newest ?? (string) get_lastpostmodified( 'gmt' ) );
		$identity      = FeedQuery::query_vars( $filters ) + $context + array( 'paged' => (string) $filters['paged'] );
		ksort( $identity );
		$etag = 'W/"' . md5( ( $newest ?? '' ) . '|' . http_build_query( $identity ) . '|' . EORB_VERSION ) . '"';

		$headers = array(
			'Content-Type'  => self::CONTENT_TYPE,
			'ETag'          => $etag,
			'Last-Modified' => $last_modified,
			'Cache-Control' => 'public, max-age=300',
		);

		if ( FeedResponse::not_modified( $etag, $last_modified, $request ) ) {
			unset( $headers['Content-Type'] );
			return new FeedResponse( 304, $headers );
		}

		$feed = $this->document( $filters, $args, $context );

		return new FeedResponse( 200, $headers, (string) wp_json_encode( $feed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * The top-level feed object.
	 *
	 * @param array                 $filters Filters.
	 * @phpstan-param Filters $filters
	 * @param array<string, mixed>  $args    WP_Query arguments.
	 * @param array<string, string> $context Main-query vars.
	 * @return array<string, mixed>
	 */
	public function document( array $filters, array $args, array $context = array() ): array {
		$query = new WP_Query( $args );
		$posts = array_values( array_filter( $query->posts, static fn( $post ): bool => $post instanceof WP_Post ) );

		$feed_url = $this->feed_url( $filters, $context );
		$language = (string) get_bloginfo( 'language' );
		$site     = html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );

		$feed        = array(
			'version'       => self::VERSION,
			'title'         => $site,
			'home_page_url' => home_url( '/' ),
			'feed_url'      => $filters['paged'] > 1 ? add_query_arg( 'paged', $filters['paged'], $feed_url ) : $feed_url,
		);
		$description = html_entity_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' );
		if ( '' !== $description ) {
			$feed['description'] = $description;
		}
		$icon = get_site_icon_url( 512 );
		if ( '' !== $icon ) {
			$feed['icon']    = $icon;
			$feed['favicon'] = get_site_icon_url( 64 );
		}
		if ( '' !== $language ) {
			$feed['language'] = $language;
		}
		$feed['authors'] = array(
			array(
				'name' => $site,
				'url'  => home_url( '/' ),
			),
		);
		if ( $filters['paged'] < (int) $query->max_num_pages ) {
			$feed['next_url'] = add_query_arg( 'paged', $filters['paged'] + 1, $feed_url );
		}

		$excerpt_only = 1 === (int) get_option( 'rss_use_excerpt', 0 );
		$expose       = $this->settings->expose_campaigns();
		$items        = array();
		foreach ( $posts as $post ) {
			$items[] = $this->item( $post, $excerpt_only, $expose, $language );
		}
		$feed['items'] = $items;

		/**
		 * Filters the whole site JSON Feed before it is encoded (EO-FEED-001).
		 *
		 * @param array $feed Top-level object.
		 */
		$filtered = apply_filters( 'eorb_feed', $feed );
		/**
		 * A callback may return anything.
		 *
		 * @var mixed $filtered
		 */

		return is_array( $filtered ) ? $filtered : $feed;
	}

	/**
	 * One item.
	 *
	 * @param WP_Post $post         Post.
	 * @param bool    $excerpt_only `rss_use_excerpt` is on.
	 * @param bool    $expose       Campaigns are exposed.
	 * @param string  $language     Site language.
	 * @return array<string, mixed>
	 */
	public function item( WP_Post $post, bool $excerpt_only, bool $expose, string $language ): array {
		$data = $this->items->item( $post, ! $excerpt_only );
		$item = array(
			'id'    => $data['id'],
			'url'   => $data['url'],
			'title' => $data['title'],
		);
		if ( ! $excerpt_only ) {
			$item['content_html'] = $data['content_html'];
		} else {
			// JSON Feed 1.1 needs content_html or content_text: excerpt mode sends the excerpt as text.
			$item['content_text'] = $data['summary'];
		}
		$item['summary'] = $data['summary'];
		if ( null !== $data['image'] ) {
			$item['image'] = $data['image']['url'];
			if ( null !== $data['banner_image'] ) {
				$item['banner_image'] = $data['banner_image'];
			}
		}
		$item['date_published'] = $data['date_published'];
		$item['date_modified']  = $data['date_modified'];
		$author                 = array_filter( $data['author'], static fn( string $value ): bool => '' !== $value );
		if ( isset( $author['name'] ) ) {
			$item['authors'] = array( $author );
		}
		$tags = array_values( array_unique( array_merge( $data['categories'], $data['tags'] ) ) );
		if ( array() !== $tags ) {
			$item['tags'] = $tags;
		}
		if ( '' !== $language ) {
			$item['language'] = $language;
		}

		$ext = $this->extension->for_site_feed( $post, $expose, null === $data['image'] ? '' : $data['image']['alt'], null !== $data['image'] );
		if ( null !== $ext ) {
			$item['_editorialorbit'] = $ext;
		}

		/**
		 * Filters one item of the site JSON Feed (EO-FEED-001).
		 *
		 * @param array   $item Item.
		 * @param WP_Post $post Post.
		 */
		$filtered = apply_filters( 'eorb_feed_item', $item, $post );
		/**
		 * A callback may return anything.
		 *
		 * @var mixed $filtered
		 */

		return is_array( $filtered ) ? $filtered : $item;
	}

	/**
	 * `feed_url`: the category or tag feed when the request came through one, plus the filters.
	 *
	 * @param array                 $filters Filters.
	 * @phpstan-param Filters $filters
	 * @param array<string, string> $context Main-query vars.
	 */
	private function feed_url( array $filters, array $context ): string {
		$base = get_feed_link( self::FEED );
		if ( isset( $context['category_name'] ) ) {
			$term = get_term_by( 'slug', basename( $context['category_name'] ), 'category' );
			if ( $term instanceof \WP_Term ) {
				$base = get_term_feed_link( $term->term_id, 'category', self::FEED );
			}
		} elseif ( isset( $context['tag'] ) ) {
			$term = get_term_by( 'slug', $context['tag'], 'post_tag' );
			if ( $term instanceof \WP_Term ) {
				$base = get_term_feed_link( $term->term_id, 'post_tag', self::FEED );
			}
		}
		$base = is_string( $base ) && '' !== $base ? $base : home_url( '/?feed=' . self::FEED );

		// Values are sanitised slugs and IDs (a-z, 0-9, -, _, :, comma): safe in a URL as they are.
		return add_query_arg( FeedQuery::query_vars( $filters ), $base );
	}
}
