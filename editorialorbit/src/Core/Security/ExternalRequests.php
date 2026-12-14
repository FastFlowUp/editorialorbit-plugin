<?php
/**
 * `EORB_DISABLE_EXTERNAL_REQUESTS`: one switch that stops every outgoing EditorialOrbit request
 * (EO-CORE-011, security.md §5 "Outgoing HTTP", settings-schema.md constants, R28).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Security;

use Closure;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Every EditorialOrbit request sends a user agent that starts with `EditorialOrbit`
 * (security.md: `EditorialOrbit` or `EditorialOrbit/{version}; {home_url}`; Pro's license
 * client `EditorialOrbit-Pro/…`). With the constant set, `pre_http_request` refuses those
 * requests before they leave the site, whichever code path made them (instances.md uses
 * the same rule for safe mode). Callers can also ask disabled() first to explain it in the UI.
 */
final class ExternalRequests {

	/**
	 * The wp-config constant.
	 */
	public const CONSTANT = 'EORB_DISABLE_EXTERNAL_REQUESTS';

	/**
	 * The user agent of every free-plugin request; Pro and the connector start with it too.
	 */
	public const USER_AGENT = 'EditorialOrbit';

	/**
	 * The error code a refused request returns.
	 */
	public const ERROR_CODE = 'eorb_external_requests_disabled';

	/**
	 * Reads a constant: `fn( string $name ): mixed`, null when undefined.
	 *
	 * @var Closure
	 */
	private Closure $constant;

	/**
	 * Build the switch.
	 *
	 * @param Closure|null $constant `fn( string $name ): mixed` returning null when undefined (tests).
	 */
	public function __construct( ?Closure $constant = null ) {
		$this->constant = $constant ?? static fn( string $name ) => defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Hook the request filter.
	 */
	public function register(): void {
		add_filter( 'pre_http_request', array( $this, 'filter' ), 1, 3 );
	}

	/**
	 * Whether the site turned EditorialOrbit's outgoing requests off.
	 */
	public function disabled(): bool {
		$value = ( $this->constant )( self::CONSTANT );

		return null !== $value && filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Whether a request's arguments mark it as one of ours.
	 *
	 * @param mixed $args Request arguments.
	 */
	public static function is_ours( $args ): bool {
		$agent = is_array( $args ) && isset( $args['user-agent'] ) && is_string( $args['user-agent'] ) ? $args['user-agent'] : '';

		return 0 === strpos( $agent, self::USER_AGENT );
	}

	/**
	 * `pre_http_request`: refuse our own requests while the constant is set; leave the rest alone.
	 *
	 * @param mixed  $preempt Earlier short-circuit value (false to go ahead).
	 * @param mixed  $args    Request arguments.
	 * @param string $url     Address.
	 * @return mixed
	 */
	public function filter( $preempt, $args, $url = '' ) {
		unset( $url );

		if ( false !== $preempt || ! $this->disabled() || ! self::is_ours( $args ) ) {
			return $preempt;
		}

		return new WP_Error(
			self::ERROR_CODE,
			__( 'Outgoing requests from EditorialOrbit are turned off on this site (EORB_DISABLE_EXTERNAL_REQUESTS).', 'editorialorbit' )
		);
	}
}
