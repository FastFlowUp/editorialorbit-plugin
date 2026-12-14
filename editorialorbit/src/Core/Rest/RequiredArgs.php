<?php
/**
 * Required route arguments checked after the permission check.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress checks `required` route arguments before the `permission_callback`, so a signed-out
 * call to a route with a required field answers `400` instead of `401`. Our routes mark such
 * fields `'eorb_required' => true` instead; this filter refuses a missing one with the same
 * `400 rest_missing_callback_param` once the permission check has passed (rest-api.md §1.1).
 */
final class RequiredArgs {

	/**
	 * The route argument key.
	 */
	public const KEY = 'eorb_required';

	/**
	 * `rest_dispatch_request`: runs after the permission callback, before the route's callback.
	 *
	 * @param mixed  $result  Null, or a result another filter already gave.
	 * @param mixed  $request Request.
	 * @param string $route   Route pattern.
	 * @param mixed  $handler Route handler.
	 * @return mixed
	 */
	public static function check( $result, $request, $route, $handler ) {
		unset( $route );
		if ( null !== $result || ! is_array( $handler ) || ! is_array( $handler['args'] ?? null ) || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		$missing = array();
		foreach ( $handler['args'] as $name => $arg ) {
			if ( is_array( $arg ) && ! empty( $arg[ self::KEY ] ) && null === $request->get_param( (string) $name ) ) {
				$missing[] = (string) $name;
			}
		}
		if ( array() === $missing ) {
			return null;
		}

		return new WP_Error(
			'rest_missing_callback_param',
			/* translators: %s: comma-separated parameter names. */
			sprintf( __( 'Missing parameter(s): %s', 'editorialorbit' ), implode( ', ', $missing ) ),
			array(
				'status' => 400,
				'params' => $missing,
			)
		);
	}
}
