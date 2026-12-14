<?php
/**
 * Shared set-up for the Plan Pro tests: both plugins loaded, `plan_pro` wired, roles installed.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\CampaignsServiceProvider;
use EditorialOrbit\Modules\Plan\Rest\CampaignsController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Base for the campaign tests. The free plugin's module loader normally loads `plan` and
 * `plan_pro` at `plugins_loaded`; when it didn't, the provider is added here.
 */
abstract class CampaignsTestCase extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		( new RoleInstaller( new Capabilities() ) )->install();

		$container = $this->container();
		if ( ! $container->has( CampaignsController::class ) ) {
			Plugin::instance()->add_provider( new CampaignsServiceProvider() );
		}

		$container->get( CampaignRepository::class )->forget();
		$container->get( TaskRepository::class )->forget();
		$container->singleton( CampaignLookup::class, static fn( Container $c ): CampaignLookup => $c->get( CampaignRepository::class ) );
		$container->singleton(
			MetaCaps::class,
			static fn( Container $c ): MetaCaps => new MetaCaps(
				$c->get( TaskLookup::class ),
				$c->get( CampaignLookup::class ),
				$c->get( TeamMembership::class )
			)
		);

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The free plugin's container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Query or JSON body params.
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
	 * A user with a role, signed in.
	 *
	 * @param string $role Role.
	 */
	protected function sign_in( string $role ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Create a campaign through the API (as the current user) and return its ID.
	 *
	 * @param array<string, mixed> $input Fields.
	 */
	protected function make_campaign( array $input = array() ): int {
		$response = $this->call( 'POST', '/campaigns', $input + array( 'title' => 'Q4 Launch' ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Create a task without a post and set columns directly.
	 *
	 * @param array<string, string|int|null> $columns Task columns (`campaign_id`, `status`, `due_at`, …).
	 */
	protected function make_task( array $columns = array() ): int {
		$task = $this->container()->get( TaskService::class )->create(
			array(
				'title'       => 'Pricing explainer',
				'create_post' => false,
			)
		);

		if ( array() !== $columns ) {
			$this->container()->get( TaskRepository::class )->update( $task->id, $columns );
		}

		return $task->id;
	}

	/**
	 * Link a task to more campaigns.
	 *
	 * @param int   $task_id      Task ID.
	 * @param int[] $campaign_ids Campaign IDs.
	 */
	protected function link( int $task_id, array $campaign_ids ): void {
		$this->container()->get( CampaignRepository::class )->set_linked( $task_id, $campaign_ids );
	}
}
