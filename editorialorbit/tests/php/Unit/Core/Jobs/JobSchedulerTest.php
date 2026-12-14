<?php
/**
 * Job conventions: group names and the daily run time.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Jobs;

use Brain\Monkey\Functions;
use DateTimeZone;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Groups are `editorialorbit-<module>`; daily jobs run at a site-time hour.
 */
final class JobSchedulerTest extends TestCase {

	public function test_groups_follow_the_editorialorbit_module_convention(): void {
		$this->assertSame( 'editorialorbit-core', JobScheduler::group( 'core' ) );
		$this->assertContains( 'editorialorbit-workflows', JobScheduler::groups() );
		$this->assertContains( 'editorialorbit-images', JobScheduler::groups() );
		$this->assertCount( 13, JobScheduler::groups() );
	}

	public function test_next_daily_run_is_later_today_in_site_time(): void {
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'Asia/Dhaka' ) );

		// 2026-12-04 18:00 UTC = 2026-12-05 00:00 in Dhaka (UTC+6); next 03:00 Dhaka = 21:00 UTC.
		$now = gmmktime( 18, 0, 0, 12, 4, 2026 );

		$this->assertSame( gmmktime( 21, 0, 0, 12, 4, 2026 ), ( new JobScheduler() )->next_daily_run( '03:00', $now ) );
	}

	public function test_next_daily_run_moves_to_tomorrow_once_the_time_has_passed(): void {
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'UTC' ) );

		$now = gmmktime( 3, 0, 0, 12, 4, 2026 );

		$this->assertSame( gmmktime( 3, 0, 0, 12, 5, 2026 ), ( new JobScheduler() )->next_daily_run( '03:00', $now ) );
	}
}
