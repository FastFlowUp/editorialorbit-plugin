<?php
/**
 * Step due dates and escalation times (EO-WF-013): calendar or business days, in the site's
 * timezone.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Sla;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * A step's due date is a day: the step is due by the end of that day (23:59:59) in the site's
 * timezone, stored in UTC. "N days after the step starts" counts from the day it starts;
 * "N days before the planned date" counts back from the task's planned day (no planned date:
 * no due date). With business days on, Saturdays and Sundays are skipped and a due date never
 * falls on one: forward counts move on to Monday, backward counts back to Friday (R42: no
 * holidays). Escalation goes `escalation_delay_days` (business days when on) after the due time.
 *
 * Pure: no database, no WordPress calls except `for_site()`.
 */
final class SlaCalculator {

	/**
	 * Build the calculator.
	 *
	 * @param DateTimeZone $timezone The site's timezone.
	 */
	public function __construct( private DateTimeZone $timezone ) {}

	/**
	 * The calculator in the site's timezone.
	 */
	public static function for_site(): self {
		return new self( wp_timezone() );
	}

	/**
	 * A step's due date, UTC `Y-m-d H:i:s`, or null when it has none.
	 *
	 * @param int|null    $offset_days   Due offset in days (null: no due date).
	 * @param string      $mode          `after_start` or `before_planned`.
	 * @param bool        $business_days Skip Saturdays and Sundays.
	 * @param string      $started_at    When the step starts, UTC `Y-m-d H:i:s`.
	 * @param string|null $planned_at    The task's planned date, UTC, or null.
	 */
	public function due_at( ?int $offset_days, string $mode, bool $business_days, string $started_at, ?string $planned_at ): ?string {
		if ( null === $offset_days || $offset_days < 0 ) {
			return null;
		}

		if ( 'before_planned' === $mode ) {
			if ( null === $planned_at || '' === $planned_at ) {
				return null;
			}
			$day = $this->subtract_days( $this->local_day( $planned_at ), $offset_days, $business_days );
		} else {
			$day = $this->add_days( $this->local_day( $started_at ), $offset_days, $business_days );
		}

		return self::utc( $day->setTime( 23, 59, 59 ) );
	}

	/**
	 * When the escalation people hear: the due time plus the delay, UTC `Y-m-d H:i:s`.
	 *
	 * @param string $due_at        Due date, UTC.
	 * @param int    $delay_days    Escalation delay in days.
	 * @param bool   $business_days Skip Saturdays and Sundays.
	 */
	public function escalate_at( string $due_at, int $delay_days, bool $business_days ): string {
		$due  = $this->local( $due_at );
		$time = array( (int) $due->format( 'G' ), (int) $due->format( 'i' ), (int) $due->format( 's' ) );
		$day  = $this->add_days( $due->setTime( 0, 0 ), max( 0, $delay_days ), $business_days );

		return self::utc( $day->setTime( ...$time ) );
	}

	/**
	 * Whole days past the due date (at least 1 once it has passed; 0 before).
	 *
	 * @param string            $due_at Due date, UTC.
	 * @param DateTimeImmutable $now    Now.
	 */
	public function days_overdue( string $due_at, DateTimeImmutable $now ): int {
		$late = $now->getTimestamp() - $this->local( $due_at )->getTimestamp();
		if ( $late <= 0 ) {
			return 0;
		}

		return max( 1, intdiv( $late, 86400 ) );
	}

	/**
	 * A day plus N days (business days: weekdays only, and never ending on a weekend).
	 *
	 * @param DateTimeImmutable $day           Start day (local).
	 * @param int               $days          How many days.
	 * @param bool              $business_days Skip Saturdays and Sundays.
	 */
	public function add_days( DateTimeImmutable $day, int $days, bool $business_days ): DateTimeImmutable {
		if ( ! $business_days ) {
			return $day->modify( '+' . $days . ' days' );
		}

		$counted = 0;
		while ( $counted < $days ) {
			$day = $day->modify( '+1 day' );
			if ( ! self::is_weekend( $day ) ) {
				++$counted;
			}
		}
		while ( self::is_weekend( $day ) ) {
			$day = $day->modify( '+1 day' );
		}

		return $day;
	}

	/**
	 * A day minus N days (business days: weekdays only, and never ending on a weekend).
	 *
	 * @param DateTimeImmutable $day           Start day (local).
	 * @param int               $days          How many days.
	 * @param bool              $business_days Skip Saturdays and Sundays.
	 */
	public function subtract_days( DateTimeImmutable $day, int $days, bool $business_days ): DateTimeImmutable {
		if ( ! $business_days ) {
			return $day->modify( '-' . $days . ' days' );
		}

		$counted = 0;
		while ( $counted < $days ) {
			$day = $day->modify( '-1 day' );
			if ( ! self::is_weekend( $day ) ) {
				++$counted;
			}
		}
		while ( self::is_weekend( $day ) ) {
			$day = $day->modify( '-1 day' );
		}

		return $day;
	}

	/**
	 * Whether a day is a Saturday or Sunday.
	 *
	 * @param DateTimeImmutable $day Day.
	 */
	public static function is_weekend( DateTimeImmutable $day ): bool {
		return (int) $day->format( 'N' ) >= 6;
	}

	/**
	 * Midnight of a UTC time's day in the site's timezone.
	 *
	 * @param string $utc UTC `Y-m-d H:i:s`.
	 */
	private function local_day( string $utc ): DateTimeImmutable {
		return $this->local( $utc )->setTime( 0, 0 );
	}

	/**
	 * A UTC time in the site's timezone.
	 *
	 * @param string $utc UTC `Y-m-d H:i:s`.
	 */
	private function local( string $utc ): DateTimeImmutable {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( $this->timezone );
	}

	/**
	 * A time as UTC `Y-m-d H:i:s`.
	 *
	 * @param DateTimeImmutable $time Time.
	 */
	private static function utc( DateTimeImmutable $time ): string {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
