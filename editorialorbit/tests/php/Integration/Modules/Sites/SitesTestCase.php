<?php
/**
 * Shared set-up for the Sites module's integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Sites\Rest\SitesController;
use EditorialOrbit\Modules\Sites\Schema;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesServiceProvider;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\Targets\Pusher;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Loads the Sites module, installs its tables and this site's row, and offers helpers: a REST
 * call as the current user, a paired MockSite, a task with a linked post, and running a push.
 */
abstract class SitesTestCase extends WP_UnitTestCase {

	/**
	 * Mock sites installed in this test.
	 *
	 * @var list<MockSite>
	 */
	protected array $mocks = array();

	/**
	 * Set up.
	 */
	public function set_up(): void {
		// Real tables, made before the test's transaction starts (DDL inside it would be turned
		// into temporary tables, which SHOW TABLES can't see).
		$schema = new Schema();
		if ( ! $schema->is_current() || array() !== $schema->missing() ) {
			$schema->install();
		}
		// Start empty: rows a crashed run committed would leak into every later test.
		global $wpdb;
		foreach ( array_keys( Schema::bodies() ) as $table ) {
			$wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test set-up, before the test's transaction.
		}

		// The test library restores the hooks of the run's first test after every test, so the
		// module's hooks are added again each time (WordPress skips an identical callback).
		// Each test starts from the bootstrap's container (ContainerReset), where the module
		// (off by default) isn't bound: bind it again with the provider added the first time.
		$container = $this->container();
		$existing  = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof SitesServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new SitesServiceProvider() );
		} else {
			if ( ! $container->has( SitesController::class ) ) {
				$existing->register( $container );
			}
			$existing->boot();
		}

		parent::set_up();

		( new RoleInstaller( new Capabilities() ) )->install();
		$container->get( SiteRepository::class )->ensure_local();
		$container->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Drop the module's tables after the class, so suites that list `eorb_*` tables (the free
	 * plugin's migrations) see only their own.
	 */
	public static function tear_down_after_class(): void {
		( new Schema() )->drop();
		parent::tear_down_after_class();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		foreach ( $this->mocks as $mock ) {
			$mock->uninstall();
		}
		$this->mocks               = array();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		delete_option( SitesSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * The container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}

	/**
	 * A REST call as the current user.
	 *
	 * @param string       $method Method.
	 * @param string       $path   Path under `editorialorbit/v1`.
	 * @param array<mixed> $params Params.
	 */
	protected function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Sign in a new user with a role.
	 *
	 * @param string $role Role.
	 */
	protected function sign_in( string $role ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Add a site as an administrator and pair a MockSite with it.
	 *
	 * @param string $url         Address.
	 * @param string $environment Environment.
	 * @return array{0: MockSite, 1: int} The site and its row ID.
	 */
	protected function paired_site( string $url = 'https://blog.lumen.test', string $environment = 'production' ): array {
		$user = get_current_user_id();
		if ( ! current_user_can( 'eorb_manage_integrations' ) ) {
			$this->sign_in( 'administrator' );
		}
		$added = $this->call(
			'POST',
			'/sites',
			array(
				'url'         => $url,
				'name'        => '',
				'environment' => $environment,
			)
		);
		$this->assertSame( 201, $added->get_status(), (string) wp_json_encode( $added->get_data() ) );

		$mock = new MockSite( $url, (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$mock->install();
		$this->mocks[] = $mock;
		$paired        = $mock->pair( $added->get_data()['pairing']['code'] );
		$this->assertSame( 200, $paired->get_status(), (string) wp_json_encode( $paired->get_data() ) );
		// The first health check, as the structure sync queued at pairing does.
		$site = $this->container()->get( SiteRepository::class )->find( (int) $added->get_data()['site']['id'] );
		$this->assertNotNull( $site );
		$this->container()->get( \EditorialOrbit\Modules\Sites\SiteService::class )->check_health( $site );
		wp_set_current_user( $user );

		return array( $mock, (int) $added->get_data()['site']['id'] );
	}

	/**
	 * A task with a linked post in a status (set directly, past the approval check).
	 *
	 * @param string $post_status Post status.
	 * @param string $title       Title.
	 */
	protected function task_with_post( string $post_status = 'draft', string $title = 'Q4 pricing explainer' ): int {
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => $title ) );
		$this->assertNotNull( $task->post_id );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => $post_status ), array( 'ID' => (int) $task->post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up past the gate.
		clean_post_cache( (int) $task->post_id );
		$this->container()->get( TaskRepository::class )->forget();

		return $task->id;
	}

	/**
	 * Run the push job for a target now.
	 *
	 * @param int    $target_id Target.
	 * @param string $action    Action.
	 * @param int    $attempt   Attempt.
	 */
	protected function push( int $target_id, string $action = 'upsert', int $attempt = 1 ): string {
		return $this->container()->get( Pusher::class )->run(
			array(
				'target_id' => $target_id,
				'action'    => $action,
				'attempt'   => $attempt,
			)
		);
	}
}
