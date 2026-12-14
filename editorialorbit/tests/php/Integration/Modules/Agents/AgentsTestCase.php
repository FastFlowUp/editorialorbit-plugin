<?php
/**
 * Shared set-up for the Agent access tests: tables, the module, people, HTTPS and helpers to
 * connect agents with OAuth or an application password.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Agents;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Modules\Agents\AgentContext;
use EditorialOrbit\Modules\Agents\AgentsServiceProvider;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use EditorialOrbit\Modules\Agents\OAuth\ConsentScreen;
use EditorialOrbit\Modules\Agents\OAuth\Metadata;
use EditorialOrbit\Modules\Agents\Rest\AgentsController;
use EditorialOrbit\Modules\Agents\Schema\AgentsSchema;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Base for the AGT tests.
 */
abstract class AgentsTestCase extends WP_UnitTestCase {

	/**
	 * People by key.
	 *
	 * @var array<string, int>
	 */
	protected array $people = array();

	/**
	 * Effective modules before the test.
	 *
	 * @var array<int, string>|null
	 */
	private ?array $effective_before = null;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		$schema = new AgentsSchema();
		if ( ! $schema->is_current() || array() !== $schema->missing() ) {
			$schema->install();
		}
		global $wpdb;
		foreach ( array_keys( AgentsSchema::bodies() ) as $table ) {
			$wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test set-up, before the test's transaction.
		}

