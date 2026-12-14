<?php
/**
 * Shared set-up for the watchers, links and files tests: Plan, Notifications and
 * TaskExtrasServiceProvider wired.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Watchers;

use EditorialOrbit\Core\Notifications\NotificationsServiceProvider;
use EditorialOrbit\Modules\Plan\TaskExtrasServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;

/**
 * Base for the M1-T73, M1-T74 and M1-T75 tests.
 */
abstract class TaskExtrasTestCase extends PlanTestCase {

	public function set_up(): void {
		parent::set_up();

		ActivityControllerTest::boot_providers( array( NotificationsServiceProvider::class ) );

		$extras = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof TaskExtrasServiceProvider ) {
				$extras = $provider;
			}
		}
		if ( null === $extras ) {
			Plugin::instance()->add_provider( new TaskExtrasServiceProvider() );
		} else {
			$extras->register( Plugin::instance()->container() ); // Fresh services over the fresh TaskRepository.
			$extras->boot();
		}

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Notification event types a user got for a task, oldest first.
	 *
	 * @param int $user_id User.
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	protected function notifications( int $user_id, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$types = $wpdb->get_col( $wpdb->prepare( 'SELECT event_type FROM %i WHERE user_id = %d AND task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_notifications', $user_id, $task_id ) );

		return array_values( array_map( 'strval', $types ) );
	}
}
