<?php
/**
 * Step due dates and escalation times (M1-T44).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Modules\Workflows\Sla\SlaCalculator;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-WF-013: a step is due by the end of its due day in the site's timezone; business days
 * skip Saturdays and Sundays. 3 Dec 2026 is a Thursday.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Sla\SlaCalculator
 * @covers TC-WF-013
 */
final class SlaCalculatorTest extends TestCase {

	public function test_counts_from_the_start(): void {
		$utc = new SlaCalculator( new DateTimeZone( 'UTC' ) );

		$this->assertSame( '2026-12-05 23:59:59', $utc->due_at( 2, 'after_start', false, '2026-12-03 10:00:00', null ) );
		$this->assertSame( '2026-12-03 23:59:59', $utc->due_at( 0, 'after_start', false, '2026-12-03 10:00:00', null ) );
		$this->assertNull( $utc->due_at( null, 'after_start', false, '2026-12-03 10:00:00', null ) );
	}

	public function test_business_days_skip_the_weekend(): void {
		$utc = new SlaCalculator( new DateTimeZone( 'UTC' ) );

		// Thursday + 2 working days: Friday, then Monday.
		$this->assertSame( '2026-12-07 23:59:59', $utc->due_at( 2, 'after_start', true, '2026-12-03 10:00:00', null ) );
		// Friday + 1 working day is Monday, not Saturday.
		$this->assertSame( '2026-12-07 23:59:59', $utc->due_at( 1, 'after_start', true, '2026-12-04 16:00:00', null ) );
		// Started on a Saturday, due "the day it starts": Monday.
		$this->assertSame( '2026-12-07 23:59:59', $utc->due_at( 0, 'after_start', true, '2026-12-05 09:00:00', null ) );
		// Without business days the weekend counts.
		$this->assertSame( '2026-12-05 23:59:59', $utc->due_at( 1, 'after_start', false, '2026-12-04 16:00:00', null ) );
	}

	public function test_counts_back_from_the_planned_date(): void {
		$utc = new SlaCalculator( new DateTimeZone( 'UTC' ) );

		// Planned Wednesday 9 Dec.
		$this->assertSame( '2026-12-06 23:59:59', $utc->due_at( 3, 'before_planned', false, '2026-12-01 10:00:00', '2026-12-09 09:00:00' ) );
		// Three working days back: Tuesday, Monday, Friday.
		$this->assertSame( '2026-12-04 23:59:59', $utc->due_at( 3, 'before_planned', true, '2026-12-01 10:00:00', '2026-12-09 09:00:00' ) );
		// Planned on a Sunday, "on the planned date" with working days: the Friday before.
		$this->assertSame( '2026-12-04 23:59:59', $utc->due_at( 0, 'before_planned', true, '2026-12-01 10:00:00', '2026-12-06 09:00:00' ) );
		// No planned date: no due date.
		$this->assertNull( $utc->due_at( 3, 'before_planned', false, '2026-12-01 10:00:00', null ) );
	}

	public function test_uses_the_site_timezone(): void {
		$sydney = new SlaCalculator( new DateTimeZone( 'Australia/Sydney' ) );

		// 15:00 UTC Friday is 02:00 Saturday in Sydney (UTC+11 in December).
		$this->assertSame( '2026-12-06 12:59:59', $sydney->due_at( 1, 'after_start', false, '2026-12-04 15:00:00', null ) );
		$this->assertSame( '2026-12-07 12:59:59', $sydney->due_at( 1, 'after_start', true, '2026-12-04 15:00:00', null ) );
	}

	public function test_escalation_time_and_days_overdue(): void {
		$utc = new SlaCalculator( new DateTimeZone( 'UTC' ) );

		$this->assertSame( '2026-12-05 23:59:59', $utc->escalate_at( '2026-12-04 23:59:59', 1, false ) );
		$this->assertSame( '2026-12-07 23:59:59', $utc->escalate_at( '2026-12-04 23:59:59', 1, true ) );
		$this->assertSame( '2026-12-04 23:59:59', $utc->escalate_at( '2026-12-04 23:59:59', 0, true ) );

		$this->assertSame( 0, $utc->days_overdue( '2026-12-04 23:59:59', new DateTimeImmutable( '2026-12-04 23:00:00', new DateTimeZone( 'UTC' ) ) ) );
		$this->assertSame( 1, $utc->days_overdue( '2026-12-04 23:59:59', new DateTimeImmutable( '2026-12-05 01:00:00', new DateTimeZone( 'UTC' ) ) ) );
		$this->assertSame( 2, $utc->days_overdue( '2026-12-04 23:59:59', new DateTimeImmutable( '2026-12-07 00:30:00', new DateTimeZone( 'UTC' ) ) ) );
	}

	public function test_weekend(): void {
		$this->assertTrue( SlaCalculator::is_weekend( new DateTimeImmutable( '2026-12-05' ) ) );
		$this->assertTrue( SlaCalculator::is_weekend( new DateTimeImmutable( '2026-12-06' ) ) );
		$this->assertFalse( SlaCalculator::is_weekend( new DateTimeImmutable( '2026-12-07' ) ) );
	}
}
