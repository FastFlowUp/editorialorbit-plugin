<?php
/**
 * Sync retries and errors (M1-T86, EO-WF-028).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\Jobs\ContentSyncRetryJob;
use EditorialOrbit\Plugin;
use RuntimeException;

/**
 * A failed sync keeps the post, sets `error`, queues `eorb_content_sync_retry` for that task, and
 * `POST /tasks/{id}/content/sync` retries; a good sync cancels the pending retry.
 *
 * @covers TC-WF-028d
 */
final class ContentSyncRetryTest extends WorkflowsTestCase {

	public function tear_down(): void {
		remove_all_filters( 'eorb_content_to_blocks' );
		$scheduler = new JobScheduler();
		foreach ( array_keys( $scheduler->pending( ContentSyncRetryJob::HOOK, array(), ContentSyncRetryJob::MODULE ) ) as $action_id ) {
			\ActionScheduler::store()->cancel_action( $action_id );
		}
		parent::tear_down();
	}

	public function test_failed_sync_queues_a_retry_and_the_sync_route_retries(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;
		$this->save( $id, ContentControllerTest::fixture( 'heading' ), 1 );
		$before = get_post_field( 'post_content', $post_id );

		$this->break_converter();
		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => 2,
			)
		);
		$this->assertSame( 'error', $response->get_data()['sync_state'] );
		$this->assertSame( $before, get_post_field( 'post_content', $post_id ), 'The post is unchanged.' );
		$this->assertSame( 'error', $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['sync_state'] );

		$pending = $this->retries( $id );
		$this->assertCount( 1, $pending, 'One retry for the task.' );
		$retry = reset( $pending );
		$this->assertSame( 1, (int) $retry['payload']['attempt'] );
		$this->assertEqualsWithDelta( time() + 120, $retry['timestamp'], 5 );

		// Retry while still broken: 500, still one pending retry.
		$failed = $this->call( 'POST', '/tasks/' . $id . '/content/sync' );
		$this->assertSame( 500, $failed->get_status() );
		$this->assertSame( 'eorb_sync_failed', $failed->get_data()['code'] );
		$this->assertCount( 1, $this->retries( $id ) );

		// Fixed: the route writes the post and cancels the retry.
		remove_all_filters( 'eorb_content_to_blocks' );
		$fixed = $this->call( 'POST', '/tasks/' . $id . '/content/sync' );
		$this->assertSame( 200, $fixed->get_status(), (string) wp_json_encode( $fixed->get_data() ) );
		$this->assertSame( 'ok', $fixed->get_data()['sync_state'] );
		$this->assertNotNull( $fixed->get_data()['synced_at'] );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', (string) get_post_field( 'post_content', $post_id ) );
		$this->assertSame( array(), $this->retries( $id ) );
		$this->assertSame( Content::SYNC_OK, $this->content( $id )->sync_state );
	}

	public function test_retry_job_writes_the_post(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;

		$this->break_converter();
		$this->save( $id, ContentControllerTest::fixture( 'quote' ), 1 );
		$this->assertSame( Content::SYNC_ERROR, $this->content( $id )->sync_state );
		remove_all_filters( 'eorb_content_to_blocks' );

		wp_set_current_user( 0 ); // Jobs run without a user.
		$job    = Plugin::instance()->container()->get( ContentSyncRetryJob::class );
		$result = $job->run(
			array(
				'task_id' => $id,
				'attempt' => 1,
			)
		);

		$this->assertSame( ContentSyncRetryJob::SYNCED, $result );
		$this->assertStringContainsString( '<!-- wp:quote -->', (string) get_post_field( 'post_content', $post_id ) );
		$this->assertSame( ContentSyncRetryJob::SKIPPED, $job->run( array( 'task_id' => $id ) ), 'Already synced: exits.' );
	}

	public function test_sync_route_refuses_detached_and_needs_edit_rights(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$this->sign_in( 'subscriber' );
		$this->assertContains( $this->call( 'POST', '/tasks/' . $id . '/content/sync' )->get_status(), array( 403, 404 ) );

		$this->sign_in( 'editor' );
		Plugin::instance()->container()->get( ContentRepository::class )->update(
			$this->content( $id )->id,
			array(
				'detached_at'   => '2026-12-01 10:00:00',
				'detached_by'   => get_current_user_id(),
				'detach_reason' => 'Needs a page builder.',
			)
		);
		$response = $this->call( 'POST', '/tasks/' . $id . '/content/sync' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_detached', $response->get_data()['code'] );
	}

	/**
	 * Make the converter throw.
	 */
	private function break_converter(): void {
		add_filter(
			'eorb_content_to_blocks',
			static function (): string {
				throw new RuntimeException( 'Converter broke.' );
			}
		);
	}

	/**
	 * Pending retries of a task.
	 *
	 * @param int $task_id Task.
	 * @return array<int, array{timestamp: int, payload: array<string, mixed>}>
	 */
	private function retries( int $task_id ): array {
		return ( new JobScheduler() )->pending( ContentSyncRetryJob::HOOK, array( 'task_id' => $task_id ), ContentSyncRetryJob::MODULE );
	}

	/**
	 * Save through the route and assert it answered 200.
	 *
	 * @param int                  $id       Task.
	 * @param array<string, mixed> $doc      Doc.
	 * @param int                  $expected Expected version.
	 */
	private function save( int $id, array $doc, int $expected ): void {
		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $expected,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The stored content of a task.
	 *
	 * @param int $id Task.
	 */
	private function content( int $id ): Content {
		$content = Plugin::instance()->container()->get( ContentRepository::class )->find_by_task( $id );
		$this->assertNotNull( $content );

		return $content;
	}
}
