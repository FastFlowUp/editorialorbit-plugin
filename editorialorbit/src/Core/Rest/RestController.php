<?php
/**
 * Base for every EditorialOrbit REST controller: namespace, permission helpers, error mapping.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Controllers register their routes under `editorialorbit/v1` and use authorize() in every
 * `permission_callback` (docs/03-architecture/security.md §1, rest-api.md §1).
 */
abstract class RestController extends WP_REST_Controller {

	/**
	 * The REST namespace.
	 */
	public const NAMESPACE = 'editorialorbit/v1';

	/**
	 * Set the namespace for WP_REST_Controller's helpers.
	 */
	public function __construct() {
		$this->namespace = self::NAMESPACE;
	}

	/**
	 * Permission check: (1) signed in, (2) the primitive capability, (3) the object meta
	 * capability. A user who can't see the object gets `404 eorb_not_found`, not `403`, so
	 * the object's existence doesn't leak.
	 *
	 * @param string      $cap       Primitive capability, e.g. `eorb_view_plan`.
	 * @param string|null $meta_cap  Meta capability, e.g. `eorb_edit_task`.
	 * @param int|null    $object_id Object the meta capability is checked against.
	 * @return true|WP_Error
	 */
	public function authorize( string $cap, ?string $meta_cap = null, ?int $object_id = null ) {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		if ( ! current_user_can( $cap ) ) {
			return $this->forbidden();
		}

		if ( null !== $meta_cap && ! current_user_can( $meta_cap, (int) $object_id ) ) {
			return $this->not_found();
		}

		return true;
	}

	/**
	 * Permission check for routes any signed-in user may call (`/me/*`, `/notifications*`).
	 *
	 * @return true|WP_Error
	 */
	public function require_login() {
		return is_user_logged_in() ? true : $this->forbidden();
	}

	/**
	 * Run a route callback, turning a thrown RestError into its WP_Error.
	 *
	 * @param callable $callback Returns the response data or a response.
	 * @phpstan-param callable(): mixed $callback
	 * @return WP_REST_Response|WP_Error
	 */
	protected function respond( callable $callback ) {
		try {
			$result = $callback();
		} catch ( RestError $e ) {
			return $e->to_wp_error();
		}

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Build an error in the shared format.
	 *
	 * @param string               $code    Machine-readable code.
	 * @param string               $message Plain message for people.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    Extra data.
	 */
	protected function error( string $code, string $message, int $status, array $data = array() ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) + $data );
	}

	/**
	 * `401 rest_forbidden` when signed out, `403 rest_forbidden` otherwise.
	 */
	protected function forbidden(): WP_Error {
		return $this->error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'editorialorbit' ),
			rest_authorization_required_code()
		);
	}

	/**
	 * `404 eorb_not_found`: the object doesn't exist or the user can't see it.
	 */
	protected function not_found(): WP_Error {
		return $this->error( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
	}

	/**
	 * `400 rest_invalid_param` with per-field messages in `data.params`.
	 *
	 * @param array<string, string> $params Field => message.
	 */
	protected function invalid_params( array $params ): WP_Error {
		return $this->error(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $params ) ) ),
			400,
			array( 'params' => $params )
		);
	}

	/**
	 * Add the `X-WP-Total` and `X-WP-TotalPages` headers to a list response (rest-api.md §1.2).
	 *
	 * @param WP_REST_Response $response Response.
	 * @param int              $total    Total items.
	 * @param int              $per_page  Items per page.
	 */
	protected function with_pagination( WP_REST_Response $response, int $total, int $per_page ): WP_REST_Response {
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ( $per_page > 0 ? (int) ceil( $total / $per_page ) : 0 ) );

		return $response;
	}
}
