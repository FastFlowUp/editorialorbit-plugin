<?php
/**
 * Status and date writes that leave a post's stored text alone (R18, R106).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * `wp_update_post()` re-saves every field of the post, so a write that only moves its status or
 * date still runs the `*_save_pre` filters over the stored title, content and excerpt. Without
 * `unfiltered_html` that is kses, which rewrites valid markup (e.g. `alt=""/>` as `alt="" />`):
 * the post's content hash changes and the approval just given resets (R18).
 *
 * During() keeps the stored bytes of every text field the write doesn't change, the way
 * `wp_publish_post()` leaves them alone. A field the write does change is filtered as usual.
 */
final class PostContentLock {

	/**
	 * Fields kept as stored.
	 *
	 * @var list<string>
	 */
	private const FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' );

	/**
	 * `wp_update_post()` of a status or date (`ID` plus the fields that change) inside during().
	 *
	 * @param array<string, mixed> $postarr Post fields, unslashed.
	 * @return int|\WP_Error The post ID, 0 or an error.
	 */
	public static function update( array $postarr ) {
		$post_id = isset( $postarr['ID'] ) && is_numeric( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;

		return self::during( $post_id, static fn() => wp_update_post( $postarr ) );
	}

	/**
	 * Run a status or date write to a post without rewriting its unchanged text.
	 *
	 * @template T
	 * @param int      $post_id Post ID.
	 * @param callable $work    The write.
	 * @phpstan-param callable(): T $work
	 * @return T
	 */
	public static function during( int $post_id, callable $work ) {
		$keep = static function ( $data, $postarr, $unsanitized = array() ) use ( $post_id ) {
			if ( ! is_array( $data ) || ! is_array( $postarr ) || ! is_array( $unsanitized ) || (int) ( $postarr['ID'] ?? 0 ) !== $post_id ) {
				return $data;
			}
			$stored = get_post( $post_id );
			if ( ! $stored instanceof WP_Post ) {
				return $data;
			}
			foreach ( self::FIELDS as $field ) {
				$value = (string) $stored->{$field};
				if ( array_key_exists( $field, $data ) && isset( $unsanitized[ $field ] ) && wp_unslash( $unsanitized[ $field ] ) === $value ) {
					$data[ $field ] = wp_slash( $value );
				}
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 3 );
		try {
			return $work();
		} finally {
			remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
		}
	}
}
