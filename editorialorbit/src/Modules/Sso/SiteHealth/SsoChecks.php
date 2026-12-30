<?php
/**
 * Single sign-on checks in Site Health (EO-SEC-008, security-assurance.md §7).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\SiteHealth;

use EditorialOrbit\Core\SiteHealth\SecurityChecks;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Added to `eorb_security_health_tests` while the module is on.
 */
final class SsoChecks {

	/**
	 * Option with the last emergency sign-in (Unix time), written by EmergencyAdmin.
	 */
	public const LAST_EMERGENCY = 'eorb_sso_emergency_last';

	/**
	 * Days an emergency admin may go without trying the emergency sign-in.
	 */
	public const TRY_DAYS = 180;

	/**
	 * `eorb_security_health_tests`.
	 *
	 * @param mixed $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function register( $tests ): array {
		$tests           = is_array( $tests ) ? $tests : array();
		$tests['direct'] = array_merge(
			(array) ( $tests['direct'] ?? array() ),
			array(
				'eorb_sec_sso_require'     => array(
					'label' => __( 'Single sign-on is required', 'editorialorbit' ),
					'test'  => array( self::class, 'sso_require' ),
				),
				'eorb_sec_emergency_admin' => array(
					'label' => __( 'Emergency admin', 'editorialorbit' ),
					'test'  => array( self::class, 'emergency_admin' ),
				),
			)
		);
		return $tests;
	}

	/**
	 * `eorb_sec_sso_require`.
	 *
	 * @return array<string, mixed>
	 */
	public static function sso_require(): array {
		$container = Plugin::instance()->container();
		$active    = $container->has( ConnectionResolver::class ) ? $container->get( ConnectionResolver::class )->active() : array();
		$settings  = new SsoSettings();
		if ( array() === $active || $settings->require_sso() ) {
			return SecurityChecks::result( 'eorb_sec_sso_require', 'good', __( 'Single sign-on is required or not set up', 'editorialorbit' ), __( 'People can\'t get around your sign-in provider with a password.', 'editorialorbit' ) );
		}

		return SecurityChecks::result(
			'eorb_sec_sso_require',
			'recommended',
			__( 'Single sign-on is set up but not required', 'editorialorbit' ),
			__( 'People can still sign in with a password, so leaving your company doesn\'t always end their access.', 'editorialorbit' ),
			__( 'Turn on Require single sign-on in Settings › Single sign-on.', 'editorialorbit' )
		);
	}

	/**
	 * Whether a two-factor plugin is active (Two Factor, Wordfence Login Security).
	 */
	public static function two_factor_active(): bool {
		$active = class_exists( 'Two_Factor_Core' ) || defined( 'WORDFENCE_LS_VERSION' ) || class_exists( '\WordfenceLS\Controller_WordfenceLS' );

		/**
		 * Filters whether a two-factor plugin protects the emergency admin.
		 *
		 * @param bool $active Whether one is active.
		 */
		return (bool) apply_filters( 'eorb_sso_two_factor_active', $active );
	}

	/**
	 * `eorb_sec_emergency_admin`.
	 *
	 * @return array<string, mixed>
	 */
	public static function emergency_admin(): array {
		$settings = new SsoSettings();
		$problems = array();
		if ( ! $settings->emergency_admin_valid() ) {
			$problems[] = __( 'No administrator is chosen as the emergency admin.', 'editorialorbit' );
		} else {
			$last = (int) get_option( self::LAST_EMERGENCY, 0 );
			if ( $last < time() - self::TRY_DAYS * DAY_IN_SECONDS ) {
				$problems[] = __( 'The emergency sign-in hasn\'t been tried in the last 180 days.', 'editorialorbit' );
			}
			if ( ! self::two_factor_active() ) {
				$problems[] = __( 'No two-factor plugin protects the emergency admin\'s password.', 'editorialorbit' );
			}
		}
		if ( array() === $problems ) {
			return SecurityChecks::result( 'eorb_sec_emergency_admin', 'good', __( 'Your emergency admin is ready', 'editorialorbit' ), __( 'The emergency sign-in was tried recently and the account has a second step.', 'editorialorbit' ) );
		}

		return SecurityChecks::result(
			'eorb_sec_emergency_admin',
			'recommended',
			__( 'Check your emergency admin', 'editorialorbit' ),
			implode( ' ', $problems ),
			__( 'Choose an emergency admin, try wp-login.php?eorb_emergency=1 once, and protect the account with a two-factor plugin such as Two Factor.', 'editorialorbit' )
		);
	}
}
