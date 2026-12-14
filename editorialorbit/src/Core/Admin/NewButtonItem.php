<?php
/**
 * The global "+ New" button in the admin bar (M1-T64; EO-CORE-006, R48, R51f; SCR-CORE-04).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use EditorialOrbit\Support\Url;
use WP_Admin_Bar;

defined( 'ABSPATH' ) || exit;

/**
 * Node `eo-new` (left of the bell) on EditorialOrbit screens for people who can create
 * tasks or campaigns. Without JavaScript it is a link to the Plan page with quick create
 * open (`&new=task`); the `new-button` script mounts the menu into `#eo-new-button`. On those
 * screens it replaces WordPress's own "+ New" (SCR-CORE-04 UX pass).
 */
final class NewButtonItem {

	public const NODE_ID  = 'eo-new';
	public const MOUNT_ID = 'eo-new-button';
	public const ENTRY    = 'new-button';

	/**
	 * Build the item.
	 *
	 * @param Menu        $menu   Knows whether this is one of our screens.
	 * @param AssetLoader $assets Enqueues the button's script.
	 */
	public function __construct( private Menu $menu, private AssetLoader $assets ) {}

	/**
	 * Hook into wp-admin.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'admin_bar_menu', array( $this, 'add_node' ), 81 );
	}

	/**
	 * What the current user can create from "+ New".
	 *
	 * @return array{create_tasks: bool, manage_campaigns: bool}
	 */
	public static function can(): array {
		return array(
			'create_tasks'     => current_user_can( 'eorb_create_tasks' ),
			'manage_campaigns' => current_user_can( 'eorb_manage_campaigns' ),
		);
	}

	/**
	 * Whether the button shows: one of our screens on a main site, and something to create.
	 */
	private function applies(): bool {
		// A connected site creates nothing: its only screens are Main site and Settings (R946).
		if ( null === $this->menu->current_screen() || SiteMode::is_connected() ) {
			return false;
		}

		return in_array( true, self::can(), true );
	}

	/**
	 * `admin_enqueue_scripts`: the button's script on our screens.
	 */
	public function enqueue(): void {
		if ( $this->applies() ) {
			$this->assets->enqueue_entry( self::ENTRY );
		}
	}

	/**
	 * `admin_bar_menu`: add "+ New" and take WordPress's "+ New" away on our screens.
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 */
	public function add_node( WP_Admin_Bar $admin_bar ): void {
		if ( ! $this->applies() ) {
			return;
		}

		$can   = self::can();
		$data  = array(
			'can'       => $can,
			// `N` opens it unless single-key shortcuts are off in the profile (WCAG 2.1.4).
			'shortcuts' => ShortcutsPreference::enabled( get_current_user_id() ),
			'urls'      => array(
				'task'     => $can['create_tasks'] ? Url::admin( 'eorb-plan', array( 'new' => 'task' ) ) : '',
				'campaign' => $can['manage_campaigns'] ? Url::admin( 'eorb-campaigns', array( 'new' => '1' ) ) : '',
				'template' => Url::admin( 'eorb-settings', array( 'tab' => 'templates' ) ),
			),
		);
		$label = __( 'New', 'editorialorbit' );

		$admin_bar->remove_node( 'new-content' );
		$admin_bar->add_node(
			array(
				'id'     => self::NODE_ID,
				'parent' => 'top-secondary',
				'title'  => '<span class="ab-icon dashicons dashicons-plus-alt2" aria-hidden="true"></span><span class="ab-label">' . esc_html( $label ) . '</span>',
				'href'   => $can['create_tasks'] ? Url::admin( 'eorb-plan', array( 'new' => 'task' ) ) : Url::admin( 'eorb-campaigns', array( 'new' => '1' ) ),
				'meta'   => array(
					'class' => 'eo-new',
					'title' => $label,
					'html'  => '<div id="' . esc_attr( self::MOUNT_ID ) . '" data-eo-new="' . esc_attr( (string) wp_json_encode( $data ) ) . '"></div>',
				),
			)
		);
	}
}
