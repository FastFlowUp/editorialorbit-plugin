<?php
/**
 * Start drafting and "Ask for a brief first" (M1-T49).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Briefs;

use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;
use EditorialOrbit\Tests\Support\ReviewSteps;
use WP_REST_Response;

/**
 * Integration tests for EO-BRF-004 and EO-BRF-005.
 */
final class StartDraftingTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();

		$container = Plugin::instance()->container();
		$briefs    = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof BriefsServiceProvider ) {
				$briefs = $provider;
			}
		}
		if ( null === $briefs ) {
			Plugin::instance()->add_provider( new BriefsServiceProvider() );
		} else {
			$briefs->register( $container );
			$briefs->boot();
		}
		$container->get( BriefRepository::class )->forget();
		delete_option( BriefTemplates::OPTION );
		update_option( 'eorb_settings_workflows', array( 'gated_post_types' => array( 'post', 'page' ) ) );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		delete_option( BriefTemplates::OPTION );
		ReviewSteps::reset_to( 'post' );
		parent::tear_down();
	}

	/**
	 * Turn "Ask for a brief first" on for post types.
	 *
	 * @param array<string, bool> $map Post type => on.
	 */
	private function require_brief( array $map ): void {
		update_option(
			'eorb_settings_workflows',
			array(
				'gated_post_types' => array( 'post', 'page' ),
				'require_brief'    => $map,
			)
		);
	}

	/**
	 * Assert a response status, showing the body on failure.
	 *
	 * @param int              $status   Expected status.
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_status( int $status, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * `POST …/brief/start-drafting`.
	 *
	 * @param int $task_id Task.
	 */
	private function start( int $task_id ): WP_REST_Response {
		return $this->call( 'POST', '/tasks/' . $task_id . '/brief/start-drafting' );
	}

	/**
	 * Take every Briefs provider's "Ask for a brief first" hooks off, as when the module is
	 * off (the test library restores the booted plugin's hooks before each test).
	 */
	private static function remove_brief_hooks(): void {
		global $wp_filter;

		foreach ( array( 'eorb_step_required_fields', 'eorb_status_change_missing' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof BriefsServiceProvider ) {
						remove_filter( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * Recipients of an event on a task.
	 *
	 * @param string $event   Event.
	 * @param int    $task_id Task.
	 * @return list<int>
	 */
	private function notified( string $event, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE event_type = %s AND task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_notifications', $event, $task_id ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * `eorb_tasks.brief_version_at_draft`.
	 *
	 * @param int $task_id Task.
	 */
	private function version_at_draft( int $task_id ): ?int {
		return Plugin::instance()->container()->get( BriefRepository::class )->version_at_draft( $task_id );
	}

	/**
	 * Maya writes a brief on a task assigned to Daniel.
	 *
	 * @param array<string, mixed> $task_input  Task input.
	 * @param array<string, mixed> $sections    Brief sections.
	 * @param string               $daniel_role Daniel's role (an author can't edit Maya's post).
	 * @return array{task: int, maya: int, daniel: int}
	 */
	private function briefed_task( array $task_input = array(), array $sections = array( 'objective' => 'Explain the new pricing tiers' ), string $daniel_role = 'author' ): array {
		$daniel = self::factory()->user->create( array( 'role' => $daniel_role ) );
		$maya   = $this->sign_in( 'editor' );
		$task   = $this->make_task( $task_input + array( 'assignee_id' => $daniel ) );
		$this->assert_status( 201, $this->call( 'PUT', '/tasks/' . $task . '/brief', array( 'sections' => $sections ) ) );

		return array(
			'task'   => $task,
			'maya'   => $maya,
			'daniel' => $daniel,
		);
	}

	/**
	 * Daniel starts drafting: Draft stays, version recorded, post created, Write tab link,
	 * Maya told, logged; a second start is refused.
	 *
	 * @covers TC-BRF-004
	 * @covers TC-BRF-004d
	 * @covers TC-BRF-004f
	 */
	public function test_start_drafting(): void {
		$ids = $this->briefed_task( array( 'create_post' => false ) );
		wp_set_current_user( $ids['daniel'] );

		$brief = $this->call( 'GET', '/tasks/' . $ids['task'] . '/brief' )->get_data();
		$this->assertTrue( $brief['can_start_drafting'] );
		$this->assertFalse( $brief['drafting_started'] );
		$this->assertSame( array(), $brief['missing_required'] );

		$response = $this->start( $ids['task'] );
		$this->assert_status( 200, $response );
		$data = $response->get_data();
		$this->assertSame( 'draft', $data['task']['status'] );
		$this->assertNotNull( $data['task']['post_id'] );
		$this->assertStringContainsString( 'page=eorb-task', $data['edit_url'] );
		$this->assertStringContainsString( 'tab=write', $data['edit_url'] );
		$this->assertStringContainsString( 'tab=write', $data['task']['page_url'] );
		$this->assertSame( 1, $this->version_at_draft( $ids['task'] ) );

		$this->assertSame( array( $ids['maya'] ), $this->notified( 'brief_started', $ids['task'] ) );
		$this->assertContains( 'drafting.started', $this->actions( $ids['task'] ) );
		$this->assertGreaterThan( 0, did_action( 'eorb_drafting_started' ) );

		$brief = $this->call( 'GET', '/tasks/' . $ids['task'] . '/brief' )->get_data();
		$this->assertTrue( $brief['drafting_started'] );
		$this->assertFalse( $brief['can_start_drafting'] );

		$again = $this->start( $ids['task'] );
		$this->assert_status( 409, $again );
		$this->assertSame( 'eorb_transition_invalid', $again->get_data()['code'] );
	}

	/**
	 * Starting your own brief's drafting tells no one.
	 *
	 * @covers TC-BRF-004d
	 */
	public function test_own_brief_not_notified(): void {
		$ids = $this->briefed_task();
		$this->repository()->update( $ids['task'], array( 'assignee_id' => $ids['maya'] ) );
		$this->repository()->forget();

		$this->assert_status( 200, $this->start( $ids['task'] ) );
		$this->assertSame( array(), $this->notified( 'brief_started', $ids['task'] ) );
	}

	/**
	 * A task already linked to a post keeps its post.
	 *
	 * @covers TC-BRF-004b
	 */
	public function test_linked_post_is_kept(): void {
		$ids  = $this->briefed_task( array(), array( 'objective' => 'Explain the new pricing tiers' ), 'editor' );
		$post = $this->task( $ids['task'] )->post_id;
		$this->assertNotNull( $post );
		wp_set_current_user( $ids['daniel'] );

		$response = $this->start( $ids['task'] );
		$this->assert_status( 200, $response );
		$this->assertSame( $post, $response->get_data()['task']['post_id'] );
		$this->assertSame( 'draft', $response->get_data()['task']['status'] );
		$this->assertStringContainsString( 'tab=write', $response->get_data()['task']['page_url'] );
	}

	/**
	 * A required section left empty refuses drafting and lists it.
	 *
	 * @covers TC-BRF-004c
	 */
	public function test_required_section_missing(): void {
		$this->sign_in( 'administrator' );
		$standard = $this->call( 'GET', '/brief-templates' )->get_data()[0];
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/brief-templates',
				array(
					'templates' => array(
						$standard,
						array(
							'name'       => 'Post brief',
							'post_types' => array( 'post' ),
							'sections'   => array_merge(
								$standard['sections'],
								array(
									array(
										'label'    => 'Legal notes',
										'required' => true,
									),
								)
							),
						),
					),
				)
			)
		);

		$ids = $this->briefed_task( array( 'create_post' => false ) );
		wp_set_current_user( $ids['daniel'] );

		$response = $this->start( $ids['task'] );
		$this->assert_status( 409, $response );
		$this->assertSame( 'eorb_brief_incomplete', $response->get_data()['code'] );
		$this->assertSame( array( 'custom_legal_notes' ), array_column( $response->get_data()['data']['missing'], 'key' ) );
		$this->assertSame( 'Legal notes', $response->get_data()['data']['missing'][0]['label'] );
		$this->assertNull( $this->version_at_draft( $ids['task'] ) );
	}

	/**
	 * Not the assignee and no `eorb_edit_all_tasks`: 403.
	 *
	 * @covers TC-BRF-004e
	 */
	public function test_not_assignee_forbidden(): void {
		$ids   = $this->briefed_task();
		$carla = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $carla );

		$response = $this->start( $ids['task'] );
		$this->assertContains( $response->get_status(), array( 403, 404 ), (string) wp_json_encode( $response->get_data() ) );
		$this->assertNull( $this->version_at_draft( $ids['task'] ) );

		wp_set_current_user( 0 );
		$this->assert_status( 401, $this->start( $ids['task'] ) );
	}

	/**
	 * No brief: 409 with the brief missing.
	 *
	 * @covers TC-BRF-004f
	 */
	public function test_no_brief(): void {
		$this->sign_in( 'administrator' );
		$task = $this->make_task();

		$response = $this->start( $task );
		$this->assert_status( 409, $response );
		$this->assertSame( 'eorb_brief_incomplete', $response->get_data()['code'] );
		$this->assertSame( 'brief', $response->get_data()['data']['missing'][0]['type'] );
	}

	/**
	 * "Ask for a brief first" on for Posts: a status change and Submit are refused.
	 *
	 * @covers TC-BRF-005
	 */
	public function test_require_brief_blocks(): void {
		$this->require_brief( array( 'post' => true ) );
		$this->sign_in( 'administrator' );
		$task = $this->make_task();

		$patch = $this->call( 'PATCH', '/tasks/' . $task, array( 'status' => 'in-review' ) );
		$this->assert_status( 409, $patch );
		$this->assertSame( 'eorb_transition_invalid', $patch->get_data()['code'] );
		$this->assertSame( 'Add a brief first.', $patch->get_data()['message'] );
		$this->assertSame( 'brief', $patch->get_data()['data']['missing'][0]['type'] );

		$submit = $this->call( 'POST', '/tasks/' . $task . '/run/submit' );
		$this->assert_status( 409, $submit );
		$this->assertContains( 'brief', array_column( $submit->get_data()['data']['missing'], 'type' ) );
		$this->assertSame( 'draft', $this->task( $task )->status );

		// With a brief it goes through.
		$this->assert_status( 201, $this->call( 'PUT', '/tasks/' . $task . '/brief', array( 'sections' => array( 'objective' => 'Why' ) ) ) );
		$this->repository()->forget();
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task . '/run/submit' ) );
	}

	/**
	 * Setting off: allowed.
	 *
	 * @covers TC-BRF-005b
	 */
	public function test_setting_off_allows(): void {
		$this->sign_in( 'administrator' );
		$task = $this->make_task();

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task . '/run/submit' ) );
	}

	/**
	 * On for Posts, off for Pages: a page task moves on.
	 *
	 * @covers TC-BRF-005c
	 */
	public function test_other_post_type_allowed(): void {
		$this->require_brief(
			array(
				'post' => true,
				'page' => false,
			)
		);
		$this->sign_in( 'administrator' );
		$task = $this->make_task( array( 'post_type' => 'page' ) );

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task . '/run/submit' ) );
	}

	/**
	 * Briefs module off: the setting isn't enforced (BRF rule 5).
	 *
	 * @covers TC-BRF-005f
	 */
	public function test_module_off_not_enforced(): void {
		$this->require_brief( array( 'post' => true ) );
		self::remove_brief_hooks();
		$this->sign_in( 'administrator' );
		$task = $this->make_task();

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task . '/run/submit' ) );
	}
}
