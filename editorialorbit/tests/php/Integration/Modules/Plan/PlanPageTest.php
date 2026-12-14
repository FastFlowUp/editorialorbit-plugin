<?php
/**
 * The one Plan page (M1-T66): who may open it, the 500-task cap of a date range and the page
 * with Plan switched off.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Admin\AdminServiceProvider;
use EditorialOrbit\Core\Admin\Menu;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use ReflectionClass;
use ReflectionProperty;

/**
 * EO-PLAN-001 (Plan rule 9), EO-CORE-006. Calendar, Board, List and Timeline are views of
 * `admin.php?page=eorb-plan` drawn in the browser; the page itself is the `eorb-plan` screen.
 */
final class PlanPageTest extends PlanTestCase {

	public function tear_down(): void {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- reset the admin menu globals this test set.
		$GLOBALS['menu']               = array();
		$GLOBALS['submenu']            = array();
		$GLOBALS['_wp_menu_nopriv']    = array();
		$GLOBALS['_wp_submenu_nopriv'] = array();
		$GLOBALS['_registered_pages']  = array();
		unset( $GLOBALS['plugin_page'], $_GET['page'] );
		$GLOBALS['pagenow'] = 'index.php';
		// phpcs:enable
		parent::tear_down();
	}

	/**
	 * Build the admin menu as AdminServiceProvider does with these modules loaded, then ask
	 * WordPress whether the current user may open `admin.php?page=$page`.
	 *
	 * @param string   $page    Page slug.
	 * @param string[] $modules Effective modules.
	 * @return array{0: bool, 1: array<string, string>} Whether the page opens; listed items.
	 */
	private function open_page( string $page, array $modules ): array {
		$loader    = ( new ReflectionClass( ModuleLoader::class ) )->newInstanceWithoutConstructor();
		$effective = new ReflectionProperty( ModuleLoader::class, 'effective' );
		$effective->setAccessible( true );
		$effective->setValue( $loader, $modules );

		$container = new Container();
		$container->instance( ModuleLoader::class, $loader );
		$provider = new AdminServiceProvider();
		$provider->register( $container );
		$provider->add_screens();

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- what wp-admin/admin.php sets for a plugin page.
		$GLOBALS['menu']               = array();
		$GLOBALS['submenu']            = array();
		$GLOBALS['_wp_menu_nopriv']    = array();
		$GLOBALS['_wp_submenu_nopriv'] = array();
		$GLOBALS['_registered_pages']  = array();
		$GLOBALS['pagenow']            = 'admin.php';
		$GLOBALS['plugin_page']        = $page;
		$GLOBALS['typenow']            = '';
		$_GET['page']                  = $page;
		// phpcs:enable
		$container->get( Menu::class )->add_pages();

		$items = array();
		foreach ( (array) $GLOBALS['submenu'] as $entries ) {
			foreach ( $entries as $entry ) {
				if ( current_user_can( (string) $entry[1] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the menu entry's capability.
					$items[ (string) $entry[2] ] = (string) $entry[0];
				}
			}
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		// wp-admin/includes/menu.php refuses with "Sorry, you are not allowed…"; admin.php then
		// needs the page's hook.
		return array( user_can_access_admin_page() && null !== get_plugin_page_hook( $page, 'admin.php' ), $items );
	}

	/**
	 * Tasks in the table (whatever the REST API says).
	 */
	private static function stored_tasks(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_tasks' ) );
	}

	/**
	 * A Subscriber (no `eorb_view_plan`) can't open the page, gets no Plan item and `403` from
	 * `GET /tasks`; an Author can.
	 *
	 * @covers TC-PLAN-001e
	 */
	public function test_role_without_view_plan_is_refused(): void {
		$this->sign_in( 'subscriber' );
		list( $opens, $items ) = $this->open_page( 'eorb-plan', array( 'plan', 'workflows' ) );
		$this->assertFalse( $opens );
		$this->assertArrayNotHasKey( 'eorb-plan', $items );

		$response = $this->call( 'GET', '/tasks' );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code() );

		$this->sign_in( 'author' );
		list( $opens, $items ) = $this->open_page( 'eorb-plan', array( 'plan', 'workflows' ) );
		$this->assertTrue( $opens );
		$this->assertArrayHasKey( 'eorb-plan', $items );
		$this->assertSame( 200, $this->call( 'GET', '/tasks' )->get_status() );
	}

	/**
	 * 501 tasks in the range: the first 500 and `X-EO-Truncated: 1`; without a range, no
	 * header.
	 *
	 * @covers TC-PLAN-001i
	 */
	public function test_range_is_capped_at_500(): void {
		$user = $this->sign_in( 'administrator' );
		$day  = gmdate( 'Y-m-d', strtotime( '+3 days' ) );
		for ( $index = 1; $index <= 501; $index++ ) {
			$this->repository()->insert(
				array(
					'title'       => 'Range task ' . $index,
					'status'      => 'draft',
					'created_by'  => $user,
					'assignee_id' => $user,
					'planned_at'  => $day . ' 10:00:00',
				)
			);
		}

		$range = array(
			'start'    => $day . 'T00:00:00Z',
			'end'      => $day . 'T23:59:59Z',
			'per_page' => TasksController::MAX_PER_PAGE,
		);

		$response = $this->call( 'GET', '/tasks', $range );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 500, $response->get_data() );
		$this->assertSame( '1', $response->get_headers()['X-EO-Truncated'] ?? null );
		$this->assertSame( 501, (int) $response->get_headers()['X-WP-Total'] );

		$narrow = $this->call( 'GET', '/tasks', array( 'per_page' => 500 ) );
		$this->assertArrayNotHasKey( 'X-EO-Truncated', $narrow->get_headers() );
	}

	/**
	 * Plan switched off: no page, `404 rest_no_route` for `GET /tasks`, tasks kept.
	 *
	 * @covers TC-PLAN-001j
	 */
	public function test_plan_off_refuses_page_and_route_but_keeps_tasks(): void {
		$this->sign_in( 'administrator' );
		$this->make_task();
		$this->make_task( array( 'title' => 'Second' ) );

		list( $opens, $items ) = $this->open_page( 'eorb-plan', array() );
		$this->assertFalse( $opens );
		$this->assertArrayNotHasKey( 'eorb-plan', $items );

		// The routes come from the Plan module: without it they aren't registered.
		$this->without_plan_hooks();
		$response = $this->call( 'GET', '/tasks' );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_no_route', $response->as_error()->get_error_code() );

		$this->assertSame( 2, self::stored_tasks() );
	}

	/**
	 * Drop every hook the Plan module added and rebuild the REST server, as on a request with
	 * Plan off (WP_UnitTestCase restores the hooks afterwards).
	 */
	private function without_plan_hooks(): void {
		global $wp_filter;
		foreach ( $wp_filter as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$owner    = is_array( $function ) && is_object( $function[0] ) ? get_class( $function[0] ) : '';
					if ( '' === $owner && $function instanceof \Closure ) {
						$scope = ( new \ReflectionFunction( $function ) )->getClosureScopeClass();
						$owner = null === $scope ? '' : $scope->getName();
					}
					if ( str_starts_with( $owner, 'EditorialOrbit\\Modules\\Plan\\' ) ) {
						remove_filter( (string) $name, $function, $priority );
					}
				}
			}
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, rebuilt without Plan.
		rest_get_server();
	}
}
