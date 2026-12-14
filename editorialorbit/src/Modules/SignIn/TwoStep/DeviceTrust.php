<?php
/**
 * Remember this device for 30 days (auth.md §5.4, EO-AUTH-017).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use EditorialOrbit\Modules\SignIn\Support\Cookies;

defined( 'ABSPATH' ) || exit;

/**
 * Cookie `eorb_2s_device` = `{selector}.{validator}` (12 + 32 random bytes, base64url). User meta
 * `eorb_two_step_devices` keeps at most 10 `{selector, validator_hash, label, created, expires}`
 * (sha256 of the validator), the oldest dropped first. Checked with `hash_equals`.
 */
class DeviceTrust {

	/**
	 * Cookie name.
	 */
	public const COOKIE = 'eorb_2s_device';

	/**
	 * User meta key.
	 */
	public const META = 'eorb_two_step_devices';

	/**
	 * Devices kept per account.
	 */
	public const MAX = 10;

	/**
	 * How long a device is remembered (seconds).
	 */
	public const TTL = 30 * DAY_IN_SECONDS;

	/**
	 * Returns the current Unix time.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $clock;

	/**
	 * Build it.
	 *
	 * @param \Closure|null $clock Returns the current Unix time (tests move it).
	 * @phpstan-param (\Closure(): int)|null $clock
	 */
	public function __construct( ?\Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Remember this browser for the account.
	 *
	 * @param int    $user_id User ID.
	 * @param string $label   Browser label ("Chrome on macOS").
	 */
	public function remember( int $user_id, string $label ): void {
		$now       = ( $this->clock )();
		$selector  = self::b64( random_bytes( 12 ) );
		$validator = self::b64( random_bytes( 32 ) );
		$devices   = array_values(
			array_filter(
				$this->devices( $user_id ),
				static fn( array $device ): bool => (int) $device['expires'] > $now
			)
		);

		$devices[] = array(
			'selector'       => $selector,
			'validator_hash' => hash( 'sha256', $validator ),
			'label'          => substr( $label, 0, 80 ),
			'created'        => $now,
			'expires'        => $now + self::TTL,
		);
		$devices   = array_slice( $devices, -self::MAX );

		update_user_meta( $user_id, self::META, $devices );
		Cookies::set( self::COOKIE, $selector . '.' . $validator, $now + self::TTL, 'Lax' );
	}

	/**
	 * Whether this browser is remembered for the account.
	 *
	 * @param int $user_id User ID.
	 */
	public function is_trusted( int $user_id ): bool {
		$cookie = Cookies::get( self::COOKIE );
		$parts  = explode( '.', $cookie, 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return false;
		}
		$now = ( $this->clock )();
		foreach ( $this->devices( $user_id ) as $device ) {
			if ( hash_equals( (string) $device['selector'], $parts[0] ) ) {
				return (int) $device['expires'] > $now && hash_equals( (string) $device['validator_hash'], hash( 'sha256', $parts[1] ) );
			}
		}

		return false;
	}

	/**
	 * Remembered devices that haven't expired.
	 *
	 * @param int $user_id User ID.
	 */
	public function count( int $user_id ): int {
		$now = ( $this->clock )();

		return count( array_filter( $this->devices( $user_id ), static fn( array $device ): bool => (int) $device['expires'] > $now ) );
	}

	/**
	 * Remembered devices that haven't expired, for the profile.
	 *
	 * @param int $user_id User ID.
	 * @return list<array{label: string, created: int, expires: int}>
	 */
	public function list( int $user_id ): array {
		$now = ( $this->clock )();
		$out = array();
		foreach ( $this->devices( $user_id ) as $device ) {
			if ( $device['expires'] > $now ) {
				$out[] = array(
					'label'   => $device['label'],
					'created' => $device['created'],
					'expires' => $device['expires'],
				);
			}
		}

		return $out;
	}

	/**
	 * Forget every device of the account.
	 *
	 * @param int $user_id User ID.
	 */
	public function forget_all( int $user_id ): void {
		delete_user_meta( $user_id, self::META );
	}

	/**
	 * The stored devices.
	 *
	 * @param int $user_id User ID.
	 * @return list<array{selector: string, validator_hash: string, label: string, created: int, expires: int}>
	 */
	private function devices( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META, true );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $device ) {
			if ( is_array( $device ) && isset( $device['selector'], $device['validator_hash'], $device['expires'] ) ) {
				$out[] = array(
					'selector'       => (string) $device['selector'],
					'validator_hash' => (string) $device['validator_hash'],
					'label'          => (string) ( $device['label'] ?? '' ),
					'created'        => (int) ( $device['created'] ?? 0 ),
					'expires'        => (int) $device['expires'],
				);
			}
		}

		return $out;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw Bytes.
	 */
	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- random cookie value.
	}
}
