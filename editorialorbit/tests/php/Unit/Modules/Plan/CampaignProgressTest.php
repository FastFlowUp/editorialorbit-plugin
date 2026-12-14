<?php
/**
 * Campaign counts and progress arithmetic.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan;

use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignProgress;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignService;
use EditorialOrbit\Modules\Plan\Campaigns\Rollup;
use EditorialOrbit\Tests\Unit\TestCase;
use DateTimeZone;

/**
 * Counts by status, percent published, overdue, each task once.
 */
final class CampaignProgressTest extends TestCase {

	/**
	 * A row.
	 *
	 * @param int    $task     Task ID.
	 * @param int    $campaign Campaign ID.
	 * @param string $status   Status.
	 * @param bool   $overdue  Overdue.
	 * @return array{task_id: int, campaign_id: int, status: string, overdue: bool}
	 */
	private static function row( int $task, int $campaign, string $status, bool $overdue = false ): array {
		return array(
			'task_id'     => $task,
			'campaign_id' => $campaign,
			'status'      => $status,
			'overdue'     => $overdue,
		);
	}

	/**
	 * 10 tasks: 4 published, 2 overdue → 40% published, overdue 2, bar 4/2/4.
	 *
	 * @covers TC-PLAN-013c
	 */
	public function test_ten_tasks_four_published_two_overdue(): void {
		$rows = array();
		for ( $i = 1; $i <= 10; $i++ ) {
			$status = $i <= 4 ? 'published' : 'draft';
			$rows[] = self::row( $i, 5, $status, $i > 8 );
		}

		$stats = CampaignProgress::stats( $rows, array( 5 ) );

		$this->assertSame( 10, $stats['tasks_total'] );
		$this->assertSame(
			array(
				'published' => 4,
				'draft'     => 6,
			),
			$stats['by_status']
		);
		$this->assertSame( 40, $stats['published_pct'] );
		$this->assertSame( 2, $stats['overdue'] );
		$this->assertSame(
			array(
				'done'  => 4,
				'late'  => 2,
				'other' => 4,
				'total' => 10,
			),
			CampaignProgress::progress( $stats )
		);
	}

	/**
	 * A task linked to the parent and the child counts once in the roll-up (Plan rule 12).
	 *
	 * @covers TC-PLAN-020
	 */
	public function test_a_task_linked_at_two_levels_counts_once(): void {
		$rows = array(
			self::row( 1, 10, 'draft' ),
			self::row( 2, 10, 'draft' ),
			self::row( 9, 10, 'published' ),
			self::row( 9, 11, 'published' ),
			self::row( 3, 11, 'draft' ),
			self::row( 4, 12, 'draft' ), // Another campaign: ignored.
		);

		$this->assertSame( 4, CampaignProgress::stats( $rows, array( 10, 11 ) )['tasks_total'] );
		$this->assertSame( 3, CampaignProgress::stats( $rows, array( 10 ) )['tasks_total'] );
	}

	/**
	 * No tasks: zeros, and an all-published campaign is 100% done.
	 *
	 * @covers TC-PLAN-013e
	 */
	public function test_empty_and_all_published(): void {
		$empty = CampaignProgress::stats( array(), array( 1 ) );
		$this->assertSame( 0, $empty['published_pct'] );
		$this->assertSame( 0, CampaignProgress::progress( $empty )['total'] );

		$all = CampaignProgress::stats( array( self::row( 1, 1, 'published', false ), self::row( 2, 1, 'published', true ) ), array( 1 ) );
		$this->assertSame( 100, $all['published_pct'] );
		$this->assertSame( 0, $all['overdue'], 'A published task is never late.' );
	}

	/**
	 * Dates are `Y-m-d`; a date-time keeps its date; nonsense is refused.
	 *
	 * @covers TC-PLAN-011c
	 */
	public function test_dates(): void {
		$this->assertSame( '2026-10-01', CampaignService::date( '2026-10-01' ) );
		$this->assertSame( '2026-10-01', CampaignService::date( '2026-10-01T09:00:00Z' ) );
		$this->assertNull( CampaignService::date( '2026-02-30' ) );
		$this->assertNull( CampaignService::date( 'next week' ) );
	}

	/**
	 * A row becomes a campaign; the path gives the ancestors; members JSON is cleaned.
	 *
	 * @covers TC-PLAN-012c
	 */
	public function test_campaign_from_row(): void {
		$campaign = Campaign::from_row(
			array(
				'id'         => 40,
				'parent_id'  => 12,
				'path'       => '/3/12/40/',
				'depth'      => 2,
				'title'      => 'EMEA push',
				'start_date' => '2026-10-01',
				'end_date'   => null,
				'members'    => '{"users":[7,"x",12],"roles":["editor"]}',
				'created_at' => '2026-12-01 10:00:00',
				'updated_at' => '2026-12-01 10:00:00',
			)
		);

		$this->assertSame( 'CPN-40', $campaign->ref() );
		$this->assertSame( array( 3, 12 ), $campaign->ancestor_ids() );
		$this->assertNull( $campaign->end_date );
		$this->assertSame(
			array(
				'users' => array( 7, 12 ),
				'roles' => array( 'editor' ),
			),
			$campaign->members
		);
		$this->assertTrue( $campaign->inherit_from_parent );
	}

