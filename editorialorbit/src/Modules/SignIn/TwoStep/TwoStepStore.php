<?php
/**
 * Two-step data on the account: user meta `eorb_two_step` (auth.md §12).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Support\Dates;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * `{secret (eo1:…), pending {secret (eo1:…), expires}, enabled_at, last_step, backup:[{hash,
 * used_at}], grace_started}`. The key is encrypted with Crypto and never leaves this class except
 * as raw bytes for checking a code, or once as Base32 during set-up.
 */
class TwoStepStore {

	/**
	 * User meta key.
	 */
	public const META = 'eorb_two_step';

	/**
	 * How long a set-up waits for its first code (seconds).
	 */
	public const SETUP_TTL = 600;

	/**
	 * Encryption.
	 *
	 * @var Crypto
	 */
	private Crypto $crypto;

	/**
	 * Returns the current Unix time.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $clock;

	/**
	 * Build the store.
	 *
	 * @param Crypto|null   $crypto Encryption.
	 * @param \Closure|null $clock  Returns the current Unix time (tests move it).
	 * @phpstan-param (\Closure(): int)|null $clock
	 */
	public function __construct( ?Crypto $crypto = null, ?\Closure $clock = null ) {
		$this->crypto = $crypto ?? new Crypto();
		$this->clock  = $clock ?? static fn(): int => time();
	}

	/**
	 * Now.
	 */
	public function now(): int {
		return ( $this->clock )();
	}

