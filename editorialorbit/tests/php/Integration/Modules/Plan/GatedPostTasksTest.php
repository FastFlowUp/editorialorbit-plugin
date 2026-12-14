<?php
/**
 * Gated posts always have a task (EO-WF-018, M1-T36).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Home\HomeServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\GatedPostTasks;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Plugin;
use RuntimeException;
use WP_REST_Request;

/**
 * Auto-create on save, `pending` → `eorb-in-review`, and Add New.
 */
final class GatedPostTasksTest extends PlanTestCase {

	/**
	 * Create a post with the gated-post hooks off, as if it existed before activation.
	 *
	 * @param array<string, mixed> $args Post fields.
	 */
	private function post_before_activation( array $args ): int {
		global $wp_filter;

		$removed = array();
		foreach ( $wp_filter['wp_after_insert_post']->callbacks[10] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof HomeServiceProvider ) {
				$removed[] = $callback['function'];
				remove_action( 'wp_after_insert_post', $callback['function'], 10 );
			}
		}
		try {
			return self::factory()->post->create( $args );
		} finally {
			foreach ( $removed as $function ) {
				add_action( 'wp_after_insert_post', $function, 10, 2 );
			}
		}
	}

	/**
	 * A published post. New posts on gated types can't be published past the Approval check
	 * (M1-T33), so the fixture takes a gate pass, like content published before activation.
	 *
	 * @param array<string, mixed> $args More post fields.
	 */
	private function published_post( array $args = array() ): int {
		return GateGuard::allow( 0, fn(): int => self::factory()->post->create( $args + array( 'post_status' => 'publish' ) ) );
	}

	/**
	 * Published posts get no task; unpublished posts from before activation get one on their
	 * next save, not before.
	 *
	 * @covers TC-WF-018b
	 */
	public function test_published_posts_get_no_task_and_old_drafts_get_one_on_next_save(): void {
		$this->sign_in( 'editor' );

		$draft     = $this->post_before_activation( array( 'post_status' => 'draft' ) );
		$published = $this->published_post();

		$this->assertNull( $this->repository()->find_by_post( $draft ) );
		$this->assertNull( $this->repository()->find_by_post( $published ) );

		wp_update_post(
			array(
				'ID'         => $draft,
				'post_title' => 'Saved again',
			)
		);

		$task = $this->repository()->find_by_post( $draft );
		$this->assertNotNull( $task );
		$this->assertSame( 'editor', $task->origin );
		$this->assertSame( 'draft', $task->status );
	}

	/**
	 * Updating an already-published post without a run is allowed and creates no task.
	 *
	 * @covers TC-WF-018c
	 */
	public function test_updating_a_published_post_is_allowed(): void {
		$this->sign_in( 'editor' );
		$published = $this->published_post();

		$result = wp_update_post(
			array(
				'ID'           => $published,
				'post_content' => 'Updated',
			),
			true
		);

		$this->assertSame( $published, $result );
		$this->assertSame( 'publish', get_post_status( $published ) );
		$this->assertNull( $this->repository()->find_by_post( $published ) );
	}

	/**
	 * Autosaves, revisions and auto-drafts create no task.
	 *
	 * @covers TC-WF-018e
	 */
	public function test_autosave_revision_and_auto_draft_create_no_task(): void {
		$this->sign_in( 'editor' );
		$auto = self::factory()->post->create( array( 'post_status' => 'auto-draft' ) );
		$this->assertNull( $this->repository()->find_by_post( $auto ) );

		$post     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$autosave = wp_create_post_autosave(
			array(
				'post_ID'      => $post,
				'post_title'   => 'Autosaved',
				'post_content' => 'Autosaved body',
				'post_type'    => 'post',
			)
		);

		$this->assertIsInt( $autosave );
		$this->assertNull( $this->repository()->find_by_post( $autosave ) );
	}

	/**
	 * Saving the same new post twice still ends with exactly one task.
	 *
	 * @covers TC-WF-018f
	 */
	public function test_two_saves_leave_one_task(): void {
		global $wpdb;

		$this->sign_in( 'editor' );
		$post = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Second save',
			)
		);
		$hooks = Plugin::instance()->container()->get( GatedPostTasks::class );
		$hooks->after_insert_post( $post, get_post( $post ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $wpdb->prefix . 'eorb_tasks', $post ) );
		$this->assertSame( 1, $count );
	}

	/**
	 * Core `pending` on a gated type becomes `eorb-in-review` and the task is In review;
	 * types that aren't gated keep `pending`.
	 *
	 * @covers TC-WF-018
	 */
	public function test_pending_becomes_in_review_on_gated_types(): void {
		$this->sign_in( 'editor' );

		$post = self::factory()->post->create( array( 'post_status' => 'pending' ) );
		$this->assertSame( 'eorb-in-review', get_post_status( $post ) );
		$this->assertSame( 'in-review', $this->repository()->find_by_post( $post )?->status );

		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'pending',
			)
		);
		$this->assertSame( 'pending', get_post_status( $page ) );
		$this->assertNull( $this->repository()->find_by_post( $page ) );
	}

	/**
	 * Add New for a gated type creates a task linked to a new draft post; not for other types
	 * or users who can't create tasks. The task is "Untitled" until the post gets a title (R96).
	 *
	 * @covers TC-WF-018
	 */
	public function test_add_new_creates_a_task_with_a_draft_post(): void {
		$hooks  = Plugin::instance()->container()->get( GatedPostTasks::class );
		$editor = $this->sign_in( 'editor' );

		$task = $hooks->start_from_add_new( 'post', $editor );

		$this->assertNotNull( $task );
		$this->assertNotNull( $task->post_id );
		$this->assertSame( 'draft', get_post_status( (int) $task->post_id ) );
		$this->assertSame( 'editor', $task->origin );
		$this->assertSame( $editor, $task->created_by );

		$this->assertNull( $hooks->start_from_add_new( 'page', $editor ) );

		// R96: stored empty, shown as "Untitled" until the writer types a title.
		$this->assertSame( '', $task->title );
		$this->assertSame( 'Untitled', $task->display_title() );
		$shape = $this->call( 'GET', '/tasks/' . $task->id )->get_data();
		$this->assertSame( '', $shape['title'] );
		$this->assertSame( 'Untitled', $shape['display_title'] );

		// A normal create still needs a title.
		$this->assertSame( 400, $this->call( 'POST', '/tasks', array( 'title' => '', 'post_type' => 'post' ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.

		wp_update_post(
			array(
				'ID'         => (int) $task->post_id,
				'post_title' => 'Lumen 3.0 launch FAQ',
			)
		);
		$this->repository()->forget();
		$titled = $this->repository()->get( $task->id );
		$this->assertSame( 'Lumen 3.0 launch FAQ', $titled?->title );
		$this->assertSame( 'Lumen 3.0 launch FAQ', $titled?->display_title() );

		// Once titled, the task's title no longer follows the post.
		wp_update_post(
			array(
				'ID'         => (int) $task->post_id,
				'post_title' => 'Renamed in the editor',
			)
		);
		$this->repository()->forget();
		$this->assertSame( 'Lumen 3.0 launch FAQ', $this->repository()->get( $task->id )?->title );

		$subscriber = $this->sign_in( 'subscriber' );
		$this->assertNull( $hooks->start_from_add_new( 'post', $subscriber ) );
	}

	/**
	 * Unpublishing a post published before activation is allowed and gives it a task (it is
	 * now unpublished); publishing it again needs the Approval check.
	 *
	 * @covers TC-WF-018d
	 */
	public function test_unpublish_then_republish_needs_the_gate(): void {
		$this->sign_in( 'editor' );
		$published = $this->published_post( array( 'post_title' => 'Old launch post' ) );

		$this->assertSame( 200, $this->core( 'POST', '/posts/' . $published, array( 'status' => 'draft' ) )->get_status() );
		$this->assertSame( 'draft', get_post_status( $published ) );
		$task = $this->repository()->find_by_post( $published );
		$this->assertNotNull( $task );

		$again = $this->core( 'POST', '/posts/' . $published, array( 'status' => 'publish' ) );
		$this->assertSame( 403, $again->get_status() );
		$this->assertSame( 'eorb_publish_gate', $again->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $published ) );
	}

	/**
	 * A post another app creates through `wp/v2` gets its task and run; `pending` arrives as
	 * In review. Pages (not gated) get none.
	 *
	 * @covers TC-WF-018
	 */
	public function test_rest_creates_get_a_task(): void {
		$this->sign_in( 'editor' );

		$draft = $this->core( 'POST', '/posts', array( 'title' => 'From the app', 'status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( 201, $draft->get_status() );
		$task = $this->repository()->find_by_post( (int) $draft->get_data()['id'] );
		$this->assertNotNull( $task );
		$this->assertSame( 'From the app', $task->title );
		$this->assertSame( 'draft', $task->status );
		$this->assertNotNull( $this->call( 'GET', '/tasks/' . $task->id, array( 'include' => array( 'run' ) ) )->get_data()['run'] ?? null );

		$pending = $this->core( 'POST', '/posts', array( 'title' => 'Ready to check', 'status' => 'pending' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( 201, $pending->get_status() );
		$this->assertSame( 'eorb-in-review', get_post_status( (int) $pending->get_data()['id'] ) );
		$this->assertSame( 'in-review', $this->repository()->find_by_post( (int) $pending->get_data()['id'] )?->status );

		$page = $this->core( 'POST', '/pages', array( 'title' => 'About', 'status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( 201, $page->get_status() );
		$this->assertNull( $this->repository()->find_by_post( (int) $page->get_data()['id'] ) );
	}

	/**
	 * Posts › Add New for a gated type opens the new task on its Write tab.
	 *
	 * @covers TC-WF-018
	 */
	public function test_add_new_opens_the_task_on_write(): void {
		$this->sign_in( 'editor' );
		$hooks = Plugin::instance()->container()->get( GatedPostTasks::class );
		$stop  = static function ( $location ): void {
			throw new RuntimeException( esc_url_raw( (string) $location ) );
		};
		add_filter( 'wp_redirect', $stop );
		$_GET['post_type'] = 'post';

		try {
			$hooks->on_post_new();
			$this->fail( 'Add New did not redirect.' );
		} catch ( RuntimeException $redirect ) {
			$location = $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
			unset( $_GET['post_type'] );
		}

		$this->assertStringContainsString( 'page=eorb-task', $location );
		$this->assertStringContainsString( 'tab=write', $location );
		$this->assertSame( 1, preg_match( '/[?&]id=(\d+)/', $location, $match ) );
		$task = $this->repository()->get( (int) $match[1] );
		$this->assertNotNull( $task?->post_id );
		$this->assertSame( 'draft', get_post_status( (int) $task->post_id ) );
	}

	/**
	 * A core `wp/v2` request.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under `wp/v2`.
	 * @param array<string, mixed> $params JSON body.
	 */
	private function core( string $method, string $path, array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wp/v2' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );

		return rest_get_server()->dispatch( $request );
	}
}
