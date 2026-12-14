<?php
/**
 * `eorb_activity_prune` against WordPress: the retention setting and the real table (R137).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Activity;

use EditorialOrbit\Core\Activity\ActivityPruneJob;
use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Activity\ActivityRetention;
use EditorialOrbit\Core\Activity\ActivityServiceProvider;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use EditorialOrbit\Plugin;
use WP_UnitTestCase;

/**
 * The daily clean-up deletes only entries older than the chosen period; Forever deletes nothing.
 */
final class ActivityPruneTest extends WP_UnitTestCase {

	/**
	 * Entry IDs this test wrote, by age in days.
	 *
	 * @var array<int, int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$repository = Plugin::instance()->container()->get( ActivityRepository::class );
		foreach ( array( 800, 400, 300, 2 ) as $days ) {
			$this->ids[ $days ] = $repository->insert(
				array(
					'object_type' => 'task',
					'object_id'   => 990000 + $days,
					'action'      => 'task.updated',
					'actor_id'    => 0,
					'source'      => 'cron',
					'created_at'  => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
				)
			);
		}
	}

	public function tear_down(): void {
		delete_option( SettingsRegistry::option_name( GeneralTab::KEY ) );
		as_unschedule_all_actions( ActivityPruneJob::HOOK );
		parent::tear_down();
	}

	/**
	 * One year: the 800- and 400-day-old entries go, the 300- and 2-day-old ones stay.
	 *
	 * @covers TC-CORE-007g
	 */
	public function test_one_year_deletes_only_entries_older_than_a_year(): void {
		$this->save_retention( 365 );

		$this->run_job();

		$this->assertSame( array( 300, 2 ), $this->kept() );
	}

	/**
	 * Two years: only the 800-day-old entry goes.
	 *
	 * @covers TC-CORE-007g
	 */
	public function test_two_years_deletes_only_entries_older_than_two_years(): void {
		$this->save_retention( 730 );

		$this->run_job();

		$this->assertSame( array( 400, 300, 2 ), $this->kept() );
	}

	/**
	 * Forever (the default, nothing saved) keeps every entry.
	 *
	 * @covers TC-CORE-007h
	 */
	public function test_forever_deletes_nothing(): void {
		$this->assertSame( ActivityRetention::FOREVER, Plugin::instance()->container()->get( SettingsRepository::class )->get( GeneralTab::KEY, ActivityRetention::KEY ) );

		$this->run_job();

		$this->assertSame( array( 800, 400, 300, 2 ), $this->kept() );
	}

	/**
	 * Saving anything but Forever, 1 year or 2 years is refused.
	 */
	public function test_other_periods_are_refused(): void {
		$this->expectException( \Throwable::class );
		$this->save_retention( 90 );
	}

	/**
	 * The job is scheduled daily at 03:50 site time in `editorialorbit-core`.
	 */
	public function test_the_job_is_scheduled_daily_in_the_core_group(): void {
		as_unschedule_all_actions( ActivityPruneJob::HOOK );
		set_current_screen( 'dashboard' );

		$provider = new ActivityServiceProvider();
		$provider->register( Plugin::instance()->container() );
		$provider->ensure_recurring();

		$actions = as_get_scheduled_actions(
			array(
				'hook'   => ActivityPruneJob::HOOK,
				'group'  => JobScheduler::group( 'core' ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			)
		);
		set_current_screen( 'front' );

		$this->assertCount( 1, $actions );
		$action = reset( $actions );
		$this->assertTrue( $action->get_schedule()->is_recurring() );
		$next = $action->get_schedule()->get_date();
		$this->assertNotNull( $next );
		$this->assertSame( '03:50', $next->setTimezone( wp_timezone() )->format( 'H:i' ) );
	}

	/**
	 * Save the period through the settings repository (as the General tab does).
	 *
	 * @param int $days Days.
	 */
	private function save_retention( int $days ): void {
		Plugin::instance()->container()->get( SettingsRepository::class )->save( GeneralTab::KEY, array( ActivityRetention::KEY => $days ), 1 );
	}

	/**
	 * Run the job's handler as Action Scheduler would.
	 */
	private function run_job(): void {
		Plugin::instance()->container()->get( ActivityPruneJob::class )->run();
	}

	/**
	 * Ages (days) of this test's entries still in the table.
	 *
	 * @return list<int>
	 */
	private function kept(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'eorb_activity';
		$ids   = implode( ',', array_map( 'intval', $this->ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test read of known integer IDs.
		$left = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE id IN ({$ids})" ) );

		return array_values( array_keys( array_intersect( $this->ids, $left ) ) );
	}
}
