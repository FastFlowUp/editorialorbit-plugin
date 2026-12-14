<?php
/**
 * Page URL → post ID (analytics.md §7, EO-ANA-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Normalise, check the host, look the path up in a map of published permalinks (built once per
 * run), fall back to `url_to_postid()`, then old slugs (`_wp_old_slug`), then the static front
 * page. Archives, tags, categories, search and unknown paths are unmatched (0). The
 * `eorb_analytics_url_to_post` filter has the last word.
 */
class UrlMatcher {

	/**
	 * Path => post ID for published posts, built on first use.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $map = null;

	/**
	 * Matches made in this run.
	 *
	 * @var array<string, int>
	 */
	private array $seen = array();

	/**
	 * Build the matcher.
	 *
	 * @param array<int, string> $hostnames Hosts that belong to this site.
	 */
	public function __construct( private array $hostnames ) {
		$this->hostnames = array_values( array_unique( array_map( 'strtolower', $hostnames ) ) );
	}

	/**
	 * The post a URL or path belongs to, or 0.
	 *
	 * @param string $url_or_path Full URL (GSC) or `https://{host}{path}` (GA4); a bare path uses the home host.
	 * @param string $source      `ga4` or `gsc`.
	 */
	public function match( string $url_or_path, string $source = 'ga4' ): int {
		$key = $source . '|' . $url_or_path;
		if ( isset( $this->seen[ $key ] ) ) {
			return $this->seen[ $key ];
		}

		$post_id = 0;
		$path    = $this->normalise( $url_or_path );
		if ( null !== $path ) {
			$post_id = $this->lookup( $path );
		}

		/**
		 * Filters the post a synced URL is matched to (e.g. for a headless front end).
		 *
		 * @param int    $post_id     Matched post ID, 0 when unmatched.
		 * @param string $url_or_path The URL from Google.
		 * @param string $source      `ga4` or `gsc`.
		 */
		$post_id = (int) apply_filters( 'eorb_analytics_url_to_post', $post_id, $url_or_path, $source );

		$this->seen[ $key ] = max( 0, $post_id );

		return $this->seen[ $key ];
	}

	/**
	 * The comparable path of a URL (lowercase host checked, query and fragment dropped,
	 * duplicate slashes collapsed, `/amp` and `/page/N` stripped, no trailing slash), or null
	 * when the host isn't this site's.
	 *
	 * @param string $url_or_path URL or path.
	 */
	public function normalise( string $url_or_path ): ?string {
		$url = trim( $url_or_path );
		if ( str_starts_with( $url, '/' ) ) {
			$url = 'https://' . ( $this->hostnames[0] ?? (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . $url;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return null;
		}

		$host = strtolower( (string) $parts['host'] );
		if ( array() !== $this->hostnames && ! in_array( $host, $this->hostnames, true ) ) {
			return null;
		}

		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$path = rawurldecode( $path );
		$path = (string) preg_replace( '#/{2,}#', '/', $path );
		$path = (string) preg_replace( '#/amp/?$#i', '/', $path );
		$path = (string) preg_replace( '#/page/\d+/?$#i', '/', $path );
		$path = strtolower( rtrim( $path, '/' ) );

		return '' === $path ? '/' : $path;
	}

	/**
	 * Map lookups and fallbacks for a normalised path.
	 *
	 * @param string $path Normalised path.
	 */
	private function lookup( string $path ): int {
		if ( '/' === $path ) {
			return 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		}

		$map = $this->map();
		if ( isset( $map[ $path ] ) ) {
			return $map[ $path ];
		}

		$found = url_to_postid( home_url( $path . '/' ) );
		if ( $found > 0 && 'publish' === get_post_status( $found ) ) {
			return $found;
		}

		return $this->old_slug( $path );
	}

	/**
	 * A post whose previous slug is the path's last segment.
	 *
	 * @param string $path Normalised path.
	 */
	private function old_slug( string $path ): int {
		$segments = explode( '/', trim( $path, '/' ) );
		$slug     = sanitize_title( (string) end( $segments ) );
		if ( '' === $slug ) {
			return 0;
		}

		$posts = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'publish',
				'meta_key'       => '_wp_old_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the old-slug lookup core itself uses.
				'meta_value'     => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		return array() === $posts ? 0 : (int) $posts[0];
	}

	/**
	 * Path => post ID for every published post of a public post type, built in batches of 500.
	 *
	 * @return array<string, int>
	 */
	private function map(): array {
		if ( null !== $this->map ) {
			return $this->map;
		}

		$this->map = array();
		$types     = array_values( get_post_types( array( 'public' => true ) ) );
		$page      = 1;
		do {
			$ids   = get_posts(
				array(
					'post_type'         => $types,
					'post_status'       => 'publish',
					'posts_per_page'    => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- batches of 500 IDs, once per sync run.
					'paged'             => $page,
					'fields'            => 'ids',
					'orderby'           => 'ID',
					'order'             => 'ASC',
						'no_found_rows' => true,
				)
			);
			$batch = count( $ids );
			foreach ( $ids as $id ) {
				$link = get_permalink( (int) $id );
				if ( false === $link ) {
					continue;
				}
				$parts = wp_parse_url( $link );
				$path  = strtolower( rtrim( rawurldecode( (string) ( $parts['path'] ?? '/' ) ), '/' ) );
				if ( '' !== $path && ! isset( $this->map[ $path ] ) ) {
					$this->map[ $path ] = (int) $id;
				}
			}
			++$page;
		} while ( 500 === $batch );

		return $this->map;
	}
}
