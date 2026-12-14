<?php
/**
 * `GET /auth/lockouts` and `DELETE /auth/lockouts/{key}` (rest-api.md §13e).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Rest;

use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Settings › Sign-in › **Locked right now** with **Unlock** (EO-AUTH-007, SCR-AUTH-07; M1-T141).
 * Core, so it works with module `sign_in` off (R98). Labels are already masked by Lockout
 * (`maya · 203.0.113.x`); raw addresses and emails are never stored or returned.
 */
final class LockoutsController extends RestController {

	/**
	 * Largest page.
	 */
	private const MAX_PER_PAGE = 100;

	/**
	 * Lockout state.
	 *
	 * @var Lockout
	 */
	private Lockout $lockout;

	/**
	 * Conflict detection (another plugin may handle lockout).
	 *
	 * @var ConflictDetector
	 */
	private ConflictDetector $conflicts;

	/**
	 * Build the controller.
	 *
	 * @param Lockout          $lockout   Lockout state.
	 * @param ConflictDetector $conflicts Conflict detection.
	 */
	public function __construct( Lockout $lockout, ConflictDetector $conflicts ) {
		parent::__construct();
		$this->lockout   = $lockout;
		$this->conflicts = $conflicts;
		$this->rest_base = 'auth/lockouts';
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_PER_PAGE,
							'default' => 50,
						),
					),
				),
			)
		);

		// Any key shape reaches the handler, which answers 404 for one it doesn't know.
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<key>[a-z0-9_]{1,80})',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * `eorb_manage_sign_in`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_sign_in' );
	}

	/**
	 * `eorb_manage_sign_in`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_sign_in' );
	}

	/**
	 * Active locks, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$plugin = $this->conflicts->handled_by( 'lockout' );
		if ( null !== $plugin ) {
			return $this->error(
				'eorb_auth_lockout_deferred',
				/* translators: %s: plugin name. */
				sprintf( __( '%s limits sign-in attempts.', 'editorialorbit' ), $plugin ),
				409,
				array( 'plugin' => $plugin )
			);
		}

		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$locks    = $this->lockout->locked_now();
		$items    = array();

		foreach ( array_slice( $locks, ( $page - 1 ) * $per_page, $per_page ) as $lock ) {
			$items[] = array(
				'key'      => $lock['key'],
				'scope'    => $lock['scope'],
				'label'    => $lock['label'],
				'since'    => gmdate( 'c', $lock['since'] ),
				'until'    => gmdate( 'c', $lock['until'] ),
				'attempts' => null,
			);
		}

		return $this->with_pagination( rest_ensure_response( $items ), count( $locks ), $per_page );
	}

	/**
	 * Remove a lock and its counters (`auth.unlocked`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$key = (string) $request->get_param( 'key' );

		if ( ! $this->lockout->unlock( $key, get_current_user_id() ) ) {
			return $this->not_found();
		}

		return rest_ensure_response( array( 'unlocked' => true ) );
	}
}
