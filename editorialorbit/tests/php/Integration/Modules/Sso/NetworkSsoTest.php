<?php
/**
 * One sign-in provider for the whole network (EO-SSO-017, R55b, M6-T37).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Modules\Sso\Admin\SsoAdmin;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Identity\Attributes;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Login\LoginScreen;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\Network\NetworkAdminPage;
use EditorialOrbit\Modules\Sso\Schema\SsoSchema;
use EditorialOrbit\Modules\Sso\SsoSettings;

/**
 * Runs only in the multisite suite (`WP_MULTISITE=1`). Site 2 uses the network's provider;
 * site 3 its own.
 *
 * @group ms-required
 */
final class NetworkSsoTest extends SsoTestCase {

	/**
	 * Sites made by the test.
	 *
	 * @var array<string, int>
	 */
	private array $sites = array();

	/**
	 * The super admin.
	 *
	 * @var int
	 */
	private int $super = 0;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->module_on();
		update_network_option( null, 'eorb_sso_network_db_version', SsoSchema::VERSION );
		delete_site_option( SsoSettings::NETWORK_OPTION );
		$this->super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $this->super );

		// Module test classes that ran earlier (Sites, Images, …) leave their providers listed while
		// ContainerReset drops their bindings; bind them again so activate_site() below can run
		// each provider's activate(). Single sign-on's own provider is already bound by the parent.
		foreach ( \EditorialOrbit\Plugin::instance()->providers() as $provider ) {
			if ( str_starts_with( $provider::class, 'EditorialOrbit\\Modules\\' ) && ! $provider instanceof \EditorialOrbit\Modules\Sso\SsoServiceProvider ) {
				$provider->register( $this->container() );
			}
		}

		foreach ( array( 'two', 'three' ) as $name ) {
			$id                   = (int) self::factory()->blog->create( array( 'path' => '/' . $name . '/' ) );
			$this->sites[ $name ] = $id;
			switch_to_blog( $id );
			\EditorialOrbit\Bootstrap\Activator::activate_site();
			( new SsoSchema() )->install();
			( new RoleInstaller( new Capabilities() ) )->install();
			restore_current_blog();
		}
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		if ( is_multisite() ) {
			revoke_super_admin( $this->super );
			delete_site_option( SsoSettings::NETWORK_OPTION );
		}
		parent::tear_down();
	}

	/**
	 * A network connection, tested (and active unless told otherwise).
	 *
	 * @param string $status Status.
	 */
	private function network_connection( string $status = 'active' ): int {
		return ( new ConnectionRepository( true ) )->insert(
			array(
				'slug'            => 'keycloak-saml',
				'name'            => 'Lumen Keycloak',
				'protocol'        => 'saml',
				'preset'          => 'generic_saml',
				'status'          => $status,
				'allowed_domains' => array( 'lumen.com' ),
				'jit_enabled'     => 1,
				'default_role'    => 'author',
				'attribute_map'   => array(
					'email'  => 'email',
					'groups' => 'groups',
				),
				'group_rules'     => array(
					array(
						'group' => 'lumen-content-approvers',
						'role'  => 'editor',
						'teams' => array(),
					),
				),
			)
		);
	}

	/**
	 * An administrator of one site.
	 *
	 * @param int $site_id Site.
	 */
	private function site_admin( int $site_id ): int {
		$user = self::factory()->user->create();
		add_user_to_blog( $site_id, $user, 'administrator' );

		return $user;
	}

	/**
	 * Activity actions on a site.
	 *
	 * @param int    $site_id Site.
	 * @param string $action  Action.
	 * @return array<int, array<string, mixed>>
	 */
	private function activity( int $site_id, string $action ): array {
		global $wpdb;
		switch_to_blog( $site_id );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}eorb_activity WHERE action = %s", $action ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test assertion.
		restore_current_blog();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A fresh resolver for the current site.
	 */
	private function resolver(): ConnectionResolver {
		return new ConnectionResolver( new ConnectionRepository(), new ConnectionRepository( true ), new SsoSettings() );
	}

	/**
	 * The super admin adds a connection through the network routes: stored once, in the main
	 * site's table with `scope = network`, and never listed as a site's own.
	 *
	 * @covers TC-SSO-017
	 */
	public function test_network_connection_stored_once(): void {
		wp_set_current_user( $this->super );
		$created = $this->call(
			'POST',
			'/network/sso/connections',
			array(
				'name'     => 'Lumen Keycloak',
				'protocol' => 'saml',
				'preset'   => 'generic_saml',
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$this->assertSame( 'network', $created->get_data()['scope'] );

		global $wpdb;
		$scope = $wpdb->get_var( $wpdb->prepare( "SELECT scope FROM {$wpdb->base_prefix}eorb_sso_connections WHERE id = %d", $created->get_data()['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( 'network', $scope );

		$this->assertCount( 1, $this->call( 'GET', '/network/sso/connections' )->get_data() );
		$this->assertCount( 0, $this->call( 'GET', '/sso/connections' )->get_data(), 'Not one of the main site\'s own.' );

		switch_to_blog( $this->sites['two'] );
		$this->assertCount( 1, $this->call( 'GET', '/network/sso/connections' )->get_data(), 'The same row from any site.' );
		restore_current_blog();
	}

	/**
	 * Site 2 has no provider of its own: the network's button, accounts made on site 2 with
	 * the network's rules, and "Using the network's sign-in provider".
	 *
	 * @covers TC-SSO-017b
	 */
	public function test_site_uses_the_network_provider(): void {
		$id = $this->network_connection();

		switch_to_blog( $this->sites['two'] );
		$resolver = $this->resolver();
		$this->assertTrue( $resolver->uses_network() );
		$this->assertSame( array( 'network' ), array_map( static fn( $c ): string => $c->scope(), $resolver->active() ) );

		$this->container()->singleton( ConnectionResolver::class, fn(): ConnectionResolver => $this->resolver() );
		wp_set_current_user( $this->site_admin( $this->sites['two'] ) );
		$context = SsoAdmin::context()['network'];
		$this->assertTrue( $context['usesNetwork'] );
		$this->assertSame( 'Lumen Keycloak', $context['networkConnection']['name'] );
		wp_set_current_user( 0 );

		ob_start();
		$this->container()->get( LoginScreen::class )->buttons();
		$this->assertStringContainsString( 'Lumen Keycloak', (string) ob_get_clean() );

		$connection = ( new ConnectionRepository( true ) )->find( $id );
		$this->assertNotNull( $connection );
		try {
			$this->container()->get( SignInFinisher::class )->complete(
				$connection,
				new Attributes(
					array(
						'external_id'    => 'kc-priya',
						'email'          => 'priya@lumen.com',
						'email_verified' => true,
						'groups'         => array( 'lumen-content-approvers' ),
					)
				),
				array()
			);
			$this->fail( 'The finisher must end with a response.' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
		$priya = get_user_by( 'email', 'priya@lumen.com' );
		$this->assertNotFalse( $priya );
		$this->assertTrue( is_user_member_of_blog( $priya->ID, $this->sites['two'] ) );
		$this->assertSame( array( 'editor' ), array_values( ( new \WP_User( $priya->ID, '', $this->sites['two'] ) )->roles ), 'The network\'s group rule.' );
		$this->assertSame( $priya->ID, ( new IdentityLinkRepository() )->find_user( $connection->link_id(), 'kc-priya' )['local_id'] ?? 0, 'Linked on site 2.' );
		restore_current_blog();

		$this->assertNull( ( new IdentityLinkRepository() )->find_user( $connection->link_id(), 'kc-priya' ), 'Links stay per site.' );
	}

	/**
	 * A network connection is one app at the provider: every site sends the main site's
	 * entity ID and its own Assertion Consumer Service address; a site's own connection keeps
	 * its own entity ID.
	 *
	 * @covers TC-SSO-017
	 * @covers TC-SSO-017b
	 */
	public function test_network_entity_id_is_the_main_sites(): void {
		$network = ( new ConnectionRepository( true ) )->find( $this->network_connection() );
		$this->assertNotNull( $network );
		$main_entity = get_home_url( get_main_site_id(), '/eorb-sso/' . $network->slug() );
		$this->assertSame( $main_entity, Endpoints::entity_id( $network ) );

		switch_to_blog( $this->sites['two'] );
		$this->assertSame( $main_entity, Endpoints::entity_id( $network ), 'Same entity ID on site 2.' );
		$this->assertStringStartsWith( home_url( '/' ), Endpoints::acs_url( $network ), 'Site 2\'s own ACS.' );
		$this->assertNotSame( $main_entity, home_url( '/eorb-sso/' . $network->slug() ) );
		$own = ( new ConnectionRepository() )->find( $this->connection_on_this_site() );
		$this->assertNotNull( $own );
		$this->assertSame( home_url( '/eorb-sso/' . $own->slug() ), Endpoints::entity_id( $own ) );
		restore_current_blog();
	}

	/**
	 * A site connection on the current site.
	 */
	private function connection_on_this_site(): int {
		return ( new ConnectionRepository() )->insert(
			array(
				'slug'     => 'site-own',
				'name'     => 'Site own',
				'protocol' => 'saml',
				'preset'   => 'generic_saml',
				'status'   => 'tested',
			)
		);
	}

	/**
	 * Site 3 uses its own provider, then switches back: logged on site 3 and the main site.
	 *
	 * @covers TC-SSO-017c
	 */
	public function test_site_uses_its_own_provider_and_switches_back(): void {
		$this->network_connection();
		$three = $this->sites['three'];
		switch_to_blog( $three );
		$own = $this->connection(
			array(
				'slug'     => 'keycloak-oidc',
				'name'     => 'Site three OIDC',
				'protocol' => 'oidc',
			)
		);
		wp_set_current_user( $this->site_admin( $three ) );

		$response = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'network_mode' => 'own' ) ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$resolver = $this->resolver();
		$this->assertFalse( $resolver->uses_network() );
		$this->assertSame( array( $own ), array_map( static fn( $c ): int => $c->id(), $resolver->active() ) );

		$response = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'network_mode' => 'inherit' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $this->resolver()->uses_network() );
		restore_current_blog();

		$on_site = $this->activity( $three, 'sso.network_connection_changed' );
		$on_main = $this->activity( get_main_site_id(), 'sso.network_connection_changed' );
		$this->assertCount( 2, $on_site, 'Both switches on site 3.' );
		$this->assertCount( 2, $on_main, 'And on the main site.' );
		$this->assertStringContainsString( 'site_uses_network', (string) end( $on_main )['meta'] );
	}

	/**
	 * "Sites can't use their own provider": `own` is refused with 403 and the screen says so.
	 *
	 * @covers TC-SSO-017d
	 */
	public function test_network_forbids_own_provider(): void {
		wp_set_current_user( $this->super );
		$response = $this->call( 'PUT', '/network/sso/settings', array( 'allow_site_override' => false ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( SsoSettings::network()['allow_site_override'] );

		switch_to_blog( $this->sites['three'] );
		wp_set_current_user( $this->site_admin( $this->sites['three'] ) );
		$this->assertFalse( SsoAdmin::context()['network']['allowSiteOverride'] );
		$response = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'network_mode' => 'own' ) ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_sso_network_locked', $response->get_data()['code'] );
		restore_current_blog();
	}

	/**
	 * Require SSO stays per site and needs that site's own emergency admin.
	 *
	 * @covers TC-SSO-017e
	 */
	public function test_require_sso_needs_the_sites_emergency_admin(): void {
		$this->network_connection();
		$two = $this->sites['two'];
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $this->super ) );

		switch_to_blog( $two );
		$this->container()->singleton( ConnectionResolver::class, fn(): ConnectionResolver => $this->resolver() );
		$admin = $this->site_admin( $two );
		wp_set_current_user( $admin );
		$response = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'require_sso' => true ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_sso_require_blocked', $response->get_data()['code'] );
		$this->assertSame( 'no_emergency_admin', $response->get_data()['data']['reason'] );

		$this->assertSame( 200, $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'emergency_admin_id' => $admin ) ) )->get_status() );
		$response = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'require_sso' => true ) ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		delete_option( SsoSettings::OPTION );
		delete_option( 'eorb_settings_auth' );
		restore_current_blog();

		$this->assertFalse( ( new SsoSettings() )->require_sso_stored(), 'The main site is unchanged.' );
	}

	/**
	 * Site admins can't reach the network routes.
	 *
	 * @covers TC-SSO-017f
	 */
	public function test_network_routes_need_manage_network_options(): void {
		wp_set_current_user( $this->site_admin( $this->sites['two'] ) );
		switch_to_blog( $this->sites['two'] );
		$this->assertSame( 403, $this->call( 'POST', '/network/sso/connections', array( 'name' => 'x' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'PUT', '/network/sso/settings', array( 'allow_site_override' => false ) )->get_status() );
		restore_current_blog();
	}

	/**
	 * A change to the network connection is logged on the main site and on every site that
	 * uses it, not on a site with its own provider.
	 *
	 * @covers TC-SSO-017g
	 */
	public function test_change_logged_on_every_affected_site(): void {
		$id = $this->network_connection();
		switch_to_blog( $this->sites['three'] );
		update_option( SsoSettings::OPTION, array( 'network_mode' => 'own' ) );
		restore_current_blog();

		wp_set_current_user( $this->super );
		$response = $this->call( 'PATCH', '/network/sso/connections/' . $id, array( 'name' => 'Lumen sign-in' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->assertCount( 1, $this->activity( get_main_site_id(), 'sso.network_connection_changed' ) );
		$this->assertCount( 1, $this->activity( $this->sites['two'], 'sso.network_connection_changed' ) );
		$this->assertCount( 0, $this->activity( $this->sites['three'], 'sso.network_connection_changed' ) );
	}

	/**
	 * Network Admin › EditorialOrbit › Single sign-on: for super admins only, with the site
	 * screen's context marked as the network's.
	 *
	 * @covers TC-SSO-017
	 */
	public function test_network_admin_page(): void {
		global $menu, $submenu, $_wp_submenu_nopriv, $_registered_pages;
		$menu               = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin menu under test.
		$submenu            = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin menu under test.
		$_wp_submenu_nopriv = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin menu under test.
		$_registered_pages  = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin menu under test.
		$this->assertNotFalse( has_action( 'network_admin_menu', array( NetworkAdminPage::class, 'menu' ) ) );

		wp_set_current_user( $this->super );
		NetworkAdminPage::menu();
		$this->assertContains( NetworkAdminPage::SLUG, array_column( $menu, 2 ) );
		$this->assertSame( array( 'manage_network_options' ), array_values( array_unique( array_column( $menu, 1 ) ) ) );
		$this->assertFalse( user_can( $this->site_admin( $this->sites['two'] ), 'manage_network_options' ), 'Site admins can\'t open it.' );
		$this->assertSame( 'Single sign-on', $submenu[ NetworkAdminPage::SLUG ][0][0] );

		ob_start();
		NetworkAdminPage::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="eo-app"', $html );
		$this->assertStringContainsString( 'network-sso', $html );

		$context = NetworkAdminPage::context();
		$this->assertTrue( $context['networkAdmin'] );
		$this->assertTrue( $context['network']['allowSiteOverride'] );
		$this->assertArrayNotHasKey( 'client_secret', $context );
	}
}
