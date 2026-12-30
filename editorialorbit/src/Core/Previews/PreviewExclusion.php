<?php
/**
 * Keeps preview copies out of every list, and renders one through a signed link (R38).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Previews;

use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Preview copies (`eorb-preview`, not public, excluded from search) are removed from every
 * query's results (front end, feeds, search, admin lists, REST listings), sitemaps (core, Yoast,
 * Rank Math) and asked-for post statuses. The one exception is the main query of a request
 * carrying a valid signed link (PreviewLink): `request` points it at that copy, and
 * `template_redirect` (priority 0) sends `noindex`, `X-Robots-Tag`, `Cache-Control: no-store`,
 * `Referrer-Policy: no-referrer` and `DONOTCACHEPAGE`. A bad or expired signature answers `403`
 * "This preview link has expired" without saying which (EO-WF-034, EO-WF-035; hooks.md §2).
 */
class PreviewExclusion {

	/**
	 * Links.
	 *
	 * @var PreviewLink
	 */
	private PreviewLink $links;

	/**
	 * Rows (SEO plugin exclusions).
	 *
	 * @var PreviewRepository
	 */
	private PreviewRepository $repository;

	/**
	 * The signed request, once read: `[state, post_id]`; state is `none` without the arguments.
	 *
	 * @var array{0: string, 1: int}|null
	 */
	private ?array $signed = null;

	/**
	 * Whether `request` pointed the main query at the copy.
	 *
	 * @var bool
	 */
	private bool $routed = false;

	/**
	 * Build the exclusions.
	 *
	 * @param PreviewLink       $links      Links.
	 * @param PreviewRepository $repository Rows.
	 */
	public function __construct( PreviewLink $links, PreviewRepository $repository ) {
		$this->links      = $links;
		$this->repository = $repository;
	}

	/**
	 * Read the signed link from the query string (once per request).
	 *
	 * @param array<string, mixed>|null $args Arguments to read instead of `$_GET` (tests).
	 * @return array{0: string, 1: int} `[valid|expired|invalid|none, post_id]`.
	 */
	public function signed_request( ?array $args = null ): array {
		if ( null !== $this->signed && null === $args ) {
			return $this->signed;
		}

		$source = $args ?? self::link_args();
		if ( ! isset( $source[ PreviewLink::ARG_POST ] ) && ! isset( $source[ PreviewLink::ARG_SIG ] ) ) {
			$signed = array( 'none', 0 );
		} else {
			$post  = is_string( $source[ PreviewLink::ARG_POST ] ?? null ) ? sanitize_text_field( $source[ PreviewLink::ARG_POST ] ) : null;
			$exp   = is_string( $source[ PreviewLink::ARG_EXP ] ?? null ) ? sanitize_text_field( $source[ PreviewLink::ARG_EXP ] ) : null;
			$sig   = is_string( $source[ PreviewLink::ARG_SIG ] ?? null ) ? sanitize_text_field( $source[ PreviewLink::ARG_SIG ] ) : null;
			$state = $this->links->verify( $post, $exp, $sig );
			if ( PreviewLink::VALID === $state && ! PreviewCopies::is_copy( get_post( (int) $post ) ) ) {
				$state = PreviewLink::EXPIRED; // Cleaned up already: the link no longer works.
			}
			$signed = array( $state, PreviewLink::VALID === $state ? (int) $post : 0 );
		}

		$this->signed = $signed;
		$this->routed = false;

		return $signed;
	}

