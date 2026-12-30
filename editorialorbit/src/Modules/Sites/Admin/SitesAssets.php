<?php
/**
 * Scripts of the Sites module: Settings › Sites & feeds and the task page's "Where to publish"
 * cards (M2-T35, M2-T39), and the open-problems badge (EO-HUB-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Admin;

use Closure;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Pause;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * `settings-sites` loads on the Settings screen after the Settings shell and registers the
 * `sites` section; `publishing-tab` loads on the task page after its script and registers the
 * connected-site cards through `editorialOrbit.taskPage.registerPublishCards` (the task page never
 * imports this module). Both get `window.eorbSites` (pause state, open problems). Settings in the
 * EditorialOrbit menu shows the open-problems count to people who manage integrations.
 */
final class SitesAssets {

	public const SETTINGS = 'editorialorbit-settings-sites';
	public const TASK     = 'editorialorbit-publishing-tab';

	/**
	 * Build the loader.
	 *
	 * @param Closure $health Returns IntegrationHealth.
	 * @param Closure $pause  Returns Pause.
	 * @phpstan-param Closure(): IntegrationHealth $health
	 * @phpstan-param Closure(): Pause $pause
	 */
	public function __construct( private Closure $health, private Closure $pause ) {
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tabs' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'admin_menu', array( $this, 'menu_badge' ), 999 );
	}

	/**
	 * `eorb_settings_tabs`: Sites & feeds loads the module's section script.
	 *
	 * @param mixed $tabs Items.
	 * @return mixed
	 */
	public function settings_tabs( $tabs ) {
		if ( is_array( $tabs ) && isset( $tabs['sites'] ) && is_array( $tabs['sites'] ) ) {
			$tabs['sites']['script'] = self::SETTINGS;
		}

		return $tabs;
	}

	/**
	 * `admin_enqueue_scripts`.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}

		if ( 'eorb-settings' === $page && current_user_can( 'eorb_manage_integrations' ) ) {
			$this->load( self::SETTINGS, 'settings-sites', 'editorialorbit-settings' );
		} elseif ( 'eorb-task' === $page && wp_script_is( 'editorialorbit-task', 'enqueued' ) ) {
			if ( current_user_can( 'upload_files' ) ) {
				wp_enqueue_media(); // "Use a different image for this site" (SCR-WF-22 in site mode).
			}
			$this->load( self::TASK, 'publishing-tab', 'editorialorbit-task' );
		}
	}

	/**
	 * Open problems after the Settings menu item (people who manage integrations).
	 */
	public function menu_badge(): void {
		global $submenu;
		if ( ! current_user_can( 'eorb_manage_integrations' ) || ! is_array( $submenu ) ) {
			return;
		}
		try {
			$open = ( $this->health )()->open_count();
		} catch ( Throwable $error ) {
			return;
		}
		if ( $open <= 0 ) {
			return;
		}
		foreach ( $submenu as $parent => $items ) {
			foreach ( (array) $items as $index => $item ) {
				if ( is_array( $item ) && 'eorb-settings' === ( $item[2] ?? '' ) && is_string( $item[0] ?? null ) && ! str_contains( $item[0], 'eo-problems-count' ) ) {
					$label = sprintf(
						/* translators: %d: number of open connection problems. */
						_n( '%d connection problem', '%d connection problems', $open, 'editorialorbit' ),
						$open
					);
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- adding a count to our own menu item, as core does for updates.
					$submenu[ $parent ][ $index ][0] = $item[0] . ' <span class="awaiting-mod eo-problems-count count-' . $open . '"><span class="pending-count" aria-hidden="true">' . number_format_i18n( $open ) . '</span><span class="screen-reader-text">' . esc_html( $label ) . '</span></span>';
				}
			}
		}
	}

	/**
	 * Enqueue one of the module's bundles after its host script.
	 *
	 * @param string $handle Handle.
	 * @param string $entry  Build entry.
	 * @param string $after  Host script handle.
	 */
	private function load( string $handle, string $entry, string $after ): void {
		if ( ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}
		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . $entry . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$deps  = array_values( array_unique( array_merge( $deps, array( $after ) ) ) );
		$url   = plugins_url( 'build/', EORB_FILE );

		wp_enqueue_script( $handle, $url . $entry . '.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( $handle, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );

		$boot = array(
			'pause'      => array(),
			'openCount'  => 0,
			'canManage'  => current_user_can( 'eorb_manage_integrations' ),
			'canPublish' => current_user_can( 'eorb_publish' ),
			'pageBanner' => null,
		);
		// Feeds on this screen (M4-T31) only while the Feeds module runs.
		$feeds_on            = false !== has_action( 'init', array( 'EditorialOrbit\\Modules\\Feeds\\FeedsServiceProvider', 'add_feed' ) );
		$boot['feedsOn']     = $feeds_on;
		$boot['siteFeedUrl'] = $feeds_on ? get_feed_link( 'json' ) : '';
		try {
			$boot['pause']     = ( $this->pause )()->state();
			$boot['openCount'] = current_user_can( 'eorb_manage_integrations' ) ? ( $this->health )()->open_count() : 0;
			// Which banner claims the page (R62c): the address-changed banner wins over Pause.
			$boot['pageBanner'] = apply_filters( 'eorb_page_banner', null );
		} catch ( Throwable $error ) {
			unset( $error );
		}
		wp_add_inline_script( $handle, 'window.eorbSites = ' . wp_json_encode( $boot ) . ';', 'before' );

		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui-' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}
		if ( is_readable( $dir . $entry . '.css' ) ) {
			wp_enqueue_style( $handle, $url . $entry . '.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}
}
