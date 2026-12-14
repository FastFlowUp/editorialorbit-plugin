<?php
/**
 * Hide menus per role (EO-ADM-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `admin_menu` (late): removes the top-level menus the person's roles hide with
 * `remove_menu_page()`. Hiding is only cosmetic: a hidden page's address still opens or refuses
 * exactly as WordPress's capability checks decide (business rule 2, TC-ADM-002d/e).
 */
final class MenuHider {

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the hider.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the admin menu.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'hide' ), PHP_INT_MAX );
	}

	/**
	 * `admin_menu`: remove the hidden menus.
	 */
	public function hide(): void {
		if ( ! $this->settings->enabled() ) {
			return;
		}

		foreach ( $this->hidden( wp_get_current_user() ) as $slug ) {
			remove_menu_page( $slug );
		}
	}

	/**
	 * The menus hidden for a user.
	 *
	 * @param WP_User $user The user.
	 * @return list<string>
	 */
	public function hidden( WP_User $user ): array {
		if ( ! $user->exists() ) {
			return array();
		}

		$slugs = BrandingSettings::hidden_for( $user, $this->settings->hidden_menus() );

		/**
		 * Filters the top-level menus hidden for a user (EO-ADM-002). Administrators are never trimmed.
		 *
		 * @param string[] $slugs Menu slugs.
		 * @param WP_User  $user  The user.
		 */
		$filtered = apply_filters( 'eorb_focused_admin_hidden_menus', $slugs, $user );

		if ( BrandingSettings::is_admin_user( $user ) || ! is_array( $filtered ) ) {
			return array();
		}

		return array_values( array_filter( $filtered, 'is_string' ) );
	}
}
