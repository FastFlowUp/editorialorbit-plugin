<?php
/**
 * Scheduled posts stay gated (M1-T34).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledGateAuditJob;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledPublishJob;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Plugin;

/**
 * EO-WF-006: the gate runs again when a scheduled post goes live, on WP-Cron's
 * `publish_future_post`, the `eorb_scheduled_publish` job and the 15-minute audit.
 */
final class ScheduledPostsTest extends WorkflowsTestCase {

	/**
	 * Author of the task.
	 *
	 * @var int
	 */
	private int $author = 0;

	/**
	 * Who scheduled it.
	 *
	 * @var int
	 */
	private int $scheduler = 0;

	/**
	 * Who approved it.
	 *
	 * @var int
	 */
	private int $approver = 0;

	public function tear_down(): void {
		as_unschedule_all_actions( '', array(), JobScheduler::group( ScheduledPublishJob::MODULE ) );
		parent::tear_down();
	}

	/**
	 * An approved task scheduled a week ahead by a second editor: [task ID, post ID].
	 *
	 * @return array{0: int, 1: int}
	 */
	private function scheduled_task(): array {
		$this->author   = $this->sign_in( 'editor' );
		$id             = $this->make_task();
		$this->approver = $this->approve( $id );

		// The time is set with the schedule: one set before approval schedules it then (R170).
		$this->scheduler = $this->sign_in( 'editor' );
		$response        = $this->call(
			'PATCH',
			'/tasks/' . $id,
			array(
				'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + WEEK_IN_SECONDS ),
				'status'     => 'scheduled',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$post_id = (int) $this->task( $id )->post_id;
		$this->assertSame( 'future', get_post_status( $post_id ) );

		return array( $id, $post_id );
	}

	/**
	 * Move a scheduled post's date without changing its status (the clock "advances").
	 *
	 * @param int $post_id Post.
	 * @param int $when    Unix time.
	 */
	private function move_date( int $post_id, int $when ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture: simulate time passing.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $when ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when ),
			),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );
	}

	/**
	 * The approval is reset while the post stays `future` (withdrawn, sent back or the workflow
	 * changed outside the task's own transitions).
	 *
	 * @param int  $task_id    Task.
	 * @param bool $keep_steps Keep the approval step approved (only the gate state changes).
	 */
	private function reset_behind_the_scenes( int $task_id, bool $keep_steps = false ): void {
		$container = Plugin::instance()->container();
		$run       = $this->run_of( $task_id );
		$this->assertNotNull( $run );
		$container->get( RunRepository::class )->update( $run->id, array( 'gate_state' => Run::GATE_RESET ) );

		if ( ! $keep_steps ) {
			foreach ( $this->workflows()->latest_step_runs( $run ) as $row ) {
				if ( StepRun::APPROVED === $row->status ) {
					$container->get( StepRunRepository::class )->update( $row->id, array( 'status' => StepRun::IN_PROGRESS ) );
				}
			}
		}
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
	 * Pending `eorb_scheduled_publish` actions of a post.
	 *
	 * @param int $post_id Post.
	 * @return array<int, array{timestamp: int, payload: array<string, mixed>}>
	 */
	private function pending_for( int $post_id ): array {
		return ( new JobScheduler() )->pending( ScheduledPublishJob::HOOK, array( 'post_id' => $post_id ), ScheduledPublishJob::MODULE );
	}

	/**
	 * The job.
	 */
	private function job(): ScheduledPublishJob {
		return Plugin::instance()->container()->get( ScheduledPublishJob::class );
	}

	/**
	 * Scheduling queues one `eorb_scheduled_publish` at `post_date_gmt` + 30 s.
	 *
	 * @covers TC-WF-006
	 */
	public function test_scheduling_queues_the_job(): void {
		list( , $post_id ) = $this->scheduled_task();

		$pending = $this->pending_for( $post_id );
		$this->assertCount( 1, $pending );
		$action = array_values( $pending )[0];
		$date   = (string) get_post_field( 'post_date_gmt', $post_id );
		$this->assertSame( strtotime( $date . ' GMT' ) + ScheduledPublishJob::DELAY, $action['timestamp'] );
		$this->assertSame(
			array(
				'post_id'       => $post_id,
				'expected_date' => $date,
			),
			$action['payload']
		);
	}

	/**
	 * WP-Cron's `publish_future_post` after the approval was reset: the gate runs first at
	 * priority 5 on the `cron` path, the post goes back to review, core doesn't publish it.
	 *
	 * @covers TC-WF-004l
	 */
	public function test_publish_future_post_refuses_a_reset_approval(): void {
		list( $id, $post_id ) = $this->scheduled_task();
		$this->reset_behind_the_scenes( $id, true );
		$this->move_date( $post_id, time() - MINUTE_IN_SECONDS );
		wp_set_current_user( 0 );

		$this->assertSame( 5, has_action( 'publish_future_post', array( $this->job(), 'on_publish_future_post' ) ) );
		do_action( 'publish_future_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP-Cron's core hook.

		$this->assertSame( 'eorb-in-review', get_post_status( $post_id ) );
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertSame( 'in_progress#2', $this->step_states( $id )['approval'] );

		$refused = $this->gate_entries( 'gate.refused' );
		$this->assertCount( 1, $refused );
		$this->assertSame( 'cron', $refused[0]['path'] );
		$this->assertSame( 0, $refused[0]['actor_id'] );
		$this->assertSame( $this->scheduler, $refused[0]['scheduled_by'] );
		$this->assertContains( 'scheduled.reverted', $this->actions( $id ) );

		$blocked = $this->notified( 'publish_blocked', $id );
		$this->assertContains( $this->author, $blocked );
		$this->assertContains( $this->approver, $blocked );
		$this->assertContains( $this->scheduler, $blocked );
		$this->assertSame( array(), $this->pending_for( $post_id ) );
	}

	/**
	 * The `eorb_scheduled_publish` job (WP-Cron missed): the same refusal; with the gate passed
	 * it publishes inside GateGuard::allow() and logs `gate.passed` on the `cron` path as the system.
	 *
	 * @covers TC-WF-004m
	 */
	public function test_the_job_refuses_or_publishes(): void {
		list( $refused_id, $refused_post ) = $this->scheduled_task();
		$this->reset_behind_the_scenes( $refused_id, true );
		$this->move_date( $refused_post, time() - MINUTE_IN_SECONDS );

		$result = $this->job()->run(
			array(
				'post_id'       => $refused_post,
				'expected_date' => (string) get_post_field( 'post_date_gmt', $refused_post ),
			)
		);
		$this->assertSame( ScheduledPublishJob::REVERTED, $result );
		$this->assertSame( 'eorb-in-review', get_post_status( $refused_post ) );
		$this->assertSame( 'in-review', $this->task( $refused_id )->status );
		$this->assertContains( $this->scheduler, $this->notified( 'publish_blocked', $refused_id ) );

		list( $id, $post_id ) = $this->scheduled_task();
		$this->move_date( $post_id, time() - MINUTE_IN_SECONDS );

		do_action(
			ScheduledPublishJob::HOOK, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the job's hook, `eorb_scheduled_publish`.
			array(
				'post_id'       => $post_id,
				'expected_date' => (string) get_post_field( 'post_date_gmt', $post_id ),
			)
		);

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'published', $this->task( $id )->status );
		$passed = $this->gate_entries( 'gate.passed' );
		$last   = end( $passed );
		$this->assertIsArray( $last );
		$this->assertSame( 'cron', $last['path'] );
		$this->assertSame( 0, $last['actor_id'] );
		$this->assertSame( 'publish', $last['status'] );
		$this->assertCount( 1, $this->gate_entries( 'gate.refused' ) );
	}

	/**
	 * Scheduled, then the approval is withdrawn behind the scenes: at publish time the post isn't
	 * published, the task is In review, and author, approvers and scheduler are told.
	 *
	 * @covers TC-WF-006b
	 */
	public function test_withdrawn_after_scheduling_is_not_published(): void {
		list( $id, $post_id ) = $this->scheduled_task();
		$this->reset_behind_the_scenes( $id );
		$this->move_date( $post_id, time() - MINUTE_IN_SECONDS );

		$this->job()->run(
			array(
				'post_id'       => $post_id,
				'expected_date' => (string) get_post_field( 'post_date_gmt', $post_id ),
			)
		);

		$this->assertSame( 'eorb-in-review', get_post_status( $post_id ) );
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertContains( 'scheduled.reverted', $this->actions( $id ) );
		$reverted = $this->gate_entries( 'scheduled.reverted' );
		$this->assertSame( 0, $reverted[0]['actor_id'] );
		$this->assertSame( array( 'approval_pending' ), $reverted[0]['reasons'] );

		$blocked = $this->notified( 'publish_blocked', $id );
		$this->assertContains( $this->author, $blocked );
		$this->assertContains( $this->approver, $blocked );
		$this->assertContains( $this->scheduler, $blocked );
	}

	/**
	 * The audit, 20 minutes before publish time, finds a reset approval and reverts early.
	 *
	 * @covers TC-WF-006c
	 */
	public function test_audit_reverts_early(): void {
		list( $id, $post_id ) = $this->scheduled_task();
		$scheduler            = $this->scheduler;
		list( , $later_post ) = $this->scheduled_task(); // Due next week: not checked yet.
		$this->reset_behind_the_scenes( $id );
		$this->move_date( $post_id, time() + 20 * MINUTE_IN_SECONDS );

		$done = Plugin::instance()->container()->get( ScheduledGateAuditJob::class )->run();

		$this->assertSame( array( $post_id ), $done['reverted'] );
		$this->assertSame( array(), $done['published'] );
		$this->assertSame( 'eorb-in-review', get_post_status( $post_id ) );
		$this->assertSame( 'future', get_post_status( $later_post ) );
		$this->assertContains( $scheduler, $this->notified( 'publish_blocked', $id ) );
	}

	/**
	 * The audit publishes a missed schedule whose gate passes; one due later is left alone.
	 *
	 * @covers TC-WF-006d
	 */
	public function test_audit_publishes_a_missed_schedule(): void {
		list( $id, $post_id ) = $this->scheduled_task();
		list( , $soon_post )  = $this->scheduled_task();
		$this->move_date( $post_id, time() - HOUR_IN_SECONDS );
		$this->move_date( $soon_post, time() + 10 * MINUTE_IN_SECONDS );

		$done = Plugin::instance()->container()->get( ScheduledGateAuditJob::class )->run();

		$this->assertSame( array( $post_id ), $done['published'] );
		$this->assertSame( array(), $done['reverted'] );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'published', $this->task( $id )->status );
		$this->assertSame( 'future', get_post_status( $soon_post ) );
	}

	/**
	 * A new date after scheduling: the old action exits, one action waits for the new date.
	 *
	 * @covers TC-WF-006e
	 */
	public function test_new_date_replaces_the_job(): void {
		list( , $post_id ) = $this->scheduled_task();
		$old               = (string) get_post_field( 'post_date_gmt', $post_id );

		$new = gmdate( 'Y-m-d H:i:s', time() + 2 * WEEK_IN_SECONDS );
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_date'     => get_date_from_gmt( $new ),
				'post_date_gmt' => $new,
				'edit_date'     => true,
			)
		);
		$this->assertSame( 'future', get_post_status( $post_id ) );

		$pending = array_values( $this->pending_for( $post_id ) );
		$this->assertCount( 1, $pending );
		$this->assertSame( $new, $pending[0]['payload']['expected_date'] );
		$this->assertSame( strtotime( $new . ' GMT' ) + ScheduledPublishJob::DELAY, $pending[0]['timestamp'] );

		$this->move_date( $post_id, time() - MINUTE_IN_SECONDS );
		$this->assertSame(
			ScheduledPublishJob::SKIPPED,
			$this->job()->run(
				array(
					'post_id'       => $post_id,
					'expected_date' => $old,
				)
			)
		);
		$this->assertSame( 'future', get_post_status( $post_id ) );
	}

	/**
	 * The audit runs every 15 minutes in the workflows group.
	 *
	 * @covers TC-WF-006c
	 */
	public function test_audit_is_recurring(): void {
		as_unschedule_all_actions( ScheduledGateAuditJob::HOOK );
		( new JobScheduler() )->schedule_every( ScheduledGateAuditJob::HOOK, ScheduledGateAuditJob::INTERVAL, ScheduledPublishJob::MODULE );

		$actions = as_get_scheduled_actions(
			array(
				'hook'   => ScheduledGateAuditJob::HOOK,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			)
		);
		$this->assertCount( 1, $actions );
		$action = array_values( $actions )[0];
		$this->assertSame( JobScheduler::group( 'workflows' ), $action->get_group() );
		$this->assertTrue( $action->get_schedule()->is_recurring() );
		$this->assertSame( 15 * MINUTE_IN_SECONDS, (int) $action->get_schedule()->get_recurrence() );
	}
}
