<?php
/**
 * Settings › Steps (M1-T40): the workflow routes and the `workflows` settings tab.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Teams\TeamService;
use EditorialOrbit\Modules\Workflows\Rest\WorkflowsController;
use EditorialOrbit\Modules\Workflows\Settings\WorkflowsTab;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;

/**
 * EO-SET-005, EO-WF-001.
 */
final class SettingsStepsTest extends WorkflowsTestCase {

	/**
	 * The built-in workflow's ID.
	 *
	 * @var int
	 */
	private int $builtin = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( DefaultWorkflowInstaller::SETTINGS_OPTION );

		$container = Plugin::instance()->container();
		$container->get( SettingsRegistry::class )->add_schema( new WorkflowsTab( static fn(): WorkflowRepository => $container->get( WorkflowRepository::class ) ) );
		$this->builtin = $this->workflows()->default_workflow_id();

		// Routes from the fresh controller, once.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		$server                    = rest_get_server();
		if ( ! isset( $server->get_routes( 'editorialorbit/v1' )['/editorialorbit/v1/workflows'] ) ) {
			$container->get( WorkflowsController::class )->register_routes();
		}
	}

	/**
	 * The current version number of a workflow.
	 *
	 * @param int $id Workflow.
	 */
	private function version_of( int $id ): int {
		$workflow = Plugin::instance()->container()->get( WorkflowRepository::class )->find( $id );
		$this->assertNotNull( $workflow );

		return $workflow->current_version;
	}

	/**
	 * The detail body's steps.
	 *
	 * @param int $id Workflow.
	 * @return list<array<string, mixed>>
	 */
	private function steps_of( int $id ): array {
		$response = $this->call( 'GET', '/workflows/' . $id );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data()['steps'];
	}

	/**
	 * The built-in set is listed with its steps and people.
	 *
	 * @covers TC-WF-001
	 * @covers TC-SET-005
	 */
	public function test_list_and_detail_of_the_built_in_set(): void {
		$this->sign_in( 'administrator' );

		$list = $this->call( 'GET', '/workflows' );
		$this->assertSame( 200, $list->get_status() );
		$rows = array_values( array_filter( $list->get_data(), fn( array $row ): bool => $row['id'] === $this->builtin ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Review and approve', $rows[0]['name'] );
		$this->assertTrue( $rows[0]['is_default'] );
		$this->assertTrue( $rows[0]['is_builtin'] );
		$this->assertTrue( $rows[0]['is_active'] );
		$this->assertSame( 2, $rows[0]['steps_count'] );
		$this->assertSame( array( 'post' ), $rows[0]['post_types'] );
		$this->assertSame( 0, $rows[0]['in_flight'] );

		$steps = $this->steps_of( $this->builtin );
		$this->assertSame( array( 'draft', 'approval' ), array_column( $steps, 'step_key' ) );
		$this->assertSame( array( 'type' => 'author' ), array_diff_key( $steps[0]['assignees'][0], array( 'name' => true ) ) );
		$this->assertFalse( $steps[0]['is_approval'] );
		$this->assertSame( 'role', $steps[1]['assignees'][0]['type'] );
		$this->assertSame( 'eorb_approver', $steps[1]['assignees'][0]['value'] );
		$this->assertNotSame( '', $steps[1]['assignees'][0]['name'] );
		$this->assertTrue( $steps[1]['is_approval'] );
	}

	/**
	 * Free: renaming and changing who approves saves a new version.
	 *
	 * @covers TC-WF-001b
	 * @covers TC-SET-005b
	 */
	public function test_free_edit_publishes_a_new_version(): void {
		$this->sign_in( 'administrator' );
		$approver = self::factory()->user->create(
			array(
				'role'         => 'eorb_approver',
				'display_name' => 'Priya Nair',
			)
		);
		$team     = Plugin::instance()->container()->get( TeamService::class )->create( 'Lumen Legal', '', array() );
		$before   = $this->version_of( $this->builtin );
		$steps    = $this->steps_of( $this->builtin );

		$steps[1]['assignees'] = array(
			array(
				'type'  => 'user',
				'value' => $approver,
			),
			array(
				'type'  => 'team',
				'value' => $team->id,
			),
		);
		$response              = $this->call(
			'PUT',
			'/workflows/' . $this->builtin,
			array(
				'name'  => 'Blog review',
				'steps' => $steps,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 'Blog review', $data['name'] );
		$this->assertSame( $before + 1, $data['version'] );
		$this->assertSame( 0, $data['migrated_runs'] );
		$this->assertSame( array( 'Priya Nair', 'Lumen Legal' ), array_column( $data['steps'][1]['assignees'], 'name' ) );

		// The earlier version is unchanged (versions are immutable).
		$old = $this->call( 'GET', '/workflows/' . $this->builtin, array( 'version' => $before ) )->get_data();
		$this->assertSame( 'eorb_approver', $old['steps'][1]['assignees'][0]['value'] );

		// Saving the same thing again doesn't add a version.
		$this->call( 'PUT', '/workflows/' . $this->builtin, array( 'name' => 'Blog review' ) );
		$this->assertSame( $before + 1, $this->version_of( $this->builtin ) );
	}

	/**
	 * Approvers must be able to approve; the author can't approve their own task (WF rule 6).
	 *
	 * @covers TC-SET-005
	 */
	public function test_approver_checks(): void {
		$this->sign_in( 'administrator' );
		$writer = self::factory()->user->create( array( 'role' => 'eorb_writer' ) );
		$steps  = $this->steps_of( $this->builtin );

		foreach ( array(
			array(
				'type'  => 'user',
				'value' => $writer,
			),
			array( 'type' => 'author' ),
			array(
				'type'  => 'role',
				'value' => 'subscriber',
			),
			array(
				'type'  => 'team',
				'value' => 999999,
			),
		) as $assignee ) {
			$steps[1]['assignees'] = array( $assignee );
			$response              = $this->call( 'PUT', '/workflows/' . $this->builtin, array( 'steps' => $steps ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $assignee ) );
			$failed = (array) ( $response->get_data()['data']['steps'] ?? array() );
			$this->assertArrayHasKey( 'assignees', (array) ( $failed[1] ?? array() ), (string) wp_json_encode( $assignee ) );
		}

		$steps[1]['assignees'] = array();
		$response              = $this->call( 'PUT', '/workflows/' . $this->builtin, array( 'steps' => $steps ) );
		$this->assertSame( 400, $response->get_status() );

		$response = $this->call( 'PUT', '/workflows/' . $this->builtin, array( 'name' => str_repeat( 'x', 101 ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'name', $response->get_data()['data']['params'] );
	}

	/**
	 * Without `eorb_manage_workflows` every change is refused.
	 *
	 * @covers TC-WF-001g
	 * @covers TC-SET-005h
	 */
	public function test_people_without_the_capability_are_refused(): void {
		$this->sign_in( 'editor' );

		$this->assertSame( 403, $this->call( 'PUT', '/workflows/' . $this->builtin, array( 'name' => 'Mine' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/workflows/' . $this->builtin )->get_status() );
		$this->assertSame( 403, $this->call( 'PUT', '/settings/workflows', array( 'values' => array( 'gated_post_types' => array( 'page' ) ) ) )->get_status() );
		$this->assertSame( 'Review and approve', Plugin::instance()->container()->get( WorkflowRepository::class )->find( $this->builtin )?->name );
	}

	/**
	 * The `workflows` settings tab reads, saves and validates.
	 *
	 * @covers TC-SET-005
	 * @covers TC-SET-005b
	 */
	public function test_settings_tab_saves_gated_post_types(): void {
		$this->sign_in( 'administrator' );

		$read = $this->call( 'GET', '/settings/workflows' );
		$this->assertSame( 200, $read->get_status() );
		$values = $read->get_data()['values'];
		$this->assertSame( array( 'post' ), $values['gated_post_types'] );
		$this->assertSame( $this->builtin, $values['default_workflow_id'] );
		$this->assertSame( 30, $values['editor_poll_seconds'] );
		$this->assertTrue( $values['self_approval_admins'] );
		$this->assertTrue( $values['classic_metabox'] );

		$saved = $this->call(
			'PUT',
			'/settings/workflows',
			array(
				'values' => array(
					'gated_post_types' => array( 'post', 'page' ),
					'require_brief'    => array( 'page' => true ),
				),
			)
		);
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->assertSame( array( 'post', 'page' ), $saved->get_data()['values']['gated_post_types'] );
		$this->assertSame( array( 'page' => true ), $saved->get_data()['values']['require_brief'] );

		$list = $this->call( 'GET', '/workflows' )->get_data();
		$row  = array_values( array_filter( $list, fn( array $item ): bool => $item['id'] === $this->builtin ) )[0];
		$this->assertSame( array( 'post', 'page' ), $row['post_types'] );

		// A new Page task now starts a run (it needs approval).
		$this->assertNotNull( $this->run_of( $this->make_task( array( 'post_type' => 'page' ) ) ) );

		$bad = $this->call(
			'PUT',
			'/settings/workflows',
			array(
				'values' => array(
					'gated_post_types'    => array( 'attachment' ),
					'editor_poll_seconds' => 5,
					'default_workflow_id' => 999999,
				),
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( array( 'gated_post_types', 'editor_poll_seconds', 'default_workflow_id' ), array_keys( $bad->get_data()['data']['params'] ) );
	}

	/**
	 * Pro: duplicate, set as default, turn off and delete.
	 *
	 * @covers TC-SET-005d
	 * @covers TC-SET-005g
	 */
	public function test_pro_duplicate_default_deactivate_delete(): void {
		$this->sign_in( 'administrator' );

		$copy = $this->call( 'POST', '/workflows/' . $this->builtin . '/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$copy_id = (int) $copy->get_data()['id'];
		$this->assertSame( 'Review and approve (copy)', $copy->get_data()['name'] );
		$this->assertFalse( $copy->get_data()['is_builtin'] );
		$this->assertCount( 2, $copy->get_data()['steps'] );

		// Built-in and default sets can't be deleted or turned off.
		$this->assertSame( 'eorb_workflow_builtin', $this->call( 'DELETE', '/workflows/' . $this->builtin )->get_data()['code'] );
		$off = $this->call( 'PATCH', '/workflows/' . $this->builtin, array( 'is_active' => false ) );
		$this->assertSame( 409, $off->get_status() );
		$this->assertSame( 'eorb_last_default', $off->get_data()['code'] );

		// Make the copy the default; new tasks use it.
		$default = $this->call( 'PATCH', '/workflows/' . $copy_id, array( 'is_default' => true ) );
		$this->assertSame( 200, $default->get_status(), (string) wp_json_encode( $default->get_data() ) );
		$this->assertTrue( $default->get_data()['is_default'] );
		$this->assertSame( $copy_id, $this->workflows()->default_workflow_id() );
		$this->assertSame( $copy_id, $this->call( 'GET', '/settings/workflows' )->get_data()['values']['default_workflow_id'] );

		$task_id = $this->make_task();
		$this->assertSame( $copy_id, $this->run_of( $task_id )?->workflow_id );

		// In use: refused, Turn off offered.
		$in_use = $this->call( 'DELETE', '/workflows/' . $copy_id );
		$this->assertSame( 409, $in_use->get_status() );
		$this->assertSame( 'eorb_workflow_in_use', $in_use->get_data()['code'] );
		$this->assertSame( 1, $in_use->get_data()['data']['in_flight'] );
		$this->assertStringContainsString( 'Turn it off instead', $in_use->get_data()['message'] );

		// Back to the built-in default; turn the copy off and on.
		$this->assertSame( 200, $this->call( 'PATCH', '/workflows/' . $this->builtin, array( 'is_default' => true ) )->get_status() );
		$turned_off = $this->call( 'PATCH', '/workflows/' . $copy_id, array( 'is_active' => false ) );
		$this->assertSame( 200, $turned_off->get_status() );
		$this->assertFalse( $turned_off->get_data()['is_active'] );
		$active_ids = array_column( $this->call( 'GET', '/workflows', array( 'active' => true ) )->get_data(), 'id' );
		$this->assertNotContains( $copy_id, $active_ids );
		$this->assertSame( 400, $this->call( 'PATCH', '/workflows/' . $copy_id, array( 'is_default' => true ) )->get_status() );

		// An unused copy can be deleted.
		$second  = (int) $this->call( 'POST', '/workflows/' . $this->builtin . '/duplicate', array( 'name' => 'Social post' ) )->get_data()['id'];
		$deleted = $this->call( 'DELETE', '/workflows/' . $second );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertSame( array( 'deleted' => true ), $deleted->get_data() );
		$this->assertSame( 404, $this->call( 'GET', '/workflows/' . $second )->get_status() );
	}

	/**
	 * Pro: a new set starts with Draft and Approval.
	 *
	 * @covers TC-SET-005d
	 */
	public function test_pro_create_starts_with_draft_and_approval(): void {
		$this->sign_in( 'administrator' );

		$created = $this->call( 'POST', '/workflows', array( 'name' => 'Landing page' ) );
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$this->assertSame( 'Landing page', $created->get_data()['name'] );
		$this->assertSame( array( 'draft', 'approval' ), array_column( $created->get_data()['steps'], 'step_key' ) );
		$this->assertFalse( $created->get_data()['is_default'] );
	}
}
