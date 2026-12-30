<?php
/**
 * A new site: no post type has review steps until an administrator chooses one (R1002).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Plan\Tasks\GatedPostTasks;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostGuard;
use EditorialOrbit\Modules\Workflows\Editor\OutsideEdits;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Support\ReviewSteps;
use WP_REST_Request;

/**
 * WordPress's own screens for posts stay as they are, while tasks, writing, scheduling and
 * publishing work without an approval; turning review steps on for the type applies all of it.
 *
 * @covers TC-WF-018l
 */
final class UngatedPostsTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( 'eorb_settings_workflows' );
	}

	public function test_nothing_is_gated_by_default(): void {
		$linker = $this->linker();
		$this->sign_in( 'administrator' );

		$this->assertSame( array(), $this->call( 'GET', '/settings/workflows' )->get_data()['values']['gated_post_types'] );
		$this->assertSame( array(), $linker->gated_post_types() );
		$this->assertFalse( $linker->is_gated( 'post' ) );
		$this->assertSame( array( 'post' ), $linker->task_post_types(), 'Tasks can still be for posts.' );
		$this->assertFalse( $linker->takes_tasks( 'page' ) );
	}

	/**
	 * Add New, saving, submitting for review and publishing in WordPress: no task, no redirect,
	 * core's `pending`, no approval check.
	 */
	public function test_wordpress_screens_are_left_alone(): void {
		$this->sign_in( 'editor' );

		$this->assertNull( Plugin::instance()->container()->get( GatedPostTasks::class )->start_from_add_new( 'post', get_current_user_id() ) );

		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertNull( $this->repository()->find_by_post( $post_id ) );
		$this->assertStringContainsString( 'post.php?post=' . $post_id, (string) get_edit_post_link( $post_id, 'raw' ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'pending',
			)
		);
		$this->assertSame( 'pending', get_post_status( $post_id ) );
		wp_publish_post( $post_id );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	/**
	 * A task has no run; it is scheduled and published from its page, with nothing said about an
	 * approval in the Activity log.
	 */
	public function test_a_task_is_published_without_approval(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task();
		$this->assertNull( $this->run_of( $task_id ) );

		$body = $this->task_with_run( $task_id );
		$this->assertNull( $body['run'] );

		$response = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'published' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'published', $this->task( $task_id )->status );
		$this->assertSame( 'publish', get_post_status( (int) $this->task( $task_id )->post_id ) );
		$this->assertNotContains( 'gate.passed', $this->actions( $task_id ) );
	}

	public function test_a_task_is_scheduled_without_approval(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task( array( 'planned_at' => '2031-03-02T09:30:00Z' ) );

		$response = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'scheduled' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'future', get_post_status( (int) $this->task( $task_id )->post_id ) );
	}

	/**
	 * A post written in the Write tab keeps WordPress's editor, and an edit there is taken by the
	 * Write tab instead of being overwritten.
	 */
	public function test_edits_in_wordpress_and_in_the_write_tab_never_overwrite_each_other(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task();
		$this->assertSame( 200, $this->write_doc( $task_id, 1 )->get_status() );

		$post_id = (int) $this->task( $task_id )->post_id;
		$this->assertFalse( Plugin::instance()->container()->get( ManagedPostGuard::class )->is_managed( $post_id ) );
		$this->assertFalse( OutsideEdits::pending( $post_id ), 'Our own save is not an outside edit.' );
		$this->assertStringContainsString( 'post.php?post=' . $post_id, (string) get_edit_post_link( $post_id, 'raw' ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'title', 'Title from WordPress' );
		$request->set_param( 'content', "<!-- wp:paragraph -->\n<p>Edited in WordPress.</p>\n<!-- /wp:paragraph -->" );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertTrue( OutsideEdits::pending( $post_id ) );

		$this->assertFalse( $this->task_with_run( $task_id )['managed'], 'Nothing to move to WordPress.' );

		// An open Write tab can't save over it.
		$this->assertSame( 409, $this->write_doc( $task_id, 2 )->get_status() );
		clean_post_cache( $post_id );
		$this->assertStringContainsString( 'Edited in WordPress.', (string) get_post_field( 'post_content', $post_id ) );

		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' )->get_data();
		$this->assertStringContainsString( 'Edited in WordPress.', (string) wp_json_encode( $content['doc'] ) );
		$this->assertSame( 'Title from WordPress', $content['title'] );
		$this->assertFalse( OutsideEdits::pending( $post_id ) );
		$this->assertSame( 200, $this->write_doc( $task_id, $content['version'] )->get_status() );
	}

	/**
	 * Publishing a task whose post was edited in WordPress publishes what WordPress has.
	 */
	public function test_publishing_keeps_an_edit_made_in_wordpress(): void {
		$this->sign_in( 'editor' );
		$task_id = $this->make_task();
		$this->write_doc( $task_id, 1 );
		$post_id = (int) $this->task( $task_id )->post_id;
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<p>Edited in WordPress.</p>',
			)
		);

		$this->assertSame( 200, $this->call( 'PATCH', '/tasks/' . $task_id, array( 'status' => 'published' ) )->get_status() );
		clean_post_cache( $post_id );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertStringContainsString( 'Edited in WordPress.', (string) get_post_field( 'post_content', $post_id ) );
	}

	/**
	 * Turning review steps on for Posts applies to tasks that were already there: they get their
	 * steps when opened, and one that was Approved without steps goes to In review.
	 */
	public function test_turning_review_steps_on_applies_to_open_tasks(): void {
		$this->sign_in( 'editor' );
		$draft    = $this->make_task();
		$approved = $this->make_task();
		$this->call( 'PATCH', '/tasks/' . $approved, array( 'status' => 'approved' ) );
		$before = $this->task( $approved )->status;
		$this->write_doc( $draft, 1 );

		ReviewSteps::on_for( 'post' );

		$this->assertIsArray( $this->task_with_run( $draft )['run'] );
		$this->assertNotNull( $this->run_of( $draft ) );
		$this->assertTrue( Plugin::instance()->container()->get( ManagedPostGuard::class )->is_managed( (int) $this->task( $draft )->post_id ) );

		$body = $this->task_with_run( $approved );
		$this->assertSame( 'approved' === $before ? 'in_review' : $before, $body['status'] );
		$this->assertNotSame( 200, $this->call( 'PATCH', '/tasks/' . $approved, array( 'status' => 'published' ) )->get_status(), 'Publishing waits for the approval now.' );
	}

	/**
	 * Save a document in the Write tab.
	 *
	 * @param int $task_id Task.
	 * @param int $version Expected version.
	 */
	private function write_doc( int $task_id, int $version ): \WP_REST_Response {
		return $this->call(
			'PUT',
			'/tasks/' . $task_id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => $version,
			)
		);
	}

	/**
	 * `GET /tasks/{id}?include[]=run`, as the task page reads it.
	 *
	 * @param int $task_id Task.
	 * @return array<string, mixed>
	 */
	private function task_with_run( int $task_id ): array {
		$this->repository()->forget();
		$request = new WP_REST_Request( 'GET', '/editorialorbit/v1/tasks/' . $task_id );
		$request->set_param( 'include', array( 'run' ) );

		return (array) rest_get_server()->dispatch( $request )->get_data();
	}

	/**
	 * The post linker in use.
	 */
	private function linker(): PostLinker {
		return Plugin::instance()->container()->get( PostLinker::class );
	}
}