		$container = $this->container();
		$existing  = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof AgentsServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new AgentsServiceProvider() );
		} else {
			if ( ! $container->has( AgentsController::class ) ) {
				$existing->register( $container );
			}
			$existing->boot();
		}

		parent::set_up();

		( new RoleInstaller( new Capabilities() ) )->install();
		$container->get( TaskRepository::class )->forget();
		$container->get( AgentContext::class )->reset();
		delete_option( AgentsSettings::OPTION );
		$this->module_on();
		$_SERVER['HTTPS']       = 'on';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );

		foreach ( array(
			'admin'   => 'administrator',
			'daniel'  => 'author',
			'maya'    => 'editor',
			'priya'   => Capabilities::APPROVER_ROLE,
			'contrib' => 'contributor',
		) as $key => $role ) {
			$this->people[ $key ] = self::factory()->user->create(
				array(
					'role'         => $role,
					'user_login'   => $key . wp_rand( 1000, 9999 ),
					'display_name' => ucfirst( $key ),
				)
			);
		}

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		rest_get_server();
	}

	/**
	 * Drop the tables after the class.
	 */
	public static function tear_down_after_class(): void {
		( new AgentsSchema() )->drop();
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
		$this->container()->get( AgentContext::class )->reset();
		wp_set_current_user( 0 );
		unset( $_SERVER['HTTPS'], $GLOBALS['wp_rest_application_password_uuid'], $GLOBALS['wp_rest_application_password_status'] ); // An app-password sign-in would make later REST checks skip the cookie nonce.
		delete_option( AgentsSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * Mark Agent access as on for the module loader (the settings tab checks it).
	 */
	private function module_on(): void {
		$loader   = $this->container()->get( ModuleLoader::class );
		$property = $this->effective_property();
		$current  = (array) $property->getValue( $loader );
		if ( null === $this->effective_before ) {
			$this->effective_before = $current;
		}
		if ( ! in_array( 'agents', $current, true ) ) {
			$current[] = 'agents';
			$property->setValue( $loader, $current );
		}
	}

	/**
	 * `ModuleLoader::$effective`.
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
	 * A REST call as the current user (cookie-style; no agent).
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path.
	 * @param array<string, mixed> $params Params.
	 */
	protected function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		$server = rest_get_server();

		return rest_ensure_response(
			apply_filters(
				'rest_post_dispatch', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, as the REST server runs it.
				$server->dispatch( $request ),
				$server,
				$request
			)
		);
	}

	/**
	 * A task made by a person through `POST /tasks`.
	 *
	 * @param string $owner Person key.
	 * @param string $title Title.
	 */
	protected function task( string $owner, string $title = 'Introducing Lumen 3.0' ): int {
		$before = get_current_user_id();
		wp_set_current_user( $this->people[ $owner ] );
		$response = $this->call( 'POST', '/tasks', array( 'title' => $title ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		wp_set_current_user( $before );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Save Agents settings.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	protected function settings( array $values ): void {
		update_option( AgentsSettings::OPTION, array_merge( (array) get_option( AgentsSettings::OPTION, array() ), $values ) );
	}

	/**
	 * Connect an agent with an application password; the `Authorization` header.
	 *
	 * @param string $person Person key.
	 * @param string $name   Agent name.
	 */
	protected function app_password( string $person, string $name = 'Bot' ): string {
		wp_set_current_user( $this->people[ $person ] );
		$response = $this->call( 'POST', '/agents/app-password', array( 'name' => $name ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		wp_set_current_user( 0 );
		$data = $response->get_data();

		return 'Basic ' . base64_encode( $data['user_login'] . ':' . str_replace( ' ', '', $data['password'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic.
	}

	/**
	 * Run the OAuth flow for a person; the token response.
	 *
	 * @param string            $person    Person key.
	 * @param string            $name      Agent name.
	 * @param list<string>|null $ticked    Rows ticked (null: all).
	 * @return array<string, mixed>
	 */
	protected function oauth( string $person, string $name = 'Claude', ?array $ticked = null ): array {
		$flow = $this->authorize( $person, $name, $ticked );
		$this->assertArrayHasKey( 'code', $flow['query'], $flow['url'] );

		$token = $this->call(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $flow['query']['code'],
				'code_verifier' => $flow['verifier'],
				'redirect_uri'  => 'https://claude.ai/api/mcp/auth_callback',
				'client_id'     => $flow['client_id'],
				'resource'      => Metadata::mcp_url(),
			)
		);
		$this->assertSame( 200, $token->get_status(), (string) wp_json_encode( $token->get_data() ) );

		return $token->get_data() + array(
			'client_id' => $flow['client_id'],
			'code'      => $flow['query']['code'],
			'verifier'  => $flow['verifier'],
		);
	}

	/**
	 * Register a client and allow it as a person; the redirect.
	 *
	 * @param string                $person Person key.
	 * @param string                $name   Agent name.
	 * @param list<string>|null     $ticked Rows ticked.
	 * @param array<string, string> $override Query overrides.
	 * @return array{url: string, query: array<string, string>, verifier: string, client_id: string, result: array<string, mixed>}
	 */
	protected function authorize( string $person, string $name = 'Claude', ?array $ticked = null, array $override = array() ): array {
		wp_set_current_user( 0 );
		$registered = $this->call(
			'POST',
			'/oauth/register',
			array(
				'client_name'   => $name,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		);
		$this->assertSame( 201, $registered->get_status(), (string) wp_json_encode( $registered->get_data() ) );
		$client_id = (string) $registered->get_data()['client_id'];
		$verifier  = str_repeat( 'v', 20 ) . wp_generate_password( 40, false );
		$query     = $override + array(
			'client_id'             => $client_id,
			'redirect_uri'          => 'https://claude.ai/api/mcp/auth_callback',
			'response_type'         => 'code',
			'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE.
			'code_challenge_method' => 'S256',
			'state'                 => 'xyz',
			'resource'              => Metadata::mcp_url(),
		);
		$user      = get_userdata( $this->people[ $person ] );
		wp_set_current_user( $user->ID );
		$screen = $this->container()->get( ConsentScreen::class );
		$post   = array(
			'_wpnonce'  => wp_create_nonce( ConsentScreen::NONCE ),
			'allow'     => '1',
			'abilities' => $ticked ?? array_keys( AgentsSettings::rows() ),
		);
		$result = $screen->handle( $query, $post, $user );
		wp_set_current_user( 0 );
		$parsed = array();
		wp_parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $parsed );

		return array(
			'url'       => $result['url'],
			'query'     => array_map( 'strval', $parsed ),
			'verifier'  => $verifier,
			'client_id' => $client_id,
			'result'    => $result,
		);
	}

	/**
	 * A client signed in with an OAuth token.
	 *
	 * @param string $person Person key.
	 * @param string $name   Agent name.
	 */
	protected function agent( string $person, string $name = 'Claude' ): McpClient {
		return new McpClient( 'Bearer ' . $this->oauth( $person, $name )['access_token'] );
	}

	/**
	 * The JSON body of a response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string, mixed>
	 */
	protected static function body( WP_REST_Response $response ): array {
		$data = json_decode( (string) wp_json_encode( $response->get_data() ), true );

		return is_array( $data ) ? $data : array();
	}
}
