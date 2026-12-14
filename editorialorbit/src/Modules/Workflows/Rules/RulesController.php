<?php
/**
 * `GET /workflows/rule-schema` (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * What the "Only when…" editor offers (M1-T117) and the Settings › Steps warnings for rules
 * that name something deleted. `eorb_manage_workflows`, like the workflow routes.
 */
final class RulesController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param RuleSchema $rule_schema The schema.
	 */
	public function __construct( private RuleSchema $rule_schema ) {
		parent::__construct();
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/workflows/rule-schema',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
				),
			)
		);
	}

	/**
	 * `eorb_manage_workflows`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function manage_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'eorb_manage_workflows' );
	}

	/**
	 * `GET /workflows/rule-schema` → `{match, max_conditions, max_values, operators, fields, problems}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		unset( $request );

		return $this->respond( fn() => $this->rule_schema->get() );
	}
}
