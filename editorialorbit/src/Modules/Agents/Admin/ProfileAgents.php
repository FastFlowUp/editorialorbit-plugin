<?php
/**
 * Profile › "EditorialOrbit agents": people's own connected agents (EO-AGT-012, SCR-AGT-01).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Admin;

use Closure;
use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Modules\Agents\OAuth\ClientRepository;
use EditorialOrbit\Modules\Agents\Rest\AgentsController;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Shown on the person's own profile (and to administrators editing them) when they can use
 * agents or have connections. Disconnect is a nonce-checked `admin-post.php` form.
 */
final class ProfileAgents {

	public const ACTION = 'eorb_agent_disconnect';

	/**
	 * Build the section.
	 *
	 * @param ClientRepository $clients    Connections.
	 * @param Closure          $controller Disconnect (shared with the REST route).
	 */
	public function __construct( private ClientRepository $clients, private Closure $controller ) {
	}

	/**
	 * The section.
	 *
	 * @param mixed $user Profile being shown.
	 */
	public function render( $user ): void {
		if ( ! $user instanceof WP_User || ( get_current_user_id() !== $user->ID && ! current_user_can( 'eorb_manage_integrations' ) ) ) {
			return;
		}
		$list = array_filter( $this->clients->connections( $user->ID ), static fn( AgentClient $c ): bool => AgentClient::STATUS_REVOKED !== $c->status );
		if ( array() === $list && ! user_can( $user, 'eorb_use_agents' ) ) {
			return;
		}

		echo '<h2 id="eorb-agents">' . esc_html__( 'EditorialOrbit agents', 'editorialorbit' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'AI assistants connected to work as you. They can never do more than you can.', 'editorialorbit' ) . '</p>';
		if ( array() === $list ) {
			echo '<p>' . esc_html__( 'No agents yet. Copy the connection details into Claude, ChatGPT or another MCP app to connect one.', 'editorialorbit' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__( 'Agent', 'editorialorbit' ) . '</th><th>' . esc_html__( 'Connected', 'editorialorbit' ) . '</th><th>' . esc_html__( 'Last used', 'editorialorbit' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'editorialorbit' ) . '</span></th></tr></thead><tbody>';
		foreach ( $list as $client ) {
			$how    = AgentClient::AUTH_OAUTH === $client->auth_type ? __( 'OAuth', 'editorialorbit' ) : __( 'App password', 'editorialorbit' );
			$status = array(
				AgentClient::STATUS_PAUSED  => __( 'Paused: this person can\'t use agents', 'editorialorbit' ),
				AgentClient::STATUS_EXPIRED => __( 'Expired: reconnect to use', 'editorialorbit' ),
			)[ $client->status ] ?? '';
			$url    = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&id=' . $client->id ), self::ACTION . '_' . $client->id );
			printf(
				'<tr><td><strong>%1$s</strong> <span class="description">(%2$s)</span>%3$s</td><td>%4$s</td><td>%5$s</td><td><a class="button button-small" href="%6$s" onclick="return confirm(%7$s)">%8$s</a></td></tr>',
				esc_html( $client->name ),
				esc_html( $how ),
				'' === $status ? '' : '<br /><span class="description">' . esc_html( $status ) . '</span>',
				esc_html( (string) mysql2date( (string) get_option( 'date_format' ), get_date_from_gmt( $client->created_at ) ) ),
				esc_html( null === $client->last_used_at ? __( 'Never', 'editorialorbit' ) : (string) mysql2date( (string) get_option( 'date_format' ), get_date_from_gmt( $client->last_used_at ) ) ),
				esc_url( $url ),
				esc_attr( (string) wp_json_encode( sprintf( /* translators: %s: agent name. */ __( 'Disconnect %s? It stops working at once.', 'editorialorbit' ), $client->name ) ) ),
				esc_html__( 'Disconnect', 'editorialorbit' )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * `admin_post_eorb_agent_disconnect`.
	 */
	public function disconnect(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked next.
		check_admin_referer( self::ACTION . '_' . $id );
		$client = $this->clients->find( $id );
		if ( null === $client || ( get_current_user_id() !== $client->user_id && ! current_user_can( 'eorb_manage_integrations' ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}
		( $this->controller )()->revoke( $client );
		wp_safe_redirect( get_current_user_id() === $client->user_id ? admin_url( 'profile.php#eorb-agents' ) : admin_url( 'user-edit.php?user_id=' . $client->user_id . '#eorb-agents' ) );
		exit;
	}
}
