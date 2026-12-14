<?php
/**
 * Connected-site mode and the upgrade from the old plugins (M7-T08, M7-T09).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the tests fire WordPress's and plugins' own hooks and set core globals.

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Modules\ConnectedSite\ConnectedSiteServiceProvider;
use EditorialOrbit\Modules\ConnectedSite\LegacyPlugins;
use EditorialOrbit\Modules\ConnectedSite\MainSiteScreen;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;

/**
 * A connected site runs no editorial modules and shows one screen; the old Pro and Connector
 * plugins are turned off with their data kept.
 *
 * @covers \EditorialOrbit\Modules\ConnectedSite\ConnectedSiteServiceProvider
 * @covers \EditorialOrbit\Modules\ConnectedSite\LegacyPlugins
 * @covers \EditorialOrbit\Modules\ConnectedSite\SiteMode
 */
final class ConnectedSiteTest extends IntegrationTestCase {

	public function tear_down(): void {
		delete_option( SiteMode::OPTION );
		delete_option( LegacyPlugins::NOTICE_OPTION );
		update_option( 'active_plugins', array() );
		parent::tear_down();
	}

	/**
	 * Connected: every module is off and the menu holds EditorialOrbit › Main site only.
	 *
	 * @covers TC-HUB-007
	 */
	public function test_a_connected_site_has_one_screen_and_no_modules(): void {
		delete_option( SiteMode::OPTION );
		$this->assertSame( SiteMode::MAIN, SiteMode::get(), 'A site is the main site until someone chooses.' );
		$this->assertFalse( SiteMode::chosen() );
		$this->assertFalse( SiteMode::set( 'hub' ) );

		$this->assertTrue( SiteMode::set( SiteMode::CONNECTED ) );
		$registry = ModuleRegistry::with_built_ins();
		$loader   = new ModuleLoader( new Container(), $registry, new DependencyResolver( $registry ) );
		$this->assertSame( $registry->keys(), $loader->forced_off() );

		global $menu, $submenu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh admin menu.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh admin menu.
		wp_set_current_user( $this->admin );
		set_current_screen( 'dashboard' );
		( new MainSiteScreen() )->register();
		$this->assertSame( array( SiteMode::PAGE ), array_column( $submenu[ SiteMode::PAGE ] ?? array(), 2 ) );
		$this->assertStringContainsString( 'page=eorb-main-site', SiteMode::page_url() );

		ob_start();
		( new MainSiteScreen() )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Connection code', $html );
		$this->assertStringNotContainsString( 'Pairing code', $html );
	}

	/**
	 * A connected site edits its own Related posts and Updated date settings (R946): Settings
	 * under Main site shows only General, whose only cards are those two; every other settings
	 * key stays locked.
	 *
	 * @covers TC-SET-001m
	 */
	public function test_a_connected_site_edits_only_related_posts_and_updated_date(): void {
		SiteMode::set( SiteMode::CONNECTED );
		$container = \EditorialOrbit\Plugin::instance()->container();

		$saved = $this->as_user( $this->admin, 'PUT', '/settings/articles', array( 'values' => array( 'related_auto' => true ) ) );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->assertTrue( $saved->get_data()['values']['related_auto'] );
		$this->assertSame( 200, $this->as_user( $this->admin, 'GET', '/settings/articles' )->get_status() );

		foreach ( array( 'general', 'fields', 'modules' ) as $tab ) {
			$refused = $this->as_user( $this->admin, 'PUT', '/settings/' . $tab, array( 'values' => array() ) );
			$this->assertSame( 403, $refused->get_status(), $tab );
			$this->assertSame( 'eorb_connected_site', $refused->get_data()['code'], $tab );
		}

		$boot = $container->get( \EditorialOrbit\Core\Settings\SettingsRegistry::class )->boot_data( $this->admin );
		$this->assertTrue( $boot['connected'] );
		$this->assertSame( array( 'general' ), array_merge( ...array_map( static fn( array $group ): array => array_column( $group['tabs'], 'key' ), $boot['groups'] ) ) );

		global $menu, $submenu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh admin menu.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh admin menu.
		wp_set_current_user( $this->admin );
		set_current_screen( 'dashboard' );
		( new MainSiteScreen() )->register();
		$screens = $container->get( \EditorialOrbit\Core\Admin\ScreenRegistry::class );
		if ( null === $screens->get( 'eorb-settings' ) ) {
			// AdminServiceProvider adds the screens on admin_menu, which this test doesn't run.
			$screens->add( new \EditorialOrbit\Core\Admin\Screen( 'eorb-settings', 'Settings', \EditorialOrbit\Core\Settings\SettingsRegistry::OPEN_CAPABILITY, null, 'settings', 60 ) );
		}
		$container->get( \EditorialOrbit\Core\Admin\Menu::class )->add_connected_settings();
		$this->assertSame( array( SiteMode::PAGE, 'eorb-settings' ), array_column( $submenu[ SiteMode::PAGE ] ?? array(), 2 ) );

		// No "+ New" there: a connected site creates nothing (its Plan data would 404).
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$_GET['page'] = 'eorb-settings';
		$bar          = new \WP_Admin_Bar();
		( new \EditorialOrbit\Core\Admin\NewButtonItem( $container->get( \EditorialOrbit\Core\Admin\Menu::class ), $container->get( \EditorialOrbit\Core\Admin\AssetLoader::class ) ) )->add_node( $bar );
		$this->assertNull( $bar->get_node( \EditorialOrbit\Core\Admin\NewButtonItem::NODE_ID ) );
		unset( $_GET['page'] );

		// The main site keeps every key.
		SiteMode::set( SiteMode::MAIN );
		$this->assertSame( 200, $this->as_user( $this->admin, 'GET', '/settings/general' )->get_status() );
	}

