<?php
/**
 * `eorb_settings_feeds` (settings-schema.md §7), read with its defaults.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

defined( 'ABSPATH' ) || exit;

/**
 * Post types in the site feed, the discovery link and whether campaigns are exposed. Items per
 * page and full text vs excerpt come from core `posts_per_rss` and `rss_use_excerpt`.
 */
class FeedsSettings {

	public const OPTION = 'eorb_settings_feeds';

	/**
	 * The stored values over the defaults.
	 *
	 * @return array{post_types: list<string>, discovery_link: bool, expose_campaigns: bool}
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$types = isset( $stored['post_types'] ) && is_array( $stored['post_types'] ) ? array_values( array_map( 'strval', array_filter( $stored['post_types'], 'is_string' ) ) ) : array( 'post' );

		return array(
			'post_types'       => array() === $types ? array( 'post' ) : $types,
			'discovery_link'   => array_key_exists( 'discovery_link', $stored ) ? (bool) $stored['discovery_link'] : true,
			'expose_campaigns' => ! empty( $stored['expose_campaigns'] ),
		);
	}

	/**
	 * Public post types in the feed, after `eorb_feed_post_types`. Never empty: `post` at least
	 * when it is public.
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		/**
		 * Filters the post types in the site JSON Feed (EO-FEED-001). Non-public types are dropped.
		 *
		 * @param string[] $types Post type names.
		 */
		$types = (array) apply_filters( 'eorb_feed_post_types', $this->all()['post_types'] );

		$public = array_values(
			array_filter(
				array_map( 'strval', array_filter( $types, 'is_string' ) ),
				static function ( string $type ): bool {
					$object = get_post_type_object( $type );
					return null !== $object && $object->public;
				}
			)
		);

		return array() === $public ? array( 'post' ) : array_values( array_unique( $public ) );
	}

	/**
	 * Whether `wp_head` prints the discovery link.
	 */
	public function discovery_link(): bool {
		return $this->all()['discovery_link'];
	}

	/**
	 * Whether `?campaign=` and `_editorialorbit.campaign` are on (off by default).
	 */
	public function expose_campaigns(): bool {
		return $this->all()['expose_campaigns'];
	}
}
