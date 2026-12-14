<?php
/**
 * The frame around EditorialOrbit screens (R855).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\Screen;
use WP_UnitTestCase;

/**
 * Every EditorialOrbit screen gets the `screen-chrome` stylesheet (page padding, the Help
 * button, the footer); other admin pages never do, because only our screens call
 * `enqueue_screen()`.
 */
final class ScreenChromeTest extends WP_UnitTestCase {

	private const HANDLE = 'editorialorbit-' . AssetLoader::CHROME_ENTRY;

	public function tear_down(): void {
		wp_dequeue_style( self::HANDLE );
		wp_deregister_style( self::HANDLE );
		parent::tear_down();
	}

	public function test_a_screen_enqueues_the_chrome_stylesheet(): void {
		if ( ! is_readable( EORB_PATH . 'build/' . AssetLoader::CHROME_ENTRY . '.css' ) ) {
			$this->markTestSkipped( 'Run `npm run build -w editorialorbit` first.' );
		}

		$this->assertFalse( wp_style_is( self::HANDLE, 'enqueued' ) );

		$loader = new AssetLoader( EORB_PATH . 'build/', EORB_URL . 'build/' );
		$loader->enqueue_screen( new Screen( 'eorb-home', 'Home', 'read', null, 'home' ) );

		$this->assertTrue( wp_style_is( self::HANDLE, 'enqueued' ) );
		$this->assertStringContainsString(
			'build/screen-chrome.css',
			(string) wp_styles()->registered[ self::HANDLE ]->src
		);
		$this->assertSame( 'replace', wp_styles()->get_data( self::HANDLE, 'rtl' ) );
	}
}
