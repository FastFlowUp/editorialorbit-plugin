<?php
/**
 * The Media Library frame on the task page, for the editor's images (M1-T79).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\EditorServiceProvider;

/**
 * `admin_enqueue_scripts` on `page=eorb-task` enqueues the media frame for people who can
 * upload files, and nowhere else.
 *
 * @covers TC-WF-024 (integration part) image from the Media Library: the frame is there.
 */
final class EditorMediaTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();
		self::fresh_scripts();
	}

	public function tear_down(): void {
		unset( $_GET['page'] );
		self::fresh_scripts();
		parent::tear_down();
	}

	/**
	 * A fresh script queue, and `wp_enqueue_media` not done yet (it runs once per request).
	 */
	private static function fresh_scripts(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test isolation.
		$GLOBALS['wp_scripts'] = new \WP_Scripts();
		unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );
	}

	public function test_task_page_enqueues_the_media_frame_for_uploaders(): void {
		$this->sign_in( 'editor' );
		$_GET['page'] = 'eorb-task';

		( new EditorServiceProvider() )->enqueue_media();

		$this->assertTrue( wp_script_is( 'media-editor', 'enqueued' ) );
	}

	public function test_other_pages_and_non_uploaders_get_nothing(): void {
		$this->sign_in( 'editor' );
		$_GET['page'] = 'eorb-plan';
		( new EditorServiceProvider() )->enqueue_media();
		$this->assertFalse( wp_script_is( 'media-editor', 'enqueued' ) );

		$this->sign_in( 'subscriber' );
		$_GET['page'] = 'eorb-task';
		( new EditorServiceProvider() )->enqueue_media();
		$this->assertFalse( wp_script_is( 'media-editor', 'enqueued' ) );
	}
}
