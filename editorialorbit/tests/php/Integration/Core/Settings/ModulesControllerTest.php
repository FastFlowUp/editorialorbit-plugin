<?php
/**
 * `GET|PUT /modules` against real WordPress (inside wp-env).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Settings;

use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use EditorialOrbit\Core\Settings\SettingsServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * EO-CORE-002, EO-CORE-003 and EO-SET-008 through the REST route.
 *
 * The activity entries of TC-CORE-002d arrive with the activity log (M1-T13).
 */
final class ModulesControllerTest extends RestTestCase {

	/**
	 * `eorb_module_toggled` calls, as [key, enabled, user, source].
	 *
	 * @var array<int, array{0: string, 1: bool, 2: int, 3: string}>
	 */
	private array $toggled = array();

	public function set_up(): void {
		parent::set_up();

		Plugin::instance()->add_provider( new SettingsServiceProvider() );
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof SettingsServiceProvider ) {
				$provider->boot(); // Hooks are reset between tests; add the route hook again.
			}
		}

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		update_option(
			ModuleLoader::OPTION,
			array(
				'plan'      => true,
				'workflows' => true,
				'briefs'    => true,
			)
		);

		$this->toggled = array();
		add_action(
			'eorb_module_toggled',
			function ( string $key, bool $enabled, int $user_id, string $source ): void {
				$this->toggled[] = array( $key, $enabled, $user_id, $source );
			},
			10,
			4
		);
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
	 * Modules of a GET or PUT response, by key.
	 *
	 * @param array<int, array<string, mixed>> $modules Modules list.
	 * @return array<string, array<string, mixed>>
	 */
	private static function by_key( array $modules ): array {
		return array_column( $modules, null, 'key' );
	}

	/**
	 * An editor can't read or change modules.
	 *
	 * @covers TC-SET-008g
	 */
	public function test_editor_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$get = $this->call( 'GET', '/modules' );
		$put = $this->call( 'PUT', '/modules', array( 'modules' => array( 'briefs' => false ) ) );

		$this->assertSame( 403, $get->get_status() );
		$this->assertSame( 'rest_forbidden', $get->get_data()['code'] );
		$this->assertSame( 403, $put->get_status() );
		$this->assertTrue( (bool) get_option( ModuleLoader::OPTION )['briefs'] );
	}

	/**
	 * Every module the plugin has code for, with name, description, state and dependencies;
	 * modules listed for a later milestone aren't shown (R381).
	 *
	 * @covers TC-SET-008
	 * @covers TC-CORE-001e
	 */
	public function test_lists_every_built_module(): void {
		$this->as_admin();

		$response = $this->call( 'GET', '/modules' );
		$this->assertSame( 200, $response->get_status() );

		$modules = self::by_key( $response->get_data() );
		// Every module with code, in table order; modules arrive with their milestones.
		$built = array_keys(
			array_filter(
				ModuleRegistry::with_built_ins()->all(),
				static fn( $definition ): bool => null !== $definition->provider() && class_exists( $definition->provider() )
			)
		);
		$this->assertSame( $built, array_keys( $modules ) );
		foreach ( array( 'plan', 'workflows', 'briefs', 'plan_pro', 'library', 'sites', 'sign_in' ) as $key ) {
			$this->assertContains( $key, $built );
		}

		foreach ( array( 'key', 'name', 'description', 'enabled', 'effective', 'depends', 'dependants', 'locked_reason' ) as $field ) {
			$this->assertArrayHasKey( $field, $modules['briefs'], $field );
		}

		$this->assertSame( 'Briefs', $modules['briefs']['name'] );
		$this->assertSame( array( 'plan', 'workflows' ), $modules['briefs']['depends'] );
		foreach ( array( 'workflows', 'briefs', 'plan_pro', 'sites' ) as $dependant ) {
			$this->assertContains( $dependant, $modules['plan']['dependants'] );
		}
		$this->assertArrayNotHasKey( 'tier', $modules['plan'] );
		$this->assertArrayNotHasKey( 'requires', $modules['plan'] );
		$this->assertNull( $modules['plan']['locked_reason'] );
		foreach ( ModuleRegistry::with_built_ins()->all() as $key => $definition ) {
			if ( null === $definition->provider() || ! class_exists( $definition->provider() ) ) {
				$this->assertArrayNotHasKey( $key, $modules, 'A module without code is not listed.' );
			}
		}
	}

	/**
	 * A module whose dependency is off reads `enabled:true`, `effective:false`.
	 *
	 * @covers TC-CORE-003d
	 */
	public function test_dependency_off_means_not_effective(): void {
		$this->as_admin();
		update_option(
			ModuleLoader::OPTION,
			array(
				'plan'      => true,
				'workflows' => false,
				'briefs'    => true,
			)
		);

		$modules = self::by_key( $this->call( 'GET', '/modules' )->get_data() );

		$this->assertTrue( $modules['briefs']['enabled'] );
		$this->assertFalse( $modules['briefs']['effective'] );
	}

	/**
	 * Plan off asks for confirmation first; with it, Plan, Workflows, Briefs and Campaigns go off.
	 *
	 * @covers TC-CORE-003c
	 */
	public function test_turning_off_with_dependants_needs_confirm(): void {
		$this->as_admin();
		$before = get_option( ModuleLoader::OPTION );

		$refused = $this->call( 'PUT', '/modules', array( 'modules' => array( 'plan' => false ) ) );

		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'eorb_confirm_required', $refused->get_data()['code'] );
		$dependants = $refused->get_data()['data']['dependants'];
		foreach ( array( 'workflows', 'briefs', 'plan_pro' ) as $dependant ) {
			$this->assertContains( $dependant, $dependants );
		}
		$this->assertSame( $before, get_option( ModuleLoader::OPTION ) );
		$this->assertSame( array(), $this->toggled );

		$done = $this->call(
			'PUT',
			'/modules',
			array(
				'modules' => array( 'plan' => false ),
				'confirm' => true,
			)
		);

		$this->assertSame( 200, $done->get_status() );
		$this->assertSame( array_merge( array( 'plan' ), $dependants ), $done->get_data()['removed'] );
		$this->assertSame( array(), $done->get_data()['added'] );

		$modules = self::by_key( $done->get_data()['modules'] );
		$this->assertFalse( $modules['plan']['enabled'] );
		$this->assertFalse( $modules['briefs']['enabled'] );
		$this->assertFalse( get_option( ModuleLoader::OPTION )['workflows'] );
	}

	/**
	 * Turning on a module that has no code yet is refused.
	 *
	 * @covers TC-SET-008c
	 */
	public function test_module_without_code_is_refused(): void {
		$this->as_admin();

		// Every built-in module has code now, so list one for a later milestone for this test.
		$registry = Plugin::instance()->container()->get( ModuleRegistry::class );
		$modules  = new \ReflectionProperty( ModuleRegistry::class, 'modules' );
		$modules->setAccessible( true );
		$before = $modules->getValue( $registry );
		$registry->add( ModuleDefinition::define( 'later_module', null, array(), false ) );

		try {
			$response = $this->call( 'PUT', '/modules', array( 'modules' => array( 'later_module' => true ) ) );
		} finally {
			$modules->setValue( $registry, $before );
		}

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_module_unavailable', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'later_module', get_option( ModuleLoader::OPTION ) );
	}

	/**
	 * Unknown keys and non-boolean values are `400 rest_invalid_param`.
	 */
	public function test_invalid_input_is_refused(): void {
		$this->as_admin();

		$unknown = $this->call( 'PUT', '/modules', array( 'modules' => array( 'nope' => true ) ) );
		$this->assertSame( 400, $unknown->get_status() );
		$this->assertSame( 'rest_invalid_param', $unknown->get_data()['code'] );
		$this->assertArrayHasKey( 'modules', $unknown->get_data()['data']['params'] );

		$not_bool = $this->call( 'PUT', '/modules', array( 'modules' => array( 'briefs' => 'maybe' ) ) );
		$this->assertSame( 400, $not_bool->get_status() );

		$missing = $this->call( 'PUT', '/modules', array( 'confirm' => true ) );
		$this->assertSame( 400, $missing->get_status() );
	}

	/**
	 * Turning a module on and off through REST fires `eorb_module_toggled` with source `rest`.
	 *
	 * @covers TC-CORE-002d
	 */
	public function test_toggle_fires_hook_with_source_rest(): void {
		$user = $this->as_admin();

		$off = $this->call( 'PUT', '/modules', array( 'modules' => array( 'briefs' => false ) ) );
		$on  = $this->call( 'PUT', '/modules', array( 'modules' => array( 'briefs' => true ) ) );

		$this->assertSame( 200, $off->get_status() );
		$this->assertSame( array( 'briefs' ), $off->get_data()['removed'] );
		$this->assertSame( 200, $on->get_status() );
		$this->assertSame( array( 'briefs' ), $on->get_data()['added'] );
		$this->assertSame(
			array(
				array( 'briefs', false, $user, ModuleSwitcher::SOURCE_REST ),
				array( 'briefs', true, $user, ModuleSwitcher::SOURCE_REST ),
			),
			$this->toggled
		);
	}

	/**
	 * Turning Briefs off leaves its rows, options and post meta byte-identical.
	 *
	 * @covers TC-CORE-002
	 */
	public function test_turning_off_keeps_data(): void {
		global $wpdb;

		$this->as_admin();
		$now     = current_time( 'mysql', true );
		$post_id = self::factory()->post->create();

		for ( $task = 1; $task <= 3; $task++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture rows.
			$wpdb->insert(
				$wpdb->prefix . 'eorb_briefs',
				array(
					'task_id'    => 9000 + $task,
					'sections'   => '{"goal":"Brief ' . $task . '"}',
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
		}
		update_post_meta( $post_id, '_eorb_task_id', 9001 );
		update_option( 'eorb_settings_workflows', array( 'require_brief' => array( 'post' => true ) ) );

		$snapshot = function () use ( $wpdb, $post_id ): array {
			return array(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test snapshot.
				'briefs'  => $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}eorb_briefs ORDER BY id", ARRAY_A ),
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test snapshot.
				'options' => $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'eorb\\_settings\\_%' ORDER BY option_name", ARRAY_A ),
				'meta'    => get_post_meta( $post_id ),
			);
		};

		$before = $snapshot();
		$this->assertCount( 3, $before['briefs'] );

		$response = $this->call( 'PUT', '/modules', array( 'modules' => array( 'briefs' => false ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'briefs' ), $response->get_data()['removed'] );
		$this->assertSame( $before, $snapshot() );
	}
}
