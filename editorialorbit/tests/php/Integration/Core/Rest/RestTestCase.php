<?php
/**
 * Shared set-up for REST integration tests: capabilities installed, core routes registered.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Rest;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\CapabilitiesServiceProvider;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Rest\RestServiceProvider;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Base for the REST tests.
 */
abstract class RestTestCase extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->add_provider( new CapabilitiesServiceProvider() );
		Plugin::instance()->add_provider( new RestServiceProvider() );
		( new RoleInstaller( new Capabilities() ) )->install();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
		wp_roles()->for_site();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace, e.g. `/users`.
	 * @param array<string, mixed> $params Query or JSON body params.
	 */
	protected function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}
}
