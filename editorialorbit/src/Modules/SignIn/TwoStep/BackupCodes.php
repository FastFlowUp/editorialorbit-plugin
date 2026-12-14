<?php
/**
 * Backup codes for two-step verification (auth.md §5.2, EO-AUTH-018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

defined( 'ABSPATH' ) || exit;

/**
 * Ten codes of ten characters from an alphabet without look-alikes, shown as `xxxxx-xxxxx`.
 * Only `wp_hash_password()` hashes are stored; typed codes are normalised (lower-case, dashes and
 * spaces removed) before `wp_check_password()`.
 */
final class BackupCodes {

	/**
	 * Codes per set.
	 */
	public const COUNT = 10;

	/**
	 * Characters per code.
	 */
	public const LENGTH = 10;

	/**
	 * The alphabet (no 0, 1, i, l, o).
	 */
	private const ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

	/**
	 * A new set of codes, formatted for people.
	 *
	 * @return list<string>
	 */
	public static function generate(): array {
		$codes = array();
		$max   = strlen( self::ALPHABET ) - 1;
		for ( $made = 0; $made < self::COUNT; $made = count( $codes ) ) {
			$code = '';
			for ( $i = 0; $i < self::LENGTH; $i++ ) {
				$code .= self::ALPHABET[ random_int( 0, $max ) ];
			}
			$codes[ $code ] = self::format( $code );
		}

		return array_values( $codes );
	}

	/**
	 * What was typed, without case, dashes or spaces.
	 *
	 * @param string $typed What was typed.
	 */
	public static function normalize( string $typed ): string {
		return strtolower( (string) preg_replace( '/[\s-]+/', '', $typed ) );
	}

	/**
	 * Whether typed text looks like a backup code (after normalising).
	 *
	 * @param string $typed What was typed.
	 */
	public static function looks_like( string $typed ): bool {
		return 1 === preg_match( '/^[' . self::ALPHABET . ']{' . self::LENGTH . '}$/', self::normalize( $typed ) );
	}

	/**
	 * `abcdefghjk` → `abcde-fghjk`.
	 *
	 * @param string $code Normalised code.
	 */
	public static function format( string $code ): string {
		return substr( $code, 0, 5 ) . '-' . substr( $code, 5 );
	}

	/**
	 * Hash a set for storage.
	 *
	 * @param string[] $codes Codes as shown.
	 * @return list<array{hash: string, used_at: string|null}>
	 */
	public static function hash_all( array $codes ): array {
		return array_map(
			static fn( string $code ): array => array(
				'hash'    => wp_hash_password( self::normalize( $code ) ),
				'used_at' => null,
			),
			$codes
		);
	}
}
