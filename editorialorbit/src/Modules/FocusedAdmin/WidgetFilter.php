<?php
/**
 * Dashboard widgets per role (EO-ADM-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `wp_dashboard_setup` (late): for everyone but administrators, keeps only EditorialOrbit's own
 * widgets and the widgets an administrator allowed for one of the person's roles.
 */
final class WidgetFilter {

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the filter.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the dashboard.
	 */
	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'filter' ), PHP_INT_MAX );
	}

	/**
	 * `wp_dashboard_setup`: remove the widgets that aren't allowed.
	 */
	public function filter(): void {
		global $wp_meta_boxes;

		$user = wp_get_current_user();
		if ( ! $this->settings->enabled() || ! $user->exists() || BrandingSettings::is_admin_user( $user ) ) {
			return;
		}

		$allowed = $this->allowed( $user );
		foreach ( array_keys( AdminItemsSnapshot::dashboard_boxes( $wp_meta_boxes ) ) as $id ) {
			if ( ! self::own( $id ) && ! in_array( $id, $allowed, true ) ) {
				foreach ( array( 'normal', 'side', 'column3', 'column4', 'advanced' ) as $context ) {
					remove_meta_box( $id, 'dashboard', $context );
				}
			}
		}
	}

	/**
	 * Widgets allowed for a user.
	 *
	 * @param WP_User $user The user.
	 * @return list<string>
	 */
	public function allowed( WP_User $user ): array {
		return BrandingSettings::allowed_for( $user, $this->settings->allowed_widgets() );
	}

	/**
	 * Whether a widget is EditorialOrbit's own (always kept).
	 *
	 * @param string $id Widget ID.
	 */
	public static function own( string $id ): bool {
		return 1 === preg_match( '/^(eorb|eo-|eo_|editorialorbit)/', $id );
	}
}
