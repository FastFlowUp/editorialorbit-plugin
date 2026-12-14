<?php
/**
 * `GET|PUT /settings/sso`: Sign-in rules (settings-schema.md §12a, EO-SSO-007…009, 013, 017).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso;

use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-field rules are checked against what's stored: Require SSO needs an active, tested
 * connection and a valid emergency admin (saved first). `emergency_admin_id` is an alias of
 * `eorb_settings_auth.emergency_admin_id` (R67): SsoServiceProvider moves it there after a save.
 * While `EORB_SSO_DISABLE` is set every save is refused (`409 eorb_locked_by_constant`).
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class SsoTab implements TabSchema {

	/**
	 * Connections, read when Require SSO is switched on.
	 *
	 * @var \Closure(): ConnectionResolver
	 */
	private \Closure $connections;

	/**
	 * Build.
	 *
	 * @param \Closure $connections fn(): ConnectionResolver.
	 * @phpstan-param \Closure(): ConnectionResolver $connections
	 */
	public function __construct( \Closure $connections ) {
		$this->connections = $connections;
	}

	/**
	 * `sso`.
	 */
	public function key(): string {
		return 'sso';
	}

	/**
	 * `eorb_manage_sso`.
	 */
	public function capability(): string {
		return 'eorb_manage_sso';
	}

	/**
	 * The Single sign-on module.
	 */
	public function module(): ?string {
		return 'sso';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'require_sso'             => array(
				'type'     => 'custom',
				'default'  => false,
				'validate' => fn( $value ) => $this->validate_require( $value ),
			),
			'emergency_admin_id'      => array(
				'type'      => 'custom',
				'default'   => static fn(): int => ( new AuthSettings() )->emergency_admin_id(),
				'validate'  => array( self::class, 'validate_emergency_admin' ),
				'normalize' => static fn(): int => ( new AuthSettings() )->emergency_admin_id(),
			),
			'allow_app_passwords'     => array(
				'type'     => 'custom',
				'default'  => static fn(): bool => ( new SsoSettings() )->allow_app_passwords(),
				'validate' => static fn( $value ) => self::bool( $value ),
			),
			'session_hours'           => array(
				'type'     => 'custom',
				'default'  => 12,
				'validate' => static function ( $value ): int {
					self::guard();
					if ( is_string( $value ) && ctype_digit( $value ) ) {
						$value = (int) $value;
					}
					if ( ! is_int( $value ) || $value < 1 || $value > 720 ) {
						throw new InvalidArgumentException( esc_html__( 'Enter a number of hours from 1 to 720.', 'editorialorbit' ) );
					}
					return $value;
				},
			),
			'slo'                     => array(
				'type'     => 'custom',
				'default'  => true,
				'validate' => static fn( $value ) => self::bool( $value ),
			),
			'reassign_to'             => array(
				'type'     => 'custom',
				'default'  => null,
				'validate' => array( self::class, 'validate_reassign' ),
			),
			'notify_emergency_logins' => array(
				'type'     => 'custom',
				'default'  => true,
				'validate' => static function ( $value ): bool {
					self::guard();
					if ( true !== $value ) {
						throw new InvalidArgumentException( esc_html__( 'Every admin is always emailed when the emergency sign-in is used.', 'editorialorbit' ) );
					}
					return true;
				},
			),
			'network_mode'            => array(
				'type'     => 'custom',
				'default'  => static fn(): string => ( new SsoSettings() )->network_mode(),
				'validate' => array( self::class, 'validate_network_mode' ),
			),
		);
	}

	/**
	 * Refuse every change while `EORB_SSO_DISABLE` is set.
	 *
	 * @throws RestError `409 eorb_locked_by_constant`.
	 */
	private static function guard(): void {
		if ( SsoSettings::disabled_by_constant() ) {
			throw new RestError( 'eorb_locked_by_constant', esc_html__( 'Single sign-on is turned off in wp-config.php.', 'editorialorbit' ), 409, array( 'keys' => array( 'EORB_SSO_DISABLE' ) ) );
		}
	}

	/**
	 * A boolean.
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException When not a boolean.
	 */
	private static function bool( $value ): bool {
		self::guard();
		if ( ! is_bool( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose on or off.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * Require SSO: an active, tested connection and an emergency admin first (SSO rule 2).
	 *
	 * @param mixed $value Value.
	 * @throws RestError `400 eorb_sso_require_blocked` with `reason`.
	 */
	private function validate_require( $value ): bool {
		$value = self::bool( $value );
		if ( ! $value ) {
			return false;
		}
		$settings = new SsoSettings();
		if ( ! $settings->emergency_admin_valid() ) {
			throw new RestError( 'eorb_sso_require_blocked', esc_html__( 'Choose an emergency admin first.', 'editorialorbit' ), 400, array( 'reason' => 'no_emergency_admin' ) );
		}
		if ( array() === ( $this->connections )()->active() ) {
			throw new RestError( 'eorb_sso_require_blocked', esc_html__( 'Test sign-in first.', 'editorialorbit' ), 400, array( 'reason' => 'no_tested_connection' ) );
		}

		return true;
	}

	/**
	 * Emergency admin: an Administrator; can't be cleared while Require SSO is on.
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException When not valid.
	 * @throws RestError When not allowed.
	 */
	public static function validate_emergency_admin( $value ): int {
		self::guard();
		$id = is_numeric( $value ) ? (int) $value : -1;
		if ( $id < 0 ) {
			throw new InvalidArgumentException( esc_html__( 'Choose an administrator.', 'editorialorbit' ) );
		}
		if ( 0 === $id ) {
			if ( ( new SsoSettings() )->require_sso_stored() ) {
				throw new RestError( 'eorb_auth_emergency_required', esc_html__( 'Turn off Require single sign-on before removing the emergency admin.', 'editorialorbit' ), 400 );
			}
			return 0;
		}
		$user = get_userdata( $id );
		if ( false === $user || ! in_array( 'administrator', (array) $user->roles, true ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose an administrator.', 'editorialorbit' ) );
		}

		return $id;
	}

	/**
	 * Where open work goes: a user who can edit every task, or a team.
	 *
	 * @param mixed $value Value.
	 * @return array{type: string, id: int}|null
	 * @throws InvalidArgumentException When not valid.
	 */
	public static function validate_reassign( $value ): ?array {
		self::guard();
		if ( null === $value ) {
			return null;
		}
		$type = is_array( $value ) ? ( $value['type'] ?? '' ) : '';
		$id   = is_array( $value ) && is_numeric( $value['id'] ?? null ) ? (int) $value['id'] : 0;
		if ( 'user' === $type && $id > 0 && user_can( $id, 'eorb_edit_all_tasks' ) ) {
			return array(
				'type' => 'user',
				'id'   => $id,
			);
		}
		if ( 'team' === $type && $id > 0 && null !== ( new TeamRepository() )->find( $id ) ) {
			return array(
				'type' => 'team',
				'id'   => $id,
			);
		}

		throw new InvalidArgumentException( esc_html__( 'Choose a person who can edit every task, or a team.', 'editorialorbit' ) );
	}

	/**
	 * `inherit` or `own`; `own` refused when the network doesn't allow it.
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException When not valid.
	 * @throws RestError When not allowed.
	 */
	public static function validate_network_mode( $value ): string {
		self::guard();
		if ( ! in_array( $value, array( 'inherit', 'own' ), true ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose one of the options.', 'editorialorbit' ) );
		}
		if ( 'own' === $value && is_multisite() && ! SsoSettings::network()['allow_site_override'] ) {
			throw new RestError( 'eorb_sso_network_locked', esc_html__( 'Sites on this network can\'t use their own sign-in provider.', 'editorialorbit' ), 403 );
		}

		return (string) $value;
	}
}
