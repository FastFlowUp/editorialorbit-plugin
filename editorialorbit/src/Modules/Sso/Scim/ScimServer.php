<?php
/**
 * The SCIM 2.0 routes and their envelope: auth, size limit, media type, errors, logging.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under `editorialorbit/v1/scim/v2` (sso.md §5.3). Every answer is
 * `application/scim+json`; every error uses the SCIM error schema. Refused requests (4xx) are
 * logged as `scim.request_refused`; 20 refused or failed requests in an hour send one
 * `scim_errors` to the admins.
 */
class ScimServer {

	public const BASE          = '/scim/v2';
	public const MAX_BODY      = 1048576;
	public const ERROR_LIMIT   = 20;
	private const ERRORS_KEY   = 'eorb_scim_errors';
	private const NOTIFIED_KEY = 'eorb_scim_errors_notified';

	/**
	 * Collaborators.
	 *
	 * @var array{auth: ScimAuth, discovery: DiscoveryController, users: UsersController, groups: GroupsController, log: SsoLog, notifier: Notifier|null}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param ScimAuth            $auth      Auth.
	 * @param DiscoveryController $discovery Discovery.
	 * @param UsersController     $users     Users.
	 * @param GroupsController    $groups    Groups.
	 * @param SsoLog              $log       Log.
	 * @param Notifier|null       $notifier  Notifications.
	 */
	public function __construct( ScimAuth $auth, DiscoveryController $discovery, UsersController $users, GroupsController $groups, SsoLog $log, ?Notifier $notifier ) {
		$this->deps = array(
			'auth'      => $auth,
			'discovery' => $discovery,
			'users'     => $users,
			'groups'    => $groups,
			'log'       => $log,
			'notifier'  => $notifier,
		);
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$d = $this->deps;
		$this->route( '/ServiceProviderConfig', WP_REST_Server::READABLE, static fn() => $d['discovery']->config() );
		$this->route( '/ResourceTypes', WP_REST_Server::READABLE, static fn() => $d['discovery']->resource_types() );
		$this->route( '/Schemas', WP_REST_Server::READABLE, static fn() => $d['discovery']->schemas() );
		$this->route( '/Users', WP_REST_Server::READABLE, array( $d['users'], 'list' ) );
		$this->route( '/Users', WP_REST_Server::CREATABLE, array( $d['users'], 'create' ) );
		$this->route( '/Users/(?P<id>[A-Za-z0-9-]{1,64})', WP_REST_Server::READABLE, array( $d['users'], 'get' ) );
		$this->route( '/Users/(?P<id>[A-Za-z0-9-]{1,64})', 'PUT', array( $d['users'], 'replace' ) );
		$this->route( '/Users/(?P<id>[A-Za-z0-9-]{1,64})', 'PATCH', array( $d['users'], 'patch' ) );
		$this->route( '/Users/(?P<id>[A-Za-z0-9-]{1,64})', WP_REST_Server::DELETABLE, array( $d['users'], 'delete' ) );
		$this->route( '/Groups', WP_REST_Server::READABLE, array( $d['groups'], 'list' ) );
		$this->route( '/Groups', WP_REST_Server::CREATABLE, array( $d['groups'], 'create' ) );
		$this->route( '/Groups/(?P<id>[A-Za-z0-9-]{1,64})', WP_REST_Server::READABLE, array( $d['groups'], 'get' ) );
		$this->route( '/Groups/(?P<id>[A-Za-z0-9-]{1,64})', 'PUT', array( $d['groups'], 'replace' ) );
		$this->route( '/Groups/(?P<id>[A-Za-z0-9-]{1,64})', 'PATCH', array( $d['groups'], 'patch' ) );
		$this->route( '/Groups/(?P<id>[A-Za-z0-9-]{1,64})', WP_REST_Server::DELETABLE, array( $d['groups'], 'delete' ) );
	}

	/**
	 * Register one route.
	 *
	 * @param string   $path    Path under the base.
	 * @param string   $methods Methods.
	 * @param callable $handler fn( WP_REST_Request ): array|WP_REST_Response.
	 */
	private function route( string $path, string $methods, callable $handler ): void {
		register_rest_route(
			RestController::NAMESPACE,
			self::BASE . $path,
			array(
				'methods'             => $methods,
				'callback'            => fn( WP_REST_Request $request ) => $this->handle( $request, $handler ),
				'permission_callback' => array( $this->deps['auth'], 'check' ),
				'args'                => array(),
			)
		);
	}

