<?php
/**
 * Users › Profile › "EditorialOrbit notifications in the toolbar" (EO-CORE-009, R1002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Core\Admin\OwnScreens;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * One checkbox (on by default): show the bell in the toolbar outside EditorialOrbit. Turned off,
 * the user meta `eorb_toolbar_bell` holds `off` and the bell shows on EditorialOrbit screens only.
 */
final class ToolbarPreference {

	public const META   = 'eorb_toolbar_bell';
	public const OFF    = 'off';
	public const FIELD  = 'eorb_toolbar_bell';
	public const NONCE  = 'eorb_toolbar_bell_nonce';
	public const ACTION = 'eorb_save_toolbar_bell';

	/**
	 * Hook the profile screen.
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ), 15 );
		add_action( 'edit_user_profile', array( $this, 'render' ), 15 );
		add_action( 'personal_options_update', array( $this, 'save' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
	}

	/**
	 * Whether the bell shows on this request for a user.
	 *
	 * @param int $user_id User.
	 */
	public static function shows( int $user_id ): bool {
		return OwnScreens::current() || self::OFF !== get_user_meta( $user_id, self::META, true );
	}

	/**
	 * `show_user_profile` / `edit_user_profile`: print the checkbox.
	 *
	 * @param WP_User $user Profile being edited.
	 */
	public function render( WP_User $user ): void {
		if ( ! AdminBarItem::is_editorial_user( $user ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		wp_nonce_field( self::ACTION, self::NONCE );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'EditorialOrbit in the toolbar', 'editorialorbit' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( self::FIELD ); ?>" value="0" />
					<label for="eo-toolbar-bell">
						<input type="checkbox" id="eo-toolbar-bell" name="<?php echo esc_attr( self::FIELD ); ?>" value="1" <?php checked( self::OFF !== get_user_meta( $user->ID, self::META, true ) ); ?> />
						<?php esc_html_e( 'Show the notifications bell on every page', 'editorialorbit' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'When this is off, the bell shows on EditorialOrbit screens only.', 'editorialorbit' ); ?></p>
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

		if ( ! isset( $_POST[ self::NONCE ], $_POST[ self::FIELD ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE ] ) ), self::ACTION )
			|| ! current_user_can( 'edit_user', $user_id )
		) {
			return;
		}

		if ( '1' === sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD ] ) ) ) {
			delete_user_meta( $user_id, self::META );
			return;
		}

		update_user_meta( $user_id, self::META, self::OFF );
	}
}
