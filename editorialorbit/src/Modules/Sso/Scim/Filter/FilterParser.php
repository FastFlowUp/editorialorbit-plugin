<?php
/**
 * The SCIM filter subset we support: `attr eq value` joined by `and` (sso.md §5.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim\Filter;

use EditorialOrbit\Modules\Sso\Scim\ScimError;

defined( 'ABSPATH' ) || exit;

/**
 * `userName eq "maya@lumen.com" and active eq true` → `[['username', 'maya@lumen.com'],
 * ['active', true]]`. Attribute names are matched case-insensitively against an allow-list and
 * returned in lower case. Anything else (other operators, `or`, `not`, brackets, unknown
 * attributes) is `400 invalidFilter`.
 */
final class FilterParser {

	/**
	 * Parse a filter.
	 *
	 * @param string             $filter  Filter text.
	 * @param array<int, string> $allowed Allowed attribute paths (any case).
	 * @return list<array{0: string, 1: string|bool|int|float|null}>
	 * @throws ScimError `400 invalidFilter`.
	 */
	public static function parse( string $filter, array $allowed ): array {
		$allowed = array_map( 'strtolower', $allowed );
		$tokens  = self::tokens( $filter );
		$terms   = array();
		$count   = count( $tokens );
		$i       = 0;

		while ( $i < $count ) {
			if ( $i + 2 >= $count ) {
				throw self::invalid();
			}
			list( $path_type, $path ) = $tokens[ $i ];
			list( $op_type, $op )     = $tokens[ $i + 1 ];
			list( $value_type, $raw ) = $tokens[ $i + 2 ];
			if ( 'word' !== $path_type || 'word' !== $op_type || 'eq' !== strtolower( (string) $op ) ) {
				throw self::invalid();
			}
			$path = strtolower( (string) $path );
			if ( ! in_array( $path, $allowed, true ) ) {
				throw self::invalid();
			}
			$terms[] = array( $path, self::value( $value_type, $raw ) );
			$i      += 3;
			if ( $i < $count ) {
				if ( 'word' !== $tokens[ $i ][0] || 'and' !== strtolower( (string) $tokens[ $i ][1] ) || $i + 1 >= $count ) {
					throw self::invalid();
				}
				++$i;
			}
		}

		if ( array() === $terms ) {
			throw self::invalid();
		}

		return $terms;
	}

	/**
	 * Split into `word` and `string` tokens.
	 *
	 * @param string $filter Filter.
	 * @return list<array{0: string, 1: string}>
	 * @throws ScimError On a broken string or a character we don't support.
	 */
	private static function tokens( string $filter ): array {
		$tokens = array();
		$length = strlen( $filter );
		$i      = 0;
		while ( $i < $length ) {
			$char = $filter[ $i ];
			if ( ctype_space( $char ) ) {
				++$i;
				continue;
			}
			if ( '"' === $char ) {
				$value = '';
				++$i;
				$closed = false;
				while ( $i < $length ) {
					$c = $filter[ $i ];
					if ( '\\' === $c && $i + 1 < $length ) {
						$value .= $filter[ $i + 1 ];
						$i     += 2;
						continue;
					}
					if ( '"' === $c ) {
						$closed = true;
						++$i;
						break;
					}
					$value .= $c;
					++$i;
				}
				if ( ! $closed ) {
					throw self::invalid();
				}
				$tokens[] = array( 'string', $value );
				continue;
			}
			if ( 1 !== preg_match( '/\G[A-Za-z0-9_.:$\-]+/', $filter, $match, 0, $i ) ) {
				throw self::invalid();
			}
			$tokens[] = array( 'word', $match[0] );
			$i       += strlen( $match[0] );
		}

		return $tokens;
	}

	/**
	 * A comparison value.
	 *
	 * @param string $type `string` or `word`.
	 * @param string $raw  Raw text.
	 * @return string|bool|int|float|null
	 * @throws ScimError When a bare word isn't true, false, null or a number.
	 */
	private static function value( string $type, string $raw ) {
		if ( 'string' === $type ) {
			return $raw;
		}
		$lower = strtolower( $raw );
		if ( 'true' === $lower ) {
			return true;
		}
		if ( 'false' === $lower ) {
			return false;
		}
		if ( 'null' === $lower ) {
			return null;
		}
		if ( is_numeric( $raw ) ) {
			return str_contains( $raw, '.' ) ? (float) $raw : (int) $raw;
		}

		throw self::invalid();
	}

	/**
	 * `400 invalidFilter`.
	 */
	private static function invalid(): ScimError {
		return new ScimError( 400, 'invalidFilter', 'This filter isn\'t supported. Use "eq" on userName, externalId, emails.value, active or displayName, joined by "and".' );
	}
}
