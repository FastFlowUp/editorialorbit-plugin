<?php
/**
 * `GET /branding/admin-items` (rest-api.md §12).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\FocusedAdmin\AdminItemsSnapshot;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The menus, dashboard widgets and admin bar items Settings › Branding offers (EO-ADM-002…004),
 * from the snapshot of the last admin page an administrator loaded. `eorb_manage_settings` only.
 */
final class AdminItemsController extends RestController {

	/**
	 * The snapshot.
	 *
	 * @var AdminItemsSnapshot
	 */
	private AdminItemsSnapshot $snapshot;

	/**
	 * Build the controller.
	 *
	 * @param AdminItemsSnapshot $snapshot The snapshot.
	 */
	public function __construct( AdminItemsSnapshot $snapshot ) {
		parent::__construct();
		$this->snapshot  = $snapshot;
		$this->rest_base = 'branding/admin-items';
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * The snapshot, without the page capabilities (only landing checks need them).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items( $request ): WP_REST_Response {
		$snapshot = $this->snapshot->get();
		$menus    = array();
		foreach ( $snapshot['menus'] as $menu ) {
			$menus[] = array(
				'slug'  => $menu['slug'],
				'title' => $menu['title'],
			);
		}

		return new WP_REST_Response(
			array(
				'menus'             => $menus,
				'dashboard_widgets' => $snapshot['dashboard_widgets'],
				'admin_bar_nodes'   => $snapshot['admin_bar_nodes'],
				'captured_at'       => $snapshot['captured_at'],
			)
		);
	}
}
