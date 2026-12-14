<?php
/**
 * EditorialOrbit › EditorialOrbit Cloud on a connected site (SCR-CLD-06; M8-T09, R612).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Admin;

use Closure;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\Screen;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;

defined( 'ABSPATH' ) || exit;

/**
 * A connected site (`eorb_site_mode = connected`) has one EditorialOrbit page, Main site, and no
 * Settings screen. So that it can connect to EditorialOrbit Cloud too (to receive through the
 * publishing relay, collect behind a firewall, and be monitored), it gets a second page under the
 * same menu, `admin.php?page=eorb-cloud`, for `manage_options`, showing the same section as
 * Settings › EditorialOrbit Cloud (`build/cloud-site.js`). Nothing is sent until an administrator
 * connects.
 */
final class ConnectedSiteCloud {

	public const PAGE     = 'eorb-cloud';
	public const ENTRY    = 'cloud-site';
	public const MOUNT_ID = 'eo-cloud-site';

	/**
	 * Screen hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Build the page.
	 *
	 * @param Closure $assets Returns the AssetLoader or null.
	 * @phpstan-param Closure(): ?AssetLoader $assets
	 */
	public function __construct( private Closure $assets ) {
	}

	/**
	 * Hook in, on connected sites only.
	 */
	public function register(): void {
		if ( ! SiteMode::is_connected() ) {
			return;
		}
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * `admin_menu` p20: after Main site.
	 */
	public function menu(): void {
		$hook       = add_submenu_page( SiteMode::PAGE, __( 'EditorialOrbit Cloud', 'editorialorbit' ), __( 'EditorialOrbit Cloud', 'editorialorbit' ), 'manage_options', self::PAGE, array( $this, 'render' ) );
		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * `admin_enqueue_scripts`.
	 *
	 * @param mixed $hook_suffix Screen.
	 */
	public function enqueue( $hook_suffix = '' ): void {
		if ( '' === $this->hook || $hook_suffix !== $this->hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$assets = ( $this->assets )();
		if ( null !== $assets ) {
			$assets->enqueue_screen( new Screen( self::PAGE, __( 'EditorialOrbit Cloud', 'editorialorbit' ), 'manage_options', null, self::ENTRY ) );
			wp_enqueue_script( 'wp-api-fetch' );
		}
	}

	/**
	 * Render the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage options for this site.', 'editorialorbit' ), 403 );
		}
		echo '<div class="wrap eorb-connector"><h1>' . esc_html__( 'EditorialOrbit Cloud', 'editorialorbit' ) . '</h1>';
		echo '<p>' . esc_html__( 'Optional services that run on editorialorbit.com: receive publications through the publishing relay (also behind a firewall) and have this site monitored. Nothing is sent until you connect.', 'editorialorbit' ) . '</p>';
		echo '<div id="' . esc_attr( self::MOUNT_ID ) . '"><p>' . esc_html__( 'Loading…', 'editorialorbit' ) . '</p></div></div>';
	}
}
