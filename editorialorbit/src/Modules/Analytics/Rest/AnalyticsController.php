<?php
/**
 * `/analytics/*` connection, sync and status routes (rest-api.md §9; EO-ANA-002…004, 007, 010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\ConnectionService;
use EditorialOrbit\Modules\Analytics\Sync\Archive;
use EditorialOrbit\Modules\Analytics\Sync\SyncJobs;
use EditorialOrbit\Modules\Analytics\Sync\SyncState;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_manage_integrations` (TC-ANA-002m, 010f). Secrets are never in a
 * response (TC-ANA-002b).
 */
final class AnalyticsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param AnalyticsSettings $settings   Settings.
	 * @param ConnectionService $connection Connect and disconnect.
	 * @param SyncState         $state      Sync state.
	 * @param SyncJobs          $jobs       Sync jobs.
	 * @param Archive|null      $archive    Archive.
	 */
	public function __construct(
		private AnalyticsSettings $settings,
		private ConnectionService $connection,
		private SyncState $state,
		private SyncJobs $jobs,
		private ?Archive $archive = null
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$admin = array( $this, 'can_manage' );
		$this->route( '/analytics/oauth/start', WP_REST_Server::CREATABLE, 'oauth_start', $admin );
		$this->route( '/analytics/service-account', WP_REST_Server::CREATABLE, 'service_account', $admin );
		$this->route( '/analytics/connection', WP_REST_Server::DELETABLE, 'disconnect', $admin );
		$this->route( '/analytics/properties', WP_REST_Server::READABLE, 'properties', $admin );
		$this->route( '/analytics/sync', WP_REST_Server::CREATABLE, 'sync', $admin );
		$this->route( '/analytics/status', WP_REST_Server::READABLE, 'status', $admin );
	}

	/**
	 * One route.
	 *
	 * @param string   $path       Path.
	 * @param string   $methods    Methods.
	 * @param string   $callback   Method name.
	 * @param callable $permission Permission check.
	 * @phpstan-param non-falsy-string $path
	 */
	private function route( string $path, string $methods, string $callback, callable $permission ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => array( $this, $callback ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * `eorb_manage_integrations`.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage() {
		return $this->authorize( 'eorb_manage_integrations' );
	}

	/**
	 * `POST /analytics/oauth/start` → `{auth_url}`.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function oauth_start() {
		return $this->respond( fn(): array => array( 'auth_url' => $this->connection->start_oauth( get_current_user_id() ) ) );
	}

	/**
	 * `POST /analytics/service-account` `{json}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function service_account( WP_REST_Request $request ) {
		$json = $request->get_param( 'json' );

		return $this->respond( fn(): array => $this->connection->connect_service_account( is_string( $json ) ? $json : '' ) );
	}

	/**
	 * `DELETE /analytics/connection` `{confirm: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function disconnect( WP_REST_Request $request ) {
		$confirm = $request->get_param( 'confirm' );
		if ( ! is_scalar( $confirm ) || true !== (bool) rest_sanitize_boolean( (string) $confirm ) ) {
			return $this->invalid_params( array( 'confirm' => __( 'Confirm that you want to disconnect Google.', 'editorialorbit' ) ) );
		}

		return $this->respond( fn(): array => $this->connection->disconnect() );
	}

	/**
	 * `GET /analytics/properties`.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function properties() {
		return $this->respond( fn(): array => $this->connection->properties() );
	}

	/**
	 * `POST /analytics/sync` → `202 {queued}` (a no-op while a sync runs).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function sync( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				if ( ! $this->settings->is_configured() ) {
					throw new RestError( 'eorb_not_configured', __( 'Connect Google and choose a property first.', 'editorialorbit' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
				}
				$source  = $request->get_param( 'source' );
				$sources = in_array( $source, array( 'ga4', 'gsc' ), true ) ? array( (string) $source ) : array( 'ga4', 'gsc' );
				$sources = array_values(
					array_filter(
						$sources,
						fn( string $s ): bool => 'cloud' === $this->settings->provider() || ( 'ga4' === $s ? '' !== $this->settings->ga4_property() : '' !== $this->settings->gsc_site() )
					)
				);

				return new WP_REST_Response( array( 'queued' => $this->jobs->sync_now( $sources ) ), 202 );
			}
		);
	}

	/**
	 * `GET /analytics/status`.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function status() {
		return $this->respond( fn(): array => $this->status_data() );
	}

	/**
	 * The status body (also the Settings tab's boot data).
	 *
	 * @return array<string, mixed>
	 */
	public function status_data(): array {
		$state = $this->state->all();
		$type  = $this->settings->auth_type();
		$last  = array();
		foreach ( array( 'ga4', 'gsc' ) as $source ) {
			$entry           = is_array( $state['last'][ $source ] ?? null ) ? $state['last'][ $source ] : null;
			$last[ $source ] = null === $entry ? null : array(
				'at'      => Dates::to_iso( (string) ( $entry['at'] ?? '' ) ),
				'status'  => $entry['status'] ?? null,
				'rows'    => (int) ( $entry['rows'] ?? 0 ),
				'matched' => (int) ( $entry['matched'] ?? 0 ),
				'days'    => (int) ( $entry['days'] ?? 0 ),
				'error'   => $entry['error'] ?? null,
			);
		}

		$log = array();
		foreach ( $this->state->entries() as $entry ) {
			$log[] = array(
				'at'       => Dates::to_iso( (string) ( $entry['at'] ?? '' ) ),
				'source'   => $entry['source'] ?? '',
				'trigger'  => $entry['trigger'] ?? '',
				'days'     => (int) ( $entry['days'] ?? 0 ),
				'rows'     => (int) ( $entry['rows'] ?? 0 ),
				'matched'  => (int) ( $entry['matched'] ?? 0 ),
				'duration' => (int) ( $entry['duration'] ?? 0 ),
				'status'   => $entry['status'] ?? '',
				'error'    => $entry['error'] ?? null,
			);
		}

		$next = null;
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$ts   = as_next_scheduled_action( SyncJobs::GA4 );
			$next = is_int( $ts ) ? gmdate( 'c', $ts ) : null;
		}

		$secrets = array(
			'oauth_client_secret'  => array( 'set' => '' !== $this->settings->oauth_client_secret() ),
			'oauth_refresh_token'  => array( 'set' => '' !== $this->settings->secret( 'oauth_refresh_token' ) ),
			'service_account_json' => array( 'set' => '' !== $this->settings->service_account_json() ),
		);

		return array(
			'provider'                => $this->settings->provider(),
			'connected'               => $this->settings->is_connected(),
			'configured'              => $this->settings->is_configured(),
			'auth_type'               => $type,
			'client_email'            => 'service_account' === $type ? (string) $this->settings->get( 'service_account_email' ) : null,
			'account_email'           => 'oauth' === $type ? (string) $this->settings->get( 'oauth_account_email' ) : null,
			'service_account_locked'  => null !== $this->settings->service_account_file(),
			'oauth_client_configured' => '' !== $this->settings->oauth_client_id() && '' !== $this->settings->oauth_client_secret(),
			'redirect_uri'            => \EditorialOrbit\Modules\Analytics\Google\OAuthClient::redirect_uri(),
			'ga4_property'            => $this->settings->ga4_property(),
			'gsc_site'                => $this->settings->gsc_site(),
			'frequency'               => $this->settings->frequency(),
			'last'                    => $last,
			'next_at'                 => $next,
			'running'                 => null !== $this->state->running( 'ga4' ) || null !== $this->state->running( 'gsc' ),
			'queued'                  => $this->jobs->manual_queued(),
			'needs_reconnect'         => ! empty( $state['needs_reconnect'] ),
			'consecutive_failures'    => (int) $state['consecutive_failures'],
			'archive'                 => array(
				'enabled'    => (bool) $this->settings->get( 'archive_enabled' ),
				'available'  => null !== $this->archive && $this->archive->available(),
				'last_error' => is_array( $state['archive'] ) ? ( $state['archive']['last_error'] ?? null ) : null,
			),
			'secrets'                 => $secrets,
			'log'                     => $log,
		);
	}
}
