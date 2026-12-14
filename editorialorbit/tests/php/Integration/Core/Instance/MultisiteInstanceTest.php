<?php
/**
 * On multisite, every site is its own instance with network defaults (EO-CORE-021, M2-T55).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use EditorialOrbit\Bootstrap\Activator;
use EditorialOrbit\Core\Instance\CloneGuard;
use EditorialOrbit\Core\Instance\InstanceBanner;
use EditorialOrbit\Core\Instance\InstanceCommand;
use EditorialOrbit\Core\Instance\InstanceIdentity;
use EditorialOrbit\Core\Instance\InstanceList;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Instance\JobGate;
use EditorialOrbit\Core\Instance\NetworkDefaults;
use EditorialOrbit\Plugin;
use WP_CLI;
use WP_UnitTestCase;

require_once dirname( __DIR__, 3 ) . '/Unit/Core/Cli/Fixtures/wp-cli.php';

/**
 * Runs only in the multisite suite (`WP_MULTISITE=1`).
 *
 * @group ms-required
 */
final class MultisiteInstanceTest extends WP_UnitTestCase {

	/**
	 * Each site's address: blog ID => URL (wp-env fixes `WP_HOME`, so `home` is filtered).
	 *
	 * @var array<int, string>
	 */
	private array $homes = array();

