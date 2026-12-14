<?php
/**
 * Dates: stored in UTC as `Y-m-d H:i:s`, shown in the site time zone.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Support;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Date helpers shared by repositories and REST controllers.
 */
final class Dates {

	public const DB_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Now, in UTC, in the database format.
	 */
	public static function now_utc(): string {
		return gmdate( self::DB_FORMAT );
	}

	/**
	 * Parse a date string (ISO 8601 or database format) into a UTC value for the database.
	 * Strings without a time zone are read in the site time zone.
	 *
	 * @param string $value Date to parse.
	 * @return string|null Database value, or null when it isn't a date.
	 */
	public static function to_utc( string $value ): ?string {
		try {
			$date = new DateTimeImmutable( $value, wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}

		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DB_FORMAT );
	}

	/**
	 * Turn a database UTC value into ISO 8601 with the UTC offset, for REST responses.
	 *
	 * @param string|null $utc Database value.
	 */
	public static function to_iso( ?string $utc ): ?string {
		if ( null === $utc || '' === $utc || '0000-00-00 00:00:00' === $utc ) {
			return null;
		}

		$date = DateTimeImmutable::createFromFormat( self::DB_FORMAT, $utc, new DateTimeZone( 'UTC' ) );

		return false === $date ? null : $date->format( DATE_ATOM );
	}
}
