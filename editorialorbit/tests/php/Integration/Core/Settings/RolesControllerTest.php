<?php
/**
 * `GET|PUT /roles`, `POST /roles/reset` against real WordPress (inside wp-env).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Settings;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * EO-SET-003 and EO-CORE-005 through the REST routes.
 */
final class RolesControllerTest extends RestTestCase {

	/**
	 * Activity entries written.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();

		// Fresh Settings services: no instance built by an earlier test is reused.
		( new SettingsServiceProvider() )->register( Plugin::instance()->container() );

		// Modules count as on when their switch is on, whether or not their code exists yet
		// (Workflows lands later in M1); AI stays off as by default.
		Plugin::instance()->container()->singleton(
			SettingsRegistry::class,
			static fn(): SettingsRegistry => new SettingsRegistry( static fn( string $module ): bool => ! in_array( $module, array( 'ai', 'storage', 'analytics', 'sso', 'agents' ), true ) )
		);

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->logged = array();
		add_action(
			'eorb_activity_logged',
			function ( int $id, array $entry ): void {
				$this->logged[] = $entry;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		( new SettingsServiceProvider() )->register( Plugin::instance()->container() );
		parent::tear_down();
	}

	/**
	 * Sign in as an administrator.
	 */
	private function as_admin(): int {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Roles of a response, by role key.
	 *
	 * @param array<string, mixed> $data Response data.
	 * @return array<string, array<string, mixed>>
	 */
	private static function roles( array $data ): array {
		return array_column( $data['roles'], null, 'role' );
	}

	/**
	 * Every role (incl. Approver) with its grants; capabilities of modules that are on only.
	 *
	 * @covers TC-SET-003b
	 * @covers TC-CORE-005
	 */
	public function test_lists_roles_and_capabilities(): void {
		$this->as_admin();

		$response = $this->call( 'GET', '/roles' );
		$this->assertSame( 200, $response->get_status() );

		$data  = $response->get_data();
		$roles = self::roles( $data );
		$this->assertArrayHasKey( Capabilities::APPROVER_ROLE, $roles );
		$this->assertSame( 'Approver', $roles[ Capabilities::APPROVER_ROLE ]['name'] );
		$this->assertTrue( $roles[ Capabilities::APPROVER_ROLE ]['caps']['eorb_approve'] );
		$this->assertFalse( $roles['author']['caps']['eorb_publish'] );
		$this->assertTrue( $roles['editor']['caps']['eorb_publish'] );

		$caps = array_column( $data['capabilities'], null, 'cap' );
		$this->assertArrayHasKey( 'eorb_manage_settings', $caps );
		$this->assertSame( array( 'cap', 'label', 'module' ), array_keys( $caps['eorb_view_plan'] ) );
		// AI is off by default: its capability isn't offered, but the grant stays on the role.
		$this->assertArrayNotHasKey( 'eorb_use_ai', $caps );
		$this->assertTrue( $roles['editor']['caps']['eorb_use_ai'] );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'eorb_use_ai' ) );
	}

	/**
	 * Grants change, the response lists them, and `roles.changed` is logged.
	 *
	 * @covers TC-SET-003c
	 */
	public function test_put_changes_grants(): void {
		$this->as_admin();
		get_role( 'author' )->remove_cap( 'eorb_approve' );
		get_role( 'contributor' )->add_cap( 'eorb_create_tasks' );

		$response = $this->call(
			'PUT',
			'/roles',
			array(
				'grants' => array(
					'author'      => array( 'eorb_approve' => true ),
					'contributor' => array(
						'eorb_create_tasks' => false,
						'eorb_view_plan'    => true,
					),
				),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame(
			array(
				array(
					'role' => 'author',
					'cap'  => 'eorb_approve',
				),
			),
			$data['added']
		);
		$this->assertSame(
			array(
				array(
					'role' => 'contributor',
					'cap'  => 'eorb_create_tasks',
				),
			),
			$data['removed']
		);
		$this->assertTrue( get_role( 'author' )->has_cap( 'eorb_approve' ) );
		$this->assertFalse( get_role( 'contributor' )->has_cap( 'eorb_create_tasks' ) );
		$this->assertFalse( self::roles( $data )['contributor']['caps']['eorb_create_tasks'] );

		$entries = array_values( array_filter( $this->logged, static fn( array $e ): bool => 'roles.changed' === $e['action'] ) );
		$this->assertCount( 1, $entries );
		$this->assertSame( $data['added'], $entries[0]['meta']['added'] );
		$this->assertSame( $data['removed'], $entries[0]['meta']['removed'] );
	}

	/**
	 * Nothing can be taken from Administrator.
	 *
	 * @covers TC-SET-003d
	 */
	public function test_admin_lockout_refused(): void {
		$this->as_admin();
		get_role( 'author' )->remove_cap( 'eorb_approve' );

		$response = $this->call(
			'PUT',
			'/roles',
			array(
				'grants' => array(
					'author'        => array( 'eorb_approve' => true ),
					'administrator' => array( 'eorb_manage_settings' => false ),
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_admin_lockout', $response->get_data()['code'] );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'eorb_manage_settings' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'eorb_approve' ) );
		$this->assertSame( array(), array_filter( $this->logged, static fn( array $e ): bool => 'roles.changed' === $e['action'] ) );
	}

	/**
	 * A non-admin who manages settings through their role can't take that away from themselves.
	 */
	public function test_self_lockout_refused(): void {
		get_role( 'editor' )->add_cap( 'eorb_manage_settings' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->call( 'PUT', '/roles', array( 'grants' => array( 'editor' => array( 'eorb_manage_settings' => false ) ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_admin_lockout', $response->get_data()['code'] );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'eorb_manage_settings' ) );

		get_role( 'editor' )->remove_cap( 'eorb_manage_settings' );
	}

	/**
	 * Unknown roles, unknown capabilities and non-bool values are refused.
	 */
	public function test_invalid_grants_refused(): void {
		$this->as_admin();

		foreach (
			array(
				array( 'nobody' => array( 'eorb_view_plan' => true ) ),
				array( 'author' => array( 'edit_posts' => false ) ),
				array( 'author' => array( 'eorb_use_ai' => false ) ), // Module off.
				array( 'author' => array( 'eorb_view_plan' => 'yes' ) ),
				'not-an-object',
			) as $grants
		) {
			$response = $this->call( 'PUT', '/roles', array( 'grants' => $grants ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $grants ) );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}
	}

	/**
	 * Reset needs `confirm: true`.
	 *
	 * @covers TC-SET-003f
	 */
	public function test_reset_needs_confirm(): void {
		$this->as_admin();
		get_role( 'author' )->add_cap( 'eorb_approve' );

		$response = $this->call( 'POST', '/roles/reset' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertTrue( get_role( 'author' )->has_cap( 'eorb_approve' ) );
	}

	/**
	 * Reset returns every role to the capabilities.md defaults.
	 *
	 * @covers TC-SET-003e
	 * @covers TC-CORE-005
	 */
	public function test_reset_restores_defaults(): void {
		$this->as_admin();
		get_role( 'author' )->add_cap( 'eorb_approve' );
		get_role( 'contributor' )->remove_cap( 'eorb_create_tasks' );
		get_role( 'subscriber' )->add_cap( 'eorb_view_plan' );

		$response = $this->call( 'POST', '/roles/reset', array( 'confirm' => true ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( get_role( 'author' )->has_cap( 'eorb_approve' ) );
		$this->assertTrue( get_role( 'contributor' )->has_cap( 'eorb_create_tasks' ) );
		$this->assertFalse( get_role( 'subscriber' )->has_cap( 'eorb_view_plan' ) );
		$this->assertTrue( get_role( Capabilities::APPROVER_ROLE )->has_cap( 'eorb_approve' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'eorb_publish' ) );
		foreach ( ( new Capabilities() )->keys() as $cap ) {
			$this->assertTrue( get_role( 'administrator' )->has_cap( $cap ), $cap );
		}

		$entries = array_values( array_filter( $this->logged, static fn( array $e ): bool => 'roles.changed' === $e['action'] ) );
		$this->assertCount( 1, $entries );
		$this->assertTrue( $entries[0]['meta']['reset'] );
	}

	/**
	 * Editors and contributors are refused.
	 *
	 * @covers TC-SET-003g
	 * @covers TC-CORE-005e
	 */
	public function test_non_admins_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$put = $this->call( 'PUT', '/roles', array( 'grants' => array( 'author' => array( 'eorb_approve' => true ) ) ) );
		$this->assertSame( 403, $put->get_status() );
		$this->assertSame( 'rest_forbidden', $put->get_data()['code'] );
		$this->assertFalse( get_role( 'author' )->has_cap( 'eorb_approve' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$get = $this->call( 'GET', '/roles' );
		$this->assertSame( 403, $get->get_status() );
		$this->assertSame( 'rest_forbidden', $get->get_data()['code'] );
	}

	/**
	 * Every Settings route: signed out 401, subscriber 403 (as RouteInventoryTest checks).
	 *
	 * @covers SEC-02
	 */
	public function test_routes_refuse_signed_out_and_subscribers(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$routes     = array(
			array( 'GET', '/roles' ),
			array( 'PUT', '/roles' ),
			array( 'POST', '/roles/reset' ),
			array( 'GET', '/settings/general' ),
			array( 'PUT', '/settings/general' ),
			array( 'GET', '/settings/1' ),
		);

		foreach ( $routes as $route ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->call( $route[0], $route[1] )->get_status(), 'signed out: ' . implode( ' ', $route ) );
			wp_set_current_user( $subscriber );
			$this->assertSame( 403, $this->call( $route[0], $route[1] )->get_status(), 'subscriber: ' . implode( ' ', $route ) );
		}
	}
}
