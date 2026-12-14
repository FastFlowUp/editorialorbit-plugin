<?php
/**
 * The signed routes a main site calls on a connected site (connector-protocol.md §5).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Rest;

use EditorialOrbit\ConnectorCore\Previews\PreviewCopies;
use EditorialOrbit\ConnectorCore\Receive\MediaSideloader;
use EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Site\Health;
use EditorialOrbit\ConnectorCore\Site\Settings;
use EditorialOrbit\ConnectorCore\Site\Structure;
use EditorialOrbit\ConnectorCore\Webhooks\EventLog;
use EditorialOrbit\ConnectorCore\Webhooks\WebhookDispatcher;
use EditorialOrbit\ConnectorCore\Connector;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Namespace `editorialorbit/v1`, every route under `/connector/`, `permission_callback`
 * RequestVerifier::check(). Before pairing only `GET /connector/health` answers (with
 * `{paired: false, reachable: true, protocol}`); everything else is `401 eorb_connector_unpaired`
 * (HUB rule 6, EO-HUB-007). Bodies are JSON and validated against `schemas/v1`.
 */
final class ConnectorController {

	public const NAMESPACE = 'editorialorbit/v1';

	private const REMOTE_ID = '(?P<remote_id>[A-Za-z0-9_.:-]{1,100})';
	private const TASK_KEY  = '(?P<task_key>[A-Za-z0-9_.-]{1,64}:[A-Za-z0-9_.-]{1,64})';

	/**
	 * The library.
	 *
	 * @var Connector
	 */
	private Connector $connector;

	/**
	 * Build the controller.
	 *
	 * @param Connector $connector The library.
	 */
	public function __construct( Connector $connector ) {
		$this->connector = $connector;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$signed = array( $this->connector->verifier, 'check' );

		register_rest_route(
			self::NAMESPACE,
			'/connector/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'health' ),
				'permission_callback' => array( $this, 'health_permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/structure',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'structure' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/publications/' . self::REMOTE_ID,
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_publication' ),
					'permission_callback' => $signed,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_publication' ),
					'permission_callback' => $signed,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/publications/' . self::REMOTE_ID . '/resolve',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resolve' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/previews/' . self::TASK_KEY,
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_preview' ),
					'permission_callback' => $signed,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_preview' ),
					'permission_callback' => $signed,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/media',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'media' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/revoke',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'revoke' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/master-moved',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'master_moved' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/master-moved/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'master_moved_status' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connector/events',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'events' ),
				'permission_callback' => $signed,
			)
		);
	}

	/**
	 * Unpaired and unsigned: allowed (minimal answer). Otherwise signed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function health_permission( WP_REST_Request $request ): bool|WP_Error {
		if ( ! $this->connector->settings->is_paired() && null === Headers::get( $request->get_headers(), Headers::SIGNATURE ) ) {
			return true;
		}

		return $this->connector->verifier->check( $request );
	}

	/**
	 * `GET /connector/health`.
	 */
	public function health(): WP_REST_Response {
		$health = new Health( $this->connector->settings, $this->connector->host );

		return new WP_REST_Response( $this->connector->settings->is_paired() ? $health->report() : $health->minimal() );
	}

	/**
	 * `GET /connector/structure`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function structure( WP_REST_Request $request ): WP_REST_Response {
		$include = $request->get_param( 'include' );
		$include = is_array( $include ) ? array_values( array_filter( $include, 'is_string' ) ) : ( is_string( $include ) ? explode( ',', $include ) : array() );
		$since   = $request->get_param( 'canonicals_since' );

		return new WP_REST_Response(
			( new Structure( $this->connector->settings ) )->get( $include, max( 1, (int) $request->get_param( 'page' ) ), is_string( $since ) ? $since : null )
		);
	}

	/**
	 * `PUT /connector/publications/{remote_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function put_publication( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$payload = self::json( $request );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$result = $this->receiver()->upsert( (string) $request['remote_id'], $payload );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result['body'], $result['status'] );
	}

	/**
	 * `DELETE /connector/publications/{remote_id}?mode=unpublish|trash`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_publication( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$mode   = $request->get_param( 'mode' );
		$result = $this->receiver()->remove( (string) $request['remote_id'], is_string( $mode ) ? $mode : 'unpublish' );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * `POST /connector/publications/{remote_id}/resolve`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function resolve( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = self::json( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = $this->receiver()->resolve( (string) $request['remote_id'], $body );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * `PUT /connector/previews/{task_key}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function put_preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$payload = self::json( $request );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$result = $this->previews()->upsert( (string) $request['task_key'], $payload );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result['body'], $result['status'] );
	}

	/**
	 * `DELETE /connector/previews/{task_key}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_preview( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->previews()->delete( (string) $request['task_key'] ) );
	}

	/**
	 * `POST /connector/media`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function media( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = self::json( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$errors = Schemas::validate( 'media', $body );
		if ( array() !== $errors ) {
			return self::invalid( $errors );
		}

		$result = $this->connector->media->sideload( $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, $result['reused'] ? 200 : 201 );
	}

	/**
	 * `POST /connector/revoke` (the main site removed this site).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revoke( WP_REST_Request $request ): WP_REST_Response {
		$body   = self::json( $request );
		$reason = is_array( $body ) && is_string( $body['reason'] ?? null ) ? $body['reason'] : 'main_site';
		$this->connector->pairing->revoked_by_master( $reason );

		return new WP_REST_Response( array( 'revoked' => true ) );
	}

	/**
	 * `POST /connector/master-moved` (EO-HUB-020): signed with the key this site already trusts;
	 * kept for this site's admin, `202 {pending: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function master_moved( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = self::json( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = $this->connector->pairing->switches()->receive_move( $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 202 );
	}

	/**
	 * `GET /connector/master-moved/status`: `{pending, approved_at?}` (the main site polls it).
	 */
	public function master_moved_status(): WP_REST_Response {
		return new WP_REST_Response( $this->connector->pairing->switches()->move_status() );
	}

	/**
	 * `GET /connector/events?since_event_id=` (pull of missed webhooks).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function events( WP_REST_Request $request ): WP_REST_Response {
		$since  = $request->get_param( 'since_event_id' );
		$events = $this->connector->events->since( is_string( $since ) ? $since : null, 100 );

		return new WP_REST_Response(
			array_map( array( $this->connector->webhooks, 'envelope' ), $events )
		);
	}

	/**
	 * The receiver.
	 */
	private function receiver(): PublicationReceiver {
		return $this->connector->receiver();
	}

	/**
	 * Preview copies.
	 */
	private function previews(): PreviewCopies {
		return $this->connector->previews();
	}

	/**
	 * The decoded JSON body.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<mixed>|WP_Error
	 */
	private static function json( WP_REST_Request $request ): array|WP_Error {
		$body = json_decode( (string) $request->get_body(), true );

		return is_array( $body ) ? $body : new WP_Error( 'eorb_invalid_payload', __( 'The body must be a JSON object.', 'editorialorbit' ), array( 'status' => 400 ) );
	}

	/**
	 * Schema errors as a REST error.
	 *
	 * @param list<array{path: string, message: string}> $errors Errors.
	 */
	private static function invalid( array $errors ): WP_Error {
		return new WP_Error(
			'eorb_invalid_payload',
			__( 'The request is not valid.', 'editorialorbit' ),
			array(
				'status' => 400,
				'errors' => $errors,
			)
		);
	}
}
