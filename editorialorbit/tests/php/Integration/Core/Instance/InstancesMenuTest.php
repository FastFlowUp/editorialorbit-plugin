<?php
/**
 * Instances in the account menu (M5-T42, EO-CORE-020) and its single sign-in links (M6-T38,
 * EO-SSO-018).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Instance\InstanceList;
use EditorialOrbit\Core\Instance\InstancesMenu;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use EditorialOrbit\Modules\Sso\Login\LoginScreen;
use EditorialOrbit\Plugin;
use ReflectionClass;
use WP_Admin_Bar;
use WP_Session_Tokens;

/**
 * `GET|PUT /me/instances`, the admin-bar group and the `eorb_instance_link` filter. The site
 * is the original Lumen at `https://lumen.com` (InstanceTestCase).
 */
final class InstancesMenuTest extends InstanceTestCase {

	/**
	 * `editor1`.
	 *
	 * @var int
	 */
	private int $editor = 0;

	public function set_up(): void {
		parent::set_up();
		$this->editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'wpt_ins_editor1',
				'display_name' => 'Maya Chen',
			)
		);
		set_current_screen( 'dashboard' );
	}

	public function tear_down(): void {
		remove_all_filters( 'eorb_instance_link' );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ], $_GET['page'] );
		$this->settings()->save( GeneralTab::KEY, array( 'instances' => array() ), 0 );
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset between tests.
		parent::tear_down();
	}

	/**
	 * Every EditorialOrbit user gets the four lists; others are refused.
	 *
	 * @covers TC-CORE-020i
	 */
	public function test_route_answers_editorial_users_only(): void {
		$this->assertSame( 401, $this->call( 'GET', '/me/instances' )->get_status(), 'Anonymous.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/me/instances' )->get_status(), 'Subscriber.' );

		wp_set_current_user( $this->editor );
		$response = $this->call( 'GET', '/me/instances' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'current', 'network', 'more', 'saved', 'starting' ), array_keys( $data ) );
		$this->assertSame( 'https://lumen.com', $data['current']['url'] );
		$this->assertSame( 'lumen.com', $data['current']['host'] );
		$this->assertSame( 'production', $data['current']['environment'] );
		$this->assertSame( array(), $data['network'] );
		$this->assertSame( array(), $data['saved'] );
	}

	/**
	 * Adding saves to user meta; bad addresses and names are refused; local hosts may use
	 * http; nothing is fetched from any address.
	 *
	 * @covers TC-CORE-020b
	 */
	public function test_adding_validates_and_fetches_nothing(): void {
		wp_set_current_user( $this->editor );
		$this->sent = array();

		$ok = $this->call( 'PUT', '/me/instances', array( 'saved' => array( $this->row( 'Northwind', 'https://northwind.co' ) ) ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 'https://northwind.co', get_user_meta( $this->editor, InstanceList::META, true )[0]['url'] );
		$this->assertSame( 'https://northwind.co/wp-admin/admin.php?page=eorb-home', $ok->get_data()['saved'][0]['href'] );

		foreach ( array( 'http://northwind.co', 'javascript:alert(1)', 'https://user:secret@northwind.co', 'northwind' ) as $bad ) {
			$response = $this->call( 'PUT', '/me/instances', array( 'saved' => array( $this->row( 'Bad', $bad ) ) ) );
			$this->assertSame( 400, $response->get_status(), $bad );
			$this->assertSame( 'eorb_invalid_instance_url', $response->as_error()->get_error_code(), $bad );
			$this->assertSame( 'Enter a full address starting with https://', $response->as_error()->get_error_message(), $bad );
			$this->assertSame( 0, $response->as_error()->get_error_data()['index'] );
		}
		$short = $this->call( 'PUT', '/me/instances', array( 'saved' => array( $this->row( 'N', 'https://northwind.co' ) ) ) );
		$this->assertSame( 'eorb_invalid_instance_name', $short->as_error()->get_error_code() );
		$this->assertCount( 1, get_user_meta( $this->editor, InstanceList::META, true ), 'Nothing saved by a refused request.' );

		$local = $this->call(
			'PUT',
			'/me/instances',
			array(
				'saved' => array(
					$this->row( 'Shop', 'http://shop.lumen.local', 'local' ),
					$this->row( 'Dev', 'http://localhost:8890', 'development' ),
					$this->row( 'Blog', 'http://blog.lumen.test', 'staging' ),
				),
			)
		);
		$this->assertSame( 200, $local->get_status() );
		$this->assertSame( array( 'shop.lumen.local', 'localhost:8890', 'blog.lumen.test' ), wp_list_pluck( $local->get_data()['saved'], 'host' ) );
		$this->assertSame( array( 'local', 'development', 'staging' ), wp_list_pluck( $local->get_data()['saved'], 'environment' ) );
		$this->assertSame( array(), $this->sent, 'No request to any address.' );
	}

	/**
	 * At most 20.
	 *
	 * @covers TC-CORE-020c
	 */
	public function test_at_most_twenty(): void {
		wp_set_current_user( $this->editor );
		$twenty = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$twenty[] = $this->row( 'Site ' . $i, 'https://site' . $i . '.example.com' );
		}
		$this->assertSame( 200, $this->call( 'PUT', '/me/instances', array( 'saved' => $twenty ) )->get_status() );

		$twenty[] = $this->row( 'Site 21', 'https://site21.example.com' );
		$response = $this->call( 'PUT', '/me/instances', array( 'saved' => $twenty ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_too_many_instances', $response->as_error()->get_error_code() );
		$this->assertCount( 20, get_user_meta( $this->editor, InstanceList::META, true ) );
	}

	/**
	 * The starting list can't be removed by a person, and each person's list is their own.
	 *
	 * @covers TC-CORE-020g
	 */
	public function test_starting_list_stays_and_lists_are_personal(): void {
		$this->settings()->save( GeneralTab::KEY, array( 'instances' => array( $this->row( 'Lumen EMEA', 'https://emea.lumen.com' ) ) ), 0 );

		wp_set_current_user( $this->editor );
		$saved = $this->call(
			'PUT',
			'/me/instances',
			array(
				'saved' => array(
					$this->row( 'Lumen staging', 'https://staging.lumen.com', 'staging', 1 ),
					$this->row( 'Northwind', 'https://northwind.co', 'production', 0 ),
					$this->row( 'Lumen EMEA again', 'https://EMEA.lumen.com/' ),
					$this->row( 'This site', 'https://www.lumen.com' ),
				),
			)
		)->get_data();
		$this->assertSame( array( 'Northwind', 'Lumen staging' ), wp_list_pluck( $saved['saved'], 'name' ), 'Saved order; repeats of the starting list and this site dropped.' );
		$this->assertSame( array( 'Lumen EMEA' ), wp_list_pluck( $saved['starting'], 'name' ), 'A PUT without the starting row still returns it.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$author = $this->call( 'GET', '/me/instances' )->get_data();
		$this->assertSame( array( 'Lumen EMEA' ), wp_list_pluck( $author['starting'], 'name' ) );
		$this->assertSame( array(), $author['saved'], 'Nothing of editor1’s list.' );

		try {
			$this->settings()->save( GeneralTab::KEY, array( 'instances' => array( $this->row( 'Plain', 'http://plain.example.com' ) ) ), 0 );
			$this->fail( 'An http address on a public host is refused.' );
		} catch ( RestError $error ) {
			$this->assertSame( 400, $error->status() );
		}
		$this->assertSame( array( 'Lumen EMEA' ), wp_list_pluck( (array) $this->settings()->get( GeneralTab::KEY, 'instances' ), 'name' ), 'An invalid starting list is not saved.' );
	}

	/**
	 * The group in the account menu: this site first (not a link), "Your list" in order, then
	 * the two actions; WordPress's items stay untouched; names are escaped.
	 *
	 * @covers TC-CORE-020
	 * @covers TC-CORE-020f
	 * @covers TC-CORE-020i
	 */
	public function test_account_menu_group(): void {
		wp_set_current_user( $this->editor );
		$this->call(
			'PUT',
			'/me/instances',
			array(
				'saved' => array(
					$this->row( 'Lumen staging', 'https://staging.lumen.com', 'staging' ),
					$this->row( '<img src=x onerror=alert(1)>', 'https://northwind.co' ),
					$this->row( 'Dev box', 'http://dev.lumen.test', 'development' ),
				),
			)
		);

		$html = $this->render_bar();

		$this->assertStringContainsString( "id='wp-admin-bar-eorb-instances'", $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		$this->assertMatchesRegularExpression( '#id=.wp-admin-bar-eorb-instance-current.[^>]*>\s*<div class=.ab-item ab-empty-item#', $html, 'This site is not a link.' );
		$this->assertStringContainsString( 'eo-instances__pill--production">Production<', $html );
		$this->assertStringContainsString( 'eo-instances__pill--staging">Staging<', $html );
		$this->assertStringContainsString( 'eo-instances__pill--development">Development<', $html );

		$order = array( 'eorb-instances-heading', 'eorb-instance-current', 'eorb-instances-saved', 'eorb-instance-1', 'eorb-instance-2', 'eorb-instance-3', 'eorb-instances-add', 'eorb-instances-edit' );
		$at    = array_map( static fn( string $id ): int => (int) strpos( $html, "id='wp-admin-bar-" . $id . "'" ), $order );
		$this->assertNotContains( 0, $at, 'Every item is there.' );
		$sorted = $at;
		sort( $sorted );
		$this->assertSame( $sorted, $at, 'In the SCR-CORE-08 order.' );
		$this->assertStringContainsString( "href='https://staging.lumen.com/wp-admin/admin.php?page=eorb-home'", $html );
		$this->assertStringContainsString( 'Edit Profile', $html );
		$this->assertMatchesRegularExpression( '#id=.wp-admin-bar-user-actions.[\s\S]*id=.wp-admin-bar-logout.[\s\S]*eorb-instances#', $html, 'WordPress\'s own items stay as they are, above ours (R1002).' );
	}

	/**
	 * This site's pill reads the recorded environment.
	 *
	 * @covers TC-CORE-020f
	 */
	public function test_this_site_pill_reads_recorded_environment(): void {
		$this->environment = 'staging';
		$_GET['page']      = 'eorb-home';
		wp_set_current_user( $this->editor );
		$this->assertStringContainsString( 'eo-instances__pill--staging">Staging<', $this->render_bar() );
	}

	/**
	 * No saved instances, single site: this site, the help line and Add only.
	 *
	 * @covers TC-CORE-020j
	 */
	public function test_empty_state(): void {
		wp_set_current_user( $this->editor );
		if ( ! is_multisite() ) {
			$this->assertStringNotContainsString( 'eorb-instances', $this->render_bar(), 'Nothing to go to: not on WordPress\'s own screens (R1002).' );
		}
		$_GET['page'] = 'eorb-home';
		$html         = $this->render_bar();

		$this->assertStringContainsString( 'Add other EditorialOrbit sites you work on.', $html );
		$this->assertStringContainsString( "id='wp-admin-bar-eorb-instances-add'", $html );
		$this->assertStringNotContainsString( "id='wp-admin-bar-eorb-instances-edit'", $html );
		$this->assertStringNotContainsString( "id='wp-admin-bar-eorb-instances-saved'", $html );
	}

	/**
	 * People without an EditorialOrbit capability see WordPress's menu unchanged.
	 *
	 * @covers TC-CORE-020i
	 */
	public function test_subscriber_menu_unchanged(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$html = $this->render_bar();

		$this->assertStringNotContainsString( 'eorb-instances', $html );
		$this->assertStringNotContainsString( 'eorb-account-end', $html );
		$this->assertMatchesRegularExpression( '#id=.wp-admin-bar-user-actions.[\s\S]*id=.wp-admin-bar-logout.#', $html );
	}

	/**
	 * Signed in through single sign-on: other instances' links start sign-in there, with only
	 * `eorb_sso` and `redirect_to`; this site's row stays plain.
	 *
	 * @covers TC-SSO-018
	 * @covers TC-SSO-018e
	 */
	public function test_links_start_single_sign_in_when_signed_in_through_it(): void {
		wp_set_current_user( $this->editor );
		$this->call( 'PUT', '/me/instances', array( 'saved' => array( $this->row( 'Site 2', 'https://site2.lumen.com' ) ) ) );
		$this->sso_session( false );

		$data = $this->call( 'GET', '/me/instances' )->get_data();
		$link = $data['saved'][0]['href'];

		$this->assertStringStartsWith( 'https://site2.lumen.com/wp-login.php?', $link );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'eorb_sso', 'redirect_to' ), array_keys( $query ), 'No token, assertion, session or user ID.' );
		$this->assertSame( 'start', $query['eorb_sso'] );
		$this->assertSame( 'https://site2.lumen.com/wp-admin/admin.php?page=eorb-home', $query['redirect_to'] );

		$html = $this->render_bar();
		$this->assertStringContainsString( 'site2.lumen.com/wp-login.php?eorb_sso=start', $html );
		$this->assertStringNotContainsString( wp_get_session_token(), $html );
	}

	/**
	 * Signed in with a password (the emergency admin, or no SSO): plain links.
	 *
	 * @covers TC-SSO-018f
	 */
	public function test_plain_links_without_single_sign_in(): void {
		wp_set_current_user( $this->editor );
		$this->call( 'PUT', '/me/instances', array( 'saved' => array( $this->row( 'Site 2', 'https://site2.lumen.com' ) ) ) );
		$plain = 'https://site2.lumen.com/wp-admin/admin.php?page=eorb-home';

		$this->sso_session( null );
		$this->assertSame( $plain, $this->call( 'GET', '/me/instances' )->get_data()['saved'][0]['href'], 'Password sign-in.' );

		$this->sso_session( true );
		$this->assertSame( $plain, $this->call( 'GET', '/me/instances' )->get_data()['saved'][0]['href'], 'Emergency admin.' );
	}

	/**
	 * Multisite: other sites where I hold an `eorb_*` capability come first under "This
	 * network", can't be removed, and stop at 10 with "More sites…".
	 *
	 * @covers TC-CORE-020e
	 */
	public function test_network_sites_are_listed(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (WP_MULTISITE=1).' );
		}
		remove_filter( 'option_home', array( $this, 'home' ), 999 );
		remove_filter( 'option_siteurl', array( $this, 'home' ), 999 );

		$basename = plugin_basename( (string) constant( 'EORB_FILE' ) );
		$blog     = (int) self::factory()->blog->create( array( 'title' => 'Lumen Blog' ) );
		$docs     = (int) self::factory()->blog->create( array( 'title' => 'Lumen Docs' ) );
		foreach ( array( $blog, $docs ) as $id ) {
			switch_to_blog( $id );
			update_option( 'active_plugins', array( $basename ) );
			( new RoleInstaller( new Capabilities() ) )->install();
			restore_current_blog();
		}
		add_user_to_blog( $blog, $this->editor, 'editor' );
		add_user_to_blog( $docs, $this->editor, 'subscriber' );

		wp_set_current_user( $this->editor );
		$this->call( 'PUT', '/me/instances', array( 'saved' => array( $this->row( 'Northwind', 'https://northwind.co' ) ) ) );
		$data = $this->call( 'GET', '/me/instances' )->get_data();

		$this->assertSame( array( 'Lumen Blog' ), wp_list_pluck( $data['network'], 'name' ), 'Lumen Docs (subscriber) is not listed.' );
		$this->assertSame( get_admin_url( $blog, 'admin.php?page=eorb-home' ), $data['network'][0]['href'] );
		$this->assertNull( $data['more'] );

		$html = $this->render_bar();
		$this->assertLessThan( strpos( $html, "id='wp-admin-bar-eorb-instances-saved'" ), strpos( $html, "id='wp-admin-bar-eorb-instances-network'" ), 'This network before Your list.' );
		$this->assertStringContainsString( "id='wp-admin-bar-eorb-instance-site-" . $blog . "'", $html );

		for ( $i = 1; $i <= 11; $i++ ) {
			$id = (int) self::factory()->blog->create( array( 'title' => 'Seed ' . $i ) );
			switch_to_blog( $id );
			update_option( 'active_plugins', array( $basename ) );
			( new RoleInstaller( new Capabilities() ) )->install();
			restore_current_blog();
			add_user_to_blog( $id, $this->editor, 'editor' );
		}
		$many = $this->call( 'GET', '/me/instances' )->get_data();
		$this->assertCount( InstanceList::NETWORK_MAX, $many['network'] );
		$this->assertSame( admin_url( 'my-sites.php' ), $many['more'] );
		$this->assertStringContainsString( 'More sites…', $this->render_bar() );
	}

	/**
	 * A filter answering something that isn't a link leaves the plain one.
	 */
	public function test_link_filter_must_return_a_link(): void {
		add_filter( 'eorb_instance_link', '__return_false' );
		$this->assertSame( 'https://a.example/wp-admin/admin.php?page=eorb-home', InstanceList::link( 'https://a.example/' ) );
	}

	/**
	 * Render the admin bar the way wp-admin does, with our group.
	 */
	private function render_bar(): string {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new WP_Admin_Bar();
		// The order of `admin_bar_menu`: the account menu (p0), ours (p100), secondary groups
		// (p200), the account item itself (p9991).
		wp_admin_bar_my_account_menu( $bar );
		Plugin::instance()->container()->get( InstancesMenu::class )->add_nodes( $bar );
		wp_admin_bar_add_secondary_groups( $bar );
		wp_admin_bar_my_account_item( $bar );

		ob_start();
		$bar->render();

		return (string) ob_get_clean();
	}

	/**
	 * Sign the current user in with a session: through SSO (`false`), as the emergency admin
	 * (`true`) or with a password (`null`), and hook single sign-on's link builder.
	 *
	 * @param bool|null $emergency Kind of sign-in.
	 */
	private function sso_session( ?bool $emergency ): void {
		$user_id = get_current_user_id();
		$manager = WP_Session_Tokens::get_instance( $user_id );
		$expires = time() + HOUR_IN_SECONDS;
		$token   = $manager->create( $expires );
		if ( null !== $emergency ) {
			$session             = (array) $manager->get( $token );
			$session['eorb_sso'] = array(
				'connection_id' => 1,
				'emergency'     => $emergency,
			);
			$manager->update( $token, $session );
		}
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token );

		remove_all_filters( 'eorb_instance_link' );
		$screen = ( new ReflectionClass( LoginScreen::class ) )->newInstanceWithoutConstructor();
		add_filter( 'eorb_instance_link', array( $screen, 'instance_link' ), 10, 2 );
	}

	/**
	 * A row.
	 *
	 * @param string   $name        Name.
	 * @param string   $url         Address.
	 * @param string   $environment Environment.
	 * @param int|null $position    Position.
	 * @return array<string, mixed>
	 */
	private function row( string $name, string $url, string $environment = 'production', ?int $position = null ): array {
		$row = array(
			'name'        => $name,
			'url'         => $url,
			'environment' => $environment,
		);
		if ( null !== $position ) {
			$row['position'] = $position;
		}

		return $row;
	}

	/**
	 * Settings.
	 */
	private function settings(): SettingsRepository {
		return Plugin::instance()->container()->get( SettingsRepository::class );
	}
}
