<?php
/**
 * The Cloud screens in wp-admin: Settings › EditorialOrbit Cloud, What's new and the
 * important notice (M8-T06, M8-T07; SCR-CLD-06, SCR-CLD-07).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Admin;

use Closure;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\Screen;
use EditorialOrbit\Core\Notifications\AdminBarItem;
use EditorialOrbit\Modules\Cloud\Announcements;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use WP_Admin_Bar;

defined( 'ABSPATH' ) || exit;

/**
 * - Settings item `cloud` (group Admin, `manage_options`) loads `build/cloud.js` after the
 *   Settings shell; the section reads `GET /cloud` (SCR-CLD-06).
 * - **What's new** (`eo-whats-new` in the admin bar, beside the bell) shows on EditorialOrbit
 *   screens to EditorialOrbit users, with the count of undismissed items; `build/cloud-news.js`
 *   opens the panel. Not connected, it lists this version's changelog (no request).
 * - Important announcements show as a notice at the top of EditorialOrbit screens only, above
 *   the folded "Notices from WordPress and other plugins" (marked as a page banner, R280).
 * - Nothing shows on the Dashboard or on other plugins' screens (Guideline 11, R1002).
 *
 * Nothing here contacts the cloud: the feed comes from the cache the fetch job keeps.
 */
final class CloudAdmin {

	public const SETTINGS_ENTRY = 'cloud';
	public const NEWS_ENTRY     = 'cloud-news';
	public const NODE_ID        = 'eo-whats-new';
	public const MOUNT_ID       = 'eo-whats-new-panel';

	/**
	 * Build the admin parts.
	 *
	 * @param Closure $announcements Returns Announcements.
	 * @param Closure $settings      Returns CloudSettings.
	 * @param Closure $assets        Returns the AssetLoader or null.
	 * @phpstan-param Closure(): Announcements $announcements
	 * @phpstan-param Closure(): CloudSettings $settings
	 * @phpstan-param Closure(): ?AssetLoader $assets
	 */
	public function __construct( private Closure $announcements, private Closure $settings, private Closure $assets ) {
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tabs' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 79 );
		add_action( 'admin_notices', array( $this, 'notice' ), 5 );
	}

	/**
	 * `eorb_settings_tabs`: Settings › Admin › EditorialOrbit Cloud.
	 *
	 * @param mixed $tabs Items.
	 * @return mixed
	 */
	public function settings_tabs( $tabs ) {
		if ( ! is_array( $tabs ) ) {
			return $tabs;
		}
		$tabs['cloud'] = array(
			'title'      => __( 'EditorialOrbit Cloud', 'editorialorbit' ),
			'group'      => 'admin',
			'capability' => 'manage_options',
			'module'     => null,
			'order'      => 90,
			'script'     => 'editorialorbit-' . self::SETTINGS_ENTRY,
		);

		return $tabs;
	}

