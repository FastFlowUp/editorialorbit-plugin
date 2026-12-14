<?php
/**
 * Shared set-up for the Home tests: Plan, teams and the Home provider wired; helpers that
 * seed workflow runs the way data-model §3.6–3.8 describes them.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Home;

use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Core\Teams\TeamsServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;

/**
 * Base for the Home tests.
 */
abstract class HomeTestCase extends PlanTestCase {

	public function set_up(): void {
		parent::set_up();

		// Home is a child of PlanServiceProvider (booted by PlanTestCase); teams feed My team's work.
		ActivityControllerTest::boot_providers( array( TeamsServiceProvider::class ) );
		ActivityControllerTest::rebind_meta_caps( Plugin::instance()->container() );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * A task written straight to the repository.
	 *
	 * @param array<string, string|int|null> $columns Columns.
	 */
	protected function task( array $columns = array() ): int {
		return $this->repository()->insert( $columns + array( 'title' => 'Lumen 3.0 launch FAQ' ) );
	}

	/**
	 * Give a task an active run whose current step run is open and assigned as asked.
	 *
	 * @param int                            $task_id  Task.
	 * @param array<string, int|string|null> $assignee `assignee_id`, `assignee_role` and/or `assignee_team_id`.
	 * @param bool                           $approval Whether the step is an approval step.
	 * @return array{run: int, step: int, step_run: int}
	 */
	protected function start_step( int $task_id, array $assignee, bool $approval = false ): array {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixtures.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_steps',
			array(
				'workflow_version_id' => 1,
				'step_key'            => $approval ? 'approval' : 'write',
				'name'                => $approval ? 'Approval' : 'Write',
				'is_approval'         => $approval ? 1 : 0,
			)
		);
		$step = (int) $wpdb->insert_id;

		$wpdb->insert(
			$wpdb->prefix . 'eorb_workflow_runs',
			array(
				'task_id'             => $task_id,
				'workflow_id'         => 1,
				'workflow_version_id' => 1,
				'status'              => 'active',
				'current_step_id'     => $step,
				'started_at'          => $now,
			)
		);
		$run = (int) $wpdb->insert_id;

		$wpdb->insert(
			$wpdb->prefix . 'eorb_step_runs',
			array(
				'run_id'     => $run,
				'step_id'    => $step,
				'task_id'    => $task_id,
				'status'     => 'in_progress',
				'started_at' => $now,
			) + $assignee
		);
		$step_run = (int) $wpdb->insert_id;
		// phpcs:enable

		$this->repository()->update( $task_id, array( 'current_run_id' => $run ) );

		return array(
			'run'      => $run,
			'step'     => $step,
			'step_run' => $step_run,
		);
	}

	/**
	 * A team with members.
	 *
	 * @param string          $name    Name.
	 * @param array<int, int> $members Members.
	 */
	protected function team( string $name, array $members ): int {
		$teams = Plugin::instance()->container()->get( TeamRepository::class );
		$id    = $teams->insert( $name, sanitize_title( $name ), '', 1 );
		$teams->add_members( $id, $members, 1 );

		return $id;
	}

	/**
	 * Task IDs of a Home tab for the current user.
	 *
	 * @param string               $tab    Tab.
	 * @param array<string, mixed> $params More query parameters.
	 * @return list<int>
	 */
	protected function home_ids( string $tab, array $params = array() ): array {
		$response = $this->call( 'GET', '/home', array( 'tab' => $tab ) + $params );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array_values( array_map( 'intval', wp_list_pluck( $response->get_data()['tasks'], 'id' ) ) );
	}
}
