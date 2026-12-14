<?php
/**
 * Base32 without padding (RFC 4648 §6), for authenticator keys.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes and decodes the RFC 4648 alphabet `A–Z2–7`. Decoding ignores spaces, dashes, padding and
 * case, so a key typed from the grouped display still reads (auth.md §5.1).
 */
final class Base32 {

	/**
	 * The alphabet.
	 */
	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	/**
	 * Bytes to Base32 without padding.
	 *
	 * @param string $bytes Raw bytes.
	 */
	public static function encode( string $bytes ): string {
		$out    = '';
		$buffer = 0;
		$bits   = 0;
		$length = strlen( $bytes );

		for ( $i = 0; $i < $length; $i++ ) {
			$buffer = ( $buffer << 8 ) | ord( $bytes[ $i ] );
			$bits  += 8;
			while ( $bits >= 5 ) {
				$bits -= 5;
				$out  .= self::ALPHABET[ ( $buffer >> $bits ) & 31 ];
			}
			$buffer &= ( 1 << $bits ) - 1;
		}

		if ( $bits > 0 ) {
			$out .= self::ALPHABET[ ( $buffer << ( 5 - $bits ) ) & 31 ];
		}

		return $out;
	}

	/**
	 * Base32 to bytes; null when a character isn't in the alphabet.
	 *
	 * @param string $text Base32 text.
	 */
	public static function decode( string $text ): ?string {
		$text   = strtoupper( (string) preg_replace( '/[\s=-]+/', '', $text ) );
		$out    = '';
		$buffer = 0;
		$bits   = 0;
		$length = strlen( $text );

		for ( $i = 0; $i < $length; $i++ ) {
			$value = strpos( self::ALPHABET, $text[ $i ] );
			if ( false === $value ) {
				return null;
			}
			$buffer = ( $buffer << 5 ) | $value;
			$bits  += 5;
			if ( $bits >= 8 ) {
				$bits -= 8;
				$out  .= chr( ( $buffer >> $bits ) & 255 );
			}
			$buffer &= ( 1 << $bits ) - 1;
		}

		return $out;
	}

	/**
	 * The key in groups of four for people to type ("JBSW Y3DP EHPK 3PXP").
	 *
	 * @param string $encoded Base32 text.
	 * @return list<string>
	 */
	public static function groups( string $encoded ): array {
		return str_split( $encoded, 4 );
	}
}
