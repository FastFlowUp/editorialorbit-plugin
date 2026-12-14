<?php
/**
 * Clean admin bar per role (EO-ADM-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use WP_Admin_Bar;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `admin_bar_menu` (999, after every plugin added its items): removes the items the person's roles
 * hide, in wp-admin and on the site. The EditorialOrbit notifications item and the account menu
 * always stay (BrandingSettings::LOCKED_ADMIN_BAR).
 */
final class AdminBarCleaner {

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the cleaner.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the admin bar.
	 */
	public function register(): void {
		add_action( 'admin_bar_menu', array( $this, 'clean' ), 999 );
	}

	/**
	 * `admin_bar_menu`: remove hidden items.
	 *
	 * @param mixed $bar The admin bar.
	 */
	public function clean( $bar ): void {
		if ( ! $bar instanceof WP_Admin_Bar || ! $this->settings->enabled() ) {
			return;
		}

		foreach ( $this->hidden( wp_get_current_user() ) as $id ) {
			$bar->remove_node( $id );
		}
	}

	/**
	 * Items hidden for a user.
	 *
	 * @param WP_User $user The user.
	 * @return list<string>
	 */
	public function hidden( WP_User $user ): array {
		if ( ! $user->exists() ) {
			return array();
		}

		return array_values( array_diff( BrandingSettings::hidden_for( $user, $this->settings->hidden_admin_bar() ), BrandingSettings::LOCKED_ADMIN_BAR ) );
	}
}
