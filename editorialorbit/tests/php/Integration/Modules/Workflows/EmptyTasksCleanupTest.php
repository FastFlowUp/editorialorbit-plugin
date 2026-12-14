<?php
/**
 * `eorb_empty_tasks_cleanup`: empty Add New tasks and their drafts go after 7 days (R231).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Plan\Home\HomeServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\GatedPostTasks;
use EditorialOrbit\Modules\Plan\Tasks\Jobs\EmptyTasksCleanupJob;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Plugin;
use WP_Post;

/**
 * Only tasks still untitled, empty and untouched 7 days after Add New are deleted, with their
 * drafts and what was made with them; anything someone did keeps the task. Nothing is logged.
 */
final class EmptyTasksCleanupTest extends WorkflowsTestCase {

	/**
	 * The administrator who presses Add New.
	 *
	 * @var int
	 */
	private int $writer = 0;

	public function set_up(): void {
		parent::set_up();
		$this->writer = $this->sign_in( 'administrator' );
	}

	/**
	 * An Add New task left alone for 8 days is deleted with its draft, its content and its
	 * run; nothing new is logged; the job is scheduled with the module's recurring jobs.
	 *
	 * @covers TC-WF-018i
	 */
	public function test_an_untouched_add_new_task_is_deleted_with_its_draft(): void {
		global $wpdb;

		$task = $this->add_new();
		$this->assertNotNull( $this->run_of( $task->id ), 'Add New starts the run.' );
		$this->age( $task, 8 );
		$logged = $this->activity_count();

		$this->assertSame( 1, $this->job()->run() );

		$this->repository()->forget();
		$this->assertNull( $this->repository()->get( $task->id ) );
		$this->assertNull( get_post( (int) $task->post_id ) );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_contents', $task->id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_workflow_runs', $task->id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->assertSame( $logged, $this->activity_count(), 'Nothing is logged per task.' );

		$this->assertSame( 0, $this->job()->run(), 'A second run finds nothing.' );
	}

	/**
	 * Younger than 7 days: kept.
	 *
	 * @covers TC-WF-018j
	 */
	public function test_a_task_younger_than_seven_days_is_kept(): void {
		$task = $this->add_new();
		$this->age( $task, 6 );

		$this->assertKept( $task );
	}

	/**
	 * A title, saved content, an assignee change or a status change keeps the task.
	 *
	 * @covers TC-WF-018j
	 */
	public function test_tasks_someone_changed_are_kept(): void {
		$titled = $this->add_new();
		$this->service()->update( $titled, array( 'title' => 'A real idea' ) );

		$written = $this->add_new();
		$save    = $this->call(
			'PUT',
			'/tasks/' . $written->id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 200, $save->get_status(), (string) wp_json_encode( $save->get_data() ) );

		$assigned = $this->add_new();
		$this->service()->update( $this->task( $assigned->id ), array( 'assignee_id' => $this->writer ) );

		foreach ( array( $titled, $written, $assigned ) as $task ) {
			$this->age( $task, 8 );
		}

		$this->assertKept( $titled, $written, $assigned );
	}

	/**
	 * A brief, a comment, or activity beyond creation keeps the task, even with nothing else.
	 *
	 * @covers TC-WF-018j
	 */
	public function test_briefs_comments_and_later_activity_keep_the_task(): void {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		$briefed = $this->add_new();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_briefs',
			array(
				'task_id'    => $briefed->id,
				'sections'   => '{}',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);

		$commented = $this->add_new();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_comments',
			array(
				'object_type' => 'task',
				'object_id'   => $commented->id,
				'task_id'     => $commented->id,
				'author_id'   => $this->writer,
				'body'        => 'Is this still on?',
				'created_at'  => $now,
			)
		);

		$watched = $this->add_new();
		Plugin::instance()->container()->get( ActivityLogger::class )->log( 'task.watched', 'task', $watched->id, array( 'task_id' => $watched->id ) );

		foreach ( array( $briefed, $commented, $watched ) as $task ) {
			$this->age( $task, 8 );
		}
		// Activity logged a day after creation still counts as a touch.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_at = %s WHERE task_id = %d AND action = 'task.watched'", $wpdb->prefix . 'eorb_activity', gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ), $watched->id ) );

