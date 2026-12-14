<?php
/**
 * An offline JSON Feed 1.1 check (the fallback validator, M4-T35; strategy.md).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Feeds;

/**
 * Checks the rules of https://www.jsonfeed.org/version/1.1/: required top-level keys, item ids,
 * content, URL and date formats, author objects and extension key names.
 */
final class JsonFeedSchema {

	/**
	 * Problems found ([] when the feed is valid).
	 *
	 * @param mixed $feed Decoded feed.
	 * @return list<string>
	 */
	public static function errors( $feed ): array {
		$errors = array();
		if ( ! is_array( $feed ) ) {
			return array( 'feed is not an object' );
		}
		if ( 'https://jsonfeed.org/version/1.1' !== ( $feed['version'] ?? null ) ) {
			$errors[] = 'version';
		}
		if ( ! is_string( $feed['title'] ?? null ) ) {
			$errors[] = 'title';
		}
		if ( ! isset( $feed['items'] ) || ! is_array( $feed['items'] ) || ! array_is_list( $feed['items'] ) ) {
			$errors[] = 'items';
			return $errors;
		}
		foreach ( array( 'home_page_url', 'feed_url', 'next_url', 'icon', 'favicon' ) as $key ) {
			if ( isset( $feed[ $key ] ) && ! self::url( $feed[ $key ] ) ) {
				$errors[] = $key;
			}
		}
		if ( isset( $feed['authors'] ) ) {
			$errors = array_merge( $errors, self::authors( $feed['authors'], 'authors' ) );
		}
		foreach ( $feed as $key => $value ) {
			if ( ! in_array( $key, array( 'version', 'title', 'home_page_url', 'feed_url', 'description', 'user_comment', 'next_url', 'icon', 'favicon', 'authors', 'language', 'expired', 'hubs', 'items' ), true ) && 0 !== strpos( (string) $key, '_' ) ) {
				$errors[] = 'unknown top-level key ' . $key;
			}
		}

		$ids = array();
		foreach ( $feed['items'] as $index => $item ) {
			$at = 'items[' . $index . ']';
			if ( ! is_array( $item ) ) {
				$errors[] = $at;
				continue;
			}
			if ( ! is_string( $item['id'] ?? null ) || '' === $item['id'] ) {
				$errors[] = $at . '.id';
			} elseif ( isset( $ids[ $item['id'] ] ) ) {
				$errors[] = $at . '.id duplicate';
			} else {
				$ids[ $item['id'] ] = true;
			}
			if ( ! isset( $item['content_html'] ) && ! isset( $item['content_text'] ) ) {
				$errors[] = $at . ' has no content_html or content_text';
			}
			foreach ( array( 'url', 'external_url', 'image', 'banner_image' ) as $key ) {
				if ( isset( $item[ $key ] ) && ! self::url( $item[ $key ] ) ) {
					$errors[] = $at . '.' . $key;
				}
			}
			foreach ( array( 'date_published', 'date_modified' ) as $key ) {
				if ( isset( $item[ $key ] ) && 1 !== preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/', (string) $item[ $key ] ) ) {
					$errors[] = $at . '.' . $key;
				}
			}
			if ( isset( $item['tags'] ) && ( ! is_array( $item['tags'] ) || array() !== array_filter( $item['tags'], static fn( $tag ): bool => ! is_string( $tag ) ) ) ) {
				$errors[] = $at . '.tags';
			}
			if ( isset( $item['authors'] ) ) {
				$errors = array_merge( $errors, self::authors( $item['authors'], $at . '.authors' ) );
			}
			foreach ( array_keys( $item ) as $key ) {
				if ( ! in_array( $key, array( 'id', 'url', 'external_url', 'title', 'content_html', 'content_text', 'summary', 'image', 'banner_image', 'date_published', 'date_modified', 'authors', 'tags', 'language', 'attachments' ), true ) && 0 !== strpos( (string) $key, '_' ) ) {
					$errors[] = $at . ' unknown key ' . $key;
				}
			}
		}

		return $errors;
	}

	/**
	 * Author objects: each needs a name, url or avatar.
	 *
	 * @param mixed  $authors Authors.
	 * @param string $at      Path.
	 * @return list<string>
	 */
	private static function authors( $authors, string $at ): array {
		if ( ! is_array( $authors ) || ! array_is_list( $authors ) ) {
			return array( $at );
		}
		$errors = array();
		foreach ( $authors as $author ) {
			if ( ! is_array( $author ) || ( ! isset( $author['name'] ) && ! isset( $author['url'] ) && ! isset( $author['avatar'] ) ) ) {
				$errors[] = $at;
			}
		}

		return $errors;
	}

	/**
	 * An absolute http(s) URL.
	 *
	 * @param mixed $value Value.
	 */
	private static function url( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '#^https?://#', $value ) && false !== filter_var( str_replace( array( '[', ']' ), '', $value ), FILTER_VALIDATE_URL );
	}
}
