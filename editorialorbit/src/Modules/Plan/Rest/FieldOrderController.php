<?php
/**
 * The shared order of the task page Details tab rows: `GET|PUT /field-order` (EO-PLAN-034,
 * M1-T71). Personal orders live in `eorb_task_page_prefs.field_order` (`/me/preferences`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\UserPreferences;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Row keys are `label:{label type slug}` and `field:{custom field key}`. The option
 * `eorb_field_order` (autoload no) holds `{post_type: [keys]}`. Reading needs
 * `eorb_view_plan`; saving the order everyone sees needs `eorb_manage_settings`.
 */
final class FieldOrderController extends RestController {

	public const OPTION = 'eorb_field_order';

	/**
	 * The shared order of every post type.
	 *
	 * @return array<string, list<string>>
	 */
	public static function orders(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $post_type => $keys ) {
			$clean = UserPreferences::clean_field_order( $keys );
			if ( is_string( $post_type ) && null !== $clean ) {
				$out[ $post_type ] = $clean;
			}
		}

		return $out;
	}

	/**
	 * Register the routes. Params are checked in the callbacks, after the permission check,
	 * so a signed-out call always gets `401`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/field-order',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `eorb_manage_settings`: the order is the same for everyone.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `GET /field-order?post_type=post` → `{post_type, order: [keys]}` (empty: the default).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );
		if ( ! post_type_exists( $post_type ) ) {
			return $this->invalid_params( array( 'post_type' => __( 'Choose a post type that exists.', 'editorialorbit' ) ) );
		}

		return rest_ensure_response(
			array(
				'post_type' => $post_type,
				'order'     => self::orders()[ $post_type ] ?? array(),
			)
		);
	}

	/**
	 * `PUT /field-order` `{post_type, order}` → `{post_type, order}`. An empty order goes
	 * back to the default (label types, then custom fields by position).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );
		$order     = UserPreferences::clean_field_order( $request->get_param( 'order' ) );

		$errors = array();
		if ( ! post_type_exists( $post_type ) ) {
			$errors['post_type'] = __( 'Choose a post type that exists.', 'editorialorbit' );
		}
		if ( null === $order ) {
			$errors['order'] = __( 'Use a list of up to 200 field keys, such as label:audience or field:tagline.', 'editorialorbit' );
		}
		if ( array() !== $errors || null === $order ) {
			return $this->invalid_params( $errors );
		}

		$orders = self::orders();
		if ( array() === $order ) {
			unset( $orders[ $post_type ] );
		} else {
			$orders[ $post_type ] = $order;
		}
		update_option( self::OPTION, $orders, false );

		return rest_ensure_response(
			array(
				'post_type' => $post_type,
				'order'     => $order,
			)
		);
	}
}
