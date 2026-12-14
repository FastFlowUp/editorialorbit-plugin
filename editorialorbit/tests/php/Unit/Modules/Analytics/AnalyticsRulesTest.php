<?php
/**
 * Pure rules of the Reports module: the losing-traffic rule, deltas, AI sources and the
 * top-queries cut (M4-T19, M4-T39, M4-T41, M4-T18).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Analytics;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Analytics\AiReferrers;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\Decay\DecayScanner;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Analytics\Reports\Compare;
use EditorialOrbit\Modules\Analytics\Sync\SyncService;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-ANA-019, EO-ANA-023, EO-ANA-024, EO-ANA-026.
 */
final class AnalyticsRulesTest extends TestCase {

	/**
	 * Default thresholds.
	 *
	 * @return array<string, mixed>
	 */
	private static function cfg(): array {
		return AnalyticsSettings::DECAY_DEFAULTS;
	}

	/**
	 * Clicks 200 → 120 (−40%, −80) flag the post on clicks with −40.
	 *
	 * @covers TC-ANA-024
	 */
	public function test_click_drop_is_flagged(): void {
		$result = DecayScanner::evaluate(
			array(
				'before_clicks' => 200,
				'now_clicks'    => 120,
				'before_views'  => 500,
				'now_views'     => 500,
			),
			self::cfg()
		);
		$this->assertTrue( $result['flag'] );
		$this->assertSame( 'clicks', $result['flagged_on'] );
		$this->assertSame( -40.0, $result['change_pct'] );
	}

	/**
	 * A small baseline or a small drop isn't flagged.
	 *
	 * @covers TC-ANA-024b
	 */
	public function test_small_baselines_and_drops_are_not_flagged(): void {
		$this->assertFalse(
			DecayScanner::evaluate(
				array(
					'before_clicks' => 40,
					'now_clicks'    => 10,
				),
				self::cfg()
			)['flag']
		);
		$this->assertFalse(
			DecayScanner::evaluate(
				array(
					'before_clicks' => 300,
					'now_clicks'    => 220,
				),
				self::cfg()
			)['flag']
		);
	}

	/**
	 * Page views 1,000 → 650 flag on views.
	 *
	 * @covers TC-ANA-024c
	 */
	public function test_view_drop_is_flagged(): void {
		$result = DecayScanner::evaluate(
			array(
				'before_clicks' => 100,
				'now_clicks'    => 100,
				'before_views'  => 1000,
				'now_views'     => 650,
			),
			self::cfg()
		);
		$this->assertTrue( $result['flag'] );
		$this->assertSame( 'views', $result['flagged_on'] );
		$this->assertSame( -35.0, $result['change_pct'] );
	}

	/**
	 * A drop that also happened last year is Seasonal and not flagged unless 15 points worse.
	 *
	 * @covers TC-ANA-024e
	 */
	public function test_seasonal_rule(): void {
		$base = array(
			'before_clicks'   => 200,
			'now_clicks'      => 120,
			'ly_before_weeks' => 4,
			'ly_now_weeks'    => 4,
		);
		$same = DecayScanner::evaluate(
			$base + array(
				'ly_before_clicks' => 200,
				'ly_now_clicks'    => 130,
			),
			self::cfg()
		);
		$this->assertTrue( $same['seasonal'] );
		$this->assertFalse( $same['flag'] );

		$milder = DecayScanner::evaluate(
			$base + array(
				'ly_before_clicks' => 200,
				'ly_now_clicks'    => 180,
			),
			self::cfg()
		);
		$this->assertFalse( $milder['seasonal'] );
		$this->assertTrue( $milder['flag'] );
	}

	/**
	 * Previous 0 is "New"; 200 → 150 is −50 / −25%; rates move in points.
	 *
	 * @covers TC-ANA-019b
	 */
	public function test_deltas(): void {
		$this->assertTrue( Compare::delta( 120, 0 )['new'] );
		$this->assertNull( Compare::delta( 120, 0 )['pct'] );
		$this->assertSame(
			array(
				'value' => -50,
				'pct'   => -25.0,
				'new'   => false,
			),
			Compare::delta( 150, 200 )
		);
		$this->assertSame( 2.0, Compare::delta( 0.63, 0.61, true )['value'] );
		$this->assertSame( 'better', Compare::kpi( 'position', 3.0, 4.0 )['better'] );
	}

	/**
	 * Known assistant hosts map to keys; `(direct)` and search engines never count as AI.
	 *
	 * @covers TC-ANA-026f
	 */
	public function test_ai_referrers(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( (string) $key ) );
		$ai = new AiReferrers();
		$this->assertSame( 'chatgpt', $ai->match( 'chat.openai.com' ) );
		$this->assertSame( 'chatgpt', $ai->match( 'chatgpt.com' ) );
		$this->assertSame( 'perplexity', $ai->match( 'www.perplexity.ai' ) );
		$this->assertNull( $ai->match( '(direct)' ) );
		$this->assertNull( $ai->match( 'bing' ) );
		$this->assertSame( AiReferrers::OTHER, $ai->match( 'newgpt.example' ) );
	}

	/**
	 * Top N queries per post by clicks, the rest summed as "(other)".
	 *
	 * @covers TC-ANA-023b
	 */
	public function test_top_queries_cut(): void {
		$queries = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$queries[ 'q' . $i ] = array_merge( MetricsRepository::zero(), array( 'clicks' => $i ) );
		}
		$cut = SyncService::top_queries( array( 7 => $queries ), 25 );
		$this->assertCount( 26, $cut[7] );
		$this->assertSame( 15, $cut[7]['(other)']['clicks'] );
		$this->assertArrayHasKey( 'q30', $cut[7] );
		$this->assertArrayNotHasKey( 'q1', $cut[7] );
	}
}
