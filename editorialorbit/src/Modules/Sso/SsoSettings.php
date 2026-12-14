<?php
/**
 * Reads `eorb_settings_sso` (settings-schema.md §12a) and the break-glass constant.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso;

use EditorialOrbit\Core\Auth\AuthSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view with defaults and ranges applied. The emergency admin is stored once, in
 * `eorb_settings_auth.emergency_admin_id` (R67), and read through AuthSettings.
 */
class SsoSettings {

	public const OPTION         = 'eorb_settings_sso';
	public const NETWORK_OPTION = 'eorb_sso_network';
	public const DISABLE_CONST  = 'EORB_SSO_DISABLE';

	/**
	 * The stored option.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Test seam: a constant can't be undefined, so integration tests switch the break-glass
	 * state through simulate_constant() instead of defining `EORB_SSO_DISABLE`.
	 *
	 * @var bool|null
	 */
	private static ?bool $simulated = null;

	/**
	 * Whether `EORB_SSO_DISABLE` is set (SSO enforcement and buttons off).
	 */
	public static function disabled_by_constant(): bool {
		if ( null !== self::$simulated ) {
			return self::$simulated;
		}

		return defined( self::DISABLE_CONST ) && (bool) constant( self::DISABLE_CONST );
	}

	/**
	 * Tests only: act as if `EORB_SSO_DISABLE` were set (true), unset (false), or read the
	 * real constant again (null).
	 *
	 * @internal
	 *
	 * @param bool|null $value Value.
	 */
	public static function simulate_constant( ?bool $value ): void {
		self::$simulated = $value;
	}

	/**
	 * Whether Require single sign-on is on (and not overridden by the constant).
	 */
	public function require_sso(): bool {
		return ! self::disabled_by_constant() && true === ( $this->all()['require_sso'] ?? false );
	}

	/**
	 * The stored Require SSO value, ignoring the constant.
	 */
	public function require_sso_stored(): bool {
		return true === ( $this->all()['require_sso'] ?? false );
	}

	/**
	 * The emergency admin's user ID, or 0.
	 */
	public function emergency_admin_id(): int {
		return ( new AuthSettings() )->emergency_admin_id();
	}

	/**
	 * Whether the emergency admin is set and still an Administrator.
	 */
	public function emergency_admin_valid(): bool {
		$id = $this->emergency_admin_id();
		if ( $id <= 0 ) {
			return false;
		}
		$user = get_userdata( $id );

		return false !== $user && in_array( 'administrator', (array) $user->roles, true );
	}

	/**
	 * Whether a user is the emergency admin.
	 *
	 * @param int $user_id User ID.
	 */
	public function is_emergency_admin( int $user_id ): bool {
		return $user_id > 0 && $user_id === $this->emergency_admin_id();
	}

	/**
	 * Whether application passwords stay usable with Require SSO on.
	 */
	public function allow_app_passwords(): bool {
		$value = $this->all()['allow_app_passwords'] ?? null;

		return is_bool( $value ) ? $value : ! $this->require_sso_stored();
	}

	/**
	 * Hours an SSO session lasts (1–720, default 12).
	 */
	public function session_hours(): int {
		$value = $this->all()['session_hours'] ?? 12;

		return is_numeric( $value ) ? max( 1, min( 720, (int) $value ) ) : 12;
	}

	/**
	 * Whether signing out also signs out of the provider.
	 */
	public function slo(): bool {
		$value = $this->all()['slo'] ?? true;

		return is_bool( $value ) ? $value : true;
	}

	/**
	 * Where open work goes when access is turned off.
	 *
	 * @return array{type: string, id: int}|null
	 */
	public function reassign_to(): ?array {
		$value = $this->all()['reassign_to'] ?? null;
		if ( ! is_array( $value ) || ! in_array( $value['type'] ?? '', array( 'user', 'team' ), true ) || (int) ( $value['id'] ?? 0 ) <= 0 ) {
			return null;
		}

		return array(
			'type' => (string) $value['type'],
			'id'   => (int) $value['id'],
		);
	}

	/**
	 * `inherit` (use the network's provider) or `own`.
	 */
	public function network_mode(): string {
		$value = $this->all()['network_mode'] ?? null;
		if ( in_array( $value, array( 'inherit', 'own' ), true ) ) {
			return (string) $value;
		}

		return is_multisite() ? 'inherit' : 'own';
	}

	/**
	 * Network settings (`allow_site_override`).
	 *
	 * @return array{allow_site_override: bool}
	 */
	public static function network(): array {
		$stored = is_multisite() ? get_site_option( self::NETWORK_OPTION, array() ) : array();
		$stored = is_array( $stored ) ? $stored : array();

		return array( 'allow_site_override' => false !== ( $stored['allow_site_override'] ?? true ) );
	}

	/**
	 * Change stored keys directly (internal changes such as the app-password default).
	 *
	 * @param array<string, mixed> $changes Keys.
	 */
	public function update( array $changes ): void {
		update_option( self::OPTION, array_merge( $this->all(), $changes ) );
	}
}
