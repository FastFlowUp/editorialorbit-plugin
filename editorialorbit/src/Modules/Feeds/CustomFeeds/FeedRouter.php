<?php
/**
 * Serves `/feed/eo/{slug}.{rss|atom|json}` on the main site (feeds.md §7.1, EO-FEED-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Modules\Feeds\FeedItems;
use EditorialOrbit\Modules\Feeds\FeedResponse;
use WP;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Unknown slug or disabled format `404`; soft-deleted `410`; private without a valid token `401`.
 * ETag/Last-Modified with `304`; public `Cache-Control: public, max-age=300`, private
 * `Cache-Control: private, max-age=0` with `X-Robots-Tag: noindex`. A site in connected-site mode
 * answers `404` (custom feeds are served only from the main site, FEED rule 6).
 */
class FeedRouter {

	public const REGEX      = '^feed/eo/([a-z0-9-]+)\.(rss|atom|json)/?$';
	public const VAR_SLUG   = 'eorb_feed';
	public const VAR_FORMAT = 'eorb_feed_format';

	/**
	 * Renderers by format.
	 *
	 * @var array<string, Renderer>
	 */
	private array $renderers = array();

	/**
	 * Build the router.
	 *
	 * @param CustomFeedRepository $feeds     Feeds.
	 * @param FeedSelector         $selector  Selection.
	 * @param FeedCache            $cache     Cache.
	 * @param array                $renderers Renderers.
	 * @phpstan-param list<Renderer> $renderers
	 */
	public function __construct(
		private CustomFeedRepository $feeds,
		private FeedSelector $selector,
		private FeedCache $cache,
		array $renderers
	) {
		foreach ( $renderers as $renderer ) {
			$this->renderers[ $renderer->format() ] = $renderer;
		}
	}

	/**
	 * Hook the rewrite rule, the query vars and the request handler.
	 */
	public function register(): void {
		add_action( 'init', array( self::class, 'add_rewrite' ) );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'parse_request', array( $this, 'maybe_serve' ), 1 );
	}

	/**
	 * The rewrite rule (also used before a flush).
	 */
	public static function add_rewrite(): void {
		add_rewrite_rule( self::REGEX, 'index.php?' . self::VAR_SLUG . '=$matches[1]&' . self::VAR_FORMAT . '=$matches[2]', 'top' );
	}

	/**
	 * Remove the rule from this request's rules (before a flush on switch-off).
	 */
	public static function remove_rewrite(): void {
		global $wp_rewrite;
		if ( $wp_rewrite instanceof \WP_Rewrite ) {
			unset( $wp_rewrite->extra_rules_top[ self::REGEX ] );
		}
	}

	/**
	 * Add the query vars.
	 *
	 * @param mixed $vars Vars.
	 * @return array<int, string>
	 */
	public function query_vars( $vars ): array {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::VAR_SLUG;
		$vars[] = self::VAR_FORMAT;

		return $vars;
	}

	/**
	 * `parse_request`: answer a custom feed request and stop.
	 *
	 * @param WP $wp The request.
	 */
	public function maybe_serve( $wp ): void {
		if ( ! $wp instanceof WP || ! isset( $wp->query_vars[ self::VAR_SLUG ], $wp->query_vars[ self::VAR_FORMAT ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a feed reader's token, compared by hash.
		$token    = isset( $_GET['token'] ) && is_string( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$response = $this->serve( (string) $wp->query_vars[ self::VAR_SLUG ], (string) $wp->query_vars[ self::VAR_FORMAT ], $token, FeedResponse::request_headers() );

		if ( isset( $response->headers['X-Robots-Tag'] ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache plugins' shared constant.
			}
			nocache_headers();
		}
		$response->send();
		exit;
	}

	/**
	 * Build the response.
	 *
	 * @param string                $slug    Slug.
	 * @param string                $format  Format.
	 * @param string                $token   `?token=`.
	 * @param array<string, string> $request Request headers, lower-case names.
	 */
	public function serve( string $slug, string $format, string $token = '', array $request = array() ): FeedResponse {
		$plain = array( 'Content-Type' => 'text/plain; charset=UTF-8' );

		if ( 'connected' === get_option( 'eorb_site_mode' ) || ! isset( $this->renderers[ $format ] ) || 1 !== preg_match( '/^[a-z0-9-]{1,60}$/', $slug ) ) {
			return new FeedResponse( 404, $plain, 'Not found' );
		}
		$feed = $this->feeds->find_by_slug( $slug );
		if ( null === $feed ) {
			return new FeedResponse( 404, $plain, 'Not found' );
		}
		if ( $feed->is_deleted() ) {
			return new FeedResponse( 410, $plain, 'Gone' );
		}
		if ( ! $feed->has_format( $format ) ) {
			return new FeedResponse( 404, $plain, 'Not found' );
		}

		$private = array(
			'Cache-Control' => 'private, max-age=0',
			'X-Robots-Tag'  => 'noindex',
		);
		if ( $feed->is_private() ) {
			$bearer = '';
			if ( isset( $request['authorization'] ) && 1 === preg_match( '/^Bearer\s+(\S+)$/i', $request['authorization'], $m ) ) {
				$bearer = $m[1];
			}
			if ( ! $feed->token_matches( $token ) && ! $feed->token_matches( $bearer ) ) {
				return new FeedResponse( 401, $plain + $private + array( 'WWW-Authenticate' => 'Bearer realm="feed"' ), 'Unauthorized' );
			}
		}

		$renderer = $this->renderers[ $format ];
		$ids      = array_keys( $this->selector->select( $feed ) );
		$posts    = array_values( array_filter( array_map( 'get_post', $ids ), static fn( $post ): bool => $post instanceof WP_Post ) );
		$newest   = array() === $posts ? (string) get_lastpostmodified( 'gmt' ) : max( array_map( static fn( WP_Post $post ): string => (string) $post->post_modified_gmt, $posts ) );
		$etag     = 'W/"' . md5( $feed->id . '|' . $feed->settings_version . '|' . $format . '|' . $newest . '|' . implode( ',', $ids ) ) . '"';
		$modified = FeedItems::http_date( $newest );

		$headers = array(
			'Content-Type'  => $renderer->content_type(),
			'ETag'          => $etag,
			'Last-Modified' => $modified,
		) + ( $feed->is_private() ? $private : array( 'Cache-Control' => 'public, max-age=300' ) );

		if ( FeedResponse::not_modified( $etag, $modified, $request ) ) {
			unset( $headers['Content-Type'] );
			return new FeedResponse( 304, $headers );
		}

		$body = $this->cache->get( $feed, $format, $etag );
		if ( null === $body ) {
			$body = $renderer->render( $feed, $posts );
			$this->cache->put( $feed, $format, $etag, $body );
		}

		return new FeedResponse( 200, $headers, $body );
	}
}