	/**
	 * Sites created by the test.
	 *
	 * @var list<int>
	 */
	private array $sites = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( EORB_FILE ) => time() ) );
		add_filter( 'option_home', array( $this, 'home' ), 999 );
		add_filter( 'option_siteurl', array( $this, 'home' ), 999 );
		add_filter( 'eorb_instance_environment', array( $this, 'environment' ) );
		$this->homes[ get_current_blog_id() ] = 'https://lumen.com';
		delete_option( InstanceService::OPTION );
		WP_CLI::$lines = array();
	}

	public function tear_down(): void {
		if ( is_multisite() ) {
			foreach ( $this->sites as $site_id ) {
				wp_delete_site( $site_id );
			}
			delete_site_option( 'active_sitewide_plugins' );
			delete_site_option( NetworkDefaults::OPTION );
		}
		parent::tear_down();
	}

	/**
	 * `option_home`: this site's address.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	public function home( $value ) {
		return $this->homes[ get_current_blog_id() ] ?? $value;
	}

	/**
	 * `eorb_instance_environment`: production on lumen hosts, staging on copies.
	 *
	 * @param mixed $environment Detected.
	 * @return mixed
	 */
	public function environment( $environment ) {
		$home = $this->homes[ get_current_blog_id() ] ?? '';

		return str_contains( $home, 'staging' ) ? 'staging' : ( '' === $home ? $environment : 'production' );
	}

	/**
	 * A new site with its own address.
	 *
	 * @param string $url Address.
	 */
	private function site( string $url ): int {
		$id                 = (int) self::factory()->blog->create();
		$this->sites[]      = $id;
		$this->homes[ $id ] = $url;

		switch_to_blog( $id );
		delete_option( InstanceService::OPTION );
		restore_current_blog();

		return $id;
	}

	/**
	 * The service.
	 */
	private function service(): InstanceService {
		return Plugin::instance()->container()->get( InstanceService::class );
	}

	/**
	 * A site's stored identity.
	 *
	 * @param int $site_id Site.
	 * @return array<string, mixed>
	 */
	private function stored( int $site_id ): array {
		switch_to_blog( $site_id );
		$stored = get_option( InstanceService::OPTION );
		restore_current_blog();
		$this->assertIsArray( $stored, 'site ' . $site_id );

		return $stored;
	}

	/**
	 * Run CloneGuard on a site.
	 *
	 * @param int $site_id Site.
	 */
	private function check( int $site_id ): bool {
		switch_to_blog( $site_id );
		$on = Plugin::instance()->container()->get( CloneGuard::class )->check();
		restore_current_blog();

		return $on;
	}

	/**
	 * Network activation gives every site its own identity; a new site gets one at creation.
	 *
	 * @covers TC-CORE-021
	 */
	public function test_every_site_has_its_own_identity(): void {
		$blog = $this->site( 'https://blog.lumen.com' );
		foreach ( array( get_current_blog_id(), $blog ) as $site_id ) {
			switch_to_blog( $site_id );
			delete_option( InstanceService::OPTION );
			restore_current_blog();
		}

		Activator::activate( true );
		$docs          = (int) self::factory()->blog->create();
		$this->sites[] = $docs;

		$main = $this->stored( get_current_blog_id() );
		$this->assertSame( 'https://lumen.com', $main['url'] );
		$this->assertSame( 'https://blog.lumen.com', $this->stored( $blog )['url'] );
		$ids = array( $main['install_id'], $this->stored( $blog )['install_id'], $this->stored( $docs )['install_id'] );
		$this->assertCount( 3, array_unique( $ids ) );
	}

	/**
	 * One site's domain changes: only that site enters safe mode; its jobs are held, the
	 * others' run; the banner shows only there.
	 *
	 * @covers TC-CORE-021b
	 */
	public function test_one_site_moving_pauses_only_that_site(): void {
		$blog = $this->site( 'https://blog.lumen.com' );
		$docs = $this->site( 'https://docs.lumen.com' );
		foreach ( array( get_current_blog_id(), $blog, $docs ) as $site_id ) {
			switch_to_blog( $site_id );
			$this->service()->ensure();
			restore_current_blog();
		}

		$this->homes[ $blog ] = 'http://lumen-blog.test';
		$this->assertFalse( $this->check( get_current_blog_id() ) );
		$this->assertTrue( $this->check( $blog ) );
		$this->assertFalse( $this->check( $docs ) );

		$gate = Plugin::instance()->container()->get( JobGate::class );
		switch_to_blog( $blog );
		$this->assertSame( JobGate::HOLD, $gate->decide( 'eorb_usage_index', 'editorialorbit-library' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
		$banner = ( new InstanceBanner( $this->service() ) )->state();
		restore_current_blog();
		$this->assertSame( 'paused', $banner['kind'] ?? null );

		switch_to_blog( $docs );
		$this->assertSame( JobGate::RUN, $gate->decide( 'eorb_usage_index', 'editorialorbit-library' ) );
		$this->assertNull( ( new InstanceBanner( $this->service() ) )->state() );
		restore_current_blog();
	}

	/**
	 * A whole network copied: each site enters safe mode on its own, and
	 * `mark-copy --network --staging` marks them all with their own new install IDs.
	 *
	 * @covers TC-CORE-021d
	 */
	public function test_a_copied_network_is_marked_in_one_command(): void {
		$sites = array( get_current_blog_id() );
		for ( $n = 1; $n <= 3; $n++ ) {
			$sites[] = $this->site( 'https://site' . $n . '.lumen.com' );
		}
		$before = array();
		foreach ( $sites as $site_id ) {
			switch_to_blog( $site_id );
			$before[ $site_id ] = $this->service()->ensure()['install_id'];
			restore_current_blog();
			$this->homes[ $site_id ] = str_replace( 'lumen.com', 'staging.lumen.com', $this->homes[ $site_id ] );
			$this->assertTrue( $this->check( $site_id ) );
		}

		Plugin::instance()->container()->get( InstanceCommand::class )->mark_copy(
			array(),
			array(
				'network' => true,
				'staging' => true,
			)
		);

		foreach ( $sites as $site_id ) {
			$stored = $this->stored( $site_id );
			$this->assertSame( 'copy', $stored['role'] );
			$this->assertSame( 'staging', $stored['environment'] );
			$this->assertNotSame( $before[ $site_id ], $stored['install_id'] );
		}
		$this->assertSame( 'success: Done on every site.', end( WP_CLI::$lines ) );
	}

	/**
	 * A whole network moved: `mark-moved --yes --network` moves every site, install IDs kept.
	 *
	 * @covers TC-CORE-021e
	 */
	public function test_a_moved_network_is_marked_in_one_command(): void {
		$sites  = array( get_current_blog_id(), $this->site( 'https://blog.lumen.com' ) );
		$before = array();
		foreach ( $sites as $site_id ) {
			switch_to_blog( $site_id );
			$before[ $site_id ] = $this->service()->ensure()['install_id'];
			restore_current_blog();
			$this->homes[ $site_id ] = str_replace( 'lumen.com', 'lumenhq.com', $this->homes[ $site_id ] );
			$this->check( $site_id );
		}

		Plugin::instance()->container()->get( InstanceCommand::class )->mark_moved(
			array(),
			array(
				'network' => true,
				'yes'     => true,
			)
		);

		foreach ( $sites as $site_id ) {
			$stored = $this->stored( $site_id );
			$this->assertStringContainsString( 'lumenhq.com', $stored['url'] );
			$this->assertSame( $before[ $site_id ], $stored['install_id'] );
			$this->assertFalse( $stored['safe_mode']['on'] );
		}
	}

	/**
	 * Network defaults: the environment for a site that sets none, and whether copies send
	 * email.
	 *
	 * @covers TC-CORE-021f
	 */
	public function test_network_defaults_apply_to_sites_without_their_own(): void {
		NetworkDefaults::update(
			array(
				'default_environment' => 'staging',
				'copies_send_email'   => true,
				'staging_domains'     => "preview.lumen.com\n*.preview.lumen.com",
			)
		);
		$this->assertSame( array( 'preview.lumen.com', '*.preview.lumen.com' ), NetworkDefaults::get()['staging_domains'] );
		$this->assertContains( 'preview.lumen.com', $this->service()->identity()->staging_patterns() );

		remove_filter( 'eorb_instance_environment', array( $this, 'environment' ) );
		// wp-env defines WP_ENVIRONMENT_TYPE, so the network default applies only where it isn't.
		$expected = defined( 'WP_ENVIRONMENT_TYPE' ) || false !== getenv( 'WP_ENVIRONMENT_TYPE' ) ? wp_get_environment_type() : 'staging';
		$this->assertSame( $expected, $this->service()->identity()->detect( 'https://lumen.com' ) );
		add_filter( 'eorb_instance_environment', array( $this, 'environment' ) );

		$this->service()->ensure();
		$this->homes[ get_current_blog_id() ] = 'https://staging.lumen.com';
		$this->assertTrue( $this->check( get_current_blog_id() ) );
		$this->service()->mark_copy( false, 'cli' );
		$this->assertTrue( $this->service()->emails_allowed() );
	}

	/**
	 * Network Admin › Settings › EditorialOrbit saves `eorb_network_defaults`; a site's own
	 * starting list wins on that site, the others use the network's; `EORB_STAGING_DOMAINS`
	 * adds to the network's staging addresses; a site administrator without
	 * `manage_network_options` neither sees nor saves the section. Integration level (R821).
	 *
	 * @covers TC-CORE-021c
	 */
	public function test_network_settings_section_saves_defaults_for_every_site(): void {
		$network_admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $network_admin );
		wp_set_current_user( $network_admin );
		$other = $this->site( 'https://news.lumen.com' );
		$own   = $this->site( 'https://shop.lumen.com' );

		// The section renders for the network admin.
		ob_start();
		do_action( 'wpmu_options' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="eorb_network_defaults[staging_domains]"', $html );
		$this->assertStringContainsString( 'name="eorb_network_defaults[instances]"', $html );

		// Save as Network Admin › Settings does.
		$this->post_section(
			array(
				'staging_domains'     => 'preview.lumen.com',
				'default_environment' => 'production',
				'copies_send_email'   => '1',
				'instances'           => "Lumen main | https://lumen.com | production\nLumen staging | https://staging.lumen.com | staging",
			)
		);
		$stored = get_site_option( NetworkDefaults::OPTION );
		$this->assertSame( array( 'preview.lumen.com' ), $stored['staging_domains'] );
		$this->assertSame( 'production', $stored['default_environment'] );
		$this->assertTrue( $stored['copies_send_email'] );
		$this->assertSame( array( 'Lumen main', 'Lumen staging' ), wp_list_pluck( $stored['instances'], 'name' ) );

		// One site has its own starting list; it wins there, the other site uses the network's.
		switch_to_blog( $own );
		update_option(
			'eorb_settings_general',
			array(
				'instances' => array(
					array(
						'name'        => 'Shop staging',
						'url'         => 'https://staging.shop.lumen.com',
						'environment' => 'staging',
					),
				),
			)
		);
		$this->assertSame( array( 'Shop staging' ), wp_list_pluck( $this->instance_list()->starting(), 'name' ) );
		restore_current_blog();

		switch_to_blog( $other );
		$this->assertSame( array( 'Lumen main', 'Lumen staging' ), wp_list_pluck( $this->instance_list()->starting(), 'name' ) );
		restore_current_blog();

		// EORB_STAGING_DOMAINS adds to the network's staging addresses.
		$identity = new InstanceIdentity( static fn( string $name ) => InstanceIdentity::STAGING_CONSTANT === $name ? 'qa.lumen.com' : null );
		$patterns = $identity->staging_patterns();
		$this->assertContains( 'preview.lumen.com', $patterns );
		$this->assertContains( 'qa.lumen.com', $patterns );

		// A site administrator without manage_network_options: no section, and a save changes nothing.
		$site_admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $site_admin );
		$this->assertFalse( current_user_can( 'manage_network_options' ) );
		ob_start();
		do_action( 'wpmu_options' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertStringNotContainsString( 'eorb_network_defaults', (string) ob_get_clean() );
		$this->post_section( array( 'staging_domains' => 'evil.example.com' ) );
		$this->assertSame( array( 'preview.lumen.com' ), get_site_option( NetworkDefaults::OPTION )['staging_domains'] );
	}

	/**
	 * Stage 1 has no view across instances: no Network Admin page and no REST route lists the
	 * network's instances (that dashboard is EditorialOrbit Cloud, R59d). Integration level (R821).
	 *
	 * @covers TC-CORE-021g
	 */
	public function test_there_is_no_cross_site_instances_view(): void {
		$network_admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $network_admin );
		wp_set_current_user( $network_admin );

		// Network Admin menus: nothing of ours but the Settings section.
		set_current_screen( 'dashboard-network' );
		do_action( 'network_admin_menu', '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		global $menu, $submenu;
		$slugs = array();
		foreach ( (array) $menu as $item ) {
			$slugs[] = (string) ( $item[2] ?? '' );
		}
		foreach ( (array) $submenu as $items ) {
			foreach ( (array) $items as $item ) {
				$slugs[] = (string) ( $item[2] ?? '' );
			}
		}
		foreach ( $slugs as $slug ) {
			$this->assertStringNotContainsString( 'eorb', $slug, 'No EditorialOrbit Network Admin page.' );
			$this->assertStringNotContainsString( 'instance', strtolower( $slug ) );
		}
		set_current_screen( 'front' );

		// The REST index: instance routes are this site's (and the person's own list) only.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		$routes                    = array_keys( rest_get_server()->get_routes( 'editorialorbit/v1' ) );
		$found                     = array_values( array_filter( $routes, static fn( string $route ): bool => 1 === preg_match( '/instance|network/i', $route ) ) );
		foreach ( $found as $route ) {
			$this->assertMatchesRegularExpression( '#^/editorialorbit/v1/(instance|me/instances)(/|$)#', $route, 'Only this site and the person\'s own list.' );
		}
		$this->assertNotContains( '/editorialorbit/v1/network/instances', $routes );
		$this->assertNotContains( '/editorialorbit/v1/instances', $routes );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
	}

	/**
	 * Post the Network Settings section as the form does and fire its save hook.
	 *
	 * @param array<string, string> $values Field values.
	 */
	private function post_section( array $values ): void {
		$_POST['_eorb_network_nonce']   = wp_create_nonce( 'eorb_network_defaults' );
		$_POST['eorb_network_defaults'] = wp_slash( $values );
		do_action( 'update_wpmu_options' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		unset( $_POST['_eorb_network_nonce'], $_POST['eorb_network_defaults'] );
	}

	/**
	 * A fresh instance list for the current site.
	 */
	private function instance_list(): InstanceList {
		return Plugin::instance()->container()->get( InstanceList::class );
	}
}
