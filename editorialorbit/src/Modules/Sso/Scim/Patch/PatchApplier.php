<?php
/**
 * Applies a SCIM PatchOp to a resource (RFC 7644 §3.5.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim\Patch;

use EditorialOrbit\Modules\Sso\Scim\ScimError;

defined( 'ABSPATH' ) || exit;

/**
 * Works on the resource as an array and returns the changed copy; the controllers compare the
 * two. Operation names are case-insensitive (Entra sends `Replace`), attribute names are
 * matched case-insensitively, and paths may carry a value filter:
 * `emails[type eq "work"].value`, `members[value eq "…"]`. Paths may start with a schema URN
 * (`urn:…:enterprise:2.0:User:department`). With no path the value is an object of
 * attribute => value (Okta: `{"active": false}`), dotted keys included.
 */
final class PatchApplier {

	public const SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:PatchOp';

	/**
	 * Apply every operation of a PatchOp body.
	 *
	 * @param array<string, mixed> $doc Resource.
	 * @param mixed                $body     PatchOp body.
	 * @return array<string, mixed>
	 * @throws ScimError `400 invalidSyntax` / `noTarget` / `invalidValue`.
	 */
	public static function apply( array $doc, $body ): array {
		if ( ! is_array( $body ) || ! isset( $body['Operations'] ) || ! is_array( $body['Operations'] ) ) {
			throw new ScimError( 400, 'invalidSyntax', 'Send a PatchOp with Operations.' );
		}
		foreach ( $body['Operations'] as $operation ) {
			if ( ! is_array( $operation ) ) {
				throw new ScimError( 400, 'invalidSyntax', 'Each operation must be an object.' );
			}
			$op = strtolower( (string) ( $operation['op'] ?? '' ) );
			if ( ! in_array( $op, array( 'add', 'replace', 'remove' ), true ) ) {
				throw new ScimError( 400, 'invalidSyntax', 'Operations must be add, replace or remove.' );
			}
			$path  = isset( $operation['path'] ) ? trim( (string) $operation['path'] ) : '';
			$value = $operation['value'] ?? null;

			if ( '' === $path ) {
				if ( 'remove' === $op ) {
					throw new ScimError( 400, 'noTarget', 'A remove operation needs a path.' );
				}
				if ( ! is_array( $value ) || array_is_list( $value ) ) {
					throw new ScimError( 400, 'invalidValue', 'Without a path the value must be an object.' );
				}
				foreach ( $value as $key => $sub_value ) {
					$doc = self::apply_path( $doc, $op, (string) $key, $sub_value );
				}
				continue;
			}

			$doc = self::apply_path( $doc, $op, $path, $value );
		}

		return $doc;
	}

	/**
	 * Apply one operation at a path.
	 *
	 * @param array<string, mixed> $doc Resource.
	 * @param string               $op       Operation.
	 * @param string               $path     Path.
	 * @param mixed                $value    Value.
	 * @return array<string, mixed>
	 * @throws ScimError On a path we can't follow.
	 */
	private static function apply_path( array $doc, string $op, string $path, $value ): array {
		list( $container, $path ) = self::split_urn( $path );
		if ( null !== $container ) {
			$key         = self::key( $doc, $container );
			$inner       = isset( $doc[ $key ] ) && is_array( $doc[ $key ] ) ? $doc[ $key ] : array();
			$doc[ $key ] = self::apply_path( $inner, $op, $path, $value );
			if ( array() === $doc[ $key ] ) {
				unset( $doc[ $key ] );
			}
			return $doc;
		}

		if ( 1 !== preg_match( '/^([A-Za-z0-9_$\-]+)(?:\[([^\]]*)\])?(?:\.([A-Za-z0-9_$\-]+))?$/', $path, $m ) ) {
			throw new ScimError( 400, 'invalidPath', 'This path isn\'t supported.' );
		}
		$attr   = $m[1];
		$filter = isset( $m[2] ) && '' !== $m[2] ? $m[2] : null;
		$sub    = $m[3] ?? '';

		if ( null !== $filter ) {
			return self::apply_filtered( $doc, $op, $attr, self::parse_filter( $filter ), $sub, $value );
		}

		$key = self::key( $doc, $attr );
		if ( '' !== $sub ) {
			$inner = isset( $doc[ $key ] ) && is_array( $doc[ $key ] ) ? $doc[ $key ] : array();
			if ( 'remove' === $op ) {
				unset( $inner[ self::key( $inner, $sub ) ] );
			} else {
				$inner[ self::key( $inner, $sub ) ] = $value;
			}
			$doc[ $key ] = $inner;
			return $doc;
		}

		$current = $doc[ $key ] ?? null;
		if ( 'remove' === $op ) {
			if ( is_array( $current ) && array_is_list( $current ) && is_array( $value ) ) {
				// `{"op":"remove","path":"members","value":[{"value":"id"}]}` removes those entries.
				$drop        = array_map( static fn( $v ) => is_array( $v ) ? strtolower( (string) ( $v['value'] ?? '' ) ) : strtolower( (string) $v ), array_is_list( $value ) ? $value : array( $value ) );
				$doc[ $key ] = array_values( array_filter( $current, static fn( $item ) => ! in_array( strtolower( (string) ( is_array( $item ) ? ( $item['value'] ?? '' ) : $item ) ), $drop, true ) ) );
				return $doc;
			}
			unset( $doc[ $key ] );
			return $doc;
		}

		if ( 'add' === $op && is_array( $current ) && array_is_list( $current ) ) {
			$add = is_array( $value ) && array_is_list( $value ) ? $value : array( $value );
			foreach ( $add as $item ) {
				if ( ! in_array( $item, $current, true ) ) {
					$current[] = $item;
				}
			}
			$doc[ $key ] = $current;
			return $doc;
		}

		if ( 'add' === $op && is_array( $current ) && ! array_is_list( $current ) && is_array( $value ) && ! array_is_list( $value ) ) {
			$doc[ $key ] = array_merge( $current, $value );
			return $doc;
		}

		$doc[ $key ] = $value;

		return $doc;
	}