	/**
	 * The stored data.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, mixed>
	 */
	public function get( int $user_id ): array {
		$data = get_user_meta( $user_id, self::META, true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Save the data (empty removes the meta).
	 *
	 * @param int                  $user_id User ID.
	 * @param array<string, mixed> $data    Data.
	 */
	private function put( int $user_id, array $data ): void {
		$data = array_filter( $data, static fn( $value ): bool => null !== $value );
		if ( array() === $data ) {
			delete_user_meta( $user_id, self::META );
			return;
		}
		update_user_meta( $user_id, self::META, $data );
	}

	/**
	 * Whether two-step is on for the account.
	 *
	 * @param int $user_id User ID.
	 */
	public function is_enabled( int $user_id ): bool {
		$data = $this->get( $user_id );

		return isset( $data['secret'] ) && is_string( $data['secret'] ) && '' !== $data['secret'];
	}

	/**
	 * When it was turned on (UTC `Y-m-d H:i:s`), or ''.
	 *
	 * @param int $user_id User ID.
	 */
	public function enabled_at( int $user_id ): string {
		$data = $this->get( $user_id );

		return isset( $data['enabled_at'] ) && is_string( $data['enabled_at'] ) ? $data['enabled_at'] : '';
	}

	/**
	 * The raw key, or '' when off or unreadable (salts changed).
	 *
	 * @param int $user_id User ID.
	 */
	public function key( int $user_id ): string {
		$data = $this->get( $user_id );

		return isset( $data['secret'] ) && is_string( $data['secret'] ) ? $this->open( $data['secret'] ) : '';
	}

	/**
	 * Start a set-up: a new pending key for 10 minutes (any earlier pending key is replaced).
	 *
	 * @param int $user_id User ID.
	 * @return array{key: string, expires: int} Raw key and expiry.
	 */
	public function start_setup( int $user_id ): array {
		$key     = Totp::new_key();
		$expires = $this->now() + self::SETUP_TTL;
		$data    = $this->get( $user_id );

		$data['pending'] = array(
			'secret'  => $this->crypto->encrypt( $key ),
			'expires' => $expires,
		);
		$this->put( $user_id, $data );

		return array(
			'key'     => $key,
			'expires' => $expires,
		);
	}

	/**
	 * The pending key: `key` raw bytes, or null when none; `expired` when it timed out.
	 *
	 * @param int $user_id User ID.
	 * @return array{key: string|null, expired: bool}
	 */
	public function pending( int $user_id ): array {
		$data    = $this->get( $user_id );
		$pending = isset( $data['pending'] ) && is_array( $data['pending'] ) ? $data['pending'] : null;
		if ( null === $pending || ! isset( $pending['secret'] ) || ! is_string( $pending['secret'] ) ) {
			return array(
				'key'     => null,
				'expired' => false,
			);
		}
		if ( (int) ( $pending['expires'] ?? 0 ) < $this->now() ) {
			return array(
				'key'     => null,
				'expired' => true,
			);
		}
		$key = $this->open( $pending['secret'] );

		return array(
			'key'     => '' === $key ? null : $key,
			'expired' => false,
		);
	}

	/**
	 * Turn on with the pending key; returns the new backup codes.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Raw key (the pending one).
	 * @param int    $step    Step of the code that confirmed it.
	 * @return list<string>
	 */
	public function enable( int $user_id, string $key, int $step ): array {
		$codes = BackupCodes::generate();
		$data  = $this->get( $user_id );

		$data['secret']     = $this->crypto->encrypt( $key );
		$data['enabled_at'] = Dates::now_utc();
		$data['last_step']  = $step;
		$data['backup']     = BackupCodes::hash_all( $codes );
		unset( $data['pending'] );
		$this->put( $user_id, $data );

		return $codes;
	}

	/**
	 * Turn off: key, pending key and backup codes go (the grace start stays).
	 *
	 * @param int $user_id User ID.
	 */
	public function disable( int $user_id ): void {
		$data = $this->get( $user_id );
		unset( $data['secret'], $data['pending'], $data['enabled_at'], $data['last_step'], $data['backup'] );
		$this->put( $user_id, $data );
	}

	/**
	 * Last step used, or null.
	 *
	 * @param int $user_id User ID.
	 */
	public function last_step( int $user_id ): ?int {
		$data = $this->get( $user_id );

		return isset( $data['last_step'] ) && is_numeric( $data['last_step'] ) ? (int) $data['last_step'] : null;
	}

	/**
	 * Record a step as used.
	 *
	 * @param int $user_id User ID.
	 * @param int $step    Step.
	 */
	public function use_step( int $user_id, int $step ): void {
		$data              = $this->get( $user_id );
		$data['last_step'] = max( $step, (int) ( $data['last_step'] ?? 0 ) );
		$this->put( $user_id, $data );
	}

	/**
	 * Check a typed code against the key (and record its step on success).
	 *
	 * @param int    $user_id User ID.
	 * @param string $typed   What was typed.
	 * @return string `ok`, `code_reused` or `code_wrong`.
	 */
	public function check_code( int $user_id, string $typed ): string {
		$key = $this->key( $user_id );
		if ( '' === $key ) {
			return 'code_wrong';
		}
		$result = Totp::verify( $key, $typed, $this->now(), $this->last_step( $user_id ) );
		if ( null !== $result['step'] ) {
			$this->use_step( $user_id, $result['step'] );
			return 'ok';
		}

		return $result['reused'] ? 'code_reused' : 'code_wrong';
	}

	/**
	 * Use a backup code: true when an unused one matches (it's marked used).
	 *
	 * @param int    $user_id User ID.
	 * @param string $typed   What was typed.
	 */
	public function use_backup( int $user_id, string $typed ): bool {
		$code = BackupCodes::normalize( $typed );
		if ( ! BackupCodes::looks_like( $code ) ) {
			return false;
		}
		$data  = $this->get( $user_id );
		$codes = isset( $data['backup'] ) && is_array( $data['backup'] ) ? $data['backup'] : array();
		foreach ( $codes as $index => $row ) {
			if ( ! is_array( $row ) || ! empty( $row['used_at'] ) || ! isset( $row['hash'] ) || ! is_string( $row['hash'] ) ) {
				continue;
			}
			if ( wp_check_password( $code, $row['hash'] ) ) {
				$data['backup'][ $index ]['used_at'] = Dates::now_utc();
				$this->put( $user_id, $data );
				return true;
			}
		}

		return false;
	}

	/**
	 * Unused backup codes.
	 *
	 * @param int $user_id User ID.
	 */
	public function backup_left( int $user_id ): int {
		$data  = $this->get( $user_id );
		$codes = isset( $data['backup'] ) && is_array( $data['backup'] ) ? $data['backup'] : array();

		return count( array_filter( $codes, static fn( $row ): bool => is_array( $row ) && empty( $row['used_at'] ) ) );
	}

	/**
	 * A new set of backup codes (the old ones stop working).
	 *
	 * @param int $user_id User ID.
	 * @return list<string>
	 */
	public function new_backup_codes( int $user_id ): array {
		$codes          = BackupCodes::generate();
		$data           = $this->get( $user_id );
		$data['backup'] = BackupCodes::hash_all( $codes );
		$this->put( $user_id, $data );

		return $codes;
	}

	/**
	 * When the grace period started (Unix time), or 0.
	 *
	 * @param int $user_id User ID.
	 */
	public function grace_started( int $user_id ): int {
		$data = $this->get( $user_id );

		return isset( $data['grace_started'] ) && is_numeric( $data['grace_started'] ) ? (int) $data['grace_started'] : 0;
	}

	/**
	 * Start the grace period now (only once).
	 *
	 * @param int $user_id User ID.
	 */
	public function start_grace( int $user_id ): int {
		$started = $this->grace_started( $user_id );
		if ( $started > 0 ) {
			return $started;
		}
		$data                  = $this->get( $user_id );
		$data['grace_started'] = $this->now();
		$this->put( $user_id, $data );

		return $data['grace_started'];
	}

	/**
	 * Decrypt a stored key; '' when it can't be read.
	 *
	 * @param string $stored `eo1:…`.
	 */
	private function open( string $stored ): string {
		try {
			return $this->crypto->decrypt( $stored );
		} catch ( Throwable $error ) {
			return '';
		}
	}
}
