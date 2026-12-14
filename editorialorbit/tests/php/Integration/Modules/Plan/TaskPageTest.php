<?php
/**
 * The task page's server side (M1-T70, M1-T99): the one load call with the full run, the
 * remembered right panel, `eorb_task_page_tabs`, the `eorb-editor&post=` redirect and the
 * boot data.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\Menu;
use EditorialOrbit\Core\Admin\Screen;
use EditorialOrbit\Core\Admin\ScreenRegistry;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Modules\Plan\Admin\TaskPageScreen;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;
use ReflectionMethod;
use WP_REST_Request;
use WP_REST_Response;

/**
 * EO-PLAN-033, EO-WF-021, EO-WF-005.
 */
final class TaskPageTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		delete_option( DefaultWorkflowInstaller::SETTINGS_OPTION );
		remove_all_filters( 'eorb_task_page_tabs' );
		parent::tear_down();
	}

	/**
	 * `GET /tasks/{id}` with `include[]`.
	 *
	 * @param int      $task_id  Task.
	 * @param string[] $includes Includes.
	 */
	private function get_task( int $task_id, array $includes ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/editorialorbit/v1/tasks/' . $task_id );
		$request->set_query_params( array( 'include' => $includes ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * `include[]=run` adds the steps with named assignees and the viewer's actions to `run`,
	 * keeping the summary fields; without it `run` stays the summary.
	 *
	 * @covers TC-WF-021b
	 * @covers TC-WF-005
	 */
	public function test_include_run_carries_the_steps_panel(): void {
		$author = $this->sign_in( 'author' );
		wp_update_user(
			array(
				'ID'           => $author,
				'display_name' => 'Daniel Okafor',
			)
		);
		$id = $this->make_task();

		$response = $this->get_task( $id, array( 'run' ) );
		$this->assertSame( 200, $response->get_status() );
		$run = $response->get_data()['run'];

		$this->assertArrayHasKey( 'current_step', $run, 'The summary stays.' );
		$this->assertArrayHasKey( 'progress', $run );
		$this->assertCount( 2, $run['steps'] );
		$this->assertSame( 'Daniel Okafor', $run['steps'][0]['assignees'][0]['name'] );
		$this->assertSame( 'Daniel Okafor', $run['steps'][0]['run']['assignee']['name'] ?? null );
		$this->assertContains( 'submit', $run['available_actions'] );

		$plain = $this->get_task( $id, array() )->get_data()['run'];
		$this->assertArrayNotHasKey( 'steps', $plain );

		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' )->get_status() );
		$after = $this->get_task( $id, array( 'run' ) )->get_data()['run'];
		$this->assertSame( 'completed', $after['steps'][0]['run']['status'] );
		$this->assertSame( 'Daniel Okafor', $after['steps'][0]['run']['completed_by']['name'] );
		$this->assertSame( 'in_progress', $after['steps'][1]['run']['status'] );
		$this->assertNotContains( 'approve', $after['available_actions'], 'Authors don\'t approve.' );
	}

	/**
	 * A task the user can't view answers 404 on the load call, like one that doesn't exist.
	 *
	 * @covers TC-PLAN-033d
	 * @group security
	 */
	public function test_unknown_or_hidden_task_is_not_found(): void {
		$this->sign_in( 'author' );
		$id = $this->make_task();

		$this->sign_in( 'contributor' );
		$this->assertSame( 404, $this->get_task( $id, array( 'run' ) )->get_status() );
		$this->assertSame( 404, $this->get_task( 999999, array( 'run' ) )->get_status() );
	}

	/**
	 * The collapsed right panel is remembered per user (`eorb_task_page_prefs`).
	 *
	 * @covers TC-PLAN-033c
	 */
	public function test_rail_collapsed_is_remembered(): void {
		$user = $this->sign_in( 'editor' );

		$this->assertFalse( $this->call( 'GET', '/me/preferences' )->get_data()['task_page']['rail_collapsed'] );

		$saved = $this->call( 'PATCH', '/me/preferences', array( 'task_page' => array( 'rail_collapsed' => true ) ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertTrue( $saved->get_data()['task_page']['rail_collapsed'] );
		$this->assertTrue( ( new UserPreferences() )->task_page( $user )['rail_collapsed'] );

		$bad = $this->call( 'PATCH', '/me/preferences', array( 'task_page' => array( 'rail_collapsed' => 'yes' ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertTrue( ( new UserPreferences() )->task_page( $user )['rail_collapsed'], 'Invalid input changes nothing.' );

		$unknown = $this->call( 'PATCH', '/me/preferences', array( 'task_page' => array( 'colour' => true ) ) );
		$this->assertSame( 400, $unknown->get_status() );
	}

	/**
	 * The task page's boot data carries the remembered panel state.
	 *
	 * @covers TC-PLAN-033c
	 */
	public function test_boot_data_has_task_page_prefs(): void {
		$user = $this->sign_in( 'editor' );
		( new UserPreferences() )->update( $user, null, null, array( 'rail_collapsed' => true ) );

		$container = Plugin::instance()->container();
		$menu      = $container->has( Menu::class )
			? $container->get( Menu::class )
			: new Menu( $container->get( ScreenRegistry::class ), $container->get( AssetLoader::class ) );
		$method    = new ReflectionMethod( Menu::class, 'boot_data' );
		$method->setAccessible( true );
		$boot = $method->invoke( $menu, new Screen( 'eorb-task', 'Task', 'eorb_view_plan', 'plan', 'task', 100, true ) );

		$this->assertTrue( $boot['task']['prefs']['rail_collapsed'] );
		// From a link is on unless EORB_DISABLE_EXTERNAL_REQUESTS turns it off (M1-T136).
		$this->assertTrue( $boot['task']['uploads']['from_link'] );
		// Workflows on: the Steps panel shows (TC-WF-005h, R767).
		$this->assertTrue( $boot['task']['workflows'] );
		$this->assertArrayNotHasKey( 'task', $method->invoke( $menu, new Screen( 'eorb-home', 'Home', 'eorb_view_plan', 'plan', 'home' ) ) );
	}

	/**
	 * Tabs: Write · Details · Publish, Related and History under More; add-ons add theirs.
	 *
	 * @covers TC-PLAN-033
	 */
	public function test_tabs_follow_r48_and_the_filter(): void {
		$this->sign_in( 'editor' );
		$task = $this->task( $this->make_task() );

		$tabs = TaskPageScreen::tabs( $task );
		$this->assertSame( array( 'write', 'details', 'publish', 'related', 'history', 'versions' ), array_column( $tabs, 'key' ) );
		$this->assertSame( array( false, false, false, true, true, true ), array_column( $tabs, 'more' ) );

		add_filter(
			'eorb_task_page_tabs',
			static function ( array $tabs ): array {
				$tabs['sites']   = array(
					'label' => 'Sites',
					'more'  => false,
				);
				$tabs['Bad Key'] = array( 'label' => 'Nope' );
				return $tabs;
			}
		);
		$keys = array_column( TaskPageScreen::tabs( $task ), 'key' );
		$this->assertContains( 'sites', $keys );
		$this->assertNotContains( 'Bad Key', $keys );
	}

	/**
	 * `eorb-editor&post=N` opens the task of post N on Write (R44).
	 *
	 * @covers TC-PLAN-033e
	 */
	public function test_editor_post_redirects_to_the_task(): void {
		$this->sign_in( 'editor' );
		$task = $this->task( $this->make_task() );

		$target = (string) TaskPageScreen::editor_target( $task );
		$this->assertStringContainsString( 'page=eorb-task', $target );
		$this->assertStringContainsString( 'id=' . $task->id, $target );
		$this->assertStringContainsString( 'tab=write', $target );
		$this->assertNull( TaskPageScreen::editor_target( null ) );
	}
}
