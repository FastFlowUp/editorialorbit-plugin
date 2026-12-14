<?php
/**
 * The site admin's view of failed webhooks (rest-api.md §13, EO-HUB-004).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Rest;

use EditorialOrbit\ConnectorCore\Connector;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Cookie-authenticated, capability from the host (`manage_options` on the Connector,
 * `eorb_manage_integrations` on the full plugin):
 * `GET /pairing/webhooks/failed` → `[{event_id, event, post_id, attempts, error, created_at}]`;
 * `POST /pairing/webhooks/{event_id}/retry` → `{queued: true}` or `404`.
 */
final class WebhookAdminController {

	/**
	 * The library.
	 *
	 * @var Connector
	 */
	private Connector $connector;

	/**
	 * Build the controller.
	 *
	 * @param Connector $connector Library.
	 */
	public function __construct( Connector $connector ) {
		$this->connector = $connector;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			ConnectorController::NAMESPACE,
			'/pairing/webhooks/failed',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'failed' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			ConnectorController::NAMESPACE,
			'/pairing/webhooks/(?P<event_id>[0-9a-f-]{36})/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Whether the current person manages the pairing.
	 */
	public function can_manage(): bool {
		return current_user_can( $this->connector->host->capability ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- manage_options or eorb_manage_integrations, set by the host.
	}

	/**
	 * `GET /pairing/webhooks/failed`.
	 */
	public function failed(): WP_REST_Response {
		return new WP_REST_Response( self::shape_failed( $this->connector->events->failed() ) );
	}

	/**
	 * `POST /pairing/webhooks/{event_id}/retry`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function retry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->connector->webhooks->retry( (string) $request['event_id'] ) ) {
			return new WP_Error( 'eorb_not_found', __( 'Not found.', 'editorialorbit' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( array( 'queued' => true ) );
	}

	/**
	 * The failed list's shape.
	 *
	 * @param list<array<string, mixed>> $events Failed events.
	 * @return list<array<string, mixed>>
	 */
	public static function shape_failed( array $events ): array {
		return array_map(
			static fn( array $event ): array => array(
				'event_id'   => (string) $event['event_id'],
				'event'      => (string) $event['event'],
				'post_id'    => (int) ( $event['post_id'] ?? 0 ),
				'attempts'   => (int) ( $event['attempts'] ?? 0 ),
				'error'      => (string) ( $event['last_error'] ?? '' ),
				'created_at' => (string) $event['occurred_at'],
			),
			$events
		);
	}
}
