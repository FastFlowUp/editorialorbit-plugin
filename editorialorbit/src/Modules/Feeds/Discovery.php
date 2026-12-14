<?php
/**
 * The JSON Feed discovery link and the feed's registration (feeds.md §1, §6; EO-FEED-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * `wp_head` prints `<link rel="alternate" type="application/feed+json" …>` while the module is on
 * and `discovery_link` is set. Not hooked when the module is off, so the link is gone too.
 */
class Discovery {

	/**
	 * Build the helper.
	 *
	 * @param FeedsSettings $settings Settings.
	 */
	public function __construct( private FeedsSettings $settings ) {
	}

	/**
	 * Hook the link and the main-query short cut.
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'print_link' ), 3 );
		add_filter( 'posts_pre_query', array( $this, 'skip_main_query' ), 10, 2 );
	}

	/**
	 * Print the discovery link.
	 */
	public function print_link(): void {
		if ( ! $this->settings->discovery_link() ) {
			return;
		}
		$title = sprintf(
			/* translators: %s: site name. */
			__( '%s » JSON Feed', 'editorialorbit' ),
			get_bloginfo( 'name' )
		);
		printf(
			'<link rel="alternate" type="application/feed+json" title="%1$s" href="%2$s" />' . "\n",
			esc_attr( $title ),
			esc_url( get_feed_link( JsonFeed::FEED ) )
		);
	}

	/**
	 * The main query of a JSON Feed request reads no posts: JsonFeed runs its own query.
	 *
	 * @param array<int, mixed>|null $posts Posts, or null to run the query.
	 * @param WP_Query               $query The query.
	 * @return array<int, mixed>|null
	 */
	public function skip_main_query( $posts, $query ) {
		if ( null === $posts && $query instanceof WP_Query && $query->is_main_query() && $query->is_feed( JsonFeed::FEED ) ) {
			return array();
		}

		return $posts;
	}
}
