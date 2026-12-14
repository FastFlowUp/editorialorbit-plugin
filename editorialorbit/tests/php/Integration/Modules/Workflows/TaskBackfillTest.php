<?php
/**
 * `wp editorialorbit tasks backfill`: tasks for unpublished posts from before EditorialOrbit (R230).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Plan\Home\HomeServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\Cli\TasksCommand;
use EditorialOrbit\Modules\Plan\Tasks\TaskBackfill;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Plugin;
use InvalidArgumentException;

/**
 * Drafts and posts waiting for review get a task (with its run and its text) in batches,
 * through the same path as a save; published, scheduled and private posts and posts of types
 * that aren't gated are left alone; the dry run counts without creating anything.
 */
final class TaskBackfillTest extends WorkflowsTestCase {

	/**
	 * Counts, then batches of 2 over 3 unpublished posts; published ones are left alone.
	 *
	 * @covers TC-WF-018g
	 */
	public function test_unpublished_posts_get_tasks_in_batches_and_published_are_left_alone(): void {
		$this->sign_in( 'administrator' );

		$draft     = $this->old_post(
			array(
				'post_status'  => 'draft',
				'post_content' => '<p>Kept text.</p>',
			)
		);
		$pending   = $this->old_post( array( 'post_status' => 'pending' ) );
		$second    = $this->old_post( array( 'post_status' => 'draft' ) );
		$published = $this->old_post( array( 'post_status' => 'publish' ) );
		$private   = $this->old_post( array( 'post_status' => 'private' ) );
		$future    = $this->old_post(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ),
			)
		);
		$page      = $this->old_post(
			array(
				'post_status' => 'draft',
				'post_type'   => 'page',
			)
		);
		$has_task  = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertNotNull( $this->repository()->find_by_post( $has_task ) );

		$backfill = $this->backfill();
		$types    = $backfill->types( null );
		$this->assertSame( array( 'post' ), $types );

		$counts = $backfill->counts( $types );
		$this->assertSame( 3, $counts[0]['unpublished'] );
		$this->assertGreaterThanOrEqual( 3, $counts[0]['published'] );
		$this->assertNull( $this->repository()->find_by_post( $draft ), 'Counting creates nothing.' );

		$totals = TasksCommand::run( $backfill, $types, 2 );
		$this->assertSame( 3, $totals['created'] );
		$this->assertSame( 0, $totals['skipped'] );
		$this->assertSame( 2, $totals['batches'] );

		$this->repository()->forget();
		foreach ( array( $draft, $pending, $second ) as $post_id ) {
			$task = $this->repository()->find_by_post( $post_id );
			$this->assertNotNull( $task, 'Post ' . $post_id . ' has its task.' );
			$this->assertNotNull( $this->run_of( $task->id ), 'Its workflow started.' );
		}
		$this->assertSame( 'in-review', $this->repository()->find_by_post( $pending )?->status );
		foreach ( array( $published, $private, $future, $page ) as $post_id ) {
			$this->assertNull( $this->repository()->find_by_post( $post_id ), 'Post ' . $post_id . ' left alone.' );
		}

		$task    = $this->repository()->find_by_post( $draft );
		$content = $this->call( 'GET', '/tasks/' . $task?->id . '/content' )->get_data();
		$this->assertStringContainsString( 'Kept text.', (string) wp_json_encode( $content['doc'] ), 'R229: the text is in the editor.' );

		$this->assertSame( 0, $backfill->counts( $types )[0]['unpublished'] );
		$this->assertSame( 0, TasksCommand::run( $backfill, $types, 2 )['created'], 'Running again creates nothing.' );
	}

	/**
	 * `--post-type` must be a gated type.
	 *
	 * @covers TC-WF-018g
	 */
	public function test_a_type_that_is_not_gated_is_refused(): void {
		$this->assertSame( array( 'post' ), $this->backfill()->types( 'post' ) );

		$this->expectException( InvalidArgumentException::class );
		$this->backfill()->types( 'page' );
	}

	/**
	 * A gated post saved with the gated-post hooks off, as if it existed before activation.
	 *
	 * @param array<string, mixed> $args Post fields.
	 */
	private function old_post( array $args ): int {
		global $wp_filter;

		$removed = array();
		foreach ( $wp_filter['wp_after_insert_post']->callbacks[10] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof HomeServiceProvider ) {
				$removed[] = $callback['function'];
				remove_action( 'wp_after_insert_post', $callback['function'], 10 );
			}
		}
		try {
			return GateGuard::allow( 0, fn(): int => self::factory()->post->create( $args ) );
		} finally {
			foreach ( $removed as $function ) {
				add_action( 'wp_after_insert_post', $function, 10, 2 );
			}
		}
	}

	/**
	 * The backfill.
	 */
	private function backfill(): TaskBackfill {
		return Plugin::instance()->container()->get( TaskBackfill::class );
	}
}
