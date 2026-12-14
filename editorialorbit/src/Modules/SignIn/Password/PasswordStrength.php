<?php
/**
 * The server side of the password strength rule (EO-AUTH-004, EO-AUTH-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Password;

defined( 'ABSPATH' ) || exit;

/**
 * The page measures with core's zxcvbn (`password-strength-meter`) and refuses a score below 3.
 * PHP has no zxcvbn, so the server re-checks with a smaller estimate on the same scale (0–4, from
 * log10 of the guesses): common passwords, the person's own details, repeats, sequences and
 * keyboard rows count as a few guesses each, the rest by its character set. It errs on the lenient
 * side, so a password the page calls Strong is never refused here; it stops what skipped the page.
 */
final class PasswordStrength {

	/**
	 * Lowest score that may be saved (zxcvbn 3: "Strong" on the page).
	 */
	public const MIN_SCORE = 3;

	/**
	 * Common passwords and words, as whole tokens (each counts as about 1,000 guesses).
	 *
	 * @var list<string>
	 */
	private const COMMON = array(
		'password',
		'passw0rd',
		'p@ssword',
		'p@ssw0rd',
		'qwerty',
		'qwertyuiop',
		'asdf',
		'asdfgh',
		'zxcvbn',
		'letmein',
		'welcome',
		'admin',
		'administrator',
		'login',
		'iloveyou',
		'monkey',
		'dragon',
		'master',
		'sunshine',
		'princess',
		'football',
		'baseball',
		'shadow',
		'superman',
		'batman',
		'trustno1',
		'abc123',
		'secret',
		'changeme',
		'default',
		'wordpress',
		'editor',
		'author',
		'user',
		'test',
		'guest',
		'hello',
		'freedom',
		'whatever',
		'computer',
		'summer',
		'winter',
		'spring',
		'autumn',
		'love',
		'lovely',
		'flower',
		'michael',
		'jennifer',
		'charlie',
	);

	/**
	 * Keyboard rows and runs counted as sequences.
	 *
	 * @var list<string>
	 */
	private const SEQUENCES = array(
		'abcdefghijklmnopqrstuvwxyz',
		'0123456789',
		'qwertyuiop',
		'asdfghjkl',
		'zxcvbnm',
		'1qaz2wsx3edc',
	);

	/**
	 * Score 0–4 like zxcvbn.
	 *
	 * @param string $password    Password.
	 * @param array  $user_inputs The person's and the site's own words (login, email, name, site).
	 * @phpstan-param list<string> $user_inputs
	 */
	public static function score( string $password, array $user_inputs = array() ): int {
		$guesses = self::log10_guesses( $password, $user_inputs );

		if ( $guesses < 3 ) {
			return 0;
		}
		if ( $guesses < 6 ) {
			return 1;
		}
		if ( $guesses < 8 ) {
			return 2;
		}
		if ( $guesses < 10 ) {
			return 3;
		}

		return 4;
	}

	/**
	 * Whether a password may be saved.
	 *
	 * @param string $password    Password.
	 * @param array  $user_inputs The person's and the site's own words.
	 * @phpstan-param list<string> $user_inputs
	 */
	public static function is_strong_enough( string $password, array $user_inputs = array() ): bool {
		return self::score( $password, $user_inputs ) >= self::MIN_SCORE;
	}

	/**
	 * The words a person's password shouldn't lean on: login, email parts, names, site name and host.
	 *
	 * @param \WP_User|null $user The person, when known.
	 * @return list<string>
	 */
	public static function user_inputs( ?\WP_User $user ): array {
		$words = array( (string) get_bloginfo( 'name' ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( null !== $user ) {
			$words[] = (string) $user->user_login;
			$words[] = (string) $user->user_email;
			$words[] = (string) $user->display_name;
			$words[] = (string) $user->first_name;
			$words[] = (string) $user->last_name;
		}

		$out = array();
		foreach ( $words as $word ) {
			$parts = preg_split( '/[^\p{L}\p{N}]+/u', strtolower( $word ) );
			foreach ( false === $parts ? array() : $parts as $part ) {
				if ( mb_strlen( $part ) >= 3 ) {
					$out[] = $part;
				}
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * The estimated number of guesses, as log10.
	 *
	 * @param string $password    Password.
	 * @param array  $user_inputs Own words.
	 * @phpstan-param list<string> $user_inputs
	 */
	private static function log10_guesses( string $password, array $user_inputs ): float {
		$length = mb_strlen( $password );
		if ( 0 === $length ) {
			return 0.0;
		}

		$lower = mb_strtolower( $password );

		// The whole password is a common one, or one of the person's own words (with a few digits).
		$bare = (string) preg_replace( '/[\d\W_]+$/u', '', $lower );
		if ( in_array( $lower, self::COMMON, true ) || in_array( $bare, self::COMMON, true ) || in_array( $bare, $user_inputs, true ) ) {
			return 1.0 + 0.5 * max( 0, $length - mb_strlen( $bare ) );
		}

		$tokens = 0.0;
		$rest   = $lower;

		// Known words count as about 1,000 guesses each, wherever they are.
		$words = array_merge( self::COMMON, $user_inputs );
		usort( $words, static fn( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );
		foreach ( $words as $word ) {
			if ( '' === $word ) {
				continue;
			}
			$count = substr_count( $rest, $word );
			if ( $count > 0 ) {
				$tokens += 3.0 * $count;
				$rest    = str_replace( $word, "\0", $rest );
			}
		}

		// Runs of one character and sequences (abcd, 4321, qwer) count as one step each.
		$rest = (string) preg_replace( '/(.)\1{2,}/u', "\0", $rest );
		foreach ( self::SEQUENCES as $sequence ) {
			$reverse = strrev( $sequence );
			$length  = strlen( $sequence );
			for ( $size = $length; $size >= 4; $size-- ) {
				for ( $start = 0; $start + $size <= $length; $start++ ) {
					foreach ( array( substr( $sequence, $start, $size ), substr( $reverse, $start, $size ) ) as $run ) {
						if ( str_contains( $rest, $run ) ) {
							$rest    = str_replace( $run, "\0", $rest );
							$tokens += 1.5;
						}
					}
				}
			}
		}

		$left = mb_strlen( str_replace( "\0", '', $rest ) );

		return $tokens + $left * log10( max( 10, self::charset( $password ) ) );
	}

	/**
	 * Size of the character set the password draws from.
	 *
	 * @param string $password Password.
	 */
	private static function charset( string $password ): int {
		$size = 0;
		if ( 1 === preg_match( '/[a-z]/', $password ) ) {
			$size += 26;
		}
		if ( 1 === preg_match( '/[A-Z]/', $password ) ) {
			$size += 26;
		}
		if ( 1 === preg_match( '/\d/', $password ) ) {
			$size += 10;
		}
		if ( 1 === preg_match( '/[^a-zA-Z\d]/', $password ) ) {
			$size += 33;
		}

		return $size;
	}
}
