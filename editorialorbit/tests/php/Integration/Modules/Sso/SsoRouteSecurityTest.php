<?php
/**
 * The permission suite over single sign-on's admin routes and the SCIM routes (M6-T34,
 * security-assurance.md §2 stage 9): module `sso` is off by default, so the route inventory
 * (TC-CORE-SEC-01) doesn't see these routes; here the module is on.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use WP_REST_Request;

/**
 * TC-CORE-SEC-01 for `/sso/*`, `/network/sso/*` and `/scim/v2/*`.
 *
 * @covers TC-CORE-SEC-01
 * @group security
 */
final class SsoRouteSecurityTest extends ScimTestCase {

	/**
	 * Routes of the module.
	 */
	private const ROUTES = '#^/editorialorbit/v1/(sso|network/sso|scim/v2)(/|$)#';

	/**
	 * SCIM routes: a provisioning key is the only sign-in.
	 */
	private const SCIM = '#^/editorialorbit/v1/scim/v2(/|$)#';

	/**
	 * WordPress checks required parameters before `permission_callback`: a call without them
	 * is refused with `400 rest_missing_callback_param` and nothing runs (status() maps it here).
	 */
	private const MISSING_PARAM = -400;

	/**
	 * Requests made, for a fresh client address each.
	 *
	 * @var int
	 */
	private int $ip = 0;

	/**
	 * The module's routes with a sample path each.
	 *
	 * @return array<string, array{path: string, methods: list<string>}>
	 */
	private function routes(): array {
		$out = array();
		foreach ( rest_get_server()->get_routes( 'editorialorbit/v1' ) as $route => $handlers ) {
			if ( 1 !== preg_match( self::ROUTES, $route ) ) {
				continue;
			}
			$path    = (string) preg_replace_callback(
				'#\(\?P<[^>]+>([^)]+)\)#',
				static function ( array $matches ): string {
					$samples = array( '1', '00000000-0000-4000-8000-000000000001', 'a', str_repeat( 'a', 64 ) );
					foreach ( $samples as $sample ) {
						if ( 1 === preg_match( '#^(?:' . $matches[1] . ')$#', $sample ) ) {
							return $sample;
						}
					}
					return '1';
				},
				$route
			);
			$methods = array();
			foreach ( $handlers as $handler ) {
				$this->assertArrayHasKey( 'permission_callback', $handler, $route );
				$this->assertNotNull( $handler['permission_callback'], $route );
				$this->assertNotSame( '__return_true', $handler['permission_callback'], $route );
				$methods = array_merge( $methods, array_keys( $handler['methods'] ) );
			}
			$out[ $route ] = array(
				'path'    => $path,
				'methods' => array_values( array_unique( $methods ) ),
			);
		}

		return $out;
	}

	/**
	 * Every route is listed: the admin routes and the SCIM resources.
	 */
	public function test_routes_are_listed(): void {
		$routes = array_keys( $this->routes() );
		foreach ( array( '/editorialorbit/v1/sso/connections', '/editorialorbit/v1/sso/scim-keys', '/editorialorbit/v1/scim/v2/Users', '/editorialorbit/v1/scim/v2/Groups', '/editorialorbit/v1/scim/v2/ServiceProviderConfig' ) as $route ) {
			$this->assertContains( $route, $routes );
		}
	}

	/**
	 * Signed out: 401. A Subscriber's cookie: 401 or 403. On SCIM routes a signed-in
	 * Administrator without a key, or a wrong key, is still 401 (cookies never count there).
	 */
	public function test_every_route_refuses_without_the_right_sign_in(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );

		foreach ( $this->routes() as $route => $item ) {
			$scim = 1 === preg_match( self::SCIM, $route );
			foreach ( $item['methods'] as $method ) {
				wp_set_current_user( 0 );
				$this->assertContains( $this->status( $method, $item['path'] ), array( 401, self::MISSING_PARAM ), "signed out: $method $route" );

				wp_set_current_user( $subscriber );
				$status = $this->status( $method, $item['path'] );
				$scim
					? $this->assertSame( 401, $status, "subscriber: $method $route" )
					: $this->assertContains( $status, array( 401, 403, self::MISSING_PARAM ), "subscriber: $method $route" );

				if ( $scim ) {
					wp_set_current_user( $admin );
					$this->assertSame( 401, $this->status( $method, $item['path'] ), "admin cookie, no key: $method $route" );
					wp_set_current_user( 0 );
					$this->assertSame( 401, $this->status( $method, $item['path'], 'eorb_scim_not-a-real-key' ), "wrong key: $method $route" );
				}
			}
		}
	}

	/**
	 * A request's status.
	 *
	 * @param string      $method Method.
	 * @param string      $path   Path.
	 * @param string|null $key    Bearer key.
	 */
	private function status( string $method, string $path, ?string $key = null ): int {
		// A fresh address each time, so SCIM's rate limit for failed keys (429) doesn't answer first.
		++$this->ip;
		$_SERVER['REMOTE_ADDR'] = '198.51.' . intdiv( $this->ip, 250 ) . '.' . ( $this->ip % 250 + 1 );
		$request                = new WP_REST_Request( $method, $path );
		if ( null !== $key ) {
			$request->set_header( 'Authorization', 'Bearer ' . $key );
		}

		$response = rest_get_server()->dispatch( $request );
		if ( 400 === $response->get_status() && 'rest_missing_callback_param' === ( $response->get_data()['code'] ?? '' ) ) {
			return self::MISSING_PARAM;
		}

		return $response->get_status();
	}
}
