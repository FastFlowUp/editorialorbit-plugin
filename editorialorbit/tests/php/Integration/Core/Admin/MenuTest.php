<?php
/**
 * The EditorialOrbit admin menu and its screens (M1-T11): Menu and ScreenRegistry.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\AdminServiceProvider;
use EditorialOrbit\Core\Admin\Menu;
use EditorialOrbit\Core\Admin\ScreenRegistry;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use ReflectionClass;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * EO-CORE-006 (R48): Home · Plan · Campaigns (Pro) · Library · Reports, plus Settings for
 * administrators; items only for modules that are on and that the user may open; hidden
 * pages (task, welcome) are registered but not listed.
 */
final class MenuTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
	}

	public function tear_down(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset the admin menu between tests.
		$GLOBALS['menu']    = array();
		$GLOBALS['submenu'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as above.
		wp_set_current_user( 0 );
		parent::tear_down();
		wp_roles()->for_site();
	}

	/**
	 * A screen registry and menu as AdminServiceProvider builds them, with these modules loaded.
	 *
	 * @param string[] $modules Effective module keys.
	 * @return array{0: ScreenRegistry, 1: Menu}
	 */
	private function build( array $modules ): array {
		$loader    = ( new ReflectionClass( ModuleLoader::class ) )->newInstanceWithoutConstructor();
		$effective = new ReflectionProperty( ModuleLoader::class, 'effective' );
		$effective->setAccessible( true );
		$effective->setValue( $loader, $modules );

		$container = new Container();
		$container->instance( ModuleLoader::class, $loader );
		$provider = new AdminServiceProvider();
		$provider->register( $container );
		$provider->add_screens();

		return array( $container->get( ScreenRegistry::class ), $container->get( Menu::class ) );
	}

	/**
	 * Build the WordPress admin menu and return the EditorialOrbit items: slug => label.
	 *
	 * @param Menu $menu Menu.
	 * @return array<string, string>
	 */
	private function menu_items( Menu $menu ): array {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh admin menu.
		$GLOBALS['menu']    = array( 80 => array( 'Settings', 'manage_options', 'options-general.php' ) );
		$GLOBALS['submenu'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as above.
		$menu->add_pages();

		$items = array();
		foreach ( (array) ( $GLOBALS['submenu'] ?? array() ) as $entries ) {
			foreach ( $entries as $entry ) {
				$items[ (string) $entry[2] ] = (string) $entry[0];
			}
		}

		return $items;
	}

	/**
	 * Top-level EditorialOrbit entries (slug => position).
	 *
	 * @return array<string, int|string>
	 */
	private static function top_level(): array {
		$top = array();
		foreach ( (array) ( $GLOBALS['menu'] ?? array() ) as $position => $entry ) {
			if ( 'EditorialOrbit' === $entry[0] ) {
				$top[ (string) $entry[2] ] = $position;
			}
		}

		return $top;
	}

	/**
	 * Every M1 module on, administrator: the R48 order with Settings last, below WordPress's own
	 * menu items (R1002).
	 *
	 * @covers TC-CORE-006
	 */
	public function test_admin_sees_the_full_menu_in_order(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		list( , $menu ) = $this->build( array( 'plan', 'workflows', 'plan_pro', 'library', 'analytics' ) );

		$items = $this->menu_items( $menu );
		$this->assertSame( array( 'eorb-home', 'eorb-plan', 'eorb-campaigns', 'eorb-library', 'eorb-reports', 'eorb-settings', 'eorb-task', 'eorb-welcome' ), array_keys( $items ) );
		$this->assertSame( array( 'eorb-home' ), array_keys( self::top_level() ) );
		$this->assertGreaterThan( 80, (float) self::top_level()['eorb-home'], 'Below WordPress\'s own items (Settings is 80).' );
	}

	/**
	 * The Reports switch controls the Reports item (R480).
	 *
	 * @covers TC-ANA-001j
	 */
	public function test_reports_follow_the_reports_switch(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		list( , $menu ) = $this->build( array( 'plan', 'workflows', 'plan_pro', 'library' ) );
		$this->assertArrayNotHasKey( 'eorb-reports', $this->menu_items( $menu ) );
	}

	/**
	 * Settings only for administrators; Reports only with `eorb_view_analytics`; Library
	 * needs `upload_files`.
	 *
	 * @covers TC-CORE-006
	 */
	public function test_items_follow_capabilities(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		list( $screens ) = $this->build( array( 'plan', 'workflows', 'library' ) );

		$slugs = array_map( static fn( $screen ): string => $screen->slug, $screens->menu_items_for_current_user() );
		$this->assertNotContains( 'eorb-settings', $slugs );
		$this->assertNotContains( 'eorb-library', $slugs );
		$this->assertContains( 'eorb-home', $slugs );
	}

	/**
	 * With every switchable module off, only Core's Settings is listed, the top-level page
	 * is Settings, and every listed or hidden page is a registered screen (no dead links).
	 * Home belongs to Plan (R87 made Plan switchable), so it leaves with it; see the open
	 * question on TC-CORE-006d.
	 *
	 * @covers TC-CORE-006d
	 */
	public function test_all_modules_off_leaves_settings_without_dead_links(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		list( $screens, $menu ) = $this->build( array() );

		$items = $this->menu_items( $menu );
		$this->assertSame( array( 'eorb-settings', 'eorb-welcome' ), array_keys( $items ) );
		$this->assertSame( array( 'eorb-settings' ), array_keys( self::top_level() ) );
		foreach ( array_keys( $items ) as $slug ) {
			$this->assertNotNull( $screens->get( $slug ), $slug );
			$this->assertContains( $slug, array_map( static fn( $screen ): string => $screen->slug, $screens->available() ), $slug );
		}
		$this->assertNull( $screens->get( 'eorb-calendar' ) );
	}

	/**
	 * Someone who can't open any screen gets no EditorialOrbit menu at all.
	 *
	 * @covers TC-CORE-006d
	 */
	public function test_no_menu_without_any_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		list( , $menu ) = $this->build( array( 'plan', 'workflows' ) );

		$this->assertSame( array(), $this->menu_items( $menu ) );
		$this->assertSame( array(), self::top_level() );
	}

	/**
	 * Hidden screens stay registered (so their URLs open) but leave the menu on `admin_head`.
	 *
	 * @covers TC-CORE-006d
	 */
	public function test_hidden_screens_are_registered_then_removed(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		list( , $menu ) = $this->build( array( 'plan' ) );
		// Only the menu's own admin_head step (WP_UnitTestCase restores the hooks).
		remove_all_actions( 'admin_head' );

		$this->assertArrayHasKey( 'eorb-task', $this->menu_items( $menu ) );
		do_action( 'admin_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the core hook the menu waits for.

		$left = array_column( (array) ( $GLOBALS['submenu']['eorb-home'] ?? array() ), 2 );
		$this->assertNotContains( 'eorb-task', $left );
		$this->assertNotContains( 'eorb-welcome', $left );
		$this->assertContains( 'eorb-plan', $left );
	}

	/**
	 * The mount node prints no heading of its own: the PageHeader is the page's only `h1`
	 * (R306). `hr.wp-header-end` marks where core puts notices, once.
	 *
	 * @covers TC-CORE-006d
	 */
	public function test_mount_node_has_no_second_heading(): void {
		[ $registry ] = $this->build( array( 'plan' ) );
		$screen       = $registry->get( 'eorb-plan' );
		$this->assertNotNull( $screen );

		ob_start();
		$registry->render( $screen, array( 'screen' => 'plan' ) );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<h1', $html );
		$this->assertSame( 1, substr_count( $html, 'wp-header-end' ) );
		$this->assertStringContainsString( 'id="eo-app"', $html );

		ob_start();
		$registry->render( $screen, array(), '<details><hr class="wp-header-end" /><div class="notice"></div></details>' );
		$this->assertSame( 1, substr_count( (string) ob_get_clean(), 'wp-header-end' ) );
	}
}