	/**
	 * On-time rate: published on or before the planned day, read in the site timezone, over
	 * the published tasks with a planned date; each task once across the subtree.
	 *
	 * @covers TC-PLAN-020
	 */
	public function test_on_time_rate_over_the_subtree(): void {
		$row = static fn( int $task, int $campaign, string $status, ?string $planned, ?string $published ): array => array(
			'task_id'      => $task,
			'campaign_id'  => $campaign,
			'status'       => $status,
			'overdue'      => false,
			'planned_at'   => $planned,
			'published_at' => $published,
		);

		$rows = array(
			$row( 1, 10, 'published', '2026-11-10 09:00:00', '2026-11-09 15:00:00' ), // Early.
			$row( 2, 10, 'draft', '2026-11-12 09:00:00', null ),                       // Not published: not counted.
			$row( 9, 10, 'published', '2026-11-20 09:00:00', '2026-11-20 22:00:00' ), // Same day in UTC.
			$row( 9, 11, 'published', '2026-11-20 09:00:00', '2026-11-20 22:00:00' ), // Same task in the child.
			$row( 3, 11, 'published', '2026-11-01 09:00:00', '2026-11-03 09:00:00' ), // Late.
			$row( 4, 11, 'published', null, '2026-11-03 09:00:00' ),                  // No planned date.
		);

		$utc = CampaignProgress::stats( $rows, array( 10, 11 ), new DateTimeZone( 'UTC' ) );
		$this->assertSame( 5, $utc['tasks_total'] );
		$this->assertSame( 2, $utc['on_time'] );
		$this->assertSame( 67, $utc['on_time_rate'] );

		// In Sydney (UTC+11) 22:00 UTC on the 20th is already the 21st: TSK-9 is a day late.
		$sydney = CampaignProgress::stats( $rows, array( 10, 11 ), new DateTimeZone( 'Australia/Sydney' ) );
		$this->assertSame( 33, $sydney['on_time_rate'] );

		$this->assertNull( CampaignProgress::stats( array( $row( 2, 10, 'draft', null, null ) ), array( 10 ) )['on_time_rate'] );
		$this->assertNull( CampaignProgress::on_time( null, '2026-11-01 00:00:00' ) );
	}

	/**
	 * The roll-up date range runs from the earliest start to the latest end in the subtree, and
	 * a sub-campaign outside its parent's dates is flagged (never blocked).
	 *
	 * @covers TC-PLAN-020
	 * @covers TC-PLAN-021b
	 */
	public function test_date_range_and_outside_parent(): void {
		$campaign = static fn( int $id, ?int $parent_id, string $path, ?string $start, ?string $end ): Campaign => Campaign::from_row(
			array(
				'id'         => $id,
				'parent_id'  => $parent_id,
				'path'       => $path,
				'depth'      => substr_count( $path, '/' ) - 2,
				'title'      => 'C' . $id,
				'start_date' => $start,
				'end_date'   => $end,
			)
		);

		$parent = $campaign( 1, null, '/1/', '2026-10-01', '2026-12-31' );
		$child  = $campaign( 2, 1, '/1/2/', '2026-09-15', '2026-11-30' );
		$grand  = $campaign( 3, 2, '/1/2/3/', '2026-11-01', '2027-01-15' );
		$other  = $campaign( 4, null, '/4/', '2025-01-01', '2028-01-01' );
		$all    = array( $parent, $child, $grand, $other );

		$ids = Rollup::subtree_ids( $parent, $all );
		$this->assertSame( array( 1, 2, 3 ), $ids );
		$this->assertSame(
			array(
				'start' => '2026-09-15',
				'end'   => '2027-01-15',
			),
			Rollup::date_range( $parent, $ids, array_combine( array( 1, 2, 3, 4 ), $all ) )
		);

		$this->assertTrue( Rollup::outside( $child, $parent ), 'Starts before the parent.' );
		$this->assertTrue( Rollup::outside( $grand, $child ), 'Ends after the parent.' );
		$this->assertFalse( Rollup::outside( $parent, null ) );
		$this->assertFalse( Rollup::outside( $campaign( 5, 1, '/1/5/', '2026-10-01', '2026-12-31' ), $parent ) );
	}
}
