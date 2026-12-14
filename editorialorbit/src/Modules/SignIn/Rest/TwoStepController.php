<?php
/**
 * Two-step verification REST routes (rest-api.md §13e; EO-AUTH-016…018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepManager;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Session_Tokens;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /me/two-step`, `POST /me/two-step/setup`, `POST /me/two-step/confirm`, `DELETE /me/two-step`,
 * `POST /me/two-step/backup-codes`, `DELETE /me/two-step/devices` and the administrator's
 * `DELETE /users/{id}/two-step`. Responses with keys or codes are `Cache-Control: no-store`.
 */
final class TwoStepController extends RestController {

	/**
	 * A session this young may start a set-up without the password (seconds).
	 */
	public const FRESH_SESSION = 15 * MINUTE_IN_SECONDS;

	/**
	 * Two-step rules.
	 *
	 * @var TwoStepManager
	 */
	private TwoStepManager $manager;

	/**
	 * Build it.
	 *
	 * @param TwoStepManager $manager Two-step rules.
	 */
	public function __construct( TwoStepManager $manager ) {
		parent::__construct();
		$this->manager   = $manager;
		$this->rest_base = 'me/two-step';
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$signed_in = array( $this, 'require_login' );
		// Not `required`: WordPress checks required args before the permission check, and a signed-out
		// request must answer 401 (RouteInventoryTest). An empty code is simply wrong.
		$code_arg = array(
			'code' => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => 32,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/me/two-step',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'status' ),
					'permission_callback' => $signed_in,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'turn_off' ),
					'permission_callback' => $signed_in,
					'args'                => $code_arg,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/me/two-step/setup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'setup' ),
				'permission_callback' => $signed_in,
				'args'                => array(
					'password' => array(
						'type'      => 'string',
						'maxLength' => 4096,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/me/two-step/confirm',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'confirm' ),
				'permission_callback' => $signed_in,
				'args'                => $code_arg,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/me/two-step/backup-codes',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'backup_codes' ),
				'permission_callback' => $signed_in,
				'args'                => $code_arg,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/me/two-step/devices',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'forget_devices' ),
				'permission_callback' => $signed_in,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/users/(?P<id>\d+)/two-step',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'reset' ),
				'permission_callback' => array( $this, 'reset_permissions_check' ),
				'args'                => array(
					'id'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'confirm' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * `GET /me/two-step`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function status( $request ): WP_REST_Response {
		unset( $request );

		return rest_ensure_response( $this->manager->status( wp_get_current_user() ) );
	}

	/**
	 * `POST /me/two-step/setup`: needs a session under 15 minutes old or the password.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function setup( $request ) {
		$user     = wp_get_current_user();
		$password = (string) $request->get_param( 'password' );
		$deferred = $this->manager->deferred_error();
		if ( null !== $deferred ) {
			return $deferred;
		}
		if ( ! self::fresh_session( $user ) && ( '' === $password || ! wp_check_password( $password, $user->user_pass, $user->ID ) ) ) {
			return $this->error( 'eorb_reauth_required', __( 'Enter your password to continue.', 'editorialorbit' ), 403 );
		}

		$view = $this->manager->start_setup( $user );
		if ( $view instanceof WP_Error ) {
			return $view;
		}

		return self::no_store(
			array(
				'qr_svg'       => $view['qr_svg'],
				'key_groups'   => $view['key_groups'],
				'account_name' => $view['account'],
				'expires_at'   => $view['expires_at'],
			)
		);
	}

	/**
	 * `POST /me/two-step/confirm`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function confirm( $request ) {
		$codes = $this->manager->confirm( wp_get_current_user(), (string) $request->get_param( 'code' ) );
		if ( $codes instanceof WP_Error ) {
			return $codes;
		}

		return self::no_store(
			array(
				'enabled'      => true,
				'backup_codes' => $codes,
			)
		);
	}

	/**
	 * `DELETE /me/two-step`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function turn_off( $request ) {
		$result = $this->manager->turn_off( wp_get_current_user(), (string) $request->get_param( 'code' ) );
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return rest_ensure_response( array( 'enabled' => false ) );
	}

	/**
	 * `POST /me/two-step/backup-codes` (needs a current code).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function backup_codes( $request ) {
		$user     = wp_get_current_user();
		$deferred = $this->manager->deferred_error();
		if ( null !== $deferred ) {
			return $deferred;
		}
		if ( 'ok' !== $this->manager->verify( $user, (string) $request->get_param( 'code' ), false ) ) {
			return $this->error( 'eorb_code_wrong', __( 'That code didn\'t work. Try the newest code or a backup code.', 'editorialorbit' ), 400 );
		}
		$codes = $this->manager->new_backup_codes( $user );
		if ( $codes instanceof WP_Error ) {
			return $codes;
		}

		return self::no_store( array( 'backup_codes' => $codes ) );
	}

	/**
	 * `DELETE /me/two-step/devices`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function forget_devices( $request ): WP_REST_Response {
		unset( $request );
		$user  = wp_get_current_user();
		$count = $this->manager->devices()->count( $user->ID );
		$this->manager->forget_devices( $user, $user->ID );

		return rest_ensure_response( array( 'forgotten' => $count ) );
	}

	/**
	 * `eorb_manage_sign_in` + `edit_user`; never one's own account.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function reset_permissions_check( $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( get_current_user_id() === $id ) {
			return $this->error( 'eorb_two_step_own_account', __( 'Change your own two-step verification in your profile.', 'editorialorbit' ), 403 );
		}

		return $this->authorize( 'eorb_manage_sign_in', 'edit_user', $id );
	}

	/**
	 * `DELETE /users/{id}/two-step`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset( $request ) {
		$user = get_userdata( (int) $request->get_param( 'id' ) );
		if ( ! $user instanceof WP_User ) {
			return $this->not_found();
		}
		if ( true !== $request->get_param( 'confirm' ) ) {
			return $this->invalid_params( array( 'confirm' => __( 'Confirm the reset.', 'editorialorbit' ) ) );
		}
		$sessions = count( WP_Session_Tokens::get_instance( $user->ID )->get_all() );
		$this->manager->reset( $user, get_current_user_id() );

		return rest_ensure_response(
			array(
				'reset'          => true,
				'sessions_ended' => $sessions,
			)
		);
	}

	/**
	 * Whether the current session started in the last 15 minutes.
	 *
	 * @param WP_User $user The person.
	 */
	private static function fresh_session( WP_User $user ): bool {
		$token = wp_get_session_token();
		if ( '' === $token ) {
			return false;
		}
		$session = WP_Session_Tokens::get_instance( $user->ID )->get( $token );

		return is_array( $session ) && isset( $session['login'] ) && (int) $session['login'] >= time() - self::FRESH_SESSION;
	}

	/**
	 * A response that browsers and proxies don't keep.
	 *
	 * @param array<string, mixed> $data Data.
	 */
	private static function no_store( array $data ): WP_REST_Response {
		$response = rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}
}
