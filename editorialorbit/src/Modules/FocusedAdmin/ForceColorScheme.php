<?php
/**
 * Force the EditorialOrbit colour scheme for chosen roles (EO-ADM-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use EditorialOrbit\Core\Admin\ColorScheme;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The scheme itself and its default live in Core (`Core/Admin/ColorScheme`, EO-CORE-014, R29). For the
 * roles in `color_scheme_roles` this makes it the only choice: the stored choice is read as the
 * EditorialOrbit scheme, and Profile shows "Set by your administrator" instead of the picker.
 */
final class ForceColorScheme {

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the rule.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the scheme and the Profile picker.
	 */
	public function register(): void {
		add_filter( 'get_user_option_admin_color', array( $this, 'force' ), 20, 3 );
		add_action( 'admin_color_scheme_picker', array( $this, 'picker' ), 1 );
	}

	/**
	 * `get_user_option_admin_color`.
	 *
	 * @param mixed $result Stored value.
	 * @param mixed $option Option name.
	 * @param mixed $user   The user.
	 * @return mixed
	 */
	public function force( $result, $option = 'admin_color', $user = null ) {
		return $user instanceof WP_User && $this->applies_to( $user ) ? ColorScheme::SLUG : $result;
	}

	/**
	 * `admin_color_scheme_picker` (1): a note instead of WordPress's picker for forced users.
	 *
	 * @param mixed $user_id The profile's user.
	 */
	public function picker( $user_id = 0 ): void {
		$user = is_numeric( $user_id ) ? get_userdata( (int) $user_id ) : false;
		if ( ! $user instanceof WP_User || ! $this->applies_to( $user ) ) {
			return;
		}

		remove_action( 'admin_color_scheme_picker', 'admin_color_scheme_picker' );
		printf(
			'<p class="description eo-color-scheme-forced"><strong>%1$s</strong> %2$s</p>',
			esc_html__( 'EditorialOrbit', 'editorialorbit' ),
			esc_html__( 'Set by your administrator.', 'editorialorbit' )
		);
	}

	/**
	 * Whether the scheme is forced for a user.
	 *
	 * @param WP_User $user The user.
	 */
	public function applies_to( WP_User $user ): bool {
		if ( ! $this->settings->enabled() ) {
			return false;
		}

		return array() !== array_intersect( (array) $user->roles, $this->settings->color_scheme_roles() );
	}
}
