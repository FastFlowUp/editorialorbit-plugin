<?php
/**
 * Shared set-up for the redirects tests (EO-CORE-022).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Redirects\RedirectMatcher;
use EditorialOrbit\Core\Redirects\RedirectsRepository;
use EditorialOrbit\Core\Redirects\RedirectsSchema;
use EditorialOrbit\Core\Redirects\RedirectsSettings;
use EditorialOrbit\Core\Redirects\RedirectService;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The table is created once outside the test's transaction and emptied before each test;
 * permalinks are `/%postname%/`.
 */
abstract class RedirectsTestCase extends WP_UnitTestCase {

	/**
	 * Users by role.
	 *
	 * @var array<string, int>
	 */
	protected array $people = array();

	/**
	 * Set up.
	 */
	public function set_up(): void {
		$schema = new RedirectsSchema();
		if ( ! RedirectsSchema::is_current() || ! $schema->exists() ) {
			$schema->install();
		}
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . RedirectsSchema::TABLE ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test set-up, before the test's transaction.

		parent::set_up();

		( new RoleInstaller( new Capabilities() ) )->install();
		delete_option( RedirectsRepository::STATE_OPTION );
		delete_option( RedirectsSettings::OPTION );
		wp_cache_set_last_changed( RedirectsRepository::CACHE_GROUP );
		$this->set_permalink_structure( '/%postname%/' );

		foreach ( array( 'administrator', 'editor', 'author' ) as $role ) {
			$this->people[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
		}
		wp_set_current_user( $this->people['administrator'] );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The service.
	 */
	protected function service(): RedirectService {
		return Plugin::instance()->container()->get( RedirectService::class );
	}

	/**
	 * The front-end matcher.
	 */
	protected function matcher(): RedirectMatcher {
		return Plugin::instance()->container()->get( RedirectMatcher::class );
	}

	/**
	 * A published post.
	 *
	 * @param string               $slug Slug.
	 * @param array<string, mixed> $args More post fields.
	 */
	protected function published( string $slug, array $args = array() ): int {
		// The approval check (Workflows) holds back publishing that skips it; tests publish directly.
		return (int) GateGuard::allow(
			0,
			fn(): int => self::factory()->post->create(
				array_merge(
					array(
						'post_name'   => $slug,
						'post_title'  => ucfirst( str_replace( '-', ' ', $slug ) ),
						'post_status' => 'publish',
					),
					$args
				)
			)
		);
	}

	/**
	 * An address on this site.
	 *
	 * @param string $path Path.
	 */
	protected function url( string $path ): string {
		return untrailingslashit( home_url() ) . $path;
	}

	/**
	 * Where a request goes: `[status, location]`, or null.
	 *
	 * @param string $uri Path and query.
	 * @return array{0: int, 1: string|null}|null
	 */
	protected function follow( string $uri ): ?array {
		$result = $this->matcher()->match( $uri );

		return null === $result ? null : array( $result['status'], $result['location'] );
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Query or JSON body.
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

	/**
	 * Every row, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	protected function rows(): array {
		return $this->service()->repository()->batch( 0, 1000 );
	}
}
