<?php
/**
 * Users › Profile › "EditorialOrbit notifications" (EO-CORE-010, M1-T15).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Core\Rest\UserPreferences;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * A server-rendered table of the user events with In-app and Email checkboxes, saved through
 * UserPreferences (the same logic as `PATCH /me/preferences`). Only changed rows are stored,
 * so untouched events keep following the site defaults. Shown to users with any
 * EditorialOrbit capability; anchor `#eo-notifications` (email footer link).
 */
class ProfileSection {

	public const FIELD  = 'eorb_notification_prefs';
	public const NONCE  = 'eorb_notification_prefs_nonce';
	public const ACTION = 'eorb_save_notification_prefs';

	/**
	 * Preference storage.
	 *
	 * @var UserPreferences
	 */
	private UserPreferences $preferences;

	/**
	 * Build the section.
	 *
	 * @param UserPreferences $preferences Preference storage.
	 */
	public function __construct( UserPreferences $preferences ) {
		$this->preferences = $preferences;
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

		$prefs  = $this->preferences->notifications( (int) $user->ID );
		$types  = EventTypes::all();
		$locked = EventTypes::email_locked_events();
		?>
		<h2 id="eo-notifications"><?php esc_html_e( 'EditorialOrbit notifications', 'editorialorbit' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Choose how you hear about your tasks. You always see them under the bell in the admin bar unless you turn In-app off.', 'editorialorbit' ); ?></p>
		<?php wp_nonce_field( self::ACTION, self::NONCE ); ?>
		<input type="hidden" name="<?php echo esc_attr( self::FIELD ); ?>[_present]" value="1" />
		<table class="form-table eo-notification-prefs" role="presentation">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'When', 'editorialorbit' ); ?></th>
					<td><strong><?php esc_html_e( 'In-app', 'editorialorbit' ); ?></strong></td>
					<td><strong><?php esc_html_e( 'Email', 'editorialorbit' ); ?></strong></td>
				</tr>
			</thead>
			<tbody>
			<?php
			foreach ( $prefs as $event => $toggle ) :
				$label     = $types[ $event ]['label'] ?? $event;
				$is_locked = in_array( $event, $locked, true );
				$name      = self::FIELD . '[' . $event . ']';
				?>
				<tr>
					<th scope="row"><?php echo esc_html( $label ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name . '[in_app]' ); ?>" value="1" <?php checked( $toggle['in_app'] ); ?> />
							<span class="screen-reader-text">
								<?php
								/* translators: %s: notification setting label. */
								echo esc_html( sprintf( __( 'In-app: %s', 'editorialorbit' ), $label ) );
								?>
							</span>
						</label>
					</td>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name . '[email]' ); ?>" value="1" <?php checked( $toggle['email'] || $is_locked ); ?> <?php disabled( $is_locked ); ?> />
							<span class="screen-reader-text">
								<?php
								/* translators: %s: notification setting label. */
								echo esc_html( sprintf( __( 'Email: %s', 'editorialorbit' ), $label ) );
								?>
							</span>
							<?php if ( $is_locked ) : ?>
								<span class="description"><?php esc_html_e( 'Always sent', 'editorialorbit' ); ?></span>
							<?php endif; ?>
						</label>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * `personal_options_update` / `edit_user_profile_update`: save the changed rows.
	 *
	 * @param int|string $user_id Profile being saved.
	 */
	public function save( $user_id ): void {
		$user_id = (int) $user_id;

		if ( ! isset( $_POST[ self::NONCE ], $_POST[ self::FIELD ] ) || ! is_array( $_POST[ self::FIELD ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE ] ) ), self::ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		$posted  = map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by map_deep.
		$changes = $this->changes( $user_id, is_array( $posted ) ? $posted : array() );

		if ( array() !== $changes ) {
			$this->preferences->update( $user_id, $changes, null );
		}
	}

	/**
	 * The rows whose posted checkboxes differ from the effective preferences.
	 *
	 * @param int          $user_id User ID.
	 * @param array<mixed> $posted  Posted `eorb_notification_prefs`.
	 * @return array<string, array{in_app?: bool, email?: bool}>
	 */
	public function changes( int $user_id, array $posted ): array {
		$changes = array();
		$locked  = EventTypes::email_locked_events();

		foreach ( $this->preferences->notifications( $user_id ) as $event => $current ) {
			$row = isset( $posted[ $event ] ) && is_array( $posted[ $event ] ) ? $posted[ $event ] : array();
			foreach ( array( 'in_app', 'email' ) as $channel ) {
				if ( 'email' === $channel && in_array( $event, $locked, true ) ) {
					continue;
				}
				$on = ! empty( $row[ $channel ] );
				if ( $on !== $current[ $channel ] ) {
					$changes[ $event ][ $channel ] = $on;
				}
			}
		}

		return $changes;
	}
}
