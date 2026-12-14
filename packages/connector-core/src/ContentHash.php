<?php
/**
 * The publication payload's content hash (connector-protocol.md §6).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore;

defined( 'ABSPATH' ) || exit;

/**
 * `content_hash` = hex SHA-256 of the canonical JSON of the payload without `content_hash`
 * itself: object keys sorted (byte order) at every depth, lists kept in order, `JSON_UNESCAPED_SLASHES
 * | JSON_UNESCAPED_UNICODE`, no whitespace. The main site computes it; the site stores it and
 * treats an equal hash as "nothing changed". Shared vector: `tests/vectors/content-hash.json`.
 */
final class ContentHash {

	/**
	 * Hash of a payload.
	 *
	 * @param array<mixed> $payload Payload.
	 */
	public static function of( array $payload ): string {
		unset( $payload['content_hash'] );

		return hash( 'sha256', self::canonical_json( $payload ) );
	}

	/**
	 * Canonical JSON of a value.
	 *
	 * @param mixed $value Value.
	 */
	public static function canonical_json( mixed $value ): string {
		return (string) json_encode( self::sorted( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- plain PHP; must match byte for byte on both sides.
	}

	/**
	 * Sort object keys recursively.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function sorted( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( array_is_list( $value ) ) {
			return array_map( array( self::class, 'sorted' ), $value );
		}

		ksort( $value, SORT_STRING );

		return array_map( array( self::class, 'sorted' ), $value );
	}
}
