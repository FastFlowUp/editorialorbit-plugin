<?php
/**
 * Connections, presets and test sign-in routes (M6-T03, M6-T14).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Settings\Rest\SettingsController;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\SsoTab;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;

/**
 * EO-SSO-001, 003, 004, 006, 007, 015, 016.
 */
final class ConnectionsRestTest extends SsoTestCase {

	/**
	 * Five presets; drafts get the preset's values and this site's addresses.
	 *
	 * @covers TC-SSO-004d
	 */
	public function test_presets_and_create(): void {
		$this->sign_in( 'administrator' );

		$presets = $this->call( 'GET', '/sso/presets' )->get_data();
		$this->assertSame( array( 'okta', 'entra', 'google', 'generic_saml', 'generic_oidc' ), array_column( $presets, 'key' ) );
		$entra = $presets[1];
		$this->assertStringStartsWith( 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/', $entra['defaults']['attribute_map']['email'] );

		$created = $this->call(
			'POST',
			'/sso/connections',
			array(
				'name'     => 'Lumen SSO',
				'protocol' => 'saml',
				'preset'   => 'okta',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$data = $created->get_data();
		$this->assertSame( 'draft', $data['status'] );
		$this->assertSame( home_url( '/eorb-sso/lumen-sso' ), $data['sp']['entity_id'] );
		$this->assertStringContainsString( 'action=eorb_saml_acs', $data['sp']['acs_url'] );
		$this->assertSame( 'firstName', $data['attribute_map']['first_name'] );

		$changed = $this->call( 'PATCH', '/sso/connections/' . $data['id'], array( 'attribute_map' => array( 'email' => 'mail' ) ) );
		$this->assertSame( 'mail', $changed->get_data()['attribute_map']['email'], 'Preset values stay editable.' );

		$again = $this->call(
			'POST',
			'/sso/connections',
			array(
				'name'     => 'Lumen SSO',
				'protocol' => 'saml',
				'preset'   => 'okta',
				'slug'     => 'lumen-sso',
			)
		);
		$this->assertSame( 'eorb_slug_exists', $again->get_data()['code'] );
	}

	/**
	 * A connection can't go on before a test passes.
	 *
	 * @covers TC-SSO-001f
	 */
	public function test_not_tested_refused(): void {
		$this->sign_in( 'administrator' );
		$id = $this->connection( array( 'status' => 'draft' ) );

		$response = $this->call( 'PATCH', "/sso/connections/{$id}", array( 'status' => 'active' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_sso_not_tested', $response->get_data()['code'] );
		( new ConnectionRepository() )->update( $id, array( 'status' => 'tested' ) );
		$this->assertSame( 'active', $this->call( 'PATCH', "/sso/connections/{$id}", array( 'status' => 'active' ) )->get_data()['status'] );
	}

	/**
	 * The client secret is stored encrypted and read back as `{set, last4}`.
	 *
	 * @covers TC-SSO-003f
	 */
	public function test_client_secret_write_only(): void {
		$this->sign_in( 'administrator' );
		$id = $this->connection(
			array(
				'protocol' => 'oidc',
				'preset'   => 'generic_oidc',
			)
		);

		$response = $this->call(
			'PATCH',
			"/sso/connections/{$id}",
			array(
				'oidc' => array(
					'client_id'     => 'eo',
					'client_secret' => 'super-secret-9xQ2',
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$raw = ( new ConnectionRepository() )->find( $id )->str( 'oidc_client_secret' );
		$this->assertStringStartsWith( 'eo1:', $raw );
		$this->assertStringNotContainsString( 'super-secret', $raw );
		$secret = $this->call( 'GET', "/sso/connections/{$id}" )->get_data()['oidc']['client_secret'];
		$this->assertSame(
			array(
				'set'   => true,
				'last4' => '9xQ2',
			),
			$secret
		);
		$this->assertStringNotContainsString( 'super-secret', (string) wp_json_encode( $this->call( 'GET', "/sso/connections/{$id}" )->get_data() ) );
	}

	/**
	 * A group can't give Administrator, or any role that manages the site.
	 *
	 * @covers TC-SSO-006d
	 */
	public function test_rules_never_give_an_administrator_role(): void {
		add_role( 'site_manager', 'Site manager', array( 'read' => true, 'manage_options' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short fixture.
		$this->sign_in( 'administrator' );
		$id = $this->connection();

		foreach ( array( 'administrator', 'site_manager' ) as $role ) {
			$rules   = array(
				array(
					'group'    => 'x',
					'role'     => $role,
					'team_ids' => array(),
				),
			);
			$refused = $this->call(
				'PATCH',
				"/sso/connections/{$id}",
				array(
					'group_rules'           => $rules,
					'confirm_admin_mapping' => true,
				)
			);
			$this->assertSame( 400, $refused->get_status(), $role );
			$this->assertSame( 'eorb_sso_admin_role', $refused->get_data()['code'], $role );
			$this->assertSame( 400, $this->call( 'PATCH', "/sso/connections/{$id}", array( 'default_role' => $role ) )->get_status(), $role );
		}
		remove_role( 'site_manager' );
	}

	/**
	 * The last active connection can't go while Require SSO is on; work-email domains are unique.
	 *
	 * @covers TC-SSO-007e
	 */
	public function test_required_last_and_domains(): void {
		$admin = $this->sign_in( 'administrator' );
		$one   = $this->connection();
		$two   = $this->connection(
			array(
				'slug'   => 'other',
				'status' => 'off',
			)
		);
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $admin ) );
		update_option( 'eorb_settings_sso', array( 'require_sso' => true ) );

		$this->assertSame( 'eorb_sso_required_last', $this->call( 'PATCH', "/sso/connections/{$one}", array( 'status' => 'off' ) )->get_data()['code'] );
		$this->assertSame( 'eorb_sso_required_last', $this->call( 'DELETE', "/sso/connections/{$one}", array( 'confirm' => 'true' ) )->get_data()['code'] );

		$this->call( 'PATCH', "/sso/connections/{$one}", array( 'email_domains' => array( 'lumen.com' ) ) );
		$this->assertSame( 'eorb_sso_domain_in_use', $this->call( 'PATCH', "/sso/connections/{$two}", array( 'email_domains' => array( 'Lumen.com' ) ) )->get_data()['code'] );
	}

	/**
	 * Require SSO needs an emergency admin and a tested, active connection.
	 *
	 * @covers TC-SSO-007e
	 */
	public function test_require_blocked_reasons(): void {
		$this->settings_tab_on();
		$admin = $this->sign_in( 'administrator' );

		$no_admin = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'require_sso' => true ) ) );
		$this->assertSame( 'eorb_sso_require_blocked', $no_admin->get_data()['code'] );
		$this->assertSame( 'no_emergency_admin', $no_admin->get_data()['data']['reason'] );

		$this->call( 'PUT', '/settings/sso', array( 'values' => array( 'emergency_admin_id' => $admin ) ) );
		$this->assertSame( $admin, (int) get_option( 'eorb_settings_auth' )['emergency_admin_id'], 'Stored once, with sign-in (R67).' );
		$no_connection = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'require_sso' => true ) ) );
		$this->assertSame( 'no_tested_connection', $no_connection->get_data()['data']['reason'] );

		$this->connection();
		$on = $this->call( 'PUT', '/settings/sso', array( 'values' => array( 'require_sso' => true ) ) );
		$this->assertSame( 200, $on->get_status() );
		$this->assertTrue( $on->get_data()['values']['require_sso'] );
		$this->assertFalse( $on->get_data()['values']['allow_app_passwords'], 'App passwords go off with Require SSO.' );
	}

	/**
	 * Settings with module `sso` reading as on (the loader ran before the test switched it on).
	 */
	private function settings_tab_on(): void {
		$container = $this->container();
		$registry  = new SettingsRegistry( static fn(): bool => true );
		$registry->add_schema( new SsoTab( fn(): ConnectionResolver => $this->container()->get( ConnectionResolver::class ) ) );
		$repository = new SettingsRepository( $registry );
		$container->instance( SettingsRegistry::class, $registry );
		$container->instance( SettingsRepository::class, $repository );
		$container->instance( SettingsController::class, new SettingsController( $registry, $repository ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		rest_get_server();
	}

	/**
	 * A test result is visible only to the admin who started it.
	 *
	 * @covers TC-SSO-015c
	 */
	public function test_result_owner_only(): void {
		$this->sign_in( 'administrator' );
		$id    = $this->connection( array( 'status' => 'draft' ) );
		$start = $this->call( 'POST', "/sso/connections/{$id}/test" )->get_data();
		$this->assertStringContainsString( 'eorb_test=' . $start['test_id'], $start['start_url'] );
		$this->assertSame( 'waiting', $this->call( 'GET', '/sso/tests/' . $start['test_id'] )->get_data()['status'] );

		$this->sign_in( 'administrator' );
		$this->assertSame( 404, $this->call( 'GET', '/sso/tests/' . $start['test_id'] )->get_status() );
		$this->assertNotNull( $this->container()->get( TestResultStore::class )->raw( $start['test_id'] ) );
	}

	/**
	 * Every admin route needs `eorb_manage_sso`.
	 *
	 * @covers TC-SSO-SEC-02
	 */
	public function test_routes_need_capability(): void {
		$id     = $this->connection();
		$routes = array(
			array( 'GET', '/sso/presets' ),
			array( 'GET', '/sso/connections' ),
			array( 'POST', '/sso/connections' ),
			array( 'GET', "/sso/connections/{$id}" ),
			array( 'PATCH', "/sso/connections/{$id}" ),
			array( 'DELETE', "/sso/connections/{$id}" ),
			array( 'POST', "/sso/connections/{$id}/test" ),
			array( 'GET', '/sso/people' ),
			array( 'POST', '/sso/people/1/deactivate' ),
			array( 'POST', '/sso/people/1/reactivate' ),
		);
		foreach ( $routes as $route ) {
			$this->assertSame( 401, $this->route_call( $route ), 'Anonymous: ' . implode( ' ', $route ) );
		}
		$this->sign_in( 'editor' );
		foreach ( $routes as $route ) {
			$this->assertSame( 403, $this->route_call( $route ), 'Editor: ' . implode( ' ', $route ) );
		}
	}

	/**
	 * Status of a route call with an optional query string.
	 *
	 * @param array{0: string, 1: string} $route Method and path.
	 */
	private function route_call( array $route ): int {
		$parts = explode( '?', $route[1], 2 );
		$query = array();
		parse_str( $parts[1] ?? '', $query );

		return $this->call( $route[0], $parts[0], $query )->get_status();
	}

	/**
	 * Network routes need `manage_network_options`.
	 *
	 * @covers TC-SSO-017f
	 */
	public function test_network_routes_need_super_admin(): void {
		if ( ! is_multisite() ) {
			$this->assertFalse( isset( rest_get_server()->get_routes()['/editorialorbit/v1/network/sso/connections'] ), 'No network routes on a single site.' );
			return;
		}
		$this->sign_in( 'administrator' );
		$this->assertSame( 403, $this->call( 'POST', '/network/sso/connections', array( 'name' => 'x' ) )->get_status() );
	}
}
