<?php
/**
 * `GET /onboarding`, `POST /onboarding/steps/{key}`, `POST /onboarding/complete`,
 * `POST /onboarding/reset` and `POST /onboarding/invites` (EO-CORE-012, SCR-CORE-01, R258).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Onboarding\Rest;

use EditorialOrbit\Core\Onboarding\OnboardingService;
use EditorialOrbit\Core\Onboarding\TeamInvites;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_manage_settings`; every answer is the `GET /onboarding` shape.
 * Arguments are checked in the callbacks, after the permission check, so a signed-out
 * request always gets 401 first.
 */
final class OnboardingController extends RestController {

	/**
	 * The wizard state.
	 *
	 * @var OnboardingService
	 */
	private OnboardingService $onboarding;

	/**
	 * The Invite your team step.
	 *
	 * @var TeamInvites
	 */
	private TeamInvites $invites;

	/**
	 * Build the controller.
	 *
	 * @param OnboardingService $onboarding The wizard state.
	 * @param TeamInvites|null  $invites    The Invite your team step.
	 */
	public function __construct( OnboardingService $onboarding, ?TeamInvites $invites = null ) {
		parent::__construct();
		$this->onboarding = $onboarding;
		$this->invites    = $invites ?? new TeamInvites();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/onboarding',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_state' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/onboarding/steps/(?P<key>[a-z0-9_]+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_step' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/onboarding/complete',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'complete' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/onboarding/invites',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'invite' ),
					'permission_callback' => array( $this, 'invite_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/onboarding/reset',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reset' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
	}

	/**
	 * `eorb_manage_settings` (TC-SET-008m).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `eorb_manage_settings` and WordPress's `create_users` (as Users › Add New).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function invite_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_manage_settings' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'create_users' ) && current_user_can( 'promote_users' ) ? true : $this->forbidden();
	}

	/**
	 * `GET /onboarding`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_state( $request ) {
		return rest_ensure_response( $this->onboarding->state( get_current_user_id() ) );
	}

	/**
	 * `POST /onboarding/steps/{key}` `{status: done|skipped}`: a step was saved or skipped.
	 * The `site_mode` step (EO-HUB-007) also takes `mode` (`main` or `connected`), required when
	 * done until a mode was chosen;
	 * `connected` ends setup and the answer carries `redirect`, Settings › Main site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_step( $request ) {
		$key    = (string) $request->get_param( 'key' );
		$status = $request->get_param( 'status' );

		$errors = array();
		if ( ! in_array( $key, OnboardingService::STEPS, true ) ) {
			$errors['key'] = __( 'Choose one of the setup steps.', 'editorialorbit' );
		} elseif ( ! $this->onboarding->is_available( $key ) ) {
			$errors['key'] = __( 'This step isn’t available on this site.', 'editorialorbit' );
		}
		if ( ! is_string( $status ) || ! in_array( $status, array( 'done', 'skipped' ), true ) ) {
			$errors['status'] = __( 'Choose done or skipped.', 'editorialorbit' );
		}
		$mode     = $request->get_param( 'mode' );
		$bad_mode = null !== $mode && ( ! is_string( $mode ) || ! in_array( $mode, array( SiteMode::MAIN, SiteMode::CONNECTED ), true ) );
		if ( 'site_mode' === $key && 'done' === $status && ( $bad_mode || ( null === $mode && ! SiteMode::chosen() ) ) ) {
			$errors['mode'] = __( 'Choose whether this is the main site or a connected site.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		$user_id = get_current_user_id();
		if ( 'site_mode' === $key && 'done' === $status && is_string( $mode ) ) {
			SiteMode::set( $mode );
		}
		$this->onboarding->mark( $key, (string) $status, $user_id );

		if ( 'site_mode' === $key && SiteMode::CONNECTED === $mode && 'done' === $status ) {
			// A connected site has no editorial screens: setup ends at Settings › Main site.
			$this->onboarding->complete( array(), true, $user_id );
			$state             = $this->onboarding->state( $user_id );
			$state['redirect'] = SiteMode::page_url();

			return rest_ensure_response( $state );
		}

		return rest_ensure_response( $this->onboarding->state( $user_id ) );
	}

	/**
	 * `POST /onboarding/complete` `{skipped_steps?: string[], dismiss_checklist?: bool}`: finish
	 * or close setup, and dismiss the Home setup checklist.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function complete( $request ) {
		$skipped = $request->get_param( 'skipped_steps' );
		$dismiss = $request->get_param( 'dismiss_checklist' );

		$skipped = null === $skipped ? array() : $skipped;
		$keys    = array();
		$valid   = is_array( $skipped );
		foreach ( is_array( $skipped ) ? $skipped : array() as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, OnboardingService::STEPS, true ) ) {
				$valid = false;
				break;
			}
			$keys[] = $key;
		}
		if ( ! $valid ) {
			return $this->invalid_params( array( 'skipped_steps' => __( 'Send a list of step keys.', 'editorialorbit' ) ) );
		}

		$dismiss = null === $dismiss ? null : (bool) rest_sanitize_boolean( is_scalar( $dismiss ) ? (string) $dismiss : '' );

		$user_id = get_current_user_id();
		$this->onboarding->complete( $keys, $dismiss, $user_id );

		return rest_ensure_response( $this->onboarding->state( $user_id ) );
	}

	/**
	 * `POST /onboarding/invites` `{invites: [{email, role}]}` (R258): add each person with their
	 * role and send their invite. Every row is checked first; any problem refuses the whole
	 * request with `400 rest_invalid_param` and messages keyed `invites.{n}.email|role`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function invite( $request ) {
		[ $rows, $errors ] = $this->invites->check( $request->get_param( 'invites' ) );
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		$results = $this->invites->invite( $rows, get_current_user_id() );
		$invited = count( array_filter( $results, static fn( array $row ): bool => null === $row['error'] ) );

		return rest_ensure_response(
			array(
				'invited' => $invited,
				'results' => $results,
			)
		);
	}

	/**
	 * `POST /onboarding/reset`: Run setup again (Settings › General).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function reset( $request ) {
		$user_id = get_current_user_id();
		$this->onboarding->reset( $user_id );

		return rest_ensure_response( $this->onboarding->state( $user_id ) );
	}
}
