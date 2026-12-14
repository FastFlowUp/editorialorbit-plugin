<?php
/**
 * Tasks routes, the post link and the status sync (M1-T23, M1-T24).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;

/**
 * EO-PLAN-007, EO-PLAN-008, EO-PLAN-033, EO-WF-018, Plan rules 2, 5, 6 and 10.
 */
final class TasksControllerTest extends PlanTestCase {

	/**
	 * `eorb_task_*` hook calls, as [hook, task ID].
	 *
	 * @var array<int, array{0: string, 1: int}>
	 */
	private array $fired = array();

	public function set_up(): void {
		parent::set_up();

		$this->fired = array();
		foreach ( array( 'eorb_task_created', 'eorb_task_updated', 'eorb_task_status_changed', 'eorb_task_archived', 'eorb_task_post_linked', 'eorb_task_post_unlinked' ) as $hook ) {
			add_action(
				$hook,
				function ( Task $task ) use ( $hook ): void {
					$this->fired[] = array( $hook, $task->id );
				}
			);
		}
	}

	/**
	 * Hooks fired, by name.
	 *
	 * @return list<string>
	 */
	private function hooks(): array {
		return array_column( $this->fired, 0 );
	}

	/**
	 * Quick create with a linked post: Draft task, draft post, both sides linked, logged.
	 *
	 * @covers TC-PLAN-008d
	 */
	public function test_create_with_linked_post(): void {
		$editor = $this->sign_in( 'editor' );

		$response = $this->call(
			'POST',
			'/tasks',
			array(
				'title'      => 'Q4 pricing explainer',
				'post_type'  => 'post',
				'planned_at' => '2030-11-12T09:00:00Z',
			)
		);

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$task = $response->get_data();
		$this->assertSame( 'TSK-' . $task['id'], $task['ref'] );
		$this->assertSame( 'draft', $task['status'] );
		$this->assertSame( 'Draft', $task['status_label'] );
		$this->assertSame( 'draft', $task['post_status'] );
		$this->assertSame( '2030-11-12T09:00:00+00:00', $task['planned_at'] );
		$this->assertSame( $editor, $task['author']['id'] );
		$this->assertStringContainsString( 'page=eorb-task', $task['page_url'] );
		$this->assertStringContainsString( 'id=' . $task['id'], $task['page_url'] );
		$this->assertFalse( $task['managed'] );
		$this->assertFalse( $task['detached'] );
		$this->assertTrue( $task['watching'], 'The creator watches a new task (EO-PLAN-036).' );
		$this->assertSame( array(), $task['waiting_on'] );
		$this->assertTrue( $task['can']['edit'] );
		$this->assertTrue( $task['can']['delete'] );

		$post = get_post( (int) $task['post_id'] );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->assertSame( 'Q4 pricing explainer', $post->post_title );
		$this->assertSame( (string) $task['id'], get_post_meta( $post->ID, PostLinker::META_TASK_ID, true ) );

		// Workflows adds run.* and step.* entries when a run starts; Plan's own entries stay in order.
		$task_actions = array_values( array_filter( $this->actions( $task['id'] ), static fn( string $action ): bool => str_starts_with( $action, 'task.' ) ) );
		$this->assertSame( array( 'task.created', 'task.post_linked' ), $task_actions );
		$this->assertSame( array( 'eorb_task_created', 'eorb_task_post_linked' ), $this->hooks() );
	}

	/**
	 * Without "Create linked post", the task has no post.
	 *
	 * @covers TC-PLAN-008e
	 */
	public function test_create_without_post(): void {
		$this->sign_in( 'author' );

		$response = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Social thread',
				'create_post' => false,
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertNull( $response->get_data()['post_id'] );
		$this->assertNull( $response->get_data()['post_status'] );
	}

