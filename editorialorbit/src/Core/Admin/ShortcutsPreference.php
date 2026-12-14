<?php
/**
 * Users › Profile › "EditorialOrbit keyboard shortcuts" (EO-CORE-006, M1-T64, WCAG 2.1.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

use EditorialOrbit\Core\Notifications\AdminBarItem;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * One checkbox, "Use single-key shortcuts" (on by default). Turned off, the user meta
 * `eorb_shortcuts` holds `off`; screens read it as `boot.user.shortcuts` (and the admin
 * bar's "+ New" as `shortcuts` in its data) and then ignore every single-character key
 * (`N`, `1`–`4`, `F`, `/`) and hide their key caps. Shortcuts with Ctrl, ⌘ or Alt, and keys
 * that act only on the focused control (arrows, `T` and `M` in a calendar grid), stay:
 * WCAG 2.1.4 covers neither. Stored per person, not per site (it is how they type).
 */
final class ShortcutsPreference {

	public const META   = 'eorb_shortcuts';
	public const OFF    = 'off';
	public const FIELD  = 'eorb_shortcuts';
	public const NONCE  = 'eorb_shortcuts_nonce';
	public const ACTION = 'eorb_save_shortcuts';

	/**
	 * Hook the profile screen.
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ), 20 );
		add_action( 'edit_user_profile', array( $this, 'render' ), 20 );
		add_action( 'personal_options_update', array( $this, 'save' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
	}

	/**
	 * Whether the user's single-key shortcuts are on (the default).
	 *
	 * @param int $user_id User.
	 */
	public static function enabled( int $user_id ): bool {
		return $user_id <= 0 || self::OFF !== get_user_meta( $user_id, self::META, true );
	}

	/**
	 * Turn the user's single-key shortcuts on or off.
	 *
	 * @param int  $user_id User.
	 * @param bool $on      On.
	 */
	public static function set( int $user_id, bool $on ): void {
		if ( $on ) {
			delete_user_meta( $user_id, self::META );
			return;
		}

		update_user_meta( $user_id, self::META, self::OFF );
	}

	/**
	 * `show_user_profile` / `edit_user_profile`: print the section.
	 *
	 * @param WP_User $user Profile being edited.
	 */
	public function render( WP_User $user ): void {
		if ( ! AdminBarItem::is_editorial_user( $user ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		?>
		<h2 id="eo-shortcuts"><?php esc_html_e( 'EditorialOrbit keyboard shortcuts', 'editorialorbit' ); ?></h2>
		<?php wp_nonce_field( self::ACTION, self::NONCE ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Single-key shortcuts', 'editorialorbit' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( self::FIELD ); ?>" value="0" />
					<label for="eo-shortcuts-on">
						<input type="checkbox" id="eo-shortcuts-on" name="<?php echo esc_attr( self::FIELD ); ?>" value="1" <?php checked( self::enabled( (int) $user->ID ) ); ?> />
						<?php esc_html_e( 'Use single-key shortcuts', 'editorialorbit' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'For example N for New, 1 to 4 to switch Plan views, F for Filters and / for Search. They never work while you type in a field. Turn them off if they get in the way of your keyboard or speech tools.', 'editorialorbit' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * `personal_options_update` / `edit_user_profile_update`: save the checkbox.
	 *
	 * @param int|string $user_id Profile being saved.
	 */
	public function save( $user_id ): void {
		$user_id = (int) $user_id;

		if ( ! isset( $_POST[ self::NONCE ], $_POST[ self::FIELD ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE ] ) ), self::ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		$posted = sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD ] ) );
		self::set( $user_id, '1' === $posted );
	}
}
