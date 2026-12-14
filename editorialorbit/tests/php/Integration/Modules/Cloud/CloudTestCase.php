<?php
/**
 * Shared set-up for the Cloud integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Cloud\Announcements;
use EditorialOrbit\Modules\Cloud\CloudServiceProvider;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Modules\Cloud\ManagedUpdates;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Every test starts not connected, with a MockCloud installed, an outbound-request log
 * (`pre_http_request`, TC-CLD-007) and an administrator signed in.
 */
abstract class CloudTestCase extends WP_UnitTestCase {

	/**
	 * The mock cloud.
	 *
	 * @var MockCloud
	 */
	protected MockCloud $cloud;

	/**
	 * Every outgoing URL.
	 *
	 * @var list<string>
	 */
	protected array $outbound = array();

	/**
	 * The log filter.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $logger = null;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		CloudServiceProvider::uninstall();
		$this->settings()->flush();

		$this->logger = function ( $pre, $args, $url ) {
			$this->outbound[] = (string) $url;
			return $pre;
		};
		add_filter( 'pre_http_request', $this->logger, 1, 3 );

		$this->cloud = new MockCloud();
		$this->cloud->install();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$this->cloud->uninstall();
		remove_filter( 'pre_http_request', $this->logger, 1 );
		CloudServiceProvider::uninstall();
		$this->settings()->flush();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		unset( $_GET['page'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}

	/**
	 * The settings.
	 */
	protected function settings(): CloudSettings {
		return $this->container()->get( CloudSettings::class );
	}

	/**
	 * A REST call as the current user.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under `editorialorbit/v1`.
	 * @param array<string, mixed> $params Body or query.
	 */
	protected function rest( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Connect through the REST route and check it worked.
	 */
	protected function connect(): WP_REST_Response {
		$response = $this->rest( 'POST', '/cloud/connect', array( 'code' => MockCloud::code() ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->settings()->flush();

		return $response;
	}

	/**
	 * Outgoing requests to the cloud or editorialorbit.com.
	 *
	 * @return list<string>
	 */
	protected function cloud_requests(): array {
		return array_values(
			array_filter(
				$this->outbound,
				static fn( string $url ): bool => str_starts_with( $url, MockCloud::API ) || 1 === preg_match( '#^https?://([a-z0-9-]+\.)*editorialorbit\.com#i', $url )
			)
		);
	}

	/**
	 * Clear the state the cloud features keep, between steps.
	 */
	protected function forget_feed(): void {
		delete_option( Announcements::OPTION );
		delete_option( ManagedUpdates::OPTION );
	}
}
