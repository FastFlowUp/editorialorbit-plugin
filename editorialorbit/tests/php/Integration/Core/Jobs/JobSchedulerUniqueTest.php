<?php
/**
 * Unique jobs with Action Scheduler 4.2, which compares hook, group and payload (R1005).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Jobs;

use ActionScheduler;
use ActionScheduler_Versions;
use EditorialOrbit\Core\Database\UninstallRepository;
use EditorialOrbit\Core\Fields\FieldValueMover;
use EditorialOrbit\Core\Fields\FieldValueRepository;
use EditorialOrbit\Core\Jobs\JobScheduler;
use WP_UnitTestCase;

/**
 * The same payload is queued once, other payloads don't block each other, and a running batch
 * can queue the next one.
 */
final class JobSchedulerUniqueTest extends WP_UnitTestCase {

	private const HOOK = 'eorb_test_unique';

	/**
	 * Scheduler under test.
	 *
	 * @var JobScheduler
	 */
	private JobScheduler $jobs;

	public function set_up(): void {
		parent::set_up();
		$this->jobs = new JobScheduler();
	}

	public function tear_down(): void {
		as_unschedule_all_actions( self::HOOK, null, JobScheduler::group( 'core' ) );
		as_unschedule_all_actions( FieldValueMover::HOOK, null, JobScheduler::group( 'core' ) );
		delete_option( FieldValueMover::OPTION );
		parent::tear_down();
	}

	/**
	 * The bundled copy (or a newer one another plugin brings) is the one that runs.
	 */
	public function test_the_bundled_version_is_loaded(): void {
		$this->assertTrue( version_compare( (string) ActionScheduler_Versions::instance()->latest_version(), '4.2.0', '>=' ) );
	}

	public function test_the_same_payload_is_queued_once_and_others_are_not_dropped(): void {
		$this->jobs->enqueue_async( self::HOOK, array( 'user_id' => 1 ) );
		$this->jobs->enqueue_async( self::HOOK, array( 'user_id' => 1 ) );
		$this->jobs->enqueue_async( self::HOOK, array( 'user_id' => 2 ) );

		$this->assertSame( array( 1, 2 ), array_column( array_column( $this->jobs->pending( self::HOOK ), 'payload' ), 'user_id' ) );
	}

	/**
	 * Before 4.0 the running batch blocked the next one, so a chain stopped after one batch.
	 */
	public function test_a_running_batch_queues_the_next(): void {
		$jobs = $this->jobs;
		add_action(
			self::HOOK,
			static function ( array $payload ) use ( $jobs ): void {
				if ( 0 === $payload['after_id'] ) {
					$jobs->enqueue_async( self::HOOK, array( 'after_id' => 50 ) );
				}
			}
		);
		$jobs->enqueue_async( self::HOOK, array( 'after_id' => 0 ) );
		$first = (int) array_key_first( $jobs->pending( self::HOOK ) );

		ActionScheduler::runner()->process_action( $first );

		$this->assertSame( array( array( 'after_id' => 50 ) ), array_column( $jobs->pending( self::HOOK ), 'payload' ) );
	}

	/**
	 * A second request while the next batch waits doesn't start a second chain.
	 */
	public function test_the_field_move_never_runs_two_chains(): void {
		update_option(
			FieldValueMover::OPTION,
			array(
				'state'    => 'running',
				'after_id' => 200,
			)
		);
		$this->jobs->schedule_single( time() + 5, FieldValueMover::HOOK, array( 'after_id' => 200 ), 'core', false );

		FieldValueMover::queue( new FieldValueRepository(), $this->jobs );

		$this->assertCount( 1, $this->jobs->pending( FieldValueMover::HOOK ) );
	}

	/**
	 * Uninstall removes our groups; the next install must not reuse their cached IDs.
	 */
	public function test_deleted_groups_leave_no_cached_id(): void {
		$this->jobs->enqueue_async( self::HOOK, array( 'n' => 1 ) );
		( new UninstallRepository() )->delete_jobs();

		$this->jobs->enqueue_async( self::HOOK, array( 'n' => 2 ) );

		$pending = as_get_scheduled_actions( array( 'hook' => self::HOOK ) );
		$this->assertCount( 1, $pending );
		$this->assertSame( JobScheduler::group( 'core' ), reset( $pending )->get_group() );
	}
}
