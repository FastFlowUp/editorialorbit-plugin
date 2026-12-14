<?php
/**
 * Users screen: **Reset two-step verification** and the "Two-step: off" filter (EO-AUTH-018, 019).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use WP_User;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

/**
 * The row action asks to confirm, then ends the person's sessions, deletes their key, backup codes
 * and remembered devices, emails them and logs `auth.two_step_reset` (admin-post, nonce). The
 * filter `users.php?eorb_two_step=off` (with `role=`) lists people without two-step ("Show who").
 */
class UsersTwoStep {

	/**
	 * The admin-post action.
	 */
	public const ACTION = 'eorb_two_step_reset';

	/**
	 * Filter query argument.
	 */
	public const FILTER = 'eorb_two_step';

	/**
	 * Two-step rules.
	 *
	 * @var TwoStepManager
	 */
	private TwoStepManager $manager;

	/**
	 * Build it.
	 *
	 * @param TwoStepManager $manager Two-step rules.
	 */
	public function __construct( TwoStepManager $manager ) {
		$this->manager = $manager;
	}

	/**
	 * Hook WordPress.
	 */
	public function register(): void {
		add_filter( 'user_row_actions', array( $this, 'row_actions' ), 20, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'pre_get_users', array( $this, 'filter' ) );
		add_filter( 'views_users', array( $this, 'views' ) );
	}

	/**
	 * `user_row_actions`: **Reset two-step verification** for people who have it on.
	 *
	 * @param mixed $actions Actions.
	 * @param mixed $user    The row's user.
	 * @return mixed
	 */
	public function row_actions( $actions, $user = null ) {
		if ( ! is_array( $actions ) || ! $user instanceof WP_User || ! $this->may_reset( $user->ID ) || ! $this->manager->enabled( $user->ID ) ) {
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
		/* translators: %s: the person's name. */
		$confirm = sprintf( __( 'Reset two-step verification for %s? Their authenticator app, backup codes and remembered devices stop working and they are signed out everywhere.', 'editorialorbit' ), $user->display_name );

		$actions['eorb_two_step_reset'] = sprintf(
			'<a href="%1$s" aria-label="%2$s" onclick="return window.confirm(%3$s);">%4$s</a>',
			esc_url( $url ),
			/* translators: %s: the person's name. */
			esc_attr( sprintf( __( 'Reset two-step verification for %s', 'editorialorbit' ), $user->display_name ) ),
			esc_attr( (string) wp_json_encode( $confirm ) ),
			esc_html__( 'Reset two-step verification', 'editorialorbit' )
		);

		return $actions;
	}

	/**
	 * The admin-post handler.
	 */
	public function handle(): void {
		$user_id = isset( $_GET['user_id'] ) && is_numeric( $_GET['user_id'] ) ? (int) $_GET['user_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked next.
		check_admin_referer( self::ACTION . '_' . $user_id );

		if ( ! $this->may_reset( $user_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), '', array( 'response' => 403 ) );
		}
		$user = get_userdata( $user_id );
		if ( $user instanceof WP_User ) {
			$this->manager->reset( $user, get_current_user_id() );
		}

		wp_safe_redirect( add_query_arg( 'eorb_two_step_reset', 'done', admin_url( 'users.php' ) ) );
		exit;
	}

	/**
	 * The notice after a reset.
	 */
	public function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag from our own redirect.
		if ( ! isset( $_GET['eorb_two_step_reset'] ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'users' !== $screen->id ) {
			return;
		}
		wp_admin_notice(
			esc_html__( 'Two-step verification was reset. They\'ll set it up again the next time they sign in if their role requires it.', 'editorialorbit' ),
			array(
				'type'        => 'success',
				'dismissible' => true,
			)
		);
	}

	/**
	 * `pre_get_users`: `eorb_two_step=off` lists people without two-step.
	 *
	 * @param mixed $query The query.
	 */
	public function filter( $query ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		if ( ! $query instanceof WP_User_Query || ! is_admin() || ! isset( $_GET[ self::FILTER ] ) || 'off' !== $_GET[ self::FILTER ] ) {
			return;
		}
		global $pagenow;
		if ( 'users.php' !== $pagenow ) {
			return;
		}
		$meta   = (array) $query->get( 'meta_query' );
		$meta[] = array(
			'relation' => 'OR',
			array(
				'key'     => TwoStepStore::META,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => TwoStepStore::META,
				'value'   => '"secret"',
				'compare' => 'NOT LIKE',
			),
		);
		$query->set( 'meta_query', $meta );
	}

	/**
	 * `views_users`: the "Two-step: off" view.
	 *
	 * @param mixed $views Views.
	 * @return mixed
	 */
	public function views( $views ) {
		if ( ! is_array( $views ) || ! current_user_can( 'eorb_manage_sign_in' ) || ! $this->manager->active() ) {
			return $views;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$current                    = isset( $_GET[ self::FILTER ] ) && 'off' === $_GET[ self::FILTER ];
		$views['eorb_two_step_off'] = sprintf(
			'<a href="%1$s"%2$s>%3$s</a>',
			esc_url( add_query_arg( self::FILTER, 'off', admin_url( 'users.php' ) ) ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Two-step: off', 'editorialorbit' )
		);

		return $views;
	}

	/**
	 * Whether the current person may reset another's two-step.
	 *
	 * @param int $user_id User ID.
	 */
	private function may_reset( int $user_id ): bool {
		return $user_id > 0 && get_current_user_id() !== $user_id && current_user_can( 'eorb_manage_sign_in' ) && current_user_can( 'edit_user', $user_id );
	}
}
