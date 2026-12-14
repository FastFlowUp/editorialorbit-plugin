<?php
/**
 * Action Scheduler wiring and the daily cleanup against WordPress (M1-T08).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Jobs;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Database\DatabaseServiceProvider;
use EditorialOrbit\Core\Jobs\CleanupJob;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Jobs\JobsServiceProvider;
use EditorialOrbit\Tests\Integration\Core\Database\RealTables;
use WP_UnitTestCase;

/**
 * `eorb_cleanup` is scheduled daily at 03:00 in `editorialorbit-core`, deactivation stops only
 * recurring jobs, and the sweep removes old read notifications and expired export files.
 */
final class JobsTest extends WP_UnitTestCase {

	use RealTables;

	/**
	 * The plugin container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * The provider under test.
	 *
	 * @var JobsServiceProvider
	 */
	private JobsServiceProvider $jobs;

	public function set_up(): void {
		parent::set_up();
		$this->use_real_tables();
		$this->reset_schema();

		$this->container = new Container();
		$database        = new DatabaseServiceProvider();
		$this->jobs      = new JobsServiceProvider();
		$database->register( $this->container );
		$this->jobs->register( $this->container );
		$database->activate();
	}

	public function tear_down(): void {
		as_unschedule_all_actions( '', array(), JobScheduler::group( 'core' ) );
		$this->restore_schema();
		parent::tear_down();
	}

	public function test_activation_schedules_cleanup_daily_at_three_in_the_core_group(): void {
		$this->jobs->activate();
		$this->jobs->activate();

		$actions = as_get_scheduled_actions(
			array(
				'hook'   => CleanupJob::HOOK,
				'status' => 'pending',
			)
		);

		$this->assertCount( 1, $actions );
		$action = reset( $actions );
		$this->assertSame( 'editorialorbit-core', $action->get_group() );
		$this->assertTrue( $action->get_schedule()->is_recurring() );
		$this->assertSame( '03:00', wp_date( 'H:i', (int) as_next_scheduled_action( CleanupJob::HOOK ) ) );
	}

	public function test_deactivation_stops_recurring_jobs_and_keeps_one_off_jobs(): void {
		$this->jobs->activate();
		as_enqueue_async_action( 'eorb_network_migrate', array( array( 'offset' => 50 ) ), 'editorialorbit-core', true );

		$this->jobs->deactivate();

		$this->assertFalse( as_has_scheduled_action( CleanupJob::HOOK ) );
		$this->assertNotFalse( as_has_scheduled_action( 'eorb_network_migrate' ) );
	}

	/**
	 * Pending actions come back by date, then in the order they were queued, whatever order
	 * the database gives for actions of the same second (AiTest's bulk alt text progress read
	 * its "first" batch from this list and failed when the query plan changed).
	 *
	 * @covers TC-AI-005d
	 */
	public function test_pending_lists_actions_by_date_then_in_the_order_queued(): void {
		$scheduler = $this->container->get( JobScheduler::class );
		$at        = time() + HOUR_IN_SECONDS;
		$ids       = array();
		foreach ( array( 1, 2, 3, 4 ) as $batch ) {
			$ids[ $batch ] = as_schedule_single_action( $at, 'eorb_test_order', array( array( 'batch' => $batch ) ), JobScheduler::group( 'core' ) );
		}
		$earlier = as_schedule_single_action( $at - 60, 'eorb_test_order', array( array( 'batch' => 0 ) ), JobScheduler::group( 'core' ) );

		$pending = $scheduler->pending( 'eorb_test_order' );

		$this->assertSame( array( $earlier, $ids[1], $ids[2], $ids[3], $ids[4] ), array_keys( $pending ) );
		$this->assertSame( array( 0, 1, 2, 3, 4 ), array_map( static fn( array $item ): int => (int) $item['payload']['batch'], array_values( $pending ) ) );
	}

	public function test_cleanup_removes_old_read_notifications_and_expired_export_files(): void {
		global $wpdb;

		$old = gmdate( 'Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS );
		$new = gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS );

		foreach ( array( array( $old, $old ), array( $old, null ), array( $new, $new ) ) as $row ) {
			$wpdb->insert(
				$wpdb->prefix . 'eorb_notifications',
				array(
					'user_id'    => 1,
					'event_type' => 'assigned',
					'created_at' => $row[0],
					'read_at'    => $row[1],
				)
			);
		}

		$folder = wp_upload_dir()['basedir'] . '/editorialorbit/exports';
		wp_mkdir_p( $folder );
		file_put_contents( $folder . '/old.csv', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$wpdb->insert(
			$wpdb->prefix . 'eorb_exports',
			array(
				'user_id'    => 1,
				'type'       => 'activity_log',
				'file_path'  => 'old.csv',
				'created_at' => $old,
				'expires_at' => $old,
			)
		);
		$export_id = (int) $wpdb->insert_id;

		$this->jobs->boot();
		do_action( 'eorb_cleanup', array() );

		$this->assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_notifications" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertFileDoesNotExist( $folder . '/old.csv' );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT file_path FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_exports', $export_id ) ) );
	}
}
