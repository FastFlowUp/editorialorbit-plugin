<?php
/**
 * Built custom feed documents, cached per feed and format (feeds.md §7.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

defined( 'ABSPATH' ) || exit;

/**
 * Transient `eorb_feed_{id}_{format}` holds `{etag, body}` for one hour (filter
 * `eorb_custom_feed_cache_ttl`). A body is used only when its ETag matches the current one;
 * invalidation only deletes keys and the next request rebuilds.
 */
class FeedCache {

	/**
	 * The transient key.
	 *
	 * @param int    $feed_id Feed.
	 * @param string $format  Format.
	 */
	public static function key( int $feed_id, string $format ): string {
		return 'eorb_feed_' . $feed_id . '_' . $format;
	}

	/**
	 * A cached body for this ETag, or null.
	 *
	 * @param Feed   $feed   Feed.
	 * @param string $format Format.
	 * @param string $etag   Current ETag.
	 */
	public function get( Feed $feed, string $format, string $etag ): ?string {
		$stored = get_transient( self::key( $feed->id, $format ) );

		return is_array( $stored ) && ( $stored['etag'] ?? null ) === $etag && is_string( $stored['body'] ?? null ) ? $stored['body'] : null;
	}

	/**
	 * Store a built body.
	 *
	 * @param Feed   $feed   Feed.
	 * @param string $format Format.
	 * @param string $etag   ETag.
	 * @param string $body   Document.
	 */
	public function put( Feed $feed, string $format, string $etag, string $body ): void {
		/**
		 * Filters how long a built custom feed is kept (EO-FEED-006).
		 *
		 * @param int  $seconds Default 3600.
		 * @param Feed $feed    Feed.
		 */
		$ttl = (int) apply_filters( 'eorb_custom_feed_cache_ttl', HOUR_IN_SECONDS, $feed );
		if ( $ttl <= 0 ) {
			return;
		}
		set_transient(
			self::key( $feed->id, $format ),
			array(
				'etag' => $etag,
				'body' => $body,
			),
			$ttl
		);
	}

	/**
	 * Forget every format of one feed.
	 *
	 * @param int $feed_id Feed.
	 */
	public function forget( int $feed_id ): void {
		foreach ( Feed::FORMATS as $format ) {
			delete_transient( self::key( $feed_id, $format ) );
		}
	}

	/**
	 * Forget every format of several feeds.
	 *
	 * @param array $feed_ids Feeds.
	 * @phpstan-param list<int> $feed_ids
	 */
	public function forget_many( array $feed_ids ): void {
		foreach ( $feed_ids as $feed_id ) {
			$this->forget( (int) $feed_id );
		}
	}
}