	/**
	 * Run a handler inside the SCIM envelope.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param callable        $handler Handler.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 * @throws ScimError Caught here: a body over 1 MB.
	 */
	private function handle( WP_REST_Request $request, callable $handler ) {
		try {
			if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
				throw new ScimError( 413, '', 'The request is larger than 1 MB.' );
			}
			$result = $handler( $request );
			return $result instanceof WP_REST_Response ? $result : new WP_REST_Response( $result, 200 );
		} catch ( ScimError $error ) {
			return $error->to_wp_error();
		} catch ( RestError $error ) {
			return ( new ScimError( $error->status(), '', $error->getMessage() ) )->to_wp_error();
		} catch ( Throwable $error ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'EditorialOrbit SCIM: ' . get_class( $error ) . ': ' . $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug only, no request data.
			}
			return ( new ScimError( 500, '', 'The change couldn\'t be applied.' ) )->to_wp_error();
		}
	}

	/**
	 * The JSON body as an array.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 * @throws ScimError `400 invalidSyntax`.
	 */
	public static function body( WP_REST_Request $request ): array {
		$body = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $body ) ) {
			throw new ScimError( 400, 'invalidSyntax', 'Send a JSON object.' );
		}

		return $body;
	}

	/**
	 * Whether a request is a SCIM request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function is_scim( WP_REST_Request $request ): bool {
		return str_starts_with( $request->get_route(), '/' . RestController::NAMESPACE . self::BASE . '/' );
	}

	/**
	 * `rest_post_dispatch`: SCIM media type and error body, refused-request log, `scim_errors`.
	 *
	 * @param mixed           $result  Response.
	 * @param mixed           $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return mixed
	 */
	public function post_dispatch( $result, $server, $request ) {
		unset( $server );
		if ( ! $request instanceof WP_REST_Request || ! self::is_scim( $request ) || ! $result instanceof WP_REST_Response ) {
			return $result;
		}
		$status = $result->get_status();
		$result->header( 'Content-Type', 'application/scim+json; charset=utf-8' );

		if ( $status >= 400 ) {
			$data      = $result->get_data();
			$data      = is_array( $data ) ? $data : array();
			$scim_type = (string) ( $data['data']['scimType'] ?? '' );
			$detail    = (string) ( $data['message'] ?? __( 'The request was refused.', 'editorialorbit' ) );
			if ( isset( $data['schemas'] ) ) {
				$scim_type = (string) ( $data['scimType'] ?? '' );
				$detail    = (string) ( $data['detail'] ?? $detail );
			}
			$result->set_data( ScimError::body( $status, $scim_type, $detail ) );
			$this->deps['log']->log(
				'scim.request_refused',
				0,
				array(
					'status'   => $status,
					'scimType' => $scim_type,
					'method'   => $request->get_method(),
					'path'     => substr( $request->get_route(), strlen( '/' . RestController::NAMESPACE ) ),
					'detail'   => $detail,
				),
				UsersController::actor()
			);
			$this->count_error();
		}

		/**
		 * Fires after every SCIM request.
		 *
		 * @param WP_REST_Request $request Request.
		 * @param int             $status  HTTP status.
		 */
		do_action( 'eorb_scim_request', $request, $status );

		return $result;
	}

	/**
	 * Count refused and failed requests; one `scim_errors` per hour past the limit.
	 */
	private function count_error(): void {
		$state = get_transient( self::ERRORS_KEY );
		$state = is_array( $state ) && (int) ( $state['since'] ?? 0 ) > time() - HOUR_IN_SECONDS ? $state : array(
			'since' => time(),
			'count' => 0,
		);
		++$state['count'];
		set_transient( self::ERRORS_KEY, $state, HOUR_IN_SECONDS );

		$notifier = $this->deps['notifier'];
		if ( $state['count'] <= self::ERROR_LIMIT || null === $notifier || false !== get_transient( self::NOTIFIED_KEY ) ) {
			return;
		}
		set_transient( self::NOTIFIED_KEY, 1, HOUR_IN_SECONDS );
		$notifier->notify(
			'scim_errors',
			$notifier->users_with_capability( 'eorb_manage_sso' ),
			array(
				'actor_id'   => 0,
				'capability' => 'eorb_manage_sso',
				'link'       => 'admin.php?page=eorb-settings&tab=sso&view=provisioning',
				'vars'       => array(
					'provider' => __( 'your sign-in provider', 'editorialorbit' ),
					/* translators: %d: number of requests. */
					'details'  => sprintf( __( '%d requests were refused or failed in the last hour. Check Recent changes.', 'editorialorbit' ), $state['count'] ),
				),
			)
		);
	}
}
