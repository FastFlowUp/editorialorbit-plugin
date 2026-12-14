<?php
/**
 * Profile › Ways to sign in (rest-api.md §13e; EO-AUTH-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Rest;

use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\SignIn\Social\IdentityLinker;
use EditorialOrbit\Modules\SignIn\Social\SocialLoginController;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepManager;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /me/sign-in-methods` and `DELETE /me/sign-in-methods/{provider}` (needs the password or a
 * two-step code; `409 eorb_auth_last_method` when it's the only way left). Adding is a browser
 * redirect (`?action=eorb_auth_start&intent=link`), so the response carries each start address.
 */
final class SignInMethodsController extends RestController {

	/**
	 * Account linking.
	 *
	 * @var IdentityLinker
	 */
	private IdentityLinker $linker;

	/**
	 * Provider buttons.
	 *
	 * @var SocialLoginController
	 */
	private SocialLoginController $social;

	/**
	 * Two-step rules.
	 *
	 * @var TwoStepManager
	 */
	private TwoStepManager $two_step;

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	private AuthSettings $settings;

	/**
	 * Build it.
	 *
	 * @param IdentityLinker        $linker   Account linking.
	 * @param SocialLoginController $social   Provider buttons.
	 * @param TwoStepManager        $two_step Two-step rules.
	 * @param AuthSettings          $settings Settings.
	 */
	public function __construct( IdentityLinker $linker, SocialLoginController $social, TwoStepManager $two_step, AuthSettings $settings ) {
		parent::__construct();
		$this->linker    = $linker;
		$this->social    = $social;
		$this->two_step  = $two_step;
		$this->settings  = $settings;
		$this->rest_base = 'me/sign-in-methods';
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => array( $this, 'require_login' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<provider>[a-z]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_item' ),
				'permission_callback' => array( $this, 'require_login' ),
				'args'                => array(
					'password' => array(
						'type'      => 'string',
						'maxLength' => 4096,
					),
					'code'     => array(
						'type'      => 'string',
						'maxLength' => 32,
					),
				),
			)
		);
	}

	/**
	 * `GET /me/sign-in-methods`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ): WP_REST_Response {
		unset( $request );
		$user      = wp_get_current_user();
		$data      = array( 'password' => $this->has_password( $user->ID ) );
		$providers = array();

		$linked = array();
		foreach ( $this->linker->identities( $user->ID ) as $row ) {
			$linked[ $row['provider'] ] = $row;
		}

		foreach ( array( 'google', 'microsoft' ) as $key ) {
			$provider = $this->social->provider( $key );
			if ( null === $provider ) {
				continue;
			}
			$row = $linked[ $key ] ?? null;
			if ( null !== $row ) {
				$data[ $key ] = array(
					'email'        => $row['email'],
					'linked_at'    => Dates::to_iso( $row['linked_at'] ),
					'last_used_at' => Dates::to_iso( $row['last_used_at'] ),
				);
			}
			$providers[] = array(
				'key'       => $key,
				'name'      => $provider->name(),
				'available' => $provider->enabled(),
				'linked'    => null !== $row,
				'add_url'   => $provider->enabled() ? SocialLoginController::start_url( $key, 'link' ) : '',
			);
		}

		$data['providers']   = $providers;
		$data['two_step_on'] = $this->two_step->enabled( $user->ID );

		return rest_ensure_response( $data );
	}

	/**
	 * `DELETE /me/sign-in-methods/{provider}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$user     = wp_get_current_user();
		$provider = (string) $request->get_param( 'provider' );
		$linked   = array_column( $this->linker->identities( $user->ID ), 'provider' );
		if ( ! in_array( $provider, $linked, true ) ) {
			return $this->not_found();
		}

		$others = count( $linked ) - 1 + ( $this->has_password( $user->ID ) && $this->settings->password_on() ? 1 : 0 );
		if ( $others < 1 ) {
			return $this->error( 'eorb_auth_last_method', __( 'This is your only way to sign in. Add another one first.', 'editorialorbit' ), 409 );
		}

		$password = (string) $request->get_param( 'password' );
		$code     = (string) $request->get_param( 'code' );
		$proved   = ( '' !== $password && $this->has_password( $user->ID ) && wp_check_password( $password, $user->user_pass, $user->ID ) )
			|| ( '' !== $code && $this->two_step->enabled( $user->ID ) && 'ok' === $this->two_step->verify( $user, $code, false ) );
		if ( ! $proved ) {
			return $this->error( 'eorb_reauth_required', __( 'Enter your password or a two-step code to remove it.', 'editorialorbit' ), 403 );
		}

		$this->linker->unlink( $user, $provider, $user->ID );

		return rest_ensure_response( array( 'removed' => true ) );
	}

	/**
	 * Whether the person has chosen a password (accounts created by Google or Microsoft haven't).
	 *
	 * @param int $user_id User ID.
	 */
	private function has_password( int $user_id ): bool {
		return '' === (string) get_user_meta( $user_id, IdentityLinker::META_NO_PASSWORD, true );
	}
}
