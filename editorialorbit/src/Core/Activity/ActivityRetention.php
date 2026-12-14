<?php
/**
 * How long activity entries are kept (R137): `eorb_settings_general.activity_retention_days`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity;

use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screens escape them where they show them.

/**
 * The allowed periods: `0` keeps every entry (Forever, the default), `365` one year, `730` two years.
 */
final class ActivityRetention {

	/**
	 * Settings key on the General tab.
	 */
	public const KEY = 'activity_retention_days';

	/**
	 * Forever: nothing is deleted.
	 */
	public const FOREVER = 0;

	/**
	 * The periods admins can choose, in days.
	 *
	 * @var list<int>
	 */
	public const CHOICES = array( self::FOREVER, 365, 730 );

	/**
	 * The saved period in days (`0` = Forever), as Settings › General › Advanced shows it.
	 */
	public static function current(): int {
		$stored = get_option( SettingsRegistry::option_name( GeneralTab::KEY ), array() );

		return is_array( $stored ) ? self::normalize( $stored[ self::KEY ] ?? self::FOREVER ) : self::FOREVER;
	}

	/**
	 * Validate a submitted value (`custom` field on the General tab).
	 *
	 * @param mixed $value   Submitted value: 0, 365 or 730 (numeric strings allowed).
	 * @param mixed $current Current value (unused).
	 * @throws InvalidArgumentException With the inline error message.
	 */
	public static function validate( $value, $current = null ): int {
		unset( $current );

		$days = self::choice( $value );
		if ( null === $days ) {
			throw new InvalidArgumentException( __( 'Choose Forever, 1 year or 2 years.', 'editorialorbit' ) );
		}

		return $days;
	}

	/**
	 * A stored value as one of the choices; anything else reads as Forever.
	 *
	 * @param mixed $stored Stored value.
	 */
	public static function normalize( $stored ): int {
		return self::choice( $stored ) ?? self::FOREVER;
	}

	/**
	 * The value as one of the choices, or null.
	 *
	 * @param mixed $value Value (numeric strings allowed).
	 */
	private static function choice( $value ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && in_array( $value, self::CHOICES, true ) ? $value : null;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
