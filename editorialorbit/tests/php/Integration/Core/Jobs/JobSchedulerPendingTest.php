<?php
/**
 * `JobScheduler::pending()` and `has_pending()` against Action Scheduler: the lookup is
 * narrowed in SQL, so its cost doesn't grow with the number of queued actions (M1-T58).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;
use WP_UnitTestCase;

/**
 * Exact payload matches only, IDs stored as numbers or strings, and a flat query count.
 */
final class JobSchedulerPendingTest extends WP_UnitTestCase {

	private const HOOK = 'eorb_test_pending_lookup';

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
		as_unschedule_all_actions( self::HOOK, null, JobScheduler::group( 'plan' ) );
		parent::tear_down();
	}

	/**
	 * Queue one action per payload.
	 *
	 * @param array<int, array<string, mixed>> $payloads Payloads.
	 */
	private function queue( array $payloads ): void {
		foreach ( $payloads as $payload ) {
			$this->jobs->schedule_single( time() + 600, self::HOOK, $payload, 'plan', false );
		}
	}

	/**
	 * Queries run by a callback.
	 *
	 * @param callable $work Work.
	 */
	private static function queries( callable $work ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		$work();

		return $wpdb->num_queries - $before;
	}

	/**
	 * `campaign_id` 12 doesn't match 120 or 312, and a string "12" does.
	 *
	 * @covers TC-PLAN-027e
	 */
	public function test_only_exact_matches_are_returned_whatever_the_stored_type(): void {
		$this->queue(
			array(
				array( 'campaign_id' => 12 ),
				array( 'campaign_id' => 120 ),
				array( 'campaign_id' => 312 ),
				array( 'campaign_id' => '12' ),
				array(
					'campaign_id' => 12,
					'extra'       => 'kept',
				),
			)
		);

		$found = $this->jobs->pending( self::HOOK, array( 'campaign_id' => 12 ), 'plan' );
		$this->assertCount( 3, $found );
		foreach ( $found as $action ) {
			$this->assertEquals( 12, $action['payload']['campaign_id'] );
		}

		$this->assertCount( 3, $this->jobs->pending( self::HOOK, array( 'campaign_id' => '12' ), 'plan' ) );
		$this->assertCount( 5, $this->jobs->pending( self::HOOK, array(), 'plan' ) );
		$this->assertSame( array(), $this->jobs->pending( self::HOOK, array( 'campaign_id' => 7 ), 'plan' ) );
	}

	/**
	 * The lookup for one campaign costs the same with 5 or 200 other campaigns queued, and
	 * `has_pending()` is a single query.
	 *
	 * @covers TC-PLAN-027e
	 */
	public function test_the_lookup_does_not_grow_with_the_queue(): void {
		$this->queue( array( array( 'campaign_id' => 9001 ) ) );
		$this->queue( array_map( static fn( int $id ): array => array( 'campaign_id' => $id ), range( 1, 5 ) ) );
		$small = self::queries( fn() => $this->jobs->pending( self::HOOK, array( 'campaign_id' => 9001 ), 'plan' ) );

		$this->queue( array_map( static fn( int $id ): array => array( 'campaign_id' => $id ), range( 6, 200 ) ) );
		$large = self::queries( fn() => $this->jobs->pending( self::HOOK, array( 'campaign_id' => 9001 ), 'plan' ) );

		$this->assertSame( $small, $large );
		$this->assertLessThanOrEqual( 8, $large );

		$this->assertTrue( $this->jobs->has_pending( self::HOOK, 'plan' ) );
		$this->assertLessThanOrEqual( 2, self::queries( fn() => $this->jobs->has_pending( self::HOOK, 'plan' ) ) );
		$this->assertFalse( $this->jobs->has_pending( 'eorb_test_nothing_queued', 'plan' ) );
	}
}
