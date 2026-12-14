<?php
/**
 * Native emoji on EditorialOrbit screens (R295).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\NativeEmoji;
use WP_UnitTestCase;

/**
 * WordPress's emoji script replaced emoji in the task editor with images the editor
 * dropped, so an autosave lost them. Our screens keep emoji as text.
 */
final class NativeEmojiTest extends WP_UnitTestCase {

	public function tear_down(): void {
		add_action( 'admin_print_scripts', 'print_emoji_detection_script' );
		add_action( 'admin_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		parent::tear_down();
	}

	/**
	 * Our screens drop WordPress's emoji script and styles.
	 *
	 * @covers TC-WF-024k Emoji in a task's content survive opening the task and autosave.
	 */
	public function test_screens_drop_the_emoji_script_and_styles(): void {
		$this->assertNotFalse( has_action( 'admin_print_scripts', 'print_emoji_detection_script' ) );

		NativeEmoji::keep();

		$this->assertFalse( has_action( 'admin_print_scripts', 'print_emoji_detection_script' ) );
		$this->assertFalse( has_action( 'admin_print_styles', 'print_emoji_styles' ) );
		$this->assertFalse( has_action( 'admin_enqueue_scripts', 'wp_enqueue_emoji_styles' ) );
	}
}