	/**
	 * Bad input is refused and nothing is created.
	 *
	 * @covers TC-PLAN-008c
	 * @covers TC-SET-002i
	 */
	public function test_create_validation(): void {
		global $wpdb;
		$this->sign_in( 'editor' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_tasks' ) );

		$cases = array(
			'title'     => array( 'title' => '' ),
			'title '    => array( 'title' => str_repeat( 'a', 201 ) ),
			'status'    => array(
				'title'  => 'Ok',
				'status' => 'approved',
			),
			'status '   => array(
				'title'  => 'Ok',
				'status' => 'pitch',
			),
			'post_type' => array(
				'title'     => 'Ok',
				'post_type' => 'page',
			),
		);

		foreach ( $cases as $field => $body ) {
			$response = $this->call( 'POST', '/tasks', $body );
			$this->assertSame( 400, $response->get_status(), $field );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], $field );
			$this->assertArrayHasKey( trim( $field ), $response->get_data()['data']['params'], $field );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->assertSame( $before, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_tasks' ) ) );
	}

	/**
	 * A custom status ordered before In review is a valid starting status (R51a).
	 *
	 * @covers TC-PLAN-008b
	 */
	public function test_create_in_custom_status_before_review(): void {
		$this->sign_in( 'administrator' );
		update_option(
			'eorb_statuses',
			array(
				array(
					'slug'     => 'idea',
					'label'    => 'Idea',
					'color'    => '#123456',
					'position' => -1,
				),
				array(
					'slug'     => 'legal',
					'label'    => 'Legal',
					'color'    => '#123456',
					'position' => 10,
				),
			)
		);
		Plugin::instance()->container()->get( \EditorialOrbit\Core\Statuses\StatusRegistry::class )->flush();
		Plugin::instance()->container()->get( \EditorialOrbit\Core\Statuses\StatusRegistry::class )->register_post_statuses();

		$ok = $this->call(
			'POST',
			'/tasks',
			array(
				'title'  => 'Idea',
				'status' => 'idea',
			)
		);
		$this->assertSame( 201, $ok->get_status() );
		$this->assertSame( 'eorb-idea', $ok->get_data()['post_status'] );

		$late = $this->call(
			'POST',
			'/tasks',
			array(
				'title'  => 'Late',
				'status' => 'legal',
			)
		);
		$this->assertSame( 400, $late->get_status() );
	}

	/**
	 * Users without `eorb_create_tasks` can't create; signed out gets 401.
	 *
	 * @covers TC-PLAN-008i
	 */
	public function test_approver_cannot_create(): void {
		$this->assertSame( 401, $this->call( 'POST', '/tasks', array( 'title' => 'x' ) )->get_status() );

		$this->sign_in( 'eorb_approver' );
		$response = $this->call( 'POST', '/tasks', array( 'title' => 'x' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
	}

	/**
	 * Linking a post that another task has is refused.
	 *
	 * @covers TC-PLAN-008f
	 */
	public function test_link_post_already_linked(): void {
		$this->sign_in( 'editor' );
		$first  = $this->repository()->get( $this->make_task() );
		$second = $this->make_task( array( 'create_post' => false ) );

		$response = $this->call( 'POST', '/tasks/' . $second . '/post', array( 'post_id' => $first?->post_id ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_post_already_linked', $response->get_data()['code'] );
	}

	/**
	 * "Link existing post" searches with `eorb_without_task=1`: posts that already belong to a
	 * task aren't offered; without the parameter core's list is unchanged.
	 *
	 * @covers TC-PLAN-008l
	 */
	public function test_link_search_leaves_out_posts_with_a_task(): void {
		$this->sign_in( 'editor' );
		$linked = (int) $this->repository()->get( $this->make_task() )?->post_id;
		// A post whose task let it go (a new post gets its task at once, EO-WF-018).
		$free = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Harvest notes free',
			)
		);
		$own  = $this->repository()->find_by_post( $free );
		if ( null !== $own ) {
			\EditorialOrbit\Plugin::instance()->container()->get( \EditorialOrbit\Modules\Plan\Tasks\PostLinker::class )->unlink( $own, 'manual' );
		}
		$this->assertNull( $this->repository()->find_by_post( $free ) );
		wp_update_post(
			array(
				'ID'         => $linked,
				'post_title' => 'Harvest notes linked',
			)
		);
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, rebuilt with the parameter.
		rest_get_server();

		$ids = static function ( bool $without ): array {
			$request = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
			$request->set_query_params(
				array_merge(
					array(
						'search' => 'Harvest notes',
						'status' => 'draft,pending,future,private,publish',
					),
					$without ? array( 'eorb_without_task' => '1' ) : array()
				)
			);
			$response = rest_get_server()->dispatch( $request );

			return array_map( static fn( array $post ): int => (int) $post['id'], (array) $response->get_data() );
		};

		$this->assertEqualsCanonicalizing( array( $linked, $free ), $ids( false ) );
		$this->assertSame( array( $free ), $ids( true ) );
		$this->assertArrayHasKey( 'eorb_without_task', rest_get_server()->get_routes()['/wp/v2/posts'][0]['args'] );
	}

	/**
	 * Linking a post of a type that isn't gated is refused.
	 *
	 * @covers TC-PLAN-008g
	 */
	public function test_link_post_not_gated(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task( array( 'create_post' => false ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$response = $this->call( 'POST', '/tasks/' . $task . '/post', array( 'post_id' => $page ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_post_type_not_gated', $response->get_data()['code'] );
	}

	/**
	 * Link an existing post, unlink it, create one; linking a published post makes the task
	 * Published.
	 *
	 * @covers TC-PLAN-008e
	 */
	public function test_link_unlink_and_create_post(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task( array( 'create_post' => false ) );
		// Published before activation: past the Approval check (M1-T33), so no task of its own.
		$post = GateGuard::allow( 0, fn(): int => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );

		$linked = $this->call( 'POST', '/tasks/' . $task . '/post', array( 'post_id' => $post ) );
		$this->assertSame( 200, $linked->get_status(), (string) wp_json_encode( $linked->get_data() ) );
		$this->assertSame( $post, $linked->get_data()['post_id'] );
		$this->assertSame( 'published', $linked->get_data()['status'] );

		$unlinked = $this->call( 'DELETE', '/tasks/' . $task . '/post' );
		$this->assertSame( 200, $unlinked->get_status() );
		$this->assertNull( $unlinked->get_data()['post_id'] );
		$this->assertSame( '', get_post_meta( $post, PostLinker::META_TASK_ID, true ) );
		$this->assertSame( 404, $this->call( 'DELETE', '/tasks/' . $task . '/post' )->get_status() );

		$other   = $this->make_task( array( 'create_post' => false ) );
		$created = $this->call( 'POST', '/tasks/' . $other . '/post', array( 'create' => true ) );
		$this->assertSame( 200, $created->get_status() );
		$this->assertIsInt( $created->get_data()['post_id'] );

		$this->assertSame( 400, $this->call( 'POST', '/tasks/' . $other . '/post', array() )->get_status() );
		$this->assertContains( 'eorb_task_post_unlinked', $this->hooks() );
	}

	/**
	 * Trashing the linked post unlinks it; the task stays (Plan rule 10).
	 *
	 * @covers TC-PLAN-008e
	 */
	public function test_trashing_the_post_unlinks_it(): void {
		$this->sign_in( 'editor' );
		$task    = $this->repository()->get( $this->make_task() );
		$post_id = (int) $task?->post_id;

		wp_trash_post( $post_id );

		$this->repository()->forget();
		$after = $this->repository()->get( (int) $task?->id );
		$this->assertNotNull( $after );
		$this->assertNull( $after->post_id );
		$this->assertContains( 'task.post_unlinked', $this->actions( $after->id ) );
	}

	/**
	 * A user who can't view the task gets 404, never 403.
	 *
	 * @covers TC-PLAN-033d
	 * @group security
	 */
	public function test_contributor_cannot_see_others_task(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$this->sign_in( 'contributor' );

		$this->assertSame( 404, $this->call( 'GET', '/tasks/' . $task )->get_status() );
		$this->assertSame( 'eorb_not_found', $this->call( 'PATCH', '/tasks/' . $task, array( 'title' => 'x' ) )->get_data()['code'] );
		$this->assertSame( 404, $this->call( 'DELETE', '/tasks/' . $task )->get_status() );
		$this->assertNotContains( $task, array_column( $this->call( 'GET', '/tasks' )->get_data(), 'id' ) );
		$this->assertSame( 404, $this->call( 'GET', '/tasks/999999' )->get_status() );
	}

	/**
	 * Read one task; the creator and the assignee can see it (Plan rule 6).
	 *
	 * @covers TC-PLAN-033d
	 */
	public function test_creator_and_assignee_can_view(): void {
		$contributor = $this->sign_in( 'contributor' );
		$own         = $this->make_task( array( 'create_post' => false ) );
		$this->assertSame( 200, $this->call( 'GET', '/tasks/' . $own )->get_status() );

		$this->sign_in( 'editor' );
		$assigned = $this->make_task(
			array(
				'assignee_id' => $contributor,
				'create_post' => false,
			)
		);

		wp_set_current_user( $contributor );
		$response = $this->call( 'GET', '/tasks/' . $assigned, array( 'include' => array( 'brief', 'run' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $contributor, $response->get_data()['assignee']['id'] );
		$this->assertArrayHasKey( 'avatar', $response->get_data()['assignee'] );
	}

	/**
	 * `can.edit_post` tells the task page whether it may ask `wp/v2` for the draft's address,
	 * so someone who can't edit the post never gets a 403 there (R305).
	 *
	 * @covers TC-PLAN-033d
	 */
	public function test_can_edit_post_flag(): void {
		$contributor = $this->sign_in( 'contributor' );
		$editor      = $this->sign_in( 'editor' );
		$task        = $this->make_task( array( 'assignee_id' => $contributor ) );

		$own = $this->call( 'GET', '/tasks/' . $task )->get_data();
		$this->assertTrue( $own['can']['edit_post'] );

		wp_set_current_user( $contributor );
		$other = $this->call( 'GET', '/tasks/' . $task );
		$this->assertSame( 200, $other->get_status() );
		$this->assertFalse( $other->get_data()['can']['edit_post'] );

		wp_set_current_user( $editor );
		$no_post = $this->make_task( array( 'create_post' => false ) );
		$this->assertFalse( $this->call( 'GET', '/tasks/' . $no_post )->get_data()['can']['edit_post'] );
	}

	/**
	 * PATCH changes fields, logs them and fires `eorb_task_updated`; status moves sync the post.
	 *
	 * @covers TC-PLAN-033g
	 */
	public function test_patch_fields_and_status(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$response = $this->call(
			'PATCH',
			'/tasks/' . $task,
			array(
				'title'      => 'New title',
				'planned_at' => '2031-01-02T10:00:00Z',
				'status'     => 'in-review',
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 'New title', $data['title'] );
		$this->assertSame( 'in-review', $data['status'] );
		$this->assertSame( 'eorb-in-review', get_post_status( (int) $data['post_id'] ) );
		$this->assertSame( 'Q4 pricing explainer', get_the_title( (int) $data['post_id'] ) );

		$actions = $this->actions( $task );
		$this->assertContains( 'task.updated', $actions );
		$this->assertContains( 'task.rescheduled', $actions );
		$this->assertContains( 'task.status_changed', $actions );
		$this->assertContains( 'eorb_task_updated', $this->hooks() );
		$this->assertContains( 'eorb_task_status_changed', $this->hooks() );

		$stale = $this->call(
			'PATCH',
			'/tasks/' . $task,
			array(
				'title'               => 'x',
				'expected_updated_at' => '2001-01-01T00:00:00Z',
			)
		);
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'eorb_conflict', $stale->get_data()['code'] );
	}

	/**
	 * Needs changes and parked statuses can't be set; no post means no move past Draft;
	 * Scheduled and Published come only from the post; a past date needs confirming.
	 *
	 * @covers TC-SET-002i
	 */
	public function test_patch_status_rules(): void {
		$this->sign_in( 'administrator' );
		$task  = $this->make_task( array( 'create_post' => false ) );
		$cases = array(
			array( array( 'status' => 'needs-changes' ), 400, 'rest_invalid_param' ),
			array( array( 'status' => 'pitch' ), 400, 'rest_invalid_param' ),
			array( array( 'status' => 'in-review' ), 409, 'eorb_transition_invalid' ),
			array( array( 'status' => 'published' ), 409, 'eorb_transition_invalid' ),
			array( array( 'planned_at' => '2001-01-01T09:00:00Z' ), 409, 'eorb_confirm_required' ),
		);

		foreach ( $cases as $case ) {
			$response = $this->call( 'PATCH', '/tasks/' . $task, $case[0] );
			$this->assertSame( $case[1], $response->get_status(), (string) wp_json_encode( $case[0] ) );
			$this->assertSame( $case[2], $response->get_data()['code'] );
		}

		$confirmed = $this->call(
			'PATCH',
			'/tasks/' . $task,
			array(
				'planned_at'        => '2001-01-01T09:00:00Z',
				'confirm_past_date' => true,
			)
		);
		$this->assertSame( 200, $confirmed->get_status() );

		$cleared = $this->call( 'PATCH', '/tasks/' . $task, array( 'planned_at' => null ) );
		$this->assertNull( $cleared->get_data()['planned_at'] );
	}

	/**
	 * Publishing the post from the editor makes the task Published and locks it.
	 *
	 * @covers TC-SET-002c
	 */
	public function test_post_publish_syncs_task(): void {
		$this->sign_in( 'administrator' );
		$task    = $this->repository()->get( $this->make_task() );
		$post_id = (int) $task?->post_id;

		// The Approval check (M1-T33) is tested on its own; this test is about the status sync.
		GateGuard::allow(
			$post_id,
			static fn() => wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			)
		);

		$this->repository()->forget();
		$after = $this->repository()->get( (int) $task?->id );
		$this->assertSame( 'published', $after?->status );
		$this->assertNotNull( $after?->published_at );

		$locked = $this->call( 'PATCH', '/tasks/' . $after?->id, array( 'status' => 'draft' ) );
		$this->assertSame( 409, $locked->get_status() );
		$this->assertSame( 'eorb_published_locked', $locked->get_data()['code'] );
	}

	/**
	 * Archive: the creator before In review or `eorb_edit_all_tasks`; archived tasks leave lists.
	 *
	 * @covers TC-PLAN-032
	 */
	public function test_archive(): void {
		$author = $this->sign_in( 'author' );
		$task   = $this->make_task( array( 'create_post' => false ) );

		$this->sign_in( 'author' );
		$this->assertSame( 404, $this->call( 'DELETE', '/tasks/' . $task )->get_status() );

		wp_set_current_user( $author );
		$response = $this->call( 'DELETE', '/tasks/' . $task, array( 'reason' => 'Duplicate' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'archived' => true ), $response->get_data() );
		$this->assertContains( 'task.archived', $this->actions( $task ) );
		$this->assertContains( 'eorb_task_archived', $this->hooks() );

		$this->assertNotContains( $task, array_column( $this->call( 'GET', '/tasks' )->get_data(), 'id' ) );
		$this->assertContains( $task, array_column( $this->call( 'GET', '/tasks', array( 'archived' => 1 ) )->get_data(), 'id' ) );
	}

	/**
	 * Each filter returns only matching tasks.
	 *
	 * @covers TC-PLAN-007c
	 * @covers TC-PLAN-007i
	 */
	public function test_filters(): void {
		global $wpdb;

		$admin  = $this->sign_in( 'administrator' );
		$writer = self::factory()->user->create( array( 'role' => 'author' ) );
		$cat    = self::factory()->category->create();

		$in_review = $this->make_task(
			array(
				'title'      => 'Pricing tiers',
				'planned_at' => '2031-03-10T09:00:00Z',
			)
		);
		$this->assertSame( 200, $this->call( 'PATCH', '/tasks/' . $in_review, array( 'status' => 'in-review' ) )->get_status() );
		$no_post  = $this->make_task(
			array(
				'title'       => 'Social',
				'create_post' => false,
				'assignee_id' => $writer,
			)
		);
		$overdue  = $this->make_task(
			array(
				'title'  => 'Late one',
				'due_at' => '2001-01-01T00:00:00Z',
			)
		);
		$category = $this->make_task( array( 'title' => 'Cat' ) );
		wp_set_post_categories( (int) $this->repository()->get( $category )?->post_id, array( $cat ) );

		// Creators watch their own tasks automatically (EO-PLAN-036): start from no watches.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		$wpdb->delete( $wpdb->prefix . 'eorb_watchers', array( 'user_id' => $admin ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture: a watcher row.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_watchers',
			array(
				'object_type' => 'task',
				'object_id'   => $overdue,
				'user_id'     => $admin,
				'source'      => 'manual',
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		$ids = fn( array $params ): array => array_column( $this->call( 'GET', '/tasks', $params )->get_data(), 'id' );

		$this->assertSame( array( $in_review ), $ids( array( 'status' => array( 'in-review' ) ) ) );
		$this->assertSame( array( $no_post ), $ids( array( 'assignee' => array( $writer ) ) ) );
		$this->assertSame( array( $no_post ), $ids( array( 'no_post' => 1 ) ) );
		$this->assertSame( array( $overdue ), $ids( array( 'overdue' => 1 ) ) );
		$this->assertSame( array( $category ), $ids( array( 'category' => array( $cat ) ) ) );
		$this->assertSame( array( $in_review ), $ids( array( 'search' => 'tiers' ) ) );
		$this->assertSame( array( $no_post ), $ids( array( 'search' => 'TSK-' . $no_post ) ) );
		$this->assertSame( array( $overdue ), $ids( array( 'watched' => 1 ) ) );
		$this->assertSame(
			array( $in_review ),
			$ids(
				array(
					'start' => '2031-03-01T00:00:00Z',
					'end'   => '2031-03-31T23:59:59Z',
				)
			)
		);
		$this->assertContains( $no_post, $ids( array( 'unscheduled' => 1 ) ) );
		$this->assertEqualsCanonicalizing( array( $in_review, $no_post, $overdue, $category ), $ids( array( 'created_by_me' => 1 ) ) );
		$this->assertSame( array(), $ids( array( 'author' => array( $writer ) ) ) );

		$response = $this->call( 'GET', '/tasks', array( 'per_page' => 1 ) );
		$this->assertCount( 1, $response->get_data() );
		$this->assertSame( '4', $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * A one-character search is refused.
	 *
	 * @covers TC-PLAN-007f
	 */
	public function test_short_search_is_refused(): void {
		$this->sign_in( 'editor' );

		$this->assertSame( 400, $this->call( 'GET', '/tasks', array( 'search' => 'p' ) )->get_status() );
	}

	/**
	 * `GET /tasks/filters` lists statuses, gated post types, users, categories and campaigns.
	 *
	 * @covers TC-PLAN-007
	 */
	public function test_filters_route(): void {
		$this->sign_in( 'author' );

		$response = $this->call( 'GET', '/tasks/filters' );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertCount( 6, $data['statuses'] );
		$this->assertSame( array( 'post' ), array_column( $data['post_types'], 'slug' ) );
		$this->assertNotEmpty( $data['users'] );
		$this->assertArrayNotHasKey( 'email', $data['users'][0] );
		$this->assertArrayHasKey( 'campaigns', $data );
	}

	/**
	 * `GET /tasks/filters` lists the active workflows with their current steps, so the Reports
	 * Filters drawer offers its Workflow filter (R661).
	 *
	 * @covers TC-ANA-001d
	 */
	public function test_filters_route_lists_workflows(): void {
		$this->sign_in( 'editor' );
		$repository = Plugin::instance()->container()->get( WorkflowRepository::class );
		// The built-in workflow, installed here rather than left over from activation or other tests.
		( new DefaultWorkflowInstaller( $repository ) )->install();
		$workflow = $repository->find_default() ?? $repository->find_builtin();
		$this->assertNotNull( $workflow );

		$data = $this->call( 'GET', '/tasks/filters' )->get_data();
		$ids  = array_column( $data['workflows'], 'id' );
		$this->assertContains( $workflow->id, $ids );
		$row = $data['workflows'][ (int) array_search( $workflow->id, $ids, true ) ];
		$this->assertSame( $workflow->name, $row['name'] );
		$this->assertNotEmpty( $row['steps'] );
		$this->assertSame( array( 'key', 'name' ), array_keys( $row['steps'][0] ) );

		$repository->update_flags( $workflow->id, array( 'is_active' => 0 ) );
		$data = $this->call( 'GET', '/tasks/filters' )->get_data();
		$this->assertNotContains( $workflow->id, array_column( $data['workflows'], 'id' ) );
	}

	/**
	 * One task per post: autosaves and revisions get none; a second call returns the first.
	 *
	 * @covers TC-WF-018e
	 * @covers TC-WF-018f
	 */
	public function test_ensure_task_is_once_per_post(): void {
		$this->sign_in( 'editor' );
		$linker = Plugin::instance()->container()->get( PostLinker::class );

		$post  = self::factory()->post->create_and_get( array( 'post_status' => 'draft' ) );
		$first = $linker->ensure_task( $post );
		$again = $linker->ensure_task( $post );
		$this->assertNotNull( $first );
		$this->assertSame( $first->id, $again?->id );
		$this->assertSame( 'editor', $first->origin );

		$published = GateGuard::allow( 0, fn() => self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) ) );
		$this->assertNull( $linker->ensure_task( $published ) );

		$revision_id = wp_save_post_revision( $post->ID );
		if ( is_int( $revision_id ) && $revision_id > 0 ) {
			$revision = get_post( $revision_id );
			$this->assertInstanceOf( \WP_Post::class, $revision );
			$this->assertNull( $linker->ensure_task( $revision ) );
		}
	}
}
