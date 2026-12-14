<?php
/**
 * **Resend invite** in Users (EO-AUTH-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Invite;

use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Adds **Resend invite** to the row of someone who was invited and hasn't signed in yet, for people
 * with `eorb_manage_sign_in` who may edit that user. The link posts through admin-post.php with a
 * nonce (like core's "Send password reset") and comes back with a notice.
 */
final class UsersRowAction {

	/**
	 * The admin-post action.
	 */
	public const ACTION = 'eorb_resend_invite';

	/**
	 * The invite flow.
	 *
	 * @var InviteFlow
	 */
	private InviteFlow $invites;

	/**
	 * Build the row action.
	 *
	 * @param InviteFlow $invites The invite flow.
	 */
	public function __construct( InviteFlow $invites ) {
		$this->invites = $invites;
	}

	/**
	 * Hook Users.
	 */
	public function register(): void {
		add_filter( 'user_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * `user_row_actions`.
	 *
	 * @param mixed $actions Row actions.
	 * @param mixed $user    The row's user.
	 * @return mixed
	 */
	public function row_actions( $actions, $user = null ) {
		if ( ! is_array( $actions ) || ! $user instanceof WP_User || ! $this->may_resend( $user->ID ) || ! InviteFlow::is_pending( $user->ID ) ) {
			return $actions;
		}

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => self::ACTION,
					'user_id' => $user->ID,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $user->ID
		);

		$actions['eorb_resend_invite'] = sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( $url ),
			/* translators: %s: the person's name. */
			esc_attr( sprintf( __( 'Resend the invite to %s', 'editorialorbit' ), $user->display_name ) ),
			esc_html__( 'Resend invite', 'editorialorbit' )
		);

		return $actions;
	}

	/**
	 * `admin_post_eorb_resend_invite`.
	 */
	public function handle(): void {
		$user_id = isset( $_GET['user_id'] ) && is_numeric( $_GET['user_id'] ) ? (int) $_GET['user_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked next.
		check_admin_referer( self::ACTION . '_' . $user_id );

		if ( ! $this->may_resend( $user_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), '', array( 'response' => 403 ) );
		}

		$user   = get_userdata( $user_id );
		$result = $user instanceof WP_User ? $this->invites->resend( $user, get_current_user_id() ) : new WP_Error( 'eorb_not_found' );
		$status = $result instanceof WP_Error ? 'failed' : 'resent';

		wp_safe_redirect( add_query_arg( 'eorb_invite', $status, admin_url( 'users.php' ) ) );
		exit;
	}

	/**
	 * The notice after a resend.
	 */
	public function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag from our own redirect.
		$status = isset( $_GET['eorb_invite'] ) && is_string( $_GET['eorb_invite'] ) ? sanitize_key( wp_unslash( $_GET['eorb_invite'] ) ) : '';
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( '' === $status || null === $screen || 'users' !== $screen->id ) {
			return;
		}

		if ( 'resent' === $status ) {
			wp_admin_notice(
				esc_html__( 'Invite sent again. The earlier link no longer works.', 'editorialorbit' ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		} elseif ( 'failed' === $status ) {
			wp_admin_notice(
				esc_html__( 'That person has already signed in, so there was no invite to send.', 'editorialorbit' ),
				array(
					'type'        => 'error',
					'dismissible' => true,
				)
			);
		}
	}

	/**
	 * Whether the current person may resend this user's invite.
	 *
	 * @param int $user_id User ID.
	 */
	private function may_resend( int $user_id ): bool {
		return $user_id > 0 && current_user_can( 'eorb_manage_sign_in' ) && current_user_can( 'edit_user', $user_id );
	}
}
