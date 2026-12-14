<?php
/**
 * `/agents`, `/agents/{id}`, `/agents/{id}/calls`, `/agents/abilities`, `/agents/app-password`
 * (rest-api.md §13c; EO-AGT-001, 002, 007, 008, 009, 012).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Agents\Abilities\AbilityRegistry;
use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use EditorialOrbit\Modules\Agents\Auth\AgentAuthenticator;
use EditorialOrbit\Modules\Agents\CallLog;
use EditorialOrbit\Modules\Agents\Mcp\McpServer;
use EditorialOrbit\Modules\Agents\OAuth\ClientRepository;
use EditorialOrbit\Modules\Agents\OAuth\Metadata;
use EditorialOrbit\Modules\Agents\OAuth\TokenRepository;
use EditorialOrbit\Support\Dates;
use WP_Application_Passwords;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Admin routes: cookie and nonce, and they keep working while agent access is off so an
 * administrator can turn it back on. People with `eorb_use_agents` see and disconnect their own.
 */
final class AgentsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param ClientRepository    $clients  Connections.
	 * @param TokenRepository     $tokens   Tokens.
	 * @param CallLog             $calls    Call log.
	 * @param AbilityRegistry     $registry Abilities.
	 * @param AgentsSettings      $settings Settings.
	 * @param ActivityLogger|null $activity Activity log.
	 * @param Notifier|null       $notifier Notifications.
	 */
	public function __construct( private ClientRepository $clients, private TokenRepository $tokens, private CallLog $calls, private AbilityRegistry $registry, private AgentsSettings $settings, private ?ActivityLogger $activity = null, private ?Notifier $notifier = null ) {
		parent::__construct();
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$id = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		register_rest_route(
			self::NAMESPACE,
			'/agents',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_agents' ),
				'permission_callback' => array( $this, 'can_list' ),
				'args'                => array(
					'user_id' => array( 'type' => 'integer' ),
					'status'  => array(
						'type' => 'string',
						'enum' => array( 'active', 'paused', 'expired', 'revoked' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/agents/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'disconnect' ),
				'permission_callback' => array( $this, 'can_manage_one' ),
				'args'                => $id,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/agents/(?P<id>\d+)/calls',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'calls' ),
				'permission_callback' => array( $this, 'can_manage_one' ),
				'args'                => $id + array(
					'limit' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 50,
						'default' => 50,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/agents/abilities',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'abilities' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_integrations' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/agents/app-password',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'app_password' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_use_agents' ),
				'args'                => array(
					'name' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 60,
						'required'  => true,
					),
				),
			)
		);
	}

	/**
	 * Admins see everyone's; people who can use agents see their own.
	 *
	 * @return true|WP_Error
	 */
	public function can_list() {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		return current_user_can( 'eorb_manage_integrations' ) || current_user_can( 'eorb_use_agents' ) ? true : $this->forbidden();
	}

	/**
	 * An admin, or the person the agent works for.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_manage_one( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}
		$client = $this->clients->find( (int) $request['id'] );
		if ( null === $client || 0 === $client->user_id ) {
			return $this->not_found();
		}
		if ( current_user_can( 'eorb_manage_integrations' ) || get_current_user_id() === $client->user_id ) {
			return true;
		}

		return $this->not_found();
	}

	/**
	 * `GET /agents`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function list_agents( WP_REST_Request $request ): WP_REST_Response {
		$admin   = current_user_can( 'eorb_manage_integrations' );
		$user_id = $admin ? ( null === $request['user_id'] ? null : (int) $request['user_id'] ) : get_current_user_id();
		$list    = $this->clients->connections( $user_id, null === $request['status'] ? null : (string) $request['status'] );
		$counts  = $this->calls->counts_7d( array_map( static fn( AgentClient $c ): int => $c->id, $list ) );

		return rest_ensure_response( array_map( fn( AgentClient $c ): array => $this->shape( $c, $counts[ $c->id ] ?? 0 ), $list ) );
	}

	/**
	 * One connection's shape.
	 *
	 * @param AgentClient $client Connection.
	 * @param int         $calls  Calls in 7 days.
	 * @return array<string, mixed>
	 */
	public function shape( AgentClient $client, int $calls ): array {
		$user      = get_userdata( $client->user_id );
		$site_on   = array_keys( array_filter( $this->settings->abilities() ) );
		$abilities = null === $client->abilities ? null : array_values( array_intersect( $client->abilities, $site_on ) );

		return array(
			'id'           => $client->id,
			'name'         => $client->name,
			'auth_type'    => $client->auth_type,
			'user'         => array(
				'id'   => $client->user_id,
				'name' => $user instanceof WP_User ? $user->display_name : __( 'Deleted user', 'editorialorbit' ),
			),
			'abilities'    => null !== $abilities && count( $abilities ) < count( $site_on ) ? $abilities : null,
			'status'       => $client->status,
			'created_at'   => Dates::to_iso( $client->created_at ),
			'last_used_at' => Dates::to_iso( $client->last_used_at ),
			'calls_7d'     => $calls,
		);
	}

	/**
	 * `DELETE /agents/{id}`: Disconnect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function disconnect( WP_REST_Request $request ): WP_REST_Response {
		$client = $this->clients->find( (int) $request['id'] );
		if ( null !== $client ) {
			$this->revoke( $client );
		}

		return rest_ensure_response( array( 'disconnected' => true ) );
	}

	/**
	 * Remove a connection's way in and mark it revoked (also used by the profile).
	 *
	 * @param AgentClient $client Connection.
	 */
	public function revoke( AgentClient $client ): void {
		$this->tokens->delete_for_client( $client->id );
		if ( null !== $client->app_password_uuid && class_exists( WP_Application_Passwords::class ) ) {
			WP_Application_Passwords::delete_application_password( $client->user_id, $client->app_password_uuid );
		}
		$this->clients->update(
			$client->id,
			array(
				'status'     => AgentClient::STATUS_REVOKED,
				'revoked_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->activity?->log(
			'agent.disconnected',
			'agent',
			$client->id,
			array(
				'meta' => array(
					'agent_client_id' => $client->id,
					'agent_name'      => $client->name,
					'user_id'         => $client->user_id,
				),
			)
		);
		$this->notifier?->notify(
			'agent_disconnected',
			array( $client->user_id ),
			array(
				'object_type' => 'agent',
				'object_id'   => $client->id,
				'link'        => 'profile.php#eorb-agents',
				'vars'        => array(
					'agent' => $client->name,
					'site'  => (string) get_bloginfo( 'name' ),
				),
			)
		);
	}

	/**
	 * `GET /agents/{id}/calls`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function calls( WP_REST_Request $request ): WP_REST_Response {
		$out = array();
		foreach ( $this->calls->recent( (int) $request['id'], (int) ( $request['limit'] ?? 50 ) ) as $row ) {
			$item = array(
				'at'          => Dates::to_iso( $row['at'] ),
				'ability'     => $row['ability'],
				'channel'     => $row['channel'],
				'result'      => $row['result'],
				'error_code'  => $row['error_code'],
				'duration_ms' => $row['duration_ms'],
			);
			if ( null !== $row['task_id'] ) {
				$item['task'] = array(
					'id'  => $row['task_id'],
					'ref' => 'TSK-' . $row['task_id'],
				);
			}
			$out[] = $item;
		}

		return rest_ensure_response( $out );
	}

	/**
	 * `GET /agents/abilities`, with the Connection details the Agents page shows (R512).
	 */
	public function abilities(): WP_REST_Response {
		$switches = $this->settings->abilities();
		$list     = array();
		foreach ( $this->registry->all() as $ability ) {
			$list[] = array(
				'name'          => $ability->name(),
				'tool'          => $ability->tool(),
				'label'         => $ability->title(),
				'description'   => $ability->description(),
				'kind'          => $ability->kind(),
				'enabled'       => ! empty( $switches[ $ability->name() ] ),
				'default'       => AgentsSettings::ABILITY_DEFAULTS[ $ability->name() ] ?? false,
				'input_schema'  => $ability->input_schema(),
				'output_schema' => $ability->output_schema(),
			);
		}
		$rows = array();
		foreach ( AgentsSettings::rows() as $key => [ $label, $sentence, $names ] ) {
			$rows[] = array(
				'key'       => $key,
				'label'     => $label,
				'sentence'  => $sentence,
				'abilities' => $names,
				'confirm'   => array() !== array_intersect( $names, AgentsSettings::CONFIRMED ),
			);
		}

		return rest_ensure_response(
			array(
				'wp_abilities_api'        => function_exists( 'wp_register_ability' ),
				'abilities'               => $list,
				'rows'                    => $rows,
				'mcp_url'                 => Metadata::mcp_url(),
				'protocol'                => McpServer::supported(),
				'secure'                  => AgentAuthenticator::site_is_secure(),
				'off'                     => $this->settings->is_off(),
				'off_by_constant'         => $this->settings->disabled_by_constant(),
				'connections'             => count( $this->clients->connections() ),
				'app_passwords_available' => function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available(),
			)
		);
	}

	/**
	 * `POST /agents/app-password`: an application password "Agent: {name}", shown once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function app_password( WP_REST_Request $request ) {
		if ( ! AgentAuthenticator::site_is_secure() ) {
			return $this->error( 'eorb_agents_https_required', __( 'Agents need a secure (https) address to connect.', 'editorialorbit' ), 403 );
		}
		$user = wp_get_current_user();
		if ( ! $this->settings->auth()['app_passwords'] || ! class_exists( WP_Application_Passwords::class ) || ! wp_is_application_passwords_available_for_user( $user ) ) {
			return $this->error( 'eorb_app_passwords_off', __( 'App passwords can\'t be used on this site. Connect with OAuth instead.', 'editorialorbit' ), 409 );
		}
		$name    = trim( sanitize_text_field( (string) $request['name'] ) );
		$created = WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => 'Agent: ' . $name,
				'app_id' => AgentAuthenticator::APP_ID,
			)
		);
		if ( is_wp_error( $created ) ) {
			return $this->error( 'eorb_app_password_failed', $created->get_error_message(), 409 );
		}
		[ $password, $item ] = $created;

		$id = $this->clients->insert(
			array(
				'user_id'           => $user->ID,
				'name'              => $name,
				'auth_type'         => AgentClient::AUTH_APP_PASSWORD,
				'app_password_uuid' => (string) $item['uuid'],
			)
		);
		$this->activity?->log(
			'agent.connected',
			'agent',
			$id,
			array(
				'meta' => array(
					'agent_client_id' => $id,
					'agent_name'      => $name,
					'auth_type'       => AgentClient::AUTH_APP_PASSWORD,
				),
			)
		);
		$client = $this->clients->find( $id );
		if ( null !== $client ) {
			/** This action is documented in src/Modules/Agents/OAuth/AuthorizationServer.php */
			do_action( 'eorb_agent_connected', $client, $user );
		}
		$this->notifier?->notify(
			'agent_connected',
			$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
			array(
				'object_type' => 'agent',
				'object_id'   => $id,
				'capability'  => 'eorb_manage_integrations',
				'link'        => 'admin.php?page=eorb-settings&tab=agents',
				'vars'        => array(
					'agent'   => $name,
					'person'  => $user->display_name,
					/* translators: 1: person, 2: agent. */
					'details' => sprintf( __( '%1$s connected %2$s with an app password.', 'editorialorbit' ), $user->display_name, $name ),
				),
			)
		);

		$response = rest_ensure_response(
			array(
				'agent_id'   => $id,
				'user_login' => $user->user_login,
				'password'   => WP_Application_Passwords::chunk_password( $password ),
				'mcp_url'    => Metadata::mcp_url(),
			)
		);
		$response->set_status( 201 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
