<?php
/**
 * Campaign health rule (EO-PLAN-027).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignHealth;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * On track, At risk and Off track from the roll-up counts and the end date.
 */
final class CampaignHealthTest extends TestCase {

	private const TODAY = '2026-12-04';

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	/**
	 * Counts as Rollup gives them.
	 *
	 * @param int $total   Tasks.
	 * @param int $done    Published.
	 * @param int $overdue Overdue, not published.
	 * @return array{tasks_total: int, published: int, overdue: int}
	 */
	private static function stats( int $total, int $done, int $overdue ): array {
		return array(
			'tasks_total' => $total,
			'published'   => $done,
			'overdue'     => $overdue,
		);
	}

	/**
	 * The five fixtures of TC-PLAN-027.
	 *
	 * @covers TC-PLAN-027
	 */
	public function test_the_five_fixtures(): void {
		// No overdue, end far away.
		$this->assertSame( 'on_track', CampaignHealth::evaluate( self::stats( 10, 2, 0 ), '2027-01-31', self::TODAY )['health'] );
		// One overdue of ten.
		$one = CampaignHealth::evaluate( self::stats( 10, 2, 1 ), '2027-01-31', self::TODAY );
		$this->assertSame( 'at_risk', $one['health'] );
		$this->assertSame( 'overdue', $one['reason'] );
		// End in 5 days at 70% done.
		$soon = CampaignHealth::evaluate( self::stats( 10, 7, 0 ), '2026-12-09', self::TODAY );
		$this->assertSame( 'at_risk', $soon['health'] );
		$this->assertSame( 'ending_soon', $soon['reason'] );
		// End passed with open tasks.
		$ended = CampaignHealth::evaluate( self::stats( 10, 9, 0 ), '2026-12-03', self::TODAY );
		$this->assertSame( 'off_track', $ended['health'] );
		$this->assertSame( 'ended_open', $ended['reason'] );
		// 30% overdue.
		$share = CampaignHealth::evaluate( self::stats( 10, 2, 3 ), '2027-01-31', self::TODAY );
		$this->assertSame( 'off_track', $share['health'] );
		$this->assertSame( 'overdue_share', $share['reason'] );
	}

	/**
	 * The edges: exactly 25% overdue is At risk, 75% done ending soon is On track, the end
	 * date today counts as within the window, ended with every task done is On track
	 * (TC-PLAN-013e), and a campaign without tasks or dates is On track.
	 *
	 * @covers TC-PLAN-027
	 * @covers TC-PLAN-013e
	 */
	public function test_edges(): void {
		$this->assertSame( 'at_risk', CampaignHealth::evaluate( self::stats( 4, 0, 1 ), null, self::TODAY )['health'] );
		$this->assertSame( 'on_track', CampaignHealth::evaluate( self::stats( 4, 3, 0 ), '2026-12-06', self::TODAY )['health'] );
		$this->assertSame( 'at_risk', CampaignHealth::evaluate( self::stats( 4, 2, 0 ), self::TODAY, self::TODAY )['health'] );
		$this->assertSame( 'on_track', CampaignHealth::evaluate( self::stats( 4, 2, 0 ), '2026-12-12', self::TODAY )['health'] );
		$this->assertSame( 'on_track', CampaignHealth::evaluate( self::stats( 5, 5, 0 ), '2026-11-01', self::TODAY )['health'] );
		$this->assertSame( 'on_track', CampaignHealth::evaluate( self::stats( 0, 0, 0 ), '2026-11-01', self::TODAY )['health'] );
		$this->assertSame( 'on_track', CampaignHealth::evaluate( self::stats( 3, 0, 0 ), null, self::TODAY )['health'] );
	}

	/**
	 * `eorb_campaign_health_rules` changes the thresholds; bad values keep the defaults.
	 *
	 * @covers TC-PLAN-027
	 */
	public function test_rules_filter(): void {
		Filters\expectApplied( 'eorb_campaign_health_rules' )->andReturn(
			array(
				'at_risk_days'          => 14,
				'at_risk_done_pct'      => 'many',
				'off_track_overdue_pct' => 50,
			)
		);

		$rules = CampaignHealth::rules();

		$this->assertSame(
			array(
				'at_risk_days'          => 14,
				'at_risk_done_pct'      => 75,
				'off_track_overdue_pct' => 50,
			),
			$rules
		);
		// 30% overdue is only At risk with a 50% threshold; 10 days out is "ending soon" at 14.
		$this->assertSame( 'at_risk', CampaignHealth::evaluate( self::stats( 10, 2, 3 ), null, self::TODAY, $rules )['health'] );
		$this->assertSame( 'ending_soon', CampaignHealth::evaluate( self::stats( 10, 2, 0 ), '2026-12-14', self::TODAY, $rules )['reason'] );
	}

	/**
	 * Plain words for the values.
	 */
	public function test_labels(): void {
		$this->assertSame( 'On track', CampaignHealth::label( 'on_track' ) );
		$this->assertSame( 'At risk', CampaignHealth::label( 'at_risk' ) );
		$this->assertSame( 'Off track', CampaignHealth::label( 'off_track' ) );
	}
}
