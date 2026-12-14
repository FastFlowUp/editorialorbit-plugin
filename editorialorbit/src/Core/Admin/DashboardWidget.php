<?php
/**
 * The EditorialOrbit widget on the WordPress dashboard (SCR-ANA-02, EO-ANA-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registered for people with `eorb_view_analytics` (TC-ANA-009d) while Plan is on (the
 * provider that registers it is part of Plan, TC-ANA-009e). The `dashboard-widget` script
 * mounts into the node and reads `GET /dashboard/summary`.
 */
final class DashboardWidget {

	public const ID = 'eorb_dashboard_widget';

	/**
	 * Build the widget.
	 *
	 * @param AssetLoader $assets Assets.
	 */
	public function __construct( private AssetLoader $assets ) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'add' ) );
	}

	/**
	 * `wp_dashboard_setup`.
	 */
	public function add(): void {
		if ( ! current_user_can( 'eorb_view_analytics' ) ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, esc_html__( 'EditorialOrbit', 'editorialorbit' ), array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Load the widget script on the dashboard.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue( $hook ): void {
		if ( 'index.php' === $hook ) {
			$this->assets->enqueue_entry( 'dashboard-widget' );
		}
	}

	/**
	 * The mount node with the REST root and nonce.
	 */
	public function render(): void {
		printf(
			'<div id="eo-dashboard-widget" data-eo-boot="%s"></div>',
			esc_attr(
				(string) wp_json_encode(
					array(
						'restRoot'  => esc_url_raw( rest_url( 'editorialorbit/v1' ) ),
						'restNonce' => wp_create_nonce( 'wp_rest' ),
						'adminUrl'  => esc_url_raw( admin_url() ),
					)
				)
			)
		);
	}
}
