<?php
/**
 * Browser notifications on the user's own profile (M8-T10, EO-CLD-011; R611).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Admin;

use Closure;
use EditorialOrbit\Core\Notifications\AdminBarItem;
use EditorialOrbit\Modules\Cloud\CloudPush;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Under "EditorialOrbit notifications" on Profile (the notifications preferences screen), a
 * "Browser notifications" row: **Turn on in this browser** registers the service worker
 * `build/cloud-push-sw.js`, asks the browser's permission, subscribes with the cloud's VAPID key
 * and sends the subscription to `POST /editorialorbit/v1/cloud/push`; **Turn off in this
 * browser** removes it. Shown only on your own profile, to EditorialOrbit users, while the site
 * is connected with a plan and Notifications on (CloudPush::available()); otherwise nothing is
 * printed and nothing is loaded. The page itself makes no cloud request: the script asks
 * `GET /cloud/push` for the key when the button is used.
 */
final class PushProfile {

	public const ENTRY    = 'cloud-push';
	public const SW_ENTRY = 'cloud-push-sw';
	public const HANDLE   = 'editorialorbit-cloud-push';
	public const SECTION  = 'eo-browser-notifications';

	/**
	 * Build the row.
	 *
	 * @param Closure $push Returns CloudPush.
	 * @phpstan-param Closure(): CloudPush $push
	 */
	public function __construct( private Closure $push ) {
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Whether to offer it to this user on this profile.
	 *
	 * @param WP_User $user Profile.
	 */
	private function offered( WP_User $user ): bool {
		return get_current_user_id() === (int) $user->ID && AdminBarItem::is_editorial_user( $user ) && ( $this->push )()->available();
	}

	/**
	 * `show_user_profile` p11: after the EditorialOrbit notifications table.
	 *
	 * @param mixed $user Profile.
	 */
	public function render( $user ): void {
		if ( ! $user instanceof WP_User || ! $this->offered( $user ) ) {
			return;
		}
		?>
		<table class="form-table" role="presentation" id="<?php echo esc_attr( self::SECTION ); ?>">
			<tr>
				<th scope="row"><?php esc_html_e( 'Browser notifications', 'editorialorbit' ); ?></th>
				<td>
					<div class="eo-browser-push" data-sw="<?php echo esc_url( self::build_url( self::SW_ENTRY . '.js' ) ); ?>">
						<p class="description eo-browser-push__status" role="status" aria-live="polite"><?php esc_html_e( 'Get your EditorialOrbit emails as notifications in this browser too, sent by EditorialOrbit Cloud.', 'editorialorbit' ); ?></p>
						<p>
							<button type="button" class="button eo-browser-push__on" hidden><?php esc_html_e( 'Turn on in this browser', 'editorialorbit' ); ?></button>
							<button type="button" class="button eo-browser-push__off" hidden><?php esc_html_e( 'Turn off in this browser', 'editorialorbit' ); ?></button>
						</p>
						<p class="description"><?php esc_html_e( 'They follow the Email column above: turn an email off and its notification stops too.', 'editorialorbit' ); ?></p>
					</div>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * `admin_enqueue_scripts`: the script on your own profile, when offered.
	 *
	 * @param mixed $hook_suffix Screen.
	 */
	public function enqueue( $hook_suffix = '' ): void {
		if ( 'profile.php' !== $hook_suffix || ! defined( 'EORB_PATH' ) ) {
			return;
		}
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! $this->offered( $user ) ) {
			return;
		}
		$asset_file = EORB_PATH . 'build/' . self::ENTRY . '.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$deps       = is_array( $asset ) && is_array( $asset['dependencies'] ?? null ) ? array_values( array_filter( $asset['dependencies'], 'is_string' ) ) : array();
		$ver        = is_array( $asset ) && is_string( $asset['version'] ?? null ) ? $asset['version'] : ( defined( 'EORB_VERSION' ) ? (string) EORB_VERSION : null );

		wp_enqueue_script( self::HANDLE, self::build_url( self::ENTRY . '.js' ), array_values( array_unique( array_merge( $deps, array( 'wp-api-fetch', 'wp-i18n' ) ) ) ), $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'editorialorbit', EORB_PATH . 'languages' );
	}

	/**
	 * A file in build/.
	 *
	 * @param string $file File.
	 */
	private static function build_url( string $file ): string {
		return defined( 'EORB_FILE' ) ? plugins_url( 'build/' . $file, (string) EORB_FILE ) : '';
	}
}
