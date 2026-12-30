<?php
/**
 * The site's own pairing routes when this plugin is the destination (rest-api.md §13, M2-T46, M2-T54).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Destination;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Connector;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Pairing\MainSiteSwitch;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Version;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The Connector plugin's routes, served by the bundled connector-core (R312, R334), with
 * `eorb_manage_integrations` instead of `manage_options` (TC-HUB-001i, TC-HUB-020o). Also
 * `GET /pairing/inspect?code=` → who a code is from and who can be the acts-as user, so the
 * connect link names the main site before anything pairs (TC-HUB-001b). Below, the Connector's
 * own description:
 *
\1:
 * - `GET /pairing` → `{paired, master: {name, url, paired_at, acts_as_user}, protocol_version,
 *   last_contact_at, failed_webhooks, outdated, share_author_emails}`
 * - `POST /pairing` `{code, acts_as_user_id}` → `{paired: true, repaired, master}`;
 *   `400 eorb_pairing_expired|eorb_pairing_used|eorb_pairing_invalid|eorb_acts_as_invalid`,
 *   `502 eorb_master_unreachable|eorb_pairing_refused`
 * - `PATCH /pairing` `{acts_as_user_id?, share_author_emails?, accept_staging_master?}` → the `GET` shape
 * - `GET|POST /pairing/switch` `{decision: switch|keep|approve_move|not_now}` (EO-HUB-020): a code
 *   from another main site answers `POST /pairing` with `{paired: false, switch_pending: true, new}`
 * - `DELETE /pairing` → `{revoked: true, master_notified}`; `404` when not paired
 * The failed-webhook routes are connector-core's (`/pairing/webhooks/…`).
 */
final class DestinationPairingController {

	public const NAMESPACE = 'editorialorbit/v1';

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
			self::NAMESPACE,
			'/pairing',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'pair' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'code'            => array(
							'type'          => 'string',
							'eorb_required' => true,
							'maxLength'     => 4096,
						),
						'acts_as_user_id' => array(
							'type'          => 'integer',
							'eorb_required' => true,
							'minimum'       => 1,
						),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'acts_as_user_id'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'share_author_emails'   => array( 'type' => 'boolean' ),
						'accept_staging_master' => array( 'type' => 'boolean' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'revoke' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		$this->register_switch_routes();

		register_rest_route(
			self::NAMESPACE,
			'/pairing/inspect',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'inspect' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'code' => array(
						'type'          => 'string',
						'eorb_required' => true,
						'maxLength'     => 4096,
					),
				),
			)
		);
	}

	/**
	 * `GET|POST /pairing/switch` (EO-HUB-020, SCR-HUB-08): the pending switch or move, and the
	 * site admin's decision.
	 */
	public function register_switch_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/pairing/switch',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'switch_view' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'switch_decide' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'decision' => array(
							'type'          => 'string',
							'eorb_required' => true,
							'enum'          => MainSiteSwitch::DECISIONS,
						),
					),
				),
			)
		);
	}

	/**
	 * `GET /pairing/switch`.
	 */
	public function switch_view(): WP_REST_Response {
		return new WP_REST_Response( $this->connector->pairing->switches()->view() );
	}

	/**
	 * `POST /pairing/switch`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function switch_decide( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$pairing = $this->connector->pairing;
		$result  = $pairing->switches()->decide(
			(string) $request['decision'],
			static fn( string $code, int $acts_as ) => $pairing->pair_switching( $code, $acts_as )
		);

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * People who manage integrations.
	 */
	public function can_manage(): bool {
		return current_user_can( 'eorb_manage_integrations' );
	}

	/**
	 * `GET /pairing/inspect`: the main site a code is from, and who can be the acts-as user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function inspect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->connector->pairing->inspect( (string) $request['code'] );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result + array( 'users' => $this->connector->pairing->eligible_users() ) );
	}

	/**
	 * `GET /pairing`.
	 */
	public function get(): WP_REST_Response {
		return new WP_REST_Response( $this->state() );
	}

	/**
	 * `POST /pairing`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function pair( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->connector->pairing->pair( (string) $request['code'], (int) $request['acts_as_user_id'] );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * `PATCH /pairing`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$changes = array();
		if ( null !== $request->get_param( 'acts_as_user_id' ) ) {
			$changes['acts_as_user_id'] = (int) $request->get_param( 'acts_as_user_id' );
		}
		if ( null !== $request->get_param( 'share_author_emails' ) ) {
			$changes['share_author_emails'] = (bool) $request->get_param( 'share_author_emails' );
		}
		if ( null !== $request->get_param( 'accept_staging_master' ) ) {
			$changes['accept_staging_master'] = (bool) $request->get_param( 'accept_staging_master' );
		}

		$result = $this->connector->pairing->update( $changes );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $this->state() );
	}

	/**
	 * `DELETE /pairing`.
	 */
	public function revoke(): WP_REST_Response|WP_Error {
		$result = $this->connector->pairing->revoke();

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * The `GET` shape.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$settings = $this->connector->settings;
		$pairing  = $settings->pairing();
		$paired   = null !== $pairing && $settings->is_paired();

		return array(
			'paired'                => $paired,
			'master'                => $paired ? $this->connector->pairing->master_summary() : null,
			'protocol_version'      => $paired ? (int) ( $pairing['protocol_version'] ?? Version::PROTOCOL_MAX ) : null,
			'last_contact_at'       => $paired && is_string( $pairing['last_contact_at'] ?? null ) ? $pairing['last_contact_at'] : null,
			'failed_webhooks'       => count( $this->connector->events->failed() ),
			'outdated'              => $paired && $this->connector->health->is_outdated(),
			'share_author_emails'   => $settings->share_author_emails(),
			'accept_staging_master' => $settings->accept_staging_master(),
			'switch_pending'        => null !== $this->connector->pairing->switches()->pending(),
			'users'                 => $this->connector->pairing->eligible_users(),
		);
	}
}
