<?php
/**
 * Reads the Free parts of `eorb_settings_auth` with the defaults from settings-schema.md §12e.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth;

use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Core\Security\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of the sign-in settings. Saving belongs to `PUT /settings/auth` (M1-T141);
 * here every value is clamped to its range, so a hand-edited option can't weaken a rule.
 * Nested keys (`lockout.attempts`) are read from nested arrays, or from dotted keys.
 */
final class AuthSettings {

	/**
	 * The option (settings-schema.md §12e).
	 */
	public const OPTION = 'eorb_settings_auth';

	/**
	 * Defaults of the keys EditorialOrbit reads.
	 */
	public const DEFAULT_KEEP_SIGNED_IN_DAYS = 14;
	public const DEFAULT_LOCKOUT_ATTEMPTS    = 5;
	public const DEFAULT_LOCKOUT_MINUTES     = 15;

	/**
	 * Days a "Keep me signed in" session lasts (1–90, default 14).
	 */
	public function keep_signed_in_days(): int {
		return $this->int_in_range( $this->value( 'keep_signed_in_days' ), self::DEFAULT_KEEP_SIGNED_IN_DAYS, 1, 90 );
	}

	/**
	 * Failed sign-ins for one account from one IP address before it's locked (3–20, default 5).
	 */
	public function lockout_attempts(): int {
		return $this->int_in_range( $this->value( 'lockout', 'attempts' ), self::DEFAULT_LOCKOUT_ATTEMPTS, 3, 20 );
	}

	/**
	 * Minutes of the first lock (5–1440, default 15).
	 */
	public function lockout_minutes(): int {
		return $this->int_in_range( $this->value( 'lockout', 'minutes' ), self::DEFAULT_LOCKOUT_MINUTES, 5, 1440 );
	}

	/**
	 * Whether Email and password is on (always on in Free; `false` needs Pro and an emergency admin).
	 */
	public function password_on(): bool {
		$value = $this->value( 'methods', 'password' );

		return null === $value ? true : (bool) $value;
	}

	/**
	 * The emergency admin's user ID, or 0 (shared with SSO, R69).
	 */
	public function emergency_admin_id(): int {
		$value = $this->value( 'emergency_admin_id' );

		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Whether a way to sign in is switched on (`google`, `microsoft`, `sign_in_link`; M5).
	 *
	 * @param string $method Method key.
	 */
	public function method_on( string $method ): bool {
		if ( 'password' === $method ) {
			return $this->password_on();
		}

		return true === $this->value( 'methods', $method );
	}

	/**
	 * A provider's client ID (`google`, `microsoft`), trimmed.
	 *
	 * @param string $provider Provider key.
	 */
	public function client_id( string $provider ): string {
		$value = $this->value( $provider, 'client_id' );

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * A provider's client secret in plain text: the wp-config constant, else the saved value
	 * (decrypted), else ''. Never logged or sent back.
	 *
	 * @param string $provider Provider key.
	 */
	public function client_secret( string $provider ): string {
		$constant = 'EORB_AUTH_' . strtoupper( $provider ) . '_CLIENT_SECRET';
		if ( defined( $constant ) && is_string( constant( $constant ) ) && '' !== constant( $constant ) ) {
			return (string) constant( $constant );
		}

		$stored = $this->value( $provider, 'client_secret' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		try {
			return ( new Secrets( new Crypto() ) )->resolve( $stored );
		} catch ( \Throwable $error ) {
			return '';
		}
	}

	/**
	 * Microsoft: `organizations` (default), `tenant` or `common`.
	 */
	public function microsoft_audience(): string {
		$value = $this->value( 'microsoft', 'audience' );

		return in_array( $value, array( 'organizations', 'tenant', 'common' ), true ) ? (string) $value : 'organizations';
	}

	/**
	 * Microsoft directory (tenant) ID for **Only our organisation**, lower-case, or ''.
	 */
	public function microsoft_tenant_id(): string {
		$value = $this->value( 'microsoft', 'tenant_id' );

		return is_string( $value ) ? strtolower( trim( $value ) ) : '';
	}

	/**
	 * Allowed email domains for Google and Microsoft (lower-case punycode, `*.` for sub-domains).
	 *
	 * @return list<string>
	 */
	public function allowed_domains(): array {
		return $this->string_list( $this->value( 'allowed_domains' ) );
	}

	/**
	 * Whether Google and Microsoft may create accounts on first sign-in.
	 */
	public function create_accounts(): bool {
		return true === $this->value( 'create_accounts' );
	}

	/**
	 * Role for accounts created on first sign-in (Contributor by default, R55c; never Administrator).
	 */
	public function default_role(): string {
		$value = $this->value( 'default_role' );

		return is_string( $value ) && '' !== $value && 'administrator' !== $value ? $value : 'contributor';
	}

	/**
	 * Roles that can't use sign-in links (Administrator by default).
	 *
	 * @return list<string>
	 */
	public function link_blocked_roles(): array {
		$value = $this->value( 'link_blocked_roles' );

		return is_array( $value ) ? $this->string_list( $value ) : array( 'administrator' );
	}

	/**
	 * Roles that must use two-step verification.
	 *
	 * @return list<string>
	 */
	public function two_step_required_roles(): array {
		return $this->string_list( $this->value( 'two_step', 'required_roles' ) );
	}

	/**
	 * Days people in those roles may put off the set-up (0–14, default 7).
	 */
	public function two_step_grace_days(): int {
		return $this->int_in_range( $this->value( 'two_step', 'grace_days' ), 7, 0, 14 );
	}

	/**
	 * Whether **Remember this device for 30 days** is offered (default on).
	 */
	public function two_step_remember_devices(): bool {
		$value = $this->value( 'two_step', 'remember_devices' );

		return null === $value ? true : (bool) $value;
	}

	/**
	 * Whether two-step is also asked after Google or Microsoft (default off).
	 */
	public function two_step_after_provider(): bool {
		return true === $this->value( 'two_step', 'after_provider' );
	}

	/**
	 * A list of non-empty strings.
	 *
	 * @param mixed $value Stored value.
	 * @return list<string>
	 */
	private function string_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values( array_filter( array_map( static fn( $item ): string => is_string( $item ) ? trim( $item ) : '', $value ), static fn( string $item ): bool => '' !== $item ) );
	}

	/**
	 * A value by key and optional sub-key; accepts nested arrays and dotted keys.
	 *
	 * @param string      $key     Key.
	 * @param string|null $sub_key Sub-key.
	 * @return mixed
	 */
	private function value( string $key, ?string $sub_key = null ) {
		$stored = get_option( self::OPTION, array() );
		$raw    = is_array( $stored ) ? $stored : array();

		if ( null === $sub_key ) {
			return $raw[ $key ] ?? null;
		}

		if ( isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) && array_key_exists( $sub_key, $raw[ $key ] ) ) {
			return $raw[ $key ][ $sub_key ];
		}

		return $raw[ $key . '.' . $sub_key ] ?? null;
	}

	/**
	 * An integer within a range, or the default when missing or not a number.
	 *
	 * @param mixed $value   Stored value.
	 * @param int   $fallback Default.
	 * @param int   $min     Minimum.
	 * @param int   $max     Maximum.
	 */
	private function int_in_range( $value, int $fallback, int $min, int $max ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}

		return max( $min, min( $max, (int) $value ) );
	}
}
