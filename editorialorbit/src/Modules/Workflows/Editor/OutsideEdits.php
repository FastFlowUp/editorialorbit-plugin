<?php
/**
 * Edits made in WordPress to a post that was written in EditorialOrbit (R1002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Without review steps for its type (or with Workflows off) a post stays WordPress's own: its
 * editor opens and saves as usual, also after someone wrote in the task's Write tab. Such a save
 * marks the post here, and ContentService takes the post's text before the Write tab shows or
 * saves anything, so neither side writes over the other.
 */
final class OutsideEdits {

	/**
	 * Post meta: the post changed in WordPress since the editor text was last written to it.
	 */
	public const META = '_eorb_changed_in_wp';

	/**
	 * `post_updated`: remember a change to the text of a post the editor also has.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $after   The post after the update.
	 * @param mixed $before  The post before the update.
	 */
	public static function on_post_updated( $post_id, $after = null, $before = null ): void {
		if ( ! is_numeric( $post_id ) || ! $after instanceof WP_Post || ! $before instanceof WP_Post || ContentSync::is_syncing( (int) $post_id ) ) {
			return;
		}
		if ( $after->post_content === $before->post_content && $after->post_title === $before->post_title && $after->post_excerpt === $before->post_excerpt ) {
			return;
		}
		// A detached post's text comes back with `reattach` (EO-WF-031).
		if ( '1' === (string) get_post_meta( (int) $post_id, ContentSync::MANAGED_META, true ) && '' === (string) get_post_meta( (int) $post_id, ManagedPostGuard::DETACHED_META, true ) ) {
			update_post_meta( (int) $post_id, self::META, '1' );
		}
	}

	/**
	 * Whether the post has text the editor hasn't taken yet.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function pending( int $post_id ): bool {
		return '1' === (string) get_post_meta( $post_id, self::META, true );
	}

	/**
	 * The editor has the post's text again.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function taken( int $post_id ): void {
		delete_post_meta( $post_id, self::META );
	}
}
