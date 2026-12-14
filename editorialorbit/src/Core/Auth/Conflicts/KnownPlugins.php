<?php
/**
 * Plugins that already do part of sign-in (auth.md §8, EO-AUTH-020).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Conflicts;

defined( 'ABSPATH' ) || exit;

/**
 * Each check names a plugin, the area it takes over and how to spot it: a class, a constant or
 * an active plugin file (any one is enough), plus an optional extra test (for example Wordfence's
 * brute force setting). Filterable with `eorb_auth_known_conflicts`.
 *
 * @phpstan-type Check array{name: string, area: string, classes?: list<string>, constants?: list<string>, plugins?: list<string>, when?: callable(): bool}
 */
final class KnownPlugins {

	/**
	 * Areas: two-step verification, lockout, login page styling, Google/Microsoft buttons.
	 *
	 * @var list<string>
	 */
	public const AREAS = array( 'two_step', 'lockout', 'styles', 'social' );

	/**
	 * The built-in checks.
	 *
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<Check>
	 */
	public static function all(): array {
		return array(
			// Two-step verification.
			array(
				'name'    => 'Wordfence',
				'area'    => 'two_step',
				'classes' => array( 'WordfenceLS\\Controller_WordfenceLS' ),
				'plugins' => array( 'wordfence/wordfence.php', 'wordfence-login-security/wordfence-login-security.php' ),
			),
			array(
				'name'    => 'Two Factor',
				'area'    => 'two_step',
				'classes' => array( 'Two_Factor_Core' ),
				'plugins' => array( 'two-factor/two-factor.php' ),
			),
			array(
				'name'    => 'Solid Security',
				'area'    => 'two_step',
				'classes' => array( 'ITSEC_Two_Factor' ),
			),
			array(
				'name'      => 'miniOrange 2FA',
				'area'      => 'two_step',
				'constants' => array( 'MO2F_VERSION' ),
				'plugins'   => array( 'miniorange-2-factor-authentication/miniorange_2_factor_settings.php' ),
			),
			array(
				'name'    => 'WP 2FA',
				'area'    => 'two_step',
				'classes' => array( 'WP2FA\\WP2FA' ),
				'plugins' => array( 'wp-2fa/wp-2fa.php' ),
			),

			// Lockout.
			array(
				'name'    => 'Wordfence',
				'area'    => 'lockout',
				'classes' => array( 'wordfence' ),
				'plugins' => array( 'wordfence/wordfence.php' ),
				'when'    => array( self::class, 'wordfence_brute_force_on' ),
			),
			array(
				'name'      => 'Limit Login Attempts Reloaded',
				'area'      => 'lockout',
				'classes'   => array( 'LLAR\\Core\\LimitLoginAttempts', 'Limit_Login_Attempts' ),
				'constants' => array( 'LLA_PLUGIN_URL' ),
				'plugins'   => array( 'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php' ),
			),
			array(
				'name'    => 'Solid Security',
				'area'    => 'lockout',
				'classes' => array( 'ITSEC_Core' ),
				'plugins' => array( 'better-wp-security/better-wp-security.php', 'ithemes-security-pro/ithemes-security-pro.php' ),
			),
			array(
				'name'      => 'Loginizer',
				'area'      => 'lockout',
				'constants' => array( 'LOGINIZER_VERSION' ),
				'plugins'   => array( 'loginizer/loginizer.php' ),
			),
			array(
				'name'    => 'All-In-One Security',
				'area'    => 'lockout',
				'classes' => array( 'AIO_WP_Security' ),
				'plugins' => array( 'all-in-one-wp-security-and-firewall/wp-security.php' ),
			),
			array(
				'name'    => 'Jetpack Protect',
				'area'    => 'lockout',
				'plugins' => array( 'jetpack-protect/jetpack-protect.php', 'jetpack/jetpack.php' ),
				'when'    => array( self::class, 'jetpack_protect_on' ),
			),

			// Login page styling.
			array(
				'name'      => 'LoginPress',
				'area'      => 'styles',
				'classes'   => array( 'LoginPress' ),
				'constants' => array( 'LOGINPRESS_VERSION' ),
				'plugins'   => array( 'loginpress/loginpress.php' ),
			),
			array(
				'name'    => 'Custom Login Page Customizer',
				'area'    => 'styles',
				'plugins' => array( 'login-customizer/login-customizer.php' ),
			),
			array(
				'name'    => 'Theme My Login',
				'area'    => 'styles',
				'classes' => array( 'Theme_My_Login' ),
				'plugins' => array( 'theme-my-login/theme-my-login.php' ),
			),
			array(
				'name'    => 'Branda',
				'area'    => 'styles',
				'classes' => array( 'Branda' ),
				'plugins' => array( 'branda-white-labeling/ultimate-branding.php', 'ultimate-branding/ultimate-branding.php' ),
			),
			array(
				'name'    => 'Admin Site Enhancements',
				'area'    => 'styles',
				'plugins' => array( 'admin-site-enhancements/admin-site-enhancements.php' ),
				'when'    => array( self::class, 'ase_login_customiser_on' ),
			),

			// Google and Microsoft buttons.
			array(
				'name'    => 'Nextend Social Login',
				'area'    => 'social',
				'classes' => array( 'NextendSocialLogin' ),
				'plugins' => array( 'nextend-facebook-connect/nextend-facebook-connect.php' ),
			),
			array(
				'name'    => 'Super Socializer',
				'area'    => 'social',
				'plugins' => array( 'super-socializer/super_socializer.php' ),
			),
			array(
				'name'    => 'miniOrange OAuth',
				'area'    => 'social',
				'plugins' => array( 'miniorange-login-with-eve-online-google-facebook/mo_oauth_settings.php' ),
			),
			array(
				'name'    => 'OpenID Connect Generic',
				'area'    => 'social',
				'classes' => array( 'OpenID_Connect_Generic' ),
				'plugins' => array( 'daggerhart-openid-connect-generic/openid-connect-generic.php' ),
			),
		);
	}

	/**
	 * Whether Wordfence's brute force protection is on.
	 */
	public static function wordfence_brute_force_on(): bool {
		$get = 'wfConfig::get';
		if ( ! class_exists( 'wfConfig' ) || ! is_callable( $get ) ) {
			return true;
		}

		return (bool) $get( 'loginSecurityEnabled' );
	}

	/**
	 * Whether Jetpack's Protect module (or the Jetpack Protect plugin) guards sign-in.
	 */
	public static function jetpack_protect_on(): bool {
		$is_active = 'Jetpack::is_module_active';
		if ( class_exists( 'Jetpack' ) && is_callable( $is_active ) ) {
			return (bool) $is_active( 'protect' );
		}

		// Without Jetpack itself, the match is the standalone Jetpack Protect plugin.
		return true;
	}

	/**
	 * Whether Admin Site Enhancements' login page customiser is on.
	 */
	public static function ase_login_customiser_on(): bool {
		$options = get_option( 'admin_site_enhancements', array() );

		return is_array( $options ) && ! empty( $options['login_page_customizer'] );
	}
}