	/**
	 * Whether this request shows an EditorialOrbit screen (`admin.php?page=eorb-…`).
	 */
	public static function on_editorialorbit_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return 0 === strpos( $page, 'eorb-' );
	}

	/**
	 * Whether the current user sees What's new.
	 */
	private static function news_user(): bool {
		return AdminBarItem::is_editorial_user( wp_get_current_user() );
	}

	/**
	 * `admin_enqueue_scripts`.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-settings' === $page && current_user_can( 'manage_options' ) ) {
			$this->load_after( self::SETTINGS_ENTRY, 'editorialorbit-settings' );
		}

		if ( self::on_editorialorbit_screen() && self::news_user() ) {
			$assets = ( $this->assets )();
			if ( null !== $assets ) {
				$assets->enqueue_screen( new Screen( self::MOUNT_ID, __( 'What’s new', 'editorialorbit' ), 'read', null, self::NEWS_ENTRY ) );
			}
		}
	}

	/**
	 * `admin_bar_menu` p79: What's new, before the bell, on EditorialOrbit screens.
	 *
	 * @param mixed $admin_bar Admin bar.
	 */
	public function admin_bar( $admin_bar ): void {
		if ( ! $admin_bar instanceof WP_Admin_Bar || ! is_admin() || ! self::on_editorialorbit_screen() || ! self::news_user() ) {
			return;
		}
		$items = ( $this->announcements )()->for_user( get_current_user_id() );
		$count = count( $items );
		$label = 0 === $count
			? __( 'What’s new', 'editorialorbit' )
			/* translators: %s: number of unread announcements. */
			: sprintf( _n( 'What’s new, %s unread', 'What’s new, %s unread', $count, 'editorialorbit' ), number_format_i18n( $count ) );

		$admin_bar->add_node(
			array(
				'id'     => self::NODE_ID,
				'parent' => 'top-secondary',
				'title'  => '<span class="ab-icon dashicons dashicons-megaphone" aria-hidden="true"></span>'
					. '<span class="ab-label eo-whats-new__label">' . esc_html__( 'What’s new', 'editorialorbit' ) . '</span>'
					. ( $count > 0 ? '<span class="eo-whats-new__count" aria-hidden="true">' . esc_html( number_format_i18n( min( $count, 9 ) ) . ( $count > 9 ? '+' : '' ) ) . '</span>' : '' ),
				'href'   => '#eo-whats-new',
				'meta'   => array(
					'class' => 'eo-whats-new' . ( $count > 0 ? ' eo-has-unread' : '' ),
					'title' => $label,
					'html'  => '<div id="' . esc_attr( self::MOUNT_ID ) . '" data-items="' . esc_attr( (string) wp_json_encode( $items ) ) . '" data-connected="' . ( ( $this->settings )()->is_connected() ? '1' : '0' ) . '" data-can-manage="' . ( current_user_can( 'manage_options' ) ? '1' : '0' ) . '"></div>',
				),
			)
		);
	}

	/**
	 * `admin_notices` p5: important announcements, on EditorialOrbit screens only.
	 */
	public function notice(): void {
		if ( ! self::on_editorialorbit_screen() || ! self::news_user() ) {
			return;
		}
		foreach ( ( $this->announcements )()->important_for( get_current_user_id() ) as $item ) {
			printf(
				'<!--eorb-page-banner--><div class="eo-root eo-cloud-notice" data-eo-announcement="%1$s"><div class="eo-cloud-notice__inner" role="note"><span class="eo-cloud-notice__icon dashicons dashicons-info-outline" aria-hidden="true"></span><div class="eo-cloud-notice__text"><strong class="eo-cloud-notice__title">%2$s</strong>%3$s</div><button type="button" class="button-link eo-cloud-notice__dismiss" data-eo-dismiss="%1$s">%4$s<span class="screen-reader-text"> %2$s</span></button></div></div><!--/eorb-page-banner-->',
				esc_attr( $item['id'] ),
				esc_html( $item['title'] ),
				Announcements::kses( $item['body_html'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses with links and basic text only.
				esc_html__( 'Dismiss', 'editorialorbit' )
			);
		}
	}

	/**
	 * Enqueue a bundle after its host script (the Settings shell).
	 *
	 * @param string $entry Build entry.
	 * @param string $after Host handle.
	 */
	private function load_after( string $entry, string $after ): void {
		if ( ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}
		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . $entry . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset  = require $asset_file;
		$deps   = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver    = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : (string) EORB_VERSION;
		$deps   = array_values( array_unique( array_merge( $deps, array( $after ) ) ) );
		$url    = plugins_url( 'build/', (string) EORB_FILE );
		$handle = 'editorialorbit-' . $entry;

		wp_enqueue_script( $handle, $url . $entry . '.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( $handle, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );
		if ( is_readable( $dir . $entry . '.css' ) ) {
			wp_enqueue_style( $handle, $url . $entry . '.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}
}
