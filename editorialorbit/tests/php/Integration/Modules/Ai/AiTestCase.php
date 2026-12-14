<?php
/**
 * Shared set-up for the AI, Brand rules, checks and provenance tests (M3).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Ai;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Settings\Rest\SettingsController;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Ai\AiServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * A mock AI provider server through `pre_http_request`: queue answers with `mock()`, read the
 * requests sent in `$this->sent`. No real provider is ever called (TC-AI shared preconditions).
 */
abstract class AiTestCase extends WP_UnitTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	protected int $admin = 0;

	/**
	 * Approver.
	 *
	 * @var int
	 */
	protected int $approver = 0;

	/**
	 * Requests that reached the mock: `{url, args, body}`.
	 *
	 * @var list<array{url: string, args: array<string, mixed>, body: mixed}>
	 */
	protected array $sent = array();

	/**
	 * Queued answers: each `array{status, body}` or a WP_Error.
	 *
	 * @var list<mixed>
	 */
	private array $answers = array();

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();
		$this->container()->get( ChecklistRegistry::class )->forget();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		rest_get_server();

		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		wp_set_current_user( $this->admin );

		global $wpdb;
		// Rows committed by an earlier run (a real COMMIT ends the test transaction).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'eorb_brand_terms' ) );

		$this->sent    = array();
		$this->answers = array();
		add_filter( 'pre_http_request', array( $this, 'mock_http' ), 1, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'mock_http' ), 1 );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Queue an answer.
	 *
	 * @param int|\WP_Error $status Status, or an error.
	 * @param mixed         $body   Body (array → JSON).
	 */
	protected function mock( $status, $body = array() ): void {
		$this->answers[] = $status instanceof \WP_Error ? $status : array(
			'status' => $status,
			'body'   => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
		);
	}

	/**
	 * `pre_http_request`.
	 *
	 * @param mixed  $preempt Preempt.
	 * @param array  $args    Args.
	 * @param string $url     URL.
	 * @return mixed
	 */
	public function mock_http( $preempt, $args, $url ) {
		$this->sent[] = array(
			'url'  => (string) $url,
			'args' => (array) $args,
			'body' => isset( $args['body'] ) && is_string( $args['body'] ) ? json_decode( $args['body'], true ) : null,
		);
		$answer       = array_shift( $this->answers );
		if ( null === $answer ) {
			return new \WP_Error( 'http_request_failed', 'No mock answer queued.' );
		}
		if ( $answer instanceof \WP_Error ) {
			return $answer;
		}

		return array(
			'headers'  => array(),
			'body'     => $answer['body'],
			'response' => array(
				'code'    => $answer['status'],
				'message' => 'Mock',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * An Anthropic answer with JSON text.
	 *
	 * @param array<string, mixed> $data   The JSON the model returns.
	 * @param string               $stop   Stop reason.
	 * @param string|null          $raw    Raw text instead of the JSON.
	 * @return array<string, mixed>
	 */
	protected static function claude( array $data, string $stop = 'end_turn', ?string $raw = null ): array {
		return array(
			'id'          => 'msg_test',
			'type'        => 'message',
			'model'       => 'claude-opus-5-5',
			'stop_reason' => $stop,
			'content'     => array(
				array(
					'type' => 'text',
					'text' => $raw ?? (string) wp_json_encode( $data ),
				),
			),
			'usage'       => array(
				'input_tokens'  => 1000,
				'output_tokens' => 500,
			),
		);
	}

	/**
	 * The wp-config constants the settings see (`EORB_ANTHROPIC_KEY`, …), by reference.
	 *
	 * @var array<string, mixed>
	 */
	protected array $constants = array();

	/**
	 * Turn the AI module on (its provider registered and booted) with a saved Anthropic key.
	 *
	 * @param array<string, mixed> $values More settings; `anthropic_key: null` saves none.
	 */
	protected function ai_on( array $values = array() ): void {
		$container = $this->container();
		$this->rebind_settings();

		$existing = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof AiServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new AiServiceProvider() );
		} else {
			$existing->register( $container );
			$existing->boot();
		}
		$loader   = $container->get( ModuleLoader::class );
		$property = new \ReflectionProperty( ModuleLoader::class, 'effective' );
		$property->setAccessible( true );
		$effective = (array) $property->getValue( $loader );
		if ( ! in_array( 'ai', $effective, true ) ) {
			$effective[] = 'ai';
			$property->setValue( $loader, $effective );
		}
		$switches       = (array) get_option( ModuleLoader::OPTION, array() );
		$switches['ai'] = true;
		update_option( ModuleLoader::OPTION, $switches );
		delete_option( 'eorb_settings_ai' );
		delete_option( 'eorb_ai_cap_warned' );
		delete_transient( 'eorb_rl_ai_site' );
		delete_transient( 'eorb_rl_ai_u_' . $this->admin );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		rest_get_server();

		$values = array_merge(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => 'sk-ant-test-0000000000007b2Q',
			),
			$values
		);
		if ( null === $values['anthropic_key'] ) {
			unset( $values['anthropic_key'] );
		}
		$user = get_current_user_id();
		wp_set_current_user( $this->admin );
		$response = $this->call( 'PUT', '/settings/ai', array( 'values' => $values ) );
		wp_set_current_user( $user );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Rebuild the settings repository and controller so they see `$this->constants` and a
	 * 32-byte test encryption key.
	 */
	protected function rebind_settings(): void {
		$container = $this->container();
		$fake      = &$this->constants;
		$reader    = static function ( string $name ) use ( &$fake ) {
			if ( array_key_exists( $name, $fake ) ) {
				return $fake[ $name ];
			}
			if ( 'EORB_ENCRYPTION_KEY' === $name ) {
				return base64_encode( str_repeat( 'k', 32 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test key.
			}
			return defined( $name ) ? constant( $name ) : null;
		};
		$container->singleton(
			SettingsRepository::class,
			static fn( $c ): SettingsRepository => new SettingsRepository( $c->get( SettingsRegistry::class ), $c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null, \Closure::fromCallable( $reader ) )
		);
		$container->singleton(
			SettingsController::class,
			static fn( $c ): SettingsController => new SettingsController( $c->get( SettingsRegistry::class ), $c->get( SettingsRepository::class ) )
		);
	}

	/**
	 * A Draft → Approval workflow.
	 *
	 * @param list<array<string, mixed>> $checklist Checklist.
	 */
	protected function workflow( array $checklist = array() ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'     => 'M3 ' . wp_generate_password( 6, false ),
				'steps'    => array(
					array(
						'name'      => 'Draft',
						'assignees' => array( array( 'type' => 'author' ) ),
						'actions'   => array( 'writeEditContent' ),
					),
					array(
						'name'        => 'Approval',
						'is_approval' => true,
						'assignees'   => array(
							array(
								'type'  => 'role',
								'value' => 'eorb_approver',
							),
						),
						'actions'     => array( 'approve' ),
					),
				),
				'settings' => array( 'checklist' => $checklist ),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * A task on a fresh workflow.
	 *
	 * @param string                     $title     Title.
	 * @param list<array<string, mixed>> $checklist Checklist.
	 */
	protected function new_task( string $title, array $checklist = array() ): Task {
		$workflow = $this->workflow( $checklist );
		$pick     = static fn(): int => $workflow;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task     = $this->container()->get( TaskService::class )->create( array( 'title' => $title ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $this->task( $task->id );
	}

	/**
	 * Save a task's doc made of paragraphs.
	 *
	 * @param int   $task_id    Task.
	 * @param array $paragraphs Paragraph texts.
	 * @param array $extra      More body fields (`seo`, `excerpt`).
	 */
	protected function save_text( int $task_id, array $paragraphs, array $extra = array() ): void {
		$user = get_current_user_id();
		wp_set_current_user( $this->admin );
		$this->container()->get( TaskRepository::class )->forget();
		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' );
		$this->assertSame( 200, $content->get_status() );
		$response = $this->call(
			'PUT',
			'/tasks/' . $task_id . '/content',
			array_merge(
				array(
					'doc'              => array(
						'type'    => 'doc',
						'content' => array_map( array( self::class, 'paragraph' ), $paragraphs ),
					),
					'expected_version' => $content->get_data()['version'],
				),
				$extra
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		wp_set_current_user( $user );
	}

	/**
	 * A published post, set straight in the database (the approval check holds back
	 * publishing a post that has no approved task).
	 *
	 * @param array<string, mixed> $args Post fields.
	 */
	protected function published_post( array $args ): int {
		global $wpdb;
		$id = (int) self::factory()->post->create( $args + array( 'post_status' => 'draft' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
		clean_post_cache( $id );

		return $id;
	}

	/**
	 * A paragraph node.
	 *
	 * @param string $text Text.
	 * @return array<string, mixed>
	 */
	protected static function paragraph( string $text ): array {
		return array(
			'type'    => 'paragraph',
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
	}

	/**
	 * Words of filler text.
	 *
	 * @param int $count Words.
	 */
	protected static function words( int $count ): string {
		return trim( str_repeat( 'Lumen helps editorial teams plan and publish. ', (int) ceil( $count / 7 ) ) );
	}

	/**
	 * A REST call, with `rest_post_dispatch` applied as for real requests.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path.
	 * @param array<string, mixed> $params Params.
	 */
	protected function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		$server   = rest_get_server();
		$response = rest_ensure_response( $server->dispatch( $request ) );

		return apply_filters( 'rest_post_dispatch', $response, $server, $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
	}

	/**
	 * Assert a status.
	 *
	 * @param int              $status   Status.
	 * @param WP_REST_Response $response Response.
	 */
	protected function assert_status( int $status, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * A fresh task.
	 *
	 * @param int $task_id Task.
	 */
	protected function task( int $task_id ): Task {
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$task = $repository->get( $task_id );
		$this->assertNotNull( $task );

		return $task;
	}

	/**
	 * Count rows of a table matching a column.
	 *
	 * @param string $table  Table without prefix.
	 * @param string $column Column.
	 * @param mixed  $value  Value.
	 */
	protected function count_rows( string $table, string $column, $value ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %s', $wpdb->prefix . 'eorb_' . $table, $column, (string) $value ) );
	}

	/**
	 * The plugin container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}
}
