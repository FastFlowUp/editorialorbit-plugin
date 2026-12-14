<?php
/**
 * Shared set-up for the Single sign-on module's integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Login\Responder;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\Schema\SsoSchema;
use EditorialOrbit\Modules\Sso\SsoServiceProvider;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Loads the module, installs its tables (empty), swaps in a Responder that records instead of
 * exiting, and offers REST, sign-in and connection helpers.
 */
abstract class SsoTestCase extends WP_UnitTestCase {

	/**
	 * The recording responder.
	 *
	 * @var RecordingResponder
	 */
	protected RecordingResponder $responder;

	/**
	 * The module loader's loaded keys before module_on(), to put back.
	 *
	 * @var array<int, string>|null
	 */
	private ?array $effective_before = null;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		$schema = new SsoSchema();
		if ( ! $schema->is_current() || array() !== $schema->missing() ) {
			$schema->install();
		}
		global $wpdb;
		foreach ( array_keys( SsoSchema::bodies() ) as $table ) {
			$wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test set-up.
		}

		$container = $this->container();
		$existing  = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof SsoServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new SsoServiceProvider() );
		} else {
			if ( ! $container->has( SignInFinisher::class ) ) {
				$existing->register( $container );
			}
			$existing->boot();
		}

		parent::set_up();

		( new RoleInstaller( new Capabilities() ) )->install();
		add_filter( 'send_auth_cookies', '__return_false' );
		$this->responder = new RecordingResponder();
		$container->get( SignInFinisher::class )->set_responder( $this->responder );
		$container->singleton( Responder::class, fn(): Responder => $this->responder );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		rest_get_server();
	}

	/**
	 * Drop the tables after the class.
	 */
	public static function tear_down_after_class(): void {
		( new SsoSchema() )->drop();
		parent::tear_down_after_class();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		if ( null !== $this->effective_before ) {
			$this->effective_property()->setValue( $this->container()->get( ModuleLoader::class ), $this->effective_before );
			$this->effective_before = null;
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		wp_set_current_user( 0 );
		delete_option( SsoSettings::OPTION );
		delete_option( 'eorb_settings_auth' );
		$_GET    = array();
		$_POST   = array();
		$_COOKIE = array();
		parent::tear_down();
	}

	/**
	 * Mark module `sso` as loaded for this test, so its Settings tab (`/settings/sso`) is
	 * available as on a site that switched it on.
	 */
	protected function module_on(): void {
		$loader   = $this->container()->get( ModuleLoader::class );
		$property = $this->effective_property();
		$current  = (array) $property->getValue( $loader );
		if ( null === $this->effective_before ) {
			$this->effective_before = $current;
		}
		if ( ! in_array( 'sso', $current, true ) ) {
			$current[] = 'sso';
			$property->setValue( $loader, $current );
		}
	}

	/**
	 * ModuleLoader's private list of loaded modules.
	 */
	private function effective_property(): \ReflectionProperty {
		$property = new \ReflectionProperty( ModuleLoader::class, 'effective' );
		$property->setAccessible( true );

		return $property;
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
	 * @param string                $method Method.
	 * @param string                $path   Path under `editorialorbit/v1`.
	 * @param array<mixed>          $params Params.
	 * @param array<string, string> $headers Headers.
	 */
	protected function call( string $method, string $path, array $params = array(), array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', $headers['Content-Type'] ?? 'application/json' );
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
	 * A connection row (site scope).
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	protected function connection( array $data = array() ): int {
		return ( new ConnectionRepository() )->insert(
			array_merge(
				array(
					'slug'            => 'lumen',
					'name'            => 'Lumen SSO',
					'protocol'        => 'saml',
					'preset'          => 'generic_saml',
					'status'          => 'active',
					'allowed_domains' => array( 'lumen.com' ),
					'attribute_map'   => array(
						'email'      => 'email',
						'first_name' => 'firstName',
						'last_name'  => 'lastName',
						'groups'     => 'groups',
					),
				),
				$data
			)
		);
	}
}
