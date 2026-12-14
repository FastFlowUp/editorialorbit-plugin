<?php
/**
 * Native emoji on EditorialOrbit screens (R295).
 *
 * WordPress's emoji script swaps emoji characters for `<img class="emoji">` in every node
 * added to the page. Inside the task editor those nodes belong to the editor: the swapped
 * image isn't part of its content, so the emoji vanished from the text and the next
 * autosave stored the post without it. Every browser WordPress 6.6 supports draws emoji
 * itself, so our screens leave them as text.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Turns WordPress's emoji script and styles off for the current admin screen.
 */
final class NativeEmoji {

	/**
	 * Call from an EditorialOrbit screen's `load-` hook, before scripts print.
	 */
	public static function keep(): void {
		remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
		remove_action( 'admin_print_styles', 'print_emoji_styles' );
		remove_action( 'admin_enqueue_scripts', 'wp_enqueue_emoji_styles' );
	}
}
