<?php
/**
 * `/instance` routes: identity, safe mode and the choice (instances.md §6, rest-api.md §15).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance\Rest;

use EditorialOrbit\Core\Instance\InstanceBanner;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Instance\PausedWork;
use EditorialOrbit\Core\Notifications\AdminBarItem;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Core (Free), registered always, also in safe mode:
 *
 * - `GET /instance`: the full identity for `eorb_manage_settings`, `{safe_mode:{on}, role}`
 *   for other EditorialOrbit users;
 * - `POST /instance/mark-copy` `{staging?}`, `POST /instance/mark-moved` `{confirm: true}`,
 *   `POST /instance/use-as-staging`: `eorb_manage_settings`;
 * - `POST /instance/dismiss-banner`: hides the copy or staging banner for the current user
 *   (SCR-CORE-06, user meta `eorb_banner_dismissed`).
 */
final class InstanceController extends RestController {

	/**
	 * The identity.
	 *
	 * @var InstanceService
	 */
	private InstanceService $service;

	/**
	 * Paused-work counts.
	 *
	 * @var PausedWork
	 */
	private PausedWork $paused;

	/**
	 * Build the controller.
	 *
	 * @param InstanceService $service The identity.
	 * @param PausedWork      $paused  Paused-work counts.
	 */
	public function __construct( InstanceService $service, PausedWork $paused ) {
		parent::__construct();
		$this->service = $service;
		$this->paused  = $paused;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/instance',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/instance/mark-copy',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_copy' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => array(
						'staging' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/instance/mark-moved',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_moved' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => array(
						'confirm' => array( 'type' => 'boolean' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/instance/use-as-staging',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'use_as_staging' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/instance/dismiss-banner',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss_banner' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Any EditorialOrbit user.
	 *
	 * @return true|WP_Error
	 */
	public function read_permissions_check() {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		return AdminBarItem::is_editorial_user( wp_get_current_user() ) ? true : $this->forbidden();
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @return true|WP_Error
	 */
	public function manage_permissions_check() {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `GET /instance`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		unset( $request );

		return $this->respond(
			function (): array {
				$full = current_user_can( 'eorb_manage_settings' );

				return $this->service->view( $full, $full ? $this->paused->counts() : array() );
			}
		);
	}

	/**
	 * `POST /instance/mark-copy`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_copy( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$this->service->mark_copy( (bool) $request->get_param( 'staging' ), 'rest' );

				return array( 'instance' => $this->service->view( true, $this->paused->counts() ) );
			}
		);
	}

	/**
	 * `POST /instance/mark-moved`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_moved( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				if ( ! $this->service->in_safe_mode() ) {
					$this->service->mark_moved( 'rest' ); // Throws 409 eorb_not_in_safe_mode.
				}
				if ( true !== $request->get_param( 'confirm' ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
					throw new RestError( 'eorb_confirm_required', __( 'Confirm that this is the new home.', 'editorialorbit' ), 400 );
				}

				$result = $this->service->mark_moved( 'rest' );

				return array(
					'instance'       => $this->service->view( true, $this->paused->counts() ),
					'sites_notified' => $result['sites_notified'],
				);
			}
		);
	}

	/**
	 * `POST /instance/use-as-staging`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function use_as_staging( WP_REST_Request $request ) {
		unset( $request );

		return $this->respond(
			function (): array {
				$this->service->use_as_staging( 'rest' );

				return array( 'instance' => $this->service->view( true, $this->paused->counts() ) );
			}
		);
	}

	/**
	 * `POST /instance/dismiss-banner`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function dismiss_banner( WP_REST_Request $request ) {
		unset( $request );

		return $this->respond(
			static function (): array {
				InstanceBanner::dismiss( get_current_user_id() );

				return array( 'dismissed' => true );
			}
		);
	}
}
