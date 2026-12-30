<?php
/**
 * JobGate with Action Scheduler: held, skipped and allowed jobs (EO-CORE-018, M2-T51, M2-T56).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use EditorialOrbit\Core\Instance\JobGate;
use EditorialOrbit\Core\Jobs\JobScheduler;

/**
 * Real Action Scheduler runs (`process_action()`), so the rescheduling and the empty runs are
 * what the queue runner would record.
 */
final class JobGateTest extends InstanceTestCase {

	/**
	 * Handler calls: hook => count.
	 *
	 * @var array<string, int>
	 */
	private array $ran = array();

	/**
	 * Count a handler call.
	 *
	 * @param string $hook Hook.
	 */
	private function listen( string $hook ): void {
		$this->ran[ $hook ] = 0;
		add_action(
			$hook,
			function () use ( $hook ): void {
				++$this->ran[ $hook ];
			}
		);
	}

	/**
	 * A copy's cron runs before any administrator visits: the first EditorialOrbit job turns
	 * safe mode on before its handler; every job is held an hour later with the same args and
	 * group, no attempt counted, and nothing leaves.
	 *
	 * @covers TC-CORE-018f
	 */
	public function test_jobs_are_held_before_anyone_visits(): void {
		$jobs = array(
			array( 'eorb_notification_email', 'core', array( 'group_key' => '7:41' ) ),
			array( 'eorb_scheduled_publish', 'workflows', array( 'post_id' => 9 ) ),
			array( 'eorb_publish_target_push', 'sites', array( 'target_id' => 3 ) ),
			array( 'eorb_analytics_sync', 'analytics', array() ),
			array( 'eorb_storage_offload', 'storage', array( 'attachment_id' => 5 ) ),
			array( 'eorb_analytics_check', 'analytics', array() ),
		);
		$ids  = array();
		foreach ( $jobs as list( $hook, $module, $payload ) ) {
			$this->listen( $hook );
			$ids[ $hook ] = (int) as_schedule_single_action( time() - 30, $hook, array( $payload ), JobScheduler::group( $module ) );
		}

		$this->move_to( 'https://staging.lumen.com' ); // A copied database; nobody has opened wp-admin.
		$this->assertFalse( $this->stored()['safe_mode']['on'] );

		foreach ( $ids as $id ) {
			$this->process( $id );
		}

		$this->assertTrue( $this->stored()['safe_mode']['on'] );
		$this->assertSame( array_fill_keys( array_keys( $ids ), 0 ), $this->ran );
		foreach ( $jobs as list( $hook, $module, $payload ) ) {
			$pending = array_values( array_filter( $this->pending( $hook ), static fn( array $action ): bool => array( $payload ) === $action['args'] ) );
			$this->assertCount( 1, $pending, $hook );
			$this->assertSame( array( $payload ), $pending[0]['args'], $hook );
			$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $pending[0]['at'], 10, $hook );
			$group = as_get_scheduled_actions(
				array(
					'hook'   => $hook,
					'args'   => array( $payload ),
					'status' => 'pending',
					'group'  => JobScheduler::group( $module ),
				),
				'ids'
			);
			$this->assertCount( 1, $group, $hook );
		}
		$this->assertCount( count( $jobs ), $this->stored()['safe_mode']['held'] );
		$this->assertSame( array(), $this->sent );

		// Held again: the copy replaces the first entry in place, the count doesn't grow.
		foreach ( array_keys( $this->pending( 'eorb_license_check' ) ) as $id ) {
			$this->process( (int) $id );
		}
		$this->assertCount( count( $jobs ), $this->stored()['safe_mode']['held'] );
	}

	/**
	 * A recurring job skips its run without piling up actions; a job allowed through the
	 * filter runs; others are held.
	 *
	 * @covers TC-CORE-018o
	 */
	public function test_recurring_jobs_skip_and_allowed_jobs_run(): void {
		$this->listen( 'eorb_site_health_poll' );
		$this->listen( 'eorb_usage_index' );
		$this->listen( 'eorb_hash_files' );
		add_filter(
			'eorb_job_allowed_in_safe_mode',
			static fn( $allowed, $hook ) => 'eorb_usage_index' === $hook ? true : $allowed,
			10,
			2
		);
		$this->become_staging_copy();

		as_schedule_recurring_action( time() - 30, HOUR_IN_SECONDS, 'eorb_site_health_poll', array( array() ), JobScheduler::group( 'sites' ) );
		as_schedule_single_action( time() - 30, 'eorb_usage_index', array( array() ), JobScheduler::group( 'library' ) );
		as_schedule_single_action( time() - 30, 'eorb_hash_files', array( array() ), JobScheduler::group( 'library' ) );

		for ( $run = 0; $run < 2; $run++ ) {
			foreach ( array( 'eorb_site_health_poll', 'eorb_usage_index', 'eorb_hash_files' ) as $hook ) {
				foreach ( $this->pending( $hook ) as $id => $action ) {
					if ( $action['at'] <= time() ) {
						$this->process( (int) $id );
					}
				}
			}
		}

		$this->assertSame( 0, $this->ran['eorb_site_health_poll'] );
		$this->assertCount( 1, $this->pending( 'eorb_site_health_poll' ) ); // The next run only.
		$this->assertSame( 1, $this->ran['eorb_usage_index'] );
		$this->assertSame( 0, $this->ran['eorb_hash_files'] );
		$this->assertCount( 1, $this->pending( 'eorb_hash_files' ) );
	}

	/**
	 * What happens to each kind of job on a copy (instances.md §4).
	 *
	 * @covers TC-CORE-019e
	 */
	public function test_copy_rules_per_group(): void {
		$this->become_staging_copy();
		$this->service()->mark_copy( false, 'cli' );
		$gate = $this->gate();

		$this->assertSame( JobGate::HOLD, $gate->decide( 'eorb_scheduled_publish', 'editorialorbit-workflows' ) );
		$this->assertSame( JobGate::SKIP, $gate->decide( 'eorb_publish_target_push', 'editorialorbit-sites' ) );
		$this->assertSame( JobGate::SKIP, $gate->decide( 'eorb_notification_email', 'editorialorbit-core' ) );
		$this->assertSame( JobGate::RUN, $gate->decide( 'eorb_usage_index', 'editorialorbit-library' ) );
		$this->assertSame( JobGate::RUN, $gate->decide( 'eorb_import_run', 'editorialorbit-import' ) );

		$this->service()->use_as_staging( 'cli' );
		$this->assertSame( JobGate::RUN, $gate->decide( 'eorb_scheduled_publish', 'editorialorbit-workflows' ) );
		$this->assertSame( JobGate::RUN, $gate->decide( 'eorb_publish_target_push', 'editorialorbit-sites' ) );
		$this->assertSame( JobGate::SKIP, $gate->decide( 'eorb_notification_email', 'editorialorbit-core' ) );
	}
}
