<?php
/**
 * The bell in the admin bar with the unread count (EO-CORE-009, R40c).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Support\Url;
use WP_Admin_Bar;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Node `eo-notifications` on `admin_bar_menu` (priority 80). Without JavaScript it is a plain
 * link with the count; the drawer script (`assets/src/notifications/`) mounts into
 * `#eo-notifications-drawer` and opens the drawer instead. There is no Notifications page:
 * the link goes to Home with `notifications=open` (or the profile section for people without
 * Plan access). Each person can keep it to EditorialOrbit screens (ToolbarPreference).
 */
class AdminBarItem {

	public const NODE_ID  = 'eo-notifications';
	public const MOUNT_ID = 'eo-notifications-drawer';

	/**
	 * A 20px outline bell in the bar's own ink (`currentColor`), crisp at any density and
	 * sized without CSS, so the front-end admin bar draws it too (R881; replaces the
	 * Dashicons glyph).
	 */
	public const ICON = '<svg class="eo-bell__svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>';

	/**
	 * Storage.
	 *
	 * @var NotificationRepository
	 */
	private NotificationRepository $repository;

	/**
	 * Build the item.
	 *
	 * @param NotificationRepository $repository Storage.
	 */
	public function __construct( NotificationRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Whether the user has any EditorialOrbit capability (capabilities.md §4).
	 *
	 * @param WP_User $user User.
	 */
	public static function is_editorial_user( WP_User $user ): bool {
		if ( 0 === (int) $user->ID ) {
			return false;
		}
		foreach ( $user->allcaps as $cap => $granted ) {
			if ( $granted && is_string( $cap ) && 0 === strpos( $cap, 'eorb_' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `admin_bar_menu`: add the bell.
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 */
	public function add_node( WP_Admin_Bar $admin_bar ): void {
		$user = wp_get_current_user();
		if ( ! self::is_editorial_user( $user ) || ! ToolbarPreference::shows( (int) $user->ID ) ) {
			return;
		}

		$unread = $this->repository->unread_count( (int) $user->ID );
		$label  = 0 === $unread
			? __( 'Notifications', 'editorialorbit' )
			/* translators: %s: number of unread notifications. */
			: sprintf( _n( 'Notifications, %s unread', 'Notifications, %s unread', $unread, 'editorialorbit' ), number_format_i18n( $unread ) );

		$title = '<span class="eo-bell" aria-hidden="true">' . self::ICON . '</span>'
			. '<span class="screen-reader-text">' . esc_html( $label ) . '</span>'
			. ( $unread > 0
				? '<span class="eo-notifications-count" aria-hidden="true" data-unread="' . esc_attr( (string) $unread ) . '">' . esc_html( number_format_i18n( min( $unread, 99 ) ) . ( $unread > 99 ? '+' : '' ) ) . '</span>'
				: '' );

		$admin_bar->add_node(
			array(
				'id'     => self::NODE_ID,
				'parent' => 'top-secondary',
				'title'  => $title,
				'href'   => self::fallback_url( $user ),
				'meta'   => array(
					'class' => 'eo-notifications' . ( $unread > 0 ? ' eo-has-unread' : '' ),
					'title' => $label,
					'html'  => '<div id="' . esc_attr( self::MOUNT_ID ) . '" data-unread="' . esc_attr( (string) $unread ) . '" data-rest-path="/editorialorbit/v1/notifications"></div>',
				),
			)
		);
	}

	/**
	 * Where the bell goes without JavaScript.
	 *
	 * @param WP_User $user User.
	 */
	public static function fallback_url( WP_User $user ): string {
		if ( user_can( $user, 'eorb_view_plan' ) ) {
			return Url::admin( 'eorb-home', array( 'notifications' => 'open' ) );
		}

		return admin_url( 'profile.php#eo-notifications' );
	}
}
