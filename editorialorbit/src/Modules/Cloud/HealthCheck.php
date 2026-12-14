<?php
/**
 * The site's own health report for monitoring and after an update (M8-T08, M8-T11;
 * EO-CLD-009, EO-CLD-012).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

defined( 'ABSPATH' ) || exit;

/**
 * `{ok, checks: {admin, rest, cron, fatal_errors}, version, checked_at}` (cloud.md §10.5):
 *
 * - `admin`: wp-admin answers (a loopback to `admin-ajax.php` when `$loopback`; the monitoring
 *   ping skips it and reports true, because the request itself reached WordPress).
 * - `rest`: the REST API answers (true when answering through REST; a loopback otherwise).
 * - `cron`: no WordPress cron event is overdue by more than an hour.
 * - `fatal_errors`: fatal PHP errors recorded in the last 10 minutes (shutdown handler, only on
 *   connected sites); `ok` needs 0.
 */
class HealthCheck {

	/**
	 * Fatal errors seen recently: list of Unix times (at most 20).
	 */
	public const FATALS_OPTION = 'eorb_cloud_fatals';

	public const FATAL_WINDOW = 600;

	/**
	 * Run the checks.
	 *
	 * @param bool $loopback Ask wp-admin and REST over HTTP (after an update).
	 * @return array{ok: bool, checks: array{admin: bool, rest: bool, cron: bool, fatal_errors: int}, version: string, checked_at: string}
	 */
	public function run( bool $loopback = false ): array {
		$checks = array(
			'admin'        => $loopback ? self::loopback( admin_url( 'admin-ajax.php' ) ) : true,
			'rest'         => $loopback ? self::loopback( rest_url( 'editorialorbit/v1/' ) ) : true,
			'cron'         => self::cron_ok(),
			'fatal_errors' => self::recent_fatals(),
		);

		return array(
			'ok'         => $checks['admin'] && $checks['rest'] && $checks['cron'] && 0 === $checks['fatal_errors'],
			'checks'     => $checks,
			'version'    => CloudClient::plugin_version(),
			'checked_at' => gmdate( 'c' ),
		);
	}

	/**
	 * Whether a loopback request gets any answer below 500.
	 *
	 * @param string $url Address on this site.
	 */
	private static function loopback( string $url ): bool {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 10,
				'sslverify' => false, // A loopback to this very site (as Site Health does).
				'headers'   => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );

		return $code > 0 && $code < 500;
	}

	/**
	 * No cron event overdue by more than an hour.
	 */
	private static function cron_ok(): bool {
		if ( ! function_exists( '_get_cron_array' ) ) {
			return true;
		}
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) || array() === $cron ) {
			return true;
		}
		$oldest = (int) min( array_keys( $cron ) );

		return $oldest > time() - HOUR_IN_SECONDS;
	}

	/**
	 * Fatal errors in the last 10 minutes.
	 */
	public static function recent_fatals(): int {
		$times = get_option( self::FATALS_OPTION, array() );
		if ( ! is_array( $times ) ) {
			return 0;
		}
		$since = time() - self::FATAL_WINDOW;

		return count( array_filter( $times, static fn( $at ): bool => is_int( $at ) && $at >= $since ) );
	}

	/**
	 * `shutdown`: remember a fatal error of this request (connected sites only).
	 */
	public static function record_fatal(): void {
		$error = error_get_last();
		if ( ! is_array( $error ) || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
			return;
		}
		$times   = get_option( self::FATALS_OPTION, array() );
		$times   = is_array( $times ) ? array_values( array_filter( $times, 'is_int' ) ) : array();
		$times[] = time();
		update_option( self::FATALS_OPTION, array_slice( $times, -20 ), false );
	}
}
