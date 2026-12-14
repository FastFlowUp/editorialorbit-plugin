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
use EditorialOrbit\Modules\Sso\Rest\ScimKeysController;
use EditorialOrbit\Modules\Sso\Scim\ScimTokenRepository;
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
		if ( null !== self::scim_connection() ) {
			$tests['async'] = array_merge(
				(array) ( $tests['async'] ?? array() ),
				array(
					'eorb_sec_scim_auth_header' => array(
						'label'    => __( 'Automatic account updates can sign in', 'editorialorbit' ),
						'test'     => 'eo-sec-scim-auth-header',
						'has_rest' => false,
					),
				)
			);
		}

		return $tests;
	}

	/**
	 * The first connection that's on with automatic account updates on, or null.
	 */
	public static function scim_connection(): ?Connection {
		$container = Plugin::instance()->container();
		$repo      = $container->has( ConnectionRepository::class ) ? $container->get( ConnectionRepository::class ) : new ConnectionRepository();
		foreach ( $repo->active() as $connection ) {
			if ( 1 === $connection->int( 'scim_enabled' ) ) {
				return $connection;
			}
		}

		return null;
	}

	/**
	 * `wp_ajax_health-check-eo-sec-scim-auth-header`.
	 */
	public static function ajax_scim_auth_header(): void {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}
		wp_send_json_success( self::scim_auth_header() );
	}

	/**
	 * `eorb_sec_scim_auth_header`: a loopback SCIM call with a one-time key must get 200
	 * (security-assurance.md §7). Critical when the server strips the `Authorization` header.
	 *
	 * @param int|null $status Loopback status (tests); null to call the site.
	 * @return array<string, mixed>
	 */
	public static function scim_auth_header( ?int $status = null ): array {
		$connection = self::scim_connection();
		if ( null === $connection ) {
			return SecurityChecks::result( 'eorb_sec_scim_auth_header', 'good', __( 'Automatic account updates are off', 'editorialorbit' ), __( 'Nothing to check: no sign-in provider sends automatic account updates.', 'editorialorbit' ) );
		}
		if ( null === $status ) {
			$container = Plugin::instance()->container();
			$tokens    = $container->has( ScimTokenRepository::class ) ? $container->get( ScimTokenRepository::class ) : new ScimTokenRepository();
			$status    = ScimKeysController::loopback( $tokens, $connection->id(), get_current_user_id() );
		}

		if ( 200 === $status ) {
			return SecurityChecks::result( 'eorb_sec_scim_auth_header', 'good', __( 'Automatic account updates can sign in', 'editorialorbit' ), __( 'Your server passes the sign-in header your provider sends with each update.', 'editorialorbit' ) );
		}
		if ( 401 === $status ) {
			return SecurityChecks::result(
				'eorb_sec_scim_auth_header',
				'critical',
				__( 'Your server removes the sign-in header automatic account updates need', 'editorialorbit' ),
				__( 'Your provider\'s updates are refused because the Authorization header never reaches WordPress.', 'editorialorbit' ),
				__( 'On Apache, add "CGIPassAuth On" to .htaccess (or SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1). Ask your host if you can\'t.', 'editorialorbit' )
			);
		}
		if ( 403 === $status ) {
			return SecurityChecks::result(
				'eorb_sec_scim_auth_header',
				'recommended',
				__( 'Automatic account updates need HTTPS', 'editorialorbit' ),
				__( 'Your provider can only send updates to the https:// address of this site.', 'editorialorbit' ),
				__( 'Turn on HTTPS for this site and give your provider the https:// base address.', 'editorialorbit' )
			);
		}

		return SecurityChecks::result(
			'eorb_sec_scim_auth_header',
			'recommended',
			__( 'Automatic account updates couldn\'t be checked', 'editorialorbit' ),
			__( 'This site couldn\'t reach its own address to try a provider update.', 'editorialorbit' ),
			__( 'Check that the site can make requests to itself, then check again.', 'editorialorbit' )
		);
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
