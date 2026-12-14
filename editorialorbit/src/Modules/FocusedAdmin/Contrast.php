<?php
/**
 * Colour contrast helpers (WCAG 2.x relative luminance).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

defined( 'ABSPATH' ) || exit;

/**
 * Contrast ratio of two `#rrggbb` colours and a darker shade for hover states. Settings ›
 * Branding warns (doesn't refuse) when button text is below 4.5:1 (EO-ADM-006, TC-ADM-006d).
 */
final class Contrast {

	/**
	 * WCAG AA for normal text.
	 */
	public const AA = 4.5;

	/**
	 * The contrast ratio, 1 to 21.
	 *
	 * @param string $first  `#rrggbb`.
	 * @param string $second `#rrggbb`.
	 */
	public static function ratio( string $first, string $second ): float {
		$a = self::luminance( $first );
		$b = self::luminance( $second );

		return ( max( $a, $b ) + 0.05 ) / ( min( $a, $b ) + 0.05 );
	}

	/**
	 * Whether text in one colour on the other passes AA.
	 *
	 * @param string $text       Text colour.
	 * @param string $background Background colour.
	 */
	public static function passes_aa( string $text, string $background ): bool {
		return self::ratio( $text, $background ) >= self::AA;
	}

	/**
	 * The colour mixed with black.
	 *
	 * @param string $hex    `#rrggbb`.
	 * @param float  $amount 0 (same) to 1 (black).
	 */
	public static function shade( string $hex, float $amount ): string {
		$out = '#';
		foreach ( self::channels( $hex ) as $channel ) {
			$out .= sprintf( '%02X', (int) round( $channel * ( 1 - $amount ) ) );
		}

		return $out;
	}

	/**
	 * Relative luminance.
	 *
	 * @param string $hex `#rrggbb`.
	 */
	private static function luminance( string $hex ): float {
		$linear = array();
		foreach ( self::channels( $hex ) as $channel ) {
			$value    = $channel / 255;
			$linear[] = $value <= 0.03928 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
		}

		return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
	}

	/**
	 * Red, green and blue, 0–255 (black for anything that isn't `#rrggbb`).
	 *
	 * @param string $hex `#rrggbb`.
	 * @return array{0: int, 1: int, 2: int}
	 */
	private static function channels( string $hex ): array {
		if ( 1 !== preg_match( '/^#?([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})$/', $hex, $match ) ) {
			return array( 0, 0, 0 );
		}

		return array( (int) hexdec( $match[1] ), (int) hexdec( $match[2] ), (int) hexdec( $match[3] ) );
	}
}
