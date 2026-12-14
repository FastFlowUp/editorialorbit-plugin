<?php
/**
 * Approval reset when approved content changes (M1-T34, R18, R68b).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledPublishJob;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Plugin;

/**
 * EO-WF-002, EO-WF-006: editing the title, content, excerpt or featured image of an Approved or
 * Scheduled task's post sends it back to review.
 */
final class ApprovalResetWatcherTest extends WorkflowsTestCase {

	public function tear_down(): void {
		as_unschedule_all_actions( '', array(), JobScheduler::group( ScheduledPublishJob::MODULE ) );
		remove_all_filters( 'eorb_reset_approval_on_edit' );
		parent::tear_down();
	}

	/**
	 * An approved task with its linked post: [task ID, post ID, approver ID].
	 *
	 * @param array<string, mixed> $input Task input.
	 * @return array{0: int, 1: int, 2: int}
	 */
	private function approved_task( array $input = array() ): array {
		$this->sign_in( 'editor' );
		$id       = $this->make_task( $input );
		$approver = $this->approve( $id );
		$this->assertSame( 'approved', $this->task( $id )->status );

		return array( $id, (int) $this->task( $id )->post_id, $approver );
	}

	/**
	 * Users who got a notification about a task.
	 *
	 * @param string $event   Event type.
	 * @param int    $task_id Task.
	 * @return list<int>
	 */
	private function notified( string $event, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$users = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE event_type = %s AND task_id = %d', $wpdb->prefix . 'eorb_notifications', $event, $task_id ) );

		return array_values( array_map( 'intval', $users ) );
	}