	/**
	 * Unpaired, nothing leaves the site; only health and the connection route answer.
	 *
	 * @covers TC-HUB-007b
	 */
	public function test_unpaired_the_site_makes_no_external_requests(): void {
		wp_set_current_user( $this->admin );
		$this->connector->webhooks->check_versions();
		$this->go_to( home_url( '/' ) );
		do_action( 'init' );
		$this->connector->webhooks->structure_touched( 'categories' );
		$this->assertNull( $this->connector->webhooks->emit( 'post.updated', array() ) );
		wp_set_current_user( 0 );

		$this->assertSame( array(), $this->http, 'No request left the site.' );

		$structure = $this->signed( 'GET', '/connector/structure' );
		$this->assertSame( 401, $structure->get_status() );
		$this->assertSame( 'eorb_connector_unpaired', $structure->get_data()['code'] );
		$this->assertSame( 200, $this->dispatch( 'GET', '/editorialorbit/v1/connector/health', array(), '', array() )->get_status() );
	}

	/**
	 * Deactivating a connected site tells the main site; a main site sends nothing.
	 *
	 * @covers TC-HUB-007d
	 */
	public function test_deactivating_a_connected_site_tells_the_main_site(): void {
		$this->pair();
		$this->http = array();
		delete_option( SiteMode::OPTION );

		ConnectedSiteServiceProvider::on_deactivate();
		$this->assertSame( array(), $this->http, 'A main site sends nothing.' );

		SiteMode::set( SiteMode::CONNECTED );
		ConnectedSiteServiceProvider::on_deactivate();
		$this->assertNotSame( array(), $this->http, 'The main site was told.' );
		$this->assertTrue( $this->connector->settings->is_paired(), 'The pairing stays.' );
	}

	/**
	 * The old plugins are turned off with one notice each; a Connector-only site is connected.
	 *
	 * @covers TC-HUB-007j
	 */
	public function test_old_plugins_are_turned_off_and_the_data_kept(): void {
		delete_option( SiteMode::OPTION );
		update_option( 'active_plugins', array( 'editorialorbit/editorialorbit.php', LegacyPlugins::CONNECTOR ) );
		update_option( 'eorb_settings_sites', array( 'kept' => true ) );

		$done = LegacyPlugins::migrate();

		$this->assertSame( array( LegacyPlugins::CONNECTOR ), array_keys( $done ) );
		$this->assertSame( array( 'editorialorbit/editorialorbit.php' ), array_values( (array) get_option( 'active_plugins' ) ) );
		$this->assertSame( SiteMode::CONNECTED, SiteMode::get() );
		$this->assertSame( array( 'kept' => true ), get_option( 'eorb_settings_sites' ) );
		$this->assertSame( array( 'EditorialOrbit Connector' ), get_option( LegacyPlugins::NOTICE_OPTION ) );

		if ( is_multisite() ) {
			grant_super_admin( $this->admin ); // Only super admins manage plugins on a network.
		}
		wp_set_current_user( $this->admin );
		ob_start();
		LegacyPlugins::notice();
		$this->assertStringContainsString( 'EditorialOrbit now includes everything; you can delete EditorialOrbit Connector.', (string) ob_get_clean() );

		$this->assertSame( array(), LegacyPlugins::migrate(), 'A second run has nothing to do.' );
	}

	/**
	 * A site that ran Pro stays the main site; a mode already chosen isn't changed.
	 *
	 * @covers TC-HUB-007j
	 */
	public function test_a_pro_site_stays_the_main_site(): void {
		delete_option( SiteMode::OPTION );
		update_option( 'active_plugins', array( 'editorialorbit/editorialorbit.php', LegacyPlugins::PRO, LegacyPlugins::CONNECTOR ) );

		$done = LegacyPlugins::migrate();

		$this->assertSame( array( LegacyPlugins::PRO, LegacyPlugins::CONNECTOR ), array_keys( $done ) );
		$this->assertSame( SiteMode::MAIN, SiteMode::get() );
		$this->assertTrue( SiteMode::chosen() );
	}

	/**
	 * Deleting the old Connector afterwards keeps the pairing: its uninstaller sees Pro active.
	 *
	 * @covers TC-HUB-007k
	 */
	public function test_deleting_the_old_connector_keeps_the_connection(): void {
		update_option( 'active_plugins', array( 'editorialorbit/editorialorbit.php' ) );

		LegacyPlugins::guard_uninstall( 'akismet/akismet.php' );
		$this->assertNotContains( LegacyPlugins::PRO, (array) get_option( 'active_plugins' ) );

		LegacyPlugins::guard_uninstall( LegacyPlugins::CONNECTOR );
		$this->assertContains( LegacyPlugins::PRO, (array) get_option( 'active_plugins' ) );
	}
}