	/**
	 * Apply an operation to the entries of a multi-valued attribute that match a filter.
	 *
	 * @param array<string, mixed>       $doc Resource.
	 * @param string                     $op       Operation.
	 * @param string                     $attr     Attribute.
	 * @param array{0: string, 1: mixed} $filter   [sub-attribute, value].
	 * @param string                     $sub      Sub-attribute to change, or ''.
	 * @param mixed                      $value    Value.
	 * @return array<string, mixed>
	 */
	private static function apply_filtered( array $doc, string $op, string $attr, array $filter, string $sub, $value ): array {
		$key     = self::key( $doc, $attr );
		$items   = isset( $doc[ $key ] ) && is_array( $doc[ $key ] ) ? array_values( $doc[ $key ] ) : array();
		$matched = false;
		foreach ( $items as $index => $item ) {
			if ( ! is_array( $item ) || ! self::matches( $item, $filter ) ) {
				continue;
			}
			$matched = true;
			if ( 'remove' === $op ) {
				if ( '' === $sub ) {
					unset( $items[ $index ] );
				} else {
					unset( $items[ $index ][ self::key( $item, $sub ) ] );
				}
				continue;
			}
			if ( '' === $sub ) {
				$items[ $index ] = is_array( $value ) ? array_merge( $item, $value ) : $item;
			} else {
				$items[ $index ][ self::key( $item, $sub ) ] = $value;
			}
		}

		if ( ! $matched && 'remove' !== $op ) {
			// Entra replaces `emails[type eq "work"].value` on a user without a work email.
			$new = array( $filter[0] => $filter[1] );
			if ( '' !== $sub ) {
				$new[ $sub ] = $value;
			} elseif ( is_array( $value ) ) {
				$new = array_merge( $new, $value );
			}
			$items[] = $new;
		}

		$doc[ $key ] = array_values( $items );

		return $doc;
	}

	/**
	 * Parse `type eq "work"` inside brackets.
	 *
	 * @param string $filter Filter.
	 * @return array{0: string, 1: mixed}
	 * @throws ScimError `400 invalidFilter`.
	 */
	private static function parse_filter( string $filter ): array {
		if ( 1 !== preg_match( '/^\s*([A-Za-z0-9_$\-]+)\s+eq\s+(?:"((?:[^"\\\\]|\\\\.)*)"|(true|false|[0-9.]+))\s*$/i', $filter, $m ) ) {
			throw new ScimError( 400, 'invalidFilter', 'Only "eq" filters are supported in paths.' );
		}
		if ( isset( $m[3] ) && '' !== $m[3] ) {
			$raw   = strtolower( $m[3] );
			$value = 'true' === $raw ? true : ( 'false' === $raw ? false : $m[3] );
			return array( $m[1], $value );
		}

		return array( $m[1], stripslashes( $m[2] ?? '' ) );
	}

	/**
	 * Whether an entry matches a filter (strings case-insensitively).
	 *
	 * @param array<string, mixed>       $item   Entry.
	 * @param array{0: string, 1: mixed} $filter Filter.
	 */
	private static function matches( array $item, array $filter ): bool {
		$actual = $item[ self::key( $item, $filter[0] ) ] ?? null;
		if ( is_string( $actual ) && is_string( $filter[1] ) ) {
			return strtolower( $actual ) === strtolower( $filter[1] );
		}

		return $actual === $filter[1] || ( is_scalar( $actual ) && is_scalar( $filter[1] ) && (string) $actual === (string) $filter[1] );
	}

	/**
	 * Split a URN-prefixed path into [schema URN, rest]; [null, path] otherwise.
	 *
	 * @param string $path Path.
	 * @return array{0: string|null, 1: string}
	 */
	private static function split_urn( string $path ): array {
		if ( 0 !== stripos( $path, 'urn:' ) ) {
			return array( null, $path );
		}
		$colon = strrpos( $path, ':' );
		if ( false === $colon ) {
			return array( null, $path );
		}
		$urn  = substr( $path, 0, $colon );
		$rest = substr( $path, $colon + 1 );
		if ( '' === $rest ) {
			return array( null, $path );
		}

		return array( $urn, $rest );
	}

	/**
	 * The existing key matching a name case-insensitively, or the name.
	 *
	 * @param array<mixed> $data Data.
	 * @param string       $name Name.
	 */
	private static function key( array $data, string $name ): string {
		foreach ( array_keys( $data ) as $key ) {
			if ( 0 === strcasecmp( (string) $key, $name ) ) {
				return (string) $key;
			}
		}

		return $name;
	}
}
