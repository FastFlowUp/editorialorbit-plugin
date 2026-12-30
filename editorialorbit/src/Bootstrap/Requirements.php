<?php
/**
 * Minimum versions: PHP 8.1 and WordPress 6.9 (EO-CORE-004).
 *
 * This class is loaded before Composer and may run on PHP versions older than
 * the plugin supports, so it uses only syntax that old PHP can parse.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Bootstrap;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the runtime and, when it falls short, stops the plugin with a clear notice.
 */
final class Requirements {

	public const MIN_PHP = '8.1';
	public const MIN_WP  = '6.9';

	/**
	 * Whether this PHP and WordPress can run the plugin.
	 *
	 * @param string|null $php PHP version to test; the running one when null.
	 * @param string|null $wp  WordPress version to test; the running one when null.
	 */
	public static function met( $php = null, $wp = null ): bool {
		return array() === self::failures( $php, $wp );
	}

	/**
	 * Every requirement that isn't met, as readable sentences.
	 *
	 * @param string|null $php PHP version to test; the running one when null.
	 * @param string|null $wp  WordPress version to test; the running one when null.
	 * @return string[]
	 */
	public static function failures( $php = null, $wp = null ): array {
		$php = null === $php ? PHP_VERSION : $php;
		$wp  = null === $wp ? self::wp_version() : $wp;

		$failures = array();

		if ( version_compare( $php, self::MIN_PHP, '<' ) ) {
			$failures[] = sprintf(
				/* translators: 1: required PHP version, 2: running PHP version. */
				__( 'EditorialOrbit needs PHP %1$s or newer. This site runs PHP %2$s.', 'editorialorbit' ),
				self::MIN_PHP,
				$php
			);
		}

		if ( version_compare( $wp, self::MIN_WP, '<' ) ) {
			$failures[] = sprintf(
				/* translators: 1: required WordPress version, 2: running WordPress version. */
				__( 'EditorialOrbit needs WordPress %1$s or newer. This site runs WordPress %2$s.', 'editorialorbit' ),
				self::MIN_WP,
				$wp
			);
		}

		return $failures;
	}

	/**
	 * Stop the plugin: explain why in wp-admin and, during activation, refuse to activate.
	 *
	 * Nothing is created: no table, option, role or scheduled action (TC-CORE-004e).
	 *
	 * @param string $plugin_file Main plugin file.
	 */
	public static function refuse( string $plugin_file ): void {
		$messages = self::failures();

		add_action(
			'admin_notices',
			static function () use ( $messages ): void {
				foreach ( $messages as $message ) {
					printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
				}
			}
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of WordPress's own activation request.
		$activating = isset( $_GET['action'] ) && 'activate' === sanitize_key( wp_unslash( $_GET['action'] ) );

		if ( $activating && function_exists( 'deactivate_plugins' ) ) {
			deactivate_plugins( plugin_basename( $plugin_file ) );
		}
	}

	/**
	 * The running WordPress version.
	 */
	private static function wp_version(): string {
		global $wp_version;

		return is_string( $wp_version ) ? $wp_version : '0';
	}
}