		$this->assertKept( $briefed, $commented, $watched );
	}

	/**
	 * A draft with text, a post that is no longer a draft, or one edited since: kept.
	 *
	 * @covers TC-WF-018j
	 */
	public function test_posts_with_text_or_changes_are_kept(): void {
		global $wpdb;

		$with_text = $this->add_new();
		$pending   = $this->add_new();
		$edited    = $this->add_new();
		foreach ( array( $with_text, $pending, $edited ) as $task ) {
			$this->age( $task, 8 );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixtures that skip the editor guards.
		$wpdb->update( $wpdb->posts, array( 'post_content' => 'Notes.' ), array( 'ID' => $with_text->post_id ) );
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'pending' ), array( 'ID' => $pending->post_id ) );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), array( 'ID' => $edited->post_id ) );
		// phpcs:enable
		foreach ( array( $with_text, $pending, $edited ) as $task ) {
			clean_post_cache( (int) $task->post_id );
		}

		$this->assertKept( $with_text, $pending, $edited );
	}

	/**
	 * An empty draft from before activation that got its task later (a save, or the backfill)
	 * wasn't made by Add New: kept.
	 *
	 * @covers TC-WF-018j
	 */
	public function test_older_empty_drafts_that_got_a_task_later_are_kept(): void {
		global $wpdb;

		$post_id = $this->empty_draft_without_task();
		$old     = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => $old,
				'post_modified_gmt' => $old,
			),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );

		Plugin::instance()->container()->get( GatedPostTasks::class )->after_insert_post( $post_id, get_post( $post_id ) );
		$this->repository()->forget();
		$task = $this->repository()->find_by_post( $post_id );
		$this->assertNotNull( $task );
		$this->assertSame( 'editor', $task->origin );
		$this->age( $task, 8, false );

		$this->assertKept( $task );
	}

	/**
	 * Assert the job deletes none of these tasks or their posts.
	 *
	 * @param Task ...$tasks Tasks.
	 */
	private function assertKept( Task ...$tasks ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHPUnit style.
		$this->assertSame( 0, $this->job()->run() );

		$this->repository()->forget();
		foreach ( $tasks as $task ) {
			$this->assertNotNull( $this->repository()->get( $task->id ), 'Task ' . $task->id . ' kept.' );
			$this->assertInstanceOf( WP_Post::class, get_post( (int) $task->post_id ), 'Post of task ' . $task->id . ' kept.' );
		}
	}

	/**
	 * Posts › Add New for a post.
	 */
	private function add_new(): Task {
		$task = Plugin::instance()->container()->get( GatedPostTasks::class )->start_from_add_new( 'post', $this->writer );
		$this->assertNotNull( $task );
		$this->assertSame( '', $task->title );

		return $task;
	}

	/**
	 * Move a task, its post and its activity back by some days.
	 *
	 * @param Task $task      Task.
	 * @param int  $days      Days.
	 * @param bool $with_post Also the post's dates.
	 */
	private function age( Task $task, int $days, bool $with_post = true ): void {
		global $wpdb;

		$then = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixtures.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s, updated_at = %s WHERE id = %d', $wpdb->prefix . 'eorb_tasks', $then, $then, $task->id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_at = %s WHERE task_id = %d OR ( object_type = 'task' AND object_id = %d )", $wpdb->prefix . 'eorb_activity', $then, $task->id, $task->id ) );
		if ( $with_post ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET post_date = %s, post_modified = %s, post_modified_gmt = %s WHERE ID = %d', $wpdb->posts, $then, $then, $then, $task->post_id ) );
		}
		// phpcs:enable
		clean_post_cache( (int) $task->post_id );
		$this->repository()->forget();
	}

	/**
	 * An empty draft saved with the gated-post hooks off.
	 */
	private function empty_draft_without_task(): int {
		global $wp_filter;

		$removed = array();
		foreach ( $wp_filter['wp_after_insert_post']->callbacks[10] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof HomeServiceProvider ) {
				$removed[] = $callback['function'];
				remove_action( 'wp_after_insert_post', $callback['function'], 10 );
			}
		}
		add_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
		try {
			return self::factory()->post->create(
				array(
					'post_status'  => 'draft',
					'post_title'   => '',
					'post_content' => '',
					'post_excerpt' => '',
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
			foreach ( $removed as $function ) {
				add_action( 'wp_after_insert_post', $function, 10, 2 );
			}
		}
	}

	/**
	 * Activity rows in all.
	 */
	private function activity_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_activity' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
	}

	/**
	 * The job.
	 */
	private function job(): EmptyTasksCleanupJob {
		return Plugin::instance()->container()->get( EmptyTasksCleanupJob::class );
	}
}
