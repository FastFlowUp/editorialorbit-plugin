<?php
/**
 * Cloud signing-key pins and rotation (R643; cloud.md §10.10, connector-protocol.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;

defined( 'ABSPATH' ) || exit;

/**
 * The site pins up to two cloud keys: `primary` (pinned at connect) and `next` (learnt from a
 * signed answer while the cloud rotates). Answers and the cloud's own requests verify with
 * either. A verified answer's `cloud_keys: {current, next}` moves the pins: `current` becomes
 * primary and `next` the next key, so a rotation never needs a reconnect. Nothing unsigned
 * changes a pin (`/v1/health`'s `next_key` is informational).
 *
 * The rules are pinned for PHP and TS by packages/connector-core/tests/vectors/cloud-keys.json.
 *
 * @phpstan-type Pin array{key_id: string, public_key: string}
 * @phpstan-type Pins array{primary: Pin|null, next: Pin|null}
 */
final class CloudKeys {

	/**
	 * The header naming the keys this site pins, most preferred first.
	 */
	public const HEADER = 'X-EO-Cloud-Key-Id';

	/**
	 * Pins after a verified answer signed by `$answer_key_id`.
	 *
	 * @param array<string, mixed> $pins          `{primary, next}`, each `{key_id, public_key}` or null.
	 * @param string               $answer_key_id The key id that signed the answer.
	 * @param mixed                $cloud_keys    The answer's `cloud_keys`, if any.
	 * @return array{accepted: bool, pins: array<string, mixed>}
	 */
	public static function after_answer( array $pins, string $answer_key_id, $cloud_keys ): array {
		$trusted = array_filter(
			array( $pins['primary'] ?? null, $pins['next'] ?? null ),
			static fn( $pin ): bool => is_array( $pin ) && is_string( $pin['key_id'] ?? null ) && hash_equals( $pin['key_id'], $answer_key_id )
		);
		if ( '' === $answer_key_id || array() === $trusted ) {
			return array(
				'accepted' => false,
				'pins'     => $pins,
			);
		}
		if ( ! is_array( $cloud_keys ) ) {
			return array(
				'accepted' => true,
				'pins'     => $pins,
			);
		}

		$current = self::valid( $cloud_keys['current'] ?? null );
		$next    = null === ( $cloud_keys['next'] ?? null ) ? null : self::valid( $cloud_keys['next'] );
		if ( null === $current || ( null !== ( $cloud_keys['next'] ?? null ) && null === $next ) ) {
			return array(
				'accepted' => true,
				'pins'     => $pins,
			);
		}

		return array(
			'accepted' => true,
			'pins'     => array(
				'primary' => $current,
				'next'    => null !== $next && $next['key_id'] !== $current['key_id'] ? $next : null,
			),
		);
	}

	/**
	 * A `{key_id, public_key}` whose id is the key's own id, or null.
	 *
	 * @param mixed $pin Candidate.
	 * @return array{key_id: string, public_key: string}|null
	 */
	public static function valid( $pin ): ?array {
		if ( ! is_array( $pin ) || ! is_string( $pin['key_id'] ?? null ) || ! is_string( $pin['public_key'] ?? null ) ) {
			return null;
		}
		$raw = Base64Url::decode( $pin['public_key'] );
		if ( ! is_string( $raw ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $raw ) || ! hash_equals( KeyPair::key_id( $raw ), $pin['key_id'] ) ) {
			return null;
		}

		return array(
			'key_id'     => $pin['key_id'],
			'public_key' => $pin['public_key'],
		);
	}

	/**
	 * What the old connection's key signs to hand this site's id to a new key (R641):
	 * `EO1MOVE\n{site_uuid}\n{new key id}`.
	 *
	 * @param string $site_uuid  This site's id at the cloud.
	 * @param string $new_key_id The new key's id.
	 */
	public static function move_message( string $site_uuid, string $new_key_id ): string {
		return "EO1MOVE\n" . strtolower( $site_uuid ) . "\n" . $new_key_id;
	}

	/**
	 * The `previous` proof for a connect body, signed with the old key.
	 *
	 * @param KeyPair $old       The key of the connection being replaced.
	 * @param string  $site_uuid This site's id.
	 * @param KeyPair $fresh     The new key.
	 * @return array{key_id: string, signature: string}
	 */
	public static function move_proof( KeyPair $old, string $site_uuid, KeyPair $fresh ): array {
		return array(
			'key_id'    => $old->id(),
			'signature' => Base64Url::encode( sodium_crypto_sign_detached( self::move_message( $site_uuid, $fresh->id() ), $old->secret_key ) ),
		);
	}
}
