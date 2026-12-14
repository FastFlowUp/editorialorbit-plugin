<?php
/**
 * Shared set-up for the Reports module's integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Modules\Analytics\AnalyticsServiceProvider;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\Google\TokenCache;
use EditorialOrbit\Modules\Analytics\Sync\SyncState;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Binds the module, empties its tables, pins "today" and routes every Google call to MockGoogle
 * (no real request is made, TC-ANA notes).
 */
abstract class AnalyticsTestCase extends WP_UnitTestCase {

	/**
	 * Today in these tests.
	 */
	protected const TODAY = '2026-10-30';

	/**
	 * The Google stand-in.
	 *
	 * @var MockGoogle
	 */
	protected MockGoogle $google;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		global $wpdb;
		foreach ( array( 'metrics_daily', 'metrics_dims', 'content_decay', 'reports', 'exports' ) as $table ) {
			$wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . 'eorb_' . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test set-up, before the test's transaction.
		}

		$container = $this->container();
		$provider  = null;
		foreach ( Plugin::instance()->providers() as $existing ) {
			if ( $existing instanceof AnalyticsServiceProvider ) {
				$provider = $existing;
			}
		}
		if ( null === $provider ) {
			$provider = new AnalyticsServiceProvider();
			Plugin::instance()->add_provider( $provider );
		}
		// Fresh services every test (the bootstrap container may hold resolved ones).
		$provider->register( $container );

		// The test site's EORB_ENCRYPTION_KEY isn't 32 bytes, so secrets get a test key here.
		$crypto = new Crypto( static fn( string $name ) => 'EORB_ENCRYPTION_KEY' === $name ? base64_encode( str_repeat( 'k', 32 ) ) : ( defined( $name ) ? constant( $name ) : null ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test key.
		$container->instance( AnalyticsSettings::class, new AnalyticsSettings( $crypto ) );
		$container->instance( TokenCache::class, new TokenCache( $crypto ) );
		$provider->boot();

		parent::set_up();

		( new RoleInstaller( new Capabilities() ) )->install();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'option_home', static fn(): string => 'https://lumen.example', 100 );
		add_filter( 'option_siteurl', static fn(): string => 'https://lumen.example', 100 );
		add_filter( 'eorb_reports_today', static fn(): string => self::TODAY );
		$this->google = new MockGoogle();
		$this->google->install();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$this->google->uninstall();
		delete_option( AnalyticsSettings::OPTION );
		delete_option( SyncState::OPTION );
		delete_option( SyncState::LOG_OPTION );
		delete_transient( TokenCache::TRANSIENT );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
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
	 * A REST call as the current user.
	 *
	 * @param string       $method Method.
	 * @param string       $path   Path under `editorialorbit/v1`.
	 * @param array<mixed> $params Params.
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
	 * Sign in a new user with a role.
	 *
	 * @param string $role Role.
	 */
	protected function sign_in( string $role ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Store an OAuth client (plain: the settings route encrypts with the site's key).
	 */
	protected function oauth_client(): void {
		$this->container()->get( AnalyticsSettings::class )->put(
			array(
				'oauth_client_id'     => '123-abc.apps.googleusercontent.com',
				'oauth_client_secret' => 'GOCSPX-secret',
			)
		);
	}

	/**
	 * Connect with the fixture service account and choose both properties.
	 */
	protected function connect(): void {
		$settings = $this->container()->get( AnalyticsSettings::class );
		$settings->put(
			array(
				'auth_type'             => 'service_account',
				'service_account_json'  => $settings->encrypt( MockGoogle::service_account_json() ),
				'service_account_email' => 'reports@lumen-analytics.iam.gserviceaccount.com',
				'ga4_property'          => 'properties/123',
				'gsc_site'              => 'sc-domain:lumen.example',
				'hostnames'             => array( 'lumen.example', 'www.lumen.example' ),
			)
		);
	}

	/**
	 * A published post.
	 *
	 * @param string $slug   Slug.
	 * @param array  $extra  Extra post fields.
	 * @phpstan-param array<string, mixed> $extra
	 */
	protected function post( string $slug, array $extra = array() ): int {
		return (int) GateGuard::allow(
			0,
			fn(): int => self::factory()->post->create(
				array_merge(
					array(
						'post_name'   => $slug,
						'post_title'  => ucwords( str_replace( '-', ' ', $slug ) ),
						'post_status' => 'publish',
					),
					$extra
				)
			)
		);
	}
}
