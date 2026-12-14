<?php
/**
 * Time-based one-time codes (RFC 6238 with HMAC-SHA1, RFC 4226 truncation).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

defined( 'ABSPATH' ) || exit;

/**
 * Six digits, 30-second steps, T0 = 0 and one step either side (auth.md §5.1). A step is accepted
 * only when it's newer than the last step used, so a code works once (`code_reused`). Codes are
 * compared with `hash_equals` and never logged.
 */
final class Totp {

	/**
	 * Seconds per step.
	 */
	public const PERIOD = 30;

	/**
	 * Digits per code.
	 */
	public const DIGITS = 6;

	/**
	 * Steps accepted either side of now.
	 */
	public const WINDOW = 1;

	/**
	 * Key length in bytes (160 bits, RFC 4226 §4).
	 */
	public const KEY_BYTES = 20;

	/**
	 * A new random key.
	 */
	public static function new_key(): string {
		return random_bytes( self::KEY_BYTES );
	}

	/**
	 * The step number of a time.
	 *
	 * @param int $time Unix time.
	 */
	public static function step( int $time ): int {
		return intdiv( $time, self::PERIOD );
	}

	/**
	 * The code for a step.
	 *
	 * @param string $key    Raw key bytes.
	 * @param int    $step   Step number.
	 * @param int    $digits Digits (6, or 8 for the RFC vectors).
	 */
	public static function code( string $key, int $step, int $digits = self::DIGITS ): string {
		$counter = pack( 'N2', ( $step >> 32 ) & 0xFFFFFFFF, $step & 0xFFFFFFFF );
		$hash    = hash_hmac( 'sha1', $counter, $key, true );
		$offset  = ord( $hash[19] ) & 0x0F;
		$value   = ( ( ord( $hash[ $offset ] ) & 0x7F ) << 24 )
			| ( ( ord( $hash[ $offset + 1 ] ) & 0xFF ) << 16 )
			| ( ( ord( $hash[ $offset + 2 ] ) & 0xFF ) << 8 )
			| ( ord( $hash[ $offset + 3 ] ) & 0xFF );

		return str_pad( (string) ( $value % ( 10 ** $digits ) ), $digits, '0', STR_PAD_LEFT );
	}

	/**
	 * Only the digits of what was typed ("123 456" and "123-456" read as "123456").
	 *
	 * @param string $typed What was typed or pasted.
	 */
	public static function clean( string $typed ): string {
		return (string) preg_replace( '/\D+/', '', $typed );
	}

	/**
	 * The step a code matches within the window, or null.
	 *
	 * @param string   $key       Raw key bytes.
	 * @param string   $typed     What was typed.
	 * @param int      $time      Unix time now.
	 * @param int|null $last_step Last step used (codes at or before it are refused).
	 * @return array{step: int|null, reused: bool}
	 */
	public static function verify( string $key, string $typed, int $time, ?int $last_step = null ): array {
		$code = self::clean( $typed );
		if ( self::DIGITS !== strlen( $code ) || '' === $key ) {
			return array(
				'step'   => null,
				'reused' => false,
			);
		}

		$now    = self::step( $time );
		$reused = false;
		for ( $offset = -self::WINDOW; $offset <= self::WINDOW; $offset++ ) {
			$step = $now + $offset;
			if ( hash_equals( self::code( $key, $step ), $code ) ) {
				if ( null !== $last_step && $step <= $last_step ) {
					$reused = true;
					continue;
				}

				return array(
					'step'   => $step,
					'reused' => false,
				);
			}
		}

		return array(
			'step'   => null,
			'reused' => $reused,
		);
	}

	/**
	 * The `otpauth://` address for the QR code (issuer = site name).
	 *
	 * @param string $issuer  Site name.
	 * @param string $account The person's email.
	 * @param string $encoded Base32 key.
	 */
	public static function uri( string $issuer, string $account, string $encoded ): string {
		$label = rawurlencode( $issuer ) . ':' . rawurlencode( $account );

		return 'otpauth://totp/' . $label . '?secret=' . $encoded . '&issuer=' . rawurlencode( $issuer ) . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
	}
}