	/**
	 * Assert a task's approval was reset for a content change.
	 *
	 * @param int $id       Task.
	 * @param int $approver Approver.
	 */
	private function assert_reset( int $id, int $approver ): void {
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertSame( 'in_progress#2', $this->step_states( $id )['approval'] );
		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::GATE_RESET, $run->gate_state );
		$this->assertNull( $run->approved_content_hash );
		$this->assertContains( 'approval.reset', $this->actions( $id ) );
		$this->assertSame( 'content_changed', $this->gate_entries( 'approval.reset' )[0]['reason'] );
		$this->assertContains( $approver, $this->notified( 'approval_reset', $id ) );
	}

	/**
	 * Approved, then the title or content is edited and saved: back to In review, approvers
	 * told, and publishing is refused again.
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_editing_approved_content_resets_the_approval(): void {
		list( $id, $post_id, $approver ) = $this->approved_task();
		$run                             = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( ApprovalResetWatcher::post_hash( get_post( $post_id ) ), $run->approved_content_hash );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Q4 pricing explainer, take two',
			)
		);

		$this->assert_reset( $id, $approver );
		$this->assertSame( 'eorb-in-review', get_post_status( $post_id ) );

		$publish = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => 'published' ) );
		$this->assertSame( 403, $publish->get_status() );
		$this->assertSame( 'eorb_publish_gate', $publish->get_data()['code'] );
	}

	/**
	 * Saves that don't change the title, content or excerpt keep the approval; Pro's switch keeps it too.
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_unchanged_saves_and_the_filter_keep_the_approval(): void {
		list( $id, $post_id ) = $this->approved_task();

		wp_update_post(
			array(
				'ID'        => $post_id,
				'post_name' => 'a-new-slug',
			)
		);
		$this->assertSame( 'approved', $this->task( $id )->status );

		add_filter( 'eorb_reset_approval_on_edit', '__return_false' );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Rewritten after approval.',
			)
		);
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertNotContains( 'approval.reset', $this->actions( $id ) );
	}

	/**
	 * An approver without `unfiltered_html` approves a post with an image whose alt is empty: the
	 * status write leaves the stored markup alone (kses would rewrite `alt=""/>` as `alt="" />`),
	 * so the approval stays.
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_approval_status_write_keeps_the_content(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;
		$markup  = '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.org/chart.png" alt=""/></figure><!-- /wp:image -->';
		kses_remove_filters(); // Store the markup as written: an editor has no `unfiltered_html` on a network.
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => $markup,
				)
			)
		);
		kses_init();
		$this->assertSame( $markup, get_post( $post_id )->post_content );

		$approver = $this->approve( $id );
		$this->assertFalse( user_can( $approver, 'unfiltered_html' ) );

		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertSame( $markup, get_post( $post_id )->post_content );
		$this->assertNotContains( 'approval.reset', $this->actions( $id ) );
		$run = $this->run_of( $id );
		$this->assertNotNull( $run );
		$this->assertSame( ApprovalResetWatcher::post_hash( get_post( $post_id ) ), $run->approved_content_hash );
	}

	/**
	 * Scheduled and approved, then the content is edited: the post moves to `eorb-in-review`
	 * through the workflow and its `eorb_scheduled_publish` is unscheduled.
	 *
	 * @covers TC-WF-004ac
	 */
	public function test_editing_a_scheduled_post_unschedules_it(): void {
		list( $id, $post_id, $approver ) = $this->approved_task();
		$scheduler                       = $this->sign_in( 'editor' );
		// The time is set with the schedule: one set before approval schedules it then (R170).
		$scheduled = array(
			'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + WEEK_IN_SECONDS ),
			'status'     => 'scheduled',
		);
		$this->assertSame( 200, $this->call( 'PATCH', '/tasks/' . $id, $scheduled )->get_status() );
		$this->assertSame( 'future', get_post_status( $post_id ) );

		$scheduler_jobs = new JobScheduler();
		$this->assertCount( 1, $scheduler_jobs->pending( ScheduledPublishJob::HOOK, array( 'post_id' => $post_id ), ScheduledPublishJob::MODULE ) );

		$author = $this->sign_in( 'editor' );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'A late change to the pricing table.',
			)
		);

		$this->assertSame( 'eorb-in-review', get_post_status( $post_id ) );
		$this->assert_reset( $id, $approver );
		$this->assertSame( array(), $scheduler_jobs->pending( ScheduledPublishJob::HOOK, array( 'post_id' => $post_id ), ScheduledPublishJob::MODULE ) );
		$this->assertContains( $scheduler, $this->notified( 'approval_reset', $id ) );
		$this->assertNotContains( $author, $this->notified( 'approval_reset', $id ) ); // The editor doesn't hear about their own change.
	}

	/**
	 * A new featured image after approval, or new alt text on it, resets the approval (R68b).
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_featured_image_changes_reset_the_approval(): void {
		list( $id, $post_id, $approver ) = $this->approved_task();
		$image                           = self::factory()->attachment->create_object( 'cover.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );

		set_post_thumbnail( $post_id, $image );
		$this->assert_reset( $id, $approver );

		$this->sign_in( 'editor' );
		$other      = $this->make_task( array( 'title' => 'Holiday hours' ) );
		$other_post = (int) $this->task( $other )->post_id;
		set_post_thumbnail( $other_post, $image );
		$other_approver = $this->approve( $other );
		$this->assertSame( 'approved', $this->task( $other )->status );

		update_post_meta( $image, '_wp_attachment_image_alt', 'A price table on a desk' );
		$this->assertSame( 'in-review', $this->task( $other )->status );
		$this->assertContains( $other_approver, $this->notified( 'approval_reset', $other ) );
	}

	/**
	 * The editor's ContentService checks its own hash and writes the post without the watch.
	 *
	 * @covers TC-WF-004aa
	 */
	public function test_editor_entry_points(): void {
		list( $id, $post_id ) = $this->approved_task();
		$watcher              = Plugin::instance()->container()->get( ApprovalResetWatcher::class );
		$run                  = $this->run_of( $id );
		$this->assertNotNull( $run );

		$this->assertFalse( $watcher->reset_if_changed( $this->task( $id ), (string) $run->approved_content_hash ) );
		ApprovalResetWatcher::without_watching(
			$post_id,
			static fn() => wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => 'Synced from the editor.',
				)
			)
		);
		$this->assertSame( 'approved', $this->task( $id )->status );

		$this->assertTrue( $watcher->reset_if_changed( $this->task( $id ), hash( 'sha256', 'edited doc' ) ) );
		$this->assertSame( 'in-review', $this->task( $id )->status );
	}
}
