<?php
/**
 * "Require a campaign" on new tasks (EO-PLAN-030, M1-T108).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Plan\Campaigns\RequireCampaign;
use WP_REST_Request;
use WP_REST_Response;

/**
 * With the setting on, `POST /tasks` and the first REST save of a new gated post need a
 * campaign; existing tasks, imports and code paths outside REST are left alone.
 */
final class RequireCampaignTest extends CampaignsTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->require_campaign( true );
	}

	public function tear_down(): void {
		delete_option( 'eorb_settings_general' );
		parent::tear_down();
	}

	/**
	 * `POST /tasks` without a campaign is refused and creates nothing; with one it saves.
	 *
	 * @covers TC-PLAN-030
	 * @covers TC-PLAN-008j
	 */
	public function test_rest_create_without_a_campaign_is_refused(): void {
		$this->sign_in( 'editor' );
		$before = $this->task_count();

		foreach ( array( array(), array( 'campaign_id' => 0 ), array( 'campaign_id' => null ) ) as $extra ) {
			$response = $this->call( 'POST', '/tasks', $extra + array( 'title' => 'Launch post' ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $extra ) );
			$this->assertSame( RequireCampaign::CODE, $response->get_data()['code'] );
			$this->assertSame( 'Choose a campaign', $response->get_data()['message'] );
			$this->assertArrayHasKey( 'campaign_id', $response->get_data()['data']['params'] );
		}
		$this->assertSame( $before, $this->task_count(), 'Nothing is created.' );
		$this->assertSame( 0, $this->posts_titled( 'Launch post' ), 'No linked post either.' );

		$campaign = $this->make_campaign();
		$created  = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Launch post',
				'campaign_id' => $campaign,
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$this->assertSame( $campaign, $created->get_data()['campaign']['id'] );
	}

	/**
	 * A campaign that doesn't exist is still `rest_invalid_param`, not "required".
	 *
	 * @covers TC-PLAN-030
	 */
	public function test_unknown_campaign_keeps_its_own_error(): void {
		$this->sign_in( 'editor' );

		$response = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Launch post',
				'campaign_id' => 999999,
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * People without `eorb_create_tasks` still get 403 first.
	 *
	 * @covers TC-PLAN-008i
	 */
	public function test_permission_is_checked_before_the_campaign(): void {
		$this->sign_in( 'subscriber' );

		$response = $this->call( 'POST', '/tasks', array( 'title' => 'Launch post' ) );

		$this->assertContains( $response->get_status(), array( 401, 403 ) );
	}

	/**
	 * The first save of a new gated post in a detached editor (core REST) is refused, both a
	 * brand-new post and the block editor's auto-draft; nothing gets a task.
	 *
	 * @covers TC-PLAN-030
	 */
	public function test_first_rest_save_of_a_new_gated_post_is_refused(): void {
		$this->sign_in( 'editor' );
		$before = $this->task_count();

		$created = $this->wp_call(
			'POST',
			'/wp/v2/posts',
			array(
				'title'  => 'Written in the block editor',
				'status' => 'draft',
			)
		);
		$this->assertSame( 400, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$this->assertSame( RequireCampaign::CODE, $created->get_data()['code'] );
		$this->assertSame( 0, $this->posts_titled( 'Written in the block editor' ) );

		// The block editor's Add New: an auto-draft, then its first save.
		$auto_draft = self::factory()->post->create(
			array(
				'post_status' => 'auto-draft',
				'post_title'  => '',
			)
		);
		$first_save = $this->wp_call(
			'POST',
			'/wp/v2/posts/' . $auto_draft,
			array(
				'title'  => 'Auto draft saved',
				'status' => 'draft',
			)
		);
		$this->assertSame( 400, $first_save->get_status(), (string) wp_json_encode( $first_save->get_data() ) );
		$this->assertSame( RequireCampaign::CODE, $first_save->get_data()['code'] );
		$this->assertSame( 'auto-draft', get_post_status( $auto_draft ) );
		$this->assertSame( $before, $this->task_count() );
	}

	/**
	 * Saving a post that already has its task passes; so does a type that isn't gated.
	 *
	 * @covers TC-PLAN-030b
	 */
	public function test_later_saves_and_other_types_pass(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();
		$task     = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'With its post',
				'campaign_id' => $campaign,
			)
		)->get_data();
		$this->assertNotEmpty( $task['post_id'] );

		$saved = $this->wp_call( 'POST', '/wp/v2/posts/' . $task['post_id'], array( 'slug' => 'with-its-post' ) );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );

		$page = $this->wp_call(
			'POST',
			'/wp/v2/pages',
			array(
				'title'  => 'About us',
				'status' => 'draft',
			)
		);
		$this->assertSame( 201, $page->get_status(), 'Pages are not gated by default.' );
	}

	/**
	 * An existing task without a campaign can still be edited, and "No campaign" lists it.
	 *
	 * @covers TC-PLAN-030b
	 */
	public function test_old_tasks_without_a_campaign_still_save_and_filter(): void {
		$this->sign_in( 'editor' );
		$old      = $this->make_task();
		$campaign = $this->make_campaign();
		$in       = $this->make_task( array( 'campaign_id' => $campaign ) );

		$patched = $this->call( 'PATCH', '/tasks/' . $old, array( 'title' => 'Renamed old task' ) );
		$this->assertSame( 200, $patched->get_status(), (string) wp_json_encode( $patched->get_data() ) );
		$this->assertSame( 'Renamed old task', $patched->get_data()['title'] );

		$ids = array_column( $this->call( 'GET', '/tasks', array( 'no_campaign' => 1 ) )->get_data(), 'id' );
		$this->assertContains( $old, $ids );
		$this->assertNotContains( $in, $ids );
	}

	/**
	 * `GET /tasks/filters` tells quick create the campaign is required.
	 *
	 * @covers TC-PLAN-008j
	 */
	public function test_filters_say_the_campaign_is_required(): void {
		$this->sign_in( 'editor' );
		$this->assertTrue( $this->call( 'GET', '/tasks/filters' )->get_data()['require_campaign'] );

		$this->require_campaign( false );
		$this->assertFalse( $this->call( 'GET', '/tasks/filters' )->get_data()['require_campaign'] );
	}

	/**
	 * Imports and code outside REST are not held to the rule: a gated post an importer
	 * inserts gets its task, and the task service (used by importers and templates) creates
	 * campaign-less tasks.
	 *
	 * @covers TC-PLAN-030c
	 */
	public function test_imports_are_not_held_to_the_rule(): void {
		$author = $this->sign_in( 'editor' );

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
				'post_title'  => 'Imported article',
				'post_author' => $author,
			)
		);
		$this->assertIsInt( $post_id );
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$task = $repository->find_by_post( $post_id );
		$this->assertNotNull( $task );
		$this->assertNull( $task->campaign_id );

		$direct = $this->container()->get( TaskService::class )->create(
			array(
				'title'       => 'From an import bundle',
				'create_post' => false,
			)
		);
		$this->assertNull( $direct->campaign_id );
	}

	/**
	 * With the setting off, nothing is required.
	 *
	 * @covers TC-PLAN-030
	 */
	public function test_off_means_optional(): void {
		$this->require_campaign( false );
		$this->sign_in( 'editor' );

		$response = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'No campaign needed',
				'create_post' => false,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$post = $this->wp_call(
			'POST',
			'/wp/v2/posts',
			array(
				'title'  => 'Block editor post',
				'status' => 'draft',
			)
		);
		$this->assertSame( 201, $post->get_status(), (string) wp_json_encode( $post->get_data() ) );
	}

	/**
	 * Posts › Add New opens quick create on the Plan page while the rule is on.
	 *
	 * @covers TC-PLAN-030
	 */
	public function test_add_new_opens_quick_create(): void {
		$user = $this->sign_in( 'editor' );
		$rule = $this->container()->get( RequireCampaign::class );

		$target = $rule->add_new_target( 'post', $user );
		$this->assertNotNull( $target );
		$this->assertStringContainsString( 'page=eorb-plan', $target );
		$this->assertStringContainsString( 'new=task', $target );
		$this->assertNull( $rule->add_new_target( 'page', $user ), 'Not a gated type.' );

		$this->require_campaign( false );
		$this->assertNull( $rule->add_new_target( 'post', $user ) );
	}

	/**
	 * Turn the setting on or off.
	 *
	 * @param bool $on On.
	 */
	private function require_campaign( bool $on ): void {
		$stored                     = get_option( 'eorb_settings_general', array() );
		$stored                     = is_array( $stored ) ? $stored : array();
		$stored['require_campaign'] = $on;
		update_option( 'eorb_settings_general', $stored );
	}

	/**
	 * Dispatch a core REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Full route.
	 * @param array<string, mixed> $params Body.
	 */
	private function wp_call( string $method, string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Tasks in the table.
	 */
	private function task_count(): int {
		$this->container()->get( TaskRepository::class )->forget();

		return count( $this->call( 'GET', '/tasks', array( 'per_page' => 500 ) )->get_data() );
	}

	/**
	 * Posts with a title (any status but auto-draft).
	 *
	 * @param string $title Title.
	 */
	private function posts_titled( string $title ): int {
		$found = get_posts(
			array(
				'post_type'   => 'any',
				'post_status' => array_values( array_diff( array_keys( get_post_stati() ), array( 'auto-draft' ) ) ),
				'title'       => $title,
				'fields'      => 'ids',
			)
		);

		return count( $found );
	}
}
