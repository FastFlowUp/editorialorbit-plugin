<?php
/**
 * The Help tab on EditorialOrbit screens (EO-CLD-017, EO-CLD-018; cloud.md §12.1).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\HelpLinks;
use WP_UnitTestCase;

/**
 * Links to the docs page for the screen, the docs search and support; nothing is sent
 * until a link is opened.
 */
final class HelpLinksTest extends WP_UnitTestCase {

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Screen keys follow the page slug and its tab or view.
	 *
	 * @covers TC-CLD-018
	 */
	public function test_screen_keys_and_urls(): void {
		$this->assertSame( 'eorb-home', HelpLinks::screen_key( 'eorb-home' ) );
		$this->assertSame( 'eorb-task.publish', HelpLinks::screen_key( 'eorb-task', array( 'tab' => 'publish' ) ) );
		$this->assertSame( 'eorb-plan.calendar', HelpLinks::screen_key( 'eorb-plan', array( 'view' => 'calendar' ) ) );
		$this->assertSame( 'eorb-plan', HelpLinks::screen_key( 'eorb-plan', array( 'view' => array( 'x' ) ) ) );

		$this->assertSame( 'https://editorialorbit.com/docs/go/eorb-task.publish', HelpLinks::docs_url( 'eorb-task.publish' ) );
		$this->assertSame( 'https://editorialorbit.com/docs?q=Plan', HelpLinks::search_url( 'Plan' ) );
		$this->assertSame( 'https://editorialorbit.com/docs', HelpLinks::search_url( '' ) );

		$url   = HelpLinks::support_url( 'eorb-settings.cloud' );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertStringStartsWith( 'https://editorialorbit.com/support?', $url );
		$this->assertSame( home_url( '/' ), $query['site'] );
		$this->assertArrayNotHasKey( 'plan', $query );
		$this->assertSame( EORB_VERSION, $query['v'] );
		$this->assertSame( get_bloginfo( 'version' ), $query['wp'] );
		$this->assertSame( 'eorb-settings.cloud', $query['screen'] );
		$this->assertSame( 'problem', $query['topic'] );
	}

	/**
	 * The tab is the same on every site: docs, Get help, Contact support and the forum, each
	 * in a new tab. It reads no cloud state (ADR-024).
	 *
	 * @covers TC-CLD-018
	 */
	public function test_tab_content(): void {
		$html = HelpLinks::content( 'Plan', 'eorb-plan.calendar' );
		$this->assertStringContainsString( 'https://editorialorbit.com/docs/go/eorb-plan.calendar', $html );
		$this->assertStringContainsString( 'https://editorialorbit.com/docs?q=Plan', $html );
		$this->assertStringContainsString( 'Get help', $html );
		$this->assertStringContainsString( 'Contact support', $html );
		$this->assertStringContainsString( 'screen=eorb-plan.calendar', $html );
		$this->assertStringNotContainsString( 'plan=', $html );
		$this->assertStringContainsString( HelpLinks::FORUM, $html );
		$this->assertSame( substr_count( $html, '<a ' ), substr_count( $html, 'target="_blank" rel="noopener noreferrer"' ) );
	}

	/**
	 * The tab is added to the screen.
	 *
	 * @covers TC-CLD-018
	 */
	public function test_adds_the_help_tab(): void {
		set_current_screen( 'toplevel_page_eorb-home' );
		HelpLinks::add( 'eorb-home', 'Home' );
		$tab = get_current_screen()->get_help_tab( 'eorb-help' );
		$this->assertIsArray( $tab );
		$this->assertStringContainsString( 'docs/go/eorb-home', $tab['content'] );
		$this->assertStringContainsString( 'wordpress.org forum', get_current_screen()->get_help_sidebar() );
		$this->assertNotFalse( has_action( 'admin_print_footer_scripts', array( HelpLinks::class, 'print_script' ) ) );
	}
}
