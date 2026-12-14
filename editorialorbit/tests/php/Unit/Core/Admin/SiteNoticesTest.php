<?php
/**
 * Other plugins' notices, folded on EditorialOrbit screens (R280).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Admin;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Admin\SiteNotices;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Counting, the error rule and the markup; collecting runs on core's hooks.
 *
 * @covers \EditorialOrbit\Core\Admin\SiteNotices
 */
final class SiteNoticesTest extends TestCase {

	/**
	 * Visible notices count; hidden and inline ones and other markup don't.
	 */
	public function test_counts_visible_notices_only(): void {
		$html = '<div class="notice notice-warning"><p>A</p></div>'
			. '<div class="updated"><p>B</p></div>'
			. '<div class="notice hidden"><p>C</p></div>'
			. '<div class="notice inline"><p>D</p></div>'
			. '<div class="something-else"><div class="inner"></div></div>';

		$this->assertSame( 2, SiteNotices::count( $html ) );
		$this->assertSame( 0, SiteNotices::count( '<p>no notices</p>' ) );
	}

	/**
	 * An error keeps the disclosure open; warnings don't.
	 */
	public function test_errors_open_the_disclosure(): void {
		$this->assertTrue( SiteNotices::has_error( '<div class="notice notice-error"><p>x</p></div>' ) );
		$this->assertTrue( SiteNotices::has_error( "<div class='error'><p>x</p></div>" ) );
		$this->assertFalse( SiteNotices::has_error( '<div class="notice notice-warning"><p>x</p></div>' ) );
	}

	/**
	 * Collected notices are wrapped in the disclosure with the header-end marker that
	 * core's common.js moves later notices after; nothing collected prints nothing.
	 */
	public function test_render_wraps_collected_notices(): void {
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'number_format_i18n' )->returnArg( 1 );

		$notices = new SiteNotices();
		$this->assertSame( '', $notices->render() );

		$notices->start();
		echo '<div class="notice notice-error"><p>Broken</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test markup.
		$notices->stop();
		$html = $notices->render();

		$this->assertStringContainsString( '<details class="eo-site-notices" open>', $html );
		$this->assertStringContainsString( '<hr class="wp-header-end" />', $html );
		$this->assertStringContainsString( '<span class="eo-site-notices__count">1</span>', $html );
		$this->assertStringContainsString( '<p>Broken</p>', $html );
	}

	/**
	 * Markup that isn't a notice prints unchanged, outside any disclosure.
	 */
	public function test_non_notice_output_passes_through(): void {
		$notices = new SiteNotices();
		$notices->start();
		echo '<script>window.x = 1;</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test markup.
		$notices->stop();

		$this->assertSame( '<script>window.x = 1;</script>', $notices->render() );
	}

	/**
	 * When `all_admin_notices` never runs, the footer prints the buffered notices as they
	 * are and closes the buffer, so nothing is lost and no buffer stays open.
	 */
	public function test_footer_releases_a_buffer_left_open(): void {
		$level   = ob_get_level();
		$notices = new SiteNotices();

		ob_start();
		$notices->start();
		echo '<div class="notice"><p>Kept</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test markup.
		$notices->release();
		$printed = (string) ob_get_clean();

		$this->assertSame( $level, ob_get_level() );
		$this->assertSame( '<div class="notice"><p>Kept</p></div>', $printed );
		$this->assertSame( '', $notices->render() );
	}
}
