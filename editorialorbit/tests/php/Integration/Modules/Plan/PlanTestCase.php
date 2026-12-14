<?php
/**
 * Shared set-up for the Plan and Statuses tests: activity, statuses and the Plan module wired.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Activity\ActivityServiceProvider;
use EditorialOrbit\Core\Capabilities\Lookups\NullTaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Statuses\StatusesServiceProvider;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\PlanServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * Base for the Plan tests.
 */
abstract class PlanTestCase extends RestTestCase {

	public function set_up(): void {
		parent::set_up();

		ActivityControllerTest::boot_providers( array( ActivityServiceProvider::class, StatusesServiceProvider::class ) );

		$container = Plugin::instance()->container();
		$plan      = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof PlanServiceProvider ) {
				$plan = $provider;
			}
		}
		if ( null === $plan ) {
			Plugin::instance()->add_provider( new PlanServiceProvider() );
		} else {
			$plan->register( $container ); // Fresh services: other tests rebind TaskLookup.
			$plan->boot();
		}
		$container->get( StatusRegistry::class )->flush();
		ActivityControllerTest::rebind_meta_caps( $container );

		delete_option( StatusRegistry::OPTION );
		$container->get( StatusRegistry::class )->flush();
		$container->get( StatusRegistry::class )->register_post_statuses();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		$container = Plugin::instance()->container();
		$container->singleton( TaskLookup::class, static fn(): TaskLookup => new NullTaskLookup() );
		ActivityControllerTest::rebind_meta_caps( $container );
		parent::tear_down();
	}

	/**
	 * The task service.
	 */
	protected function service(): TaskService {
		return Plugin::instance()->container()->get( TaskService::class );
	}

	/**
	 * The task repository.
	 */
	protected function repository(): TaskRepository {
		return Plugin::instance()->container()->get( TaskRepository::class );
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
	 * Create a task through the service as the current user.
	 *
	 * @param array<string, mixed> $input Input.
	 */
	protected function make_task( array $input = array() ): int {
		return $this->service()->create( $input + array( 'title' => 'Q4 pricing explainer' ) )->id;
	}

	/**
	 * Activity actions logged for a task, oldest first.
	 *
	 * @param int $task_id Task ID.
	 * @return list<string>
	 */
	protected function actions( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $task_id ) );

		return array_values( array_map( 'strval', $actions ) );
	}
}