	/**
	 * The link's three arguments from the address, sanitised.
	 *
	 * @return array<string, string>
	 */
	private static function link_args(): array {
		$out = array();
		foreach ( array( PreviewLink::ARG_POST, PreviewLink::ARG_EXP, PreviewLink::ARG_SIG ) as $key ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signature is the check (security.md §4).
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		return $out;
	}

	/**
	 * Forget the request read so far (tests).
	 */
	public function reset(): void {
		$this->signed = null;
		$this->routed = false;
	}

	/**
	 * `request`: with a valid link, the main query asks for that copy (and nothing else).
	 *
	 * @param mixed $query_vars Query vars.
	 * @return mixed
	 */
	public function request( $query_vars ) {
		if ( ! is_array( $query_vars ) || isset( $query_vars['rest_route'] ) ) {
			return $query_vars;
		}

		[ $state, $post_id ] = $this->signed_request();
		if ( PreviewLink::VALID !== $state ) {
			return $query_vars;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return $query_vars;
		}

		$this->routed = true;
		$key          = 'page' === $post->post_type ? 'page_id' : 'p';

		return array(
			$key          => $post->ID,
			'post_type'   => $post->post_type,
			'post_status' => PreviewRepository::STATUS,
		);
	}

	/**
	 * `pre_get_posts`: no other query may ask for the preview status.
	 *
	 * @param mixed $query Query.
	 */
	public function pre_get_posts( $query ): void {
		if ( ! $query instanceof WP_Query || $this->is_preview_query( $query ) ) {
			return;
		}

		$status = $query->get( 'post_status' );
		$clean  = self::without_preview_status( $status );
		if ( $clean !== $status ) {
			$query->set( 'post_status', $clean );
		}
	}

	/**
	 * `posts_results`: drop copies from every result but the signed main query's own copy.
	 *
	 * @param mixed $posts Posts.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public function posts_results( $posts, $query = null ) {
		if ( ! is_array( $posts ) || array() === $posts ) {
			return $posts;
		}

		if ( $query instanceof WP_Query && true === $query->get( 'eorb_preview_internal' ) ) {
			return $posts;
		}

		$allowed = $query instanceof WP_Query && $this->is_preview_query( $query ) ? $this->signed_request()[1] : 0;

		return array_values(
			array_filter(
				$posts,
				static function ( $post ) use ( $allowed ): bool {
					if ( ! $post instanceof WP_Post ) {
						return true; // `fields => ids` and the like carry no status; the status rules above apply.
					}
					return ! PreviewCopies::is_copy( $post ) || ( $allowed > 0 && $post->ID === $allowed );
				}
			)
		);
	}

	/**
	 * `wp_sitemaps_posts_query_args` and `rest_{post_type}_query`: never ask for the preview status.
	 *
	 * @param mixed $args Query arguments.
	 * @return mixed
	 */
	public function query_args( $args ) {
		if ( is_array( $args ) && isset( $args['post_status'] ) ) {
			$args['post_status'] = self::without_preview_status( $args['post_status'] );
		}

		return $args;
	}

	/**
	 * `wpseo_exclude_from_sitemap_by_post_ids` (Yoast).
	 *
	 * @param mixed $ids Excluded IDs.
	 * @return mixed
	 */
	public function yoast_excluded_ids( $ids ) {
		$ids = is_array( $ids ) ? $ids : array();

		return array_values( array_unique( array_merge( $ids, $this->repository->preview_post_ids( 1000 ) ) ) );
	}

	/**
	 * `rank_math/sitemap/entry`: no entry for a copy.
	 *
	 * @param mixed $url    Entry.
	 * @param mixed $type   Entry type.
	 * @param mixed $item   The post.
	 * @return mixed
	 */
	public function rank_math_entry( $url, $type = '', $item = null ) {
		unset( $type );

		return PreviewCopies::is_copy( $item ) ? false : $url;
	}

	/**
	 * `wp_revisions_to_keep`: copies keep no revisions.
	 *
	 * @param mixed $num  Revisions to keep.
	 * @param mixed $post Post.
	 * @return mixed
	 */
	public function revisions_to_keep( $num, $post = null ) {
		return PreviewCopies::is_copy( $post ) ? 0 : $num;
	}

	/**
	 * `template_redirect` priority 0: refuse a bad or expired link; mark a good one private.
	 */
	public function template_redirect(): void {
		[ $state, $post_id ] = $this->signed_request();
		if ( 'none' === $state ) {
			return;
		}

		$this->send_headers( $this->headers() );

		if ( PreviewLink::VALID !== $state || ! $this->routed || ! is_singular() || get_queried_object_id() !== $post_id ) {
			wp_die(
				esc_html__( 'This preview link has expired', 'editorialorbit' ),
				esc_html__( 'Preview', 'editorialorbit' ),
				array( 'response' => 403 )
			);
		}

		$this->prepare_page();
	}

	/**
	 * Headers of a preview page (and of its `403`).
	 *
	 * @return array<string, string>
	 */
	public function headers(): array {
		return array(
			'X-Robots-Tag'    => 'noindex, nofollow, noarchive',
			'Cache-Control'   => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'Referrer-Policy' => 'no-referrer',
		);
	}

	/**
	 * Mark the page private: robots meta, no page cache, no canonical redirect, and no links
	 * in the head that point to the copy by ID.
	 */
	public function prepare_page(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache convention (security.md §4).
		}

		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		remove_action( 'template_redirect', 'redirect_canonical' );
		remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		remove_action( 'wp_head', 'rel_canonical' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
		remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
		remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		add_filter( 'comments_open', '__return_false' );
	}

	/**
	 * Whether a query is the signed request's main query.
	 *
	 * @param WP_Query $query Query.
	 */
	private function is_preview_query( WP_Query $query ): bool {
		// connector-core's own lookups of the copies it keeps for a main site (on a connected site
		// or a main site that is also a destination) mark themselves internal (M7-T08).
		if ( true === $query->get( 'eorb_preview_internal' ) ) {
			return true;
		}

		return $this->routed && $query->is_main_query() && PreviewLink::VALID === $this->signed_request()[0];
	}

	/**
	 * Send headers unless output started.
	 *
	 * @param array<string, string> $headers Name => value.
	 */
	private function send_headers( array $headers ): void {
		nocache_headers();
		if ( headers_sent() ) {
			return;
		}
		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	/**
	 * A post_status query value without the preview status (`any` already leaves it out).
	 *
	 * @param mixed $status `post_status` value.
	 * @return mixed
	 */
	private static function without_preview_status( $status ) {
		if ( is_string( $status ) && str_contains( $status, PreviewRepository::STATUS ) ) {
			$parts = array_filter( array_map( 'trim', explode( ',', $status ) ), static fn( string $s ): bool => PreviewRepository::STATUS !== $s && '' !== $s );
			return array() === $parts ? 'publish' : implode( ',', $parts );
		}
		if ( is_array( $status ) && in_array( PreviewRepository::STATUS, $status, true ) ) {
			$parts = array_values( array_diff( $status, array( PreviewRepository::STATUS ) ) );
			return array() === $parts ? array( 'publish' ) : $parts;
		}

		return $status;
	}
}
