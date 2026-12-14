<?php
/**
 * The free plugin makes no outgoing request in normal operation (EO-CORE-011).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Security;

use ActionScheduler;
use EditorialOrbit\Core\Admin\AdminServiceProvider;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Core\Security\SecurityServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;
use Throwable;
use WP_Error;
use WP_REST_Request;

/**
 * The HTTP spy: a `pre_http_request` recorder that runs before anything else, stops every
 * request and keeps those that EditorialOrbit code made (an `editorialorbit*` plugin file in
 * the call stack) to a host other than the site itself. Then wp-admin, the front end, every
 * readable REST route and every due EditorialOrbit job run on a fresh install with default
 * settings, and the spy must have seen nothing.
 */
final class NoExternalCallsTest extends RestTestCase {

	/**
	 * Requests EditorialOrbit made to another host: `METHOD url (file:line)`.
	 *
	 * @var list<string>
	 */
	private array $outgoing = array();

	public function set_up(): void {
		parent::set_up();
		$this->outgoing = array();
		add_filter( 'pre_http_request', array( $this, 'spy' ), PHP_INT_MIN, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'spy' ), PHP_INT_MIN );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * `pre_http_request`: record EditorialOrbit's requests to other hosts, then stop every request.
	 * An earlier answer (a refusal) is passed on.
	 *
	 * @param mixed  $preempt Earlier value.
	 * @param mixed  $args    Request arguments.
	 * @param string $url     Address.
	 * @return mixed
	 */
	public function spy( $preempt, $args, $url ) {
		if ( false !== $preempt ) {
			return $preempt;
		}

		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$own  = array( (string) wp_parse_url( home_url(), PHP_URL_HOST ), (string) wp_parse_url( site_url(), PHP_URL_HOST ), 'localhost', '127.0.0.1' );

		if ( ! in_array( $host, $own, true ) ) {
			$caller = self::plugin_caller();
			if ( null !== $caller ) {
				$method           = is_array( $args ) && isset( $args['method'] ) ? (string) $args['method'] : 'GET';
				$this->outgoing[] = $method . ' ' . $url . ' (' . $caller . ')';
			}
		}

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * The first EditorialOrbit plugin file in the call stack, outside the tests, or null.
	 */
	private static function plugin_caller(): ?string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the spy needs the caller.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = isset( $frame['file'] ) ? wp_normalize_path( (string) $frame['file'] ) : '';
			if ( 1 === preg_match( '#/plugins/editorialorbit[^/]*/(src/|build/|vendor-prefixed/|vendor/woocommerce/action-scheduler/|[^/]+\.php$)#', $file ) ) {
				return $file . ':' . ( $frame['line'] ?? 0 );
			}
		}

		return null;
	}

	/**
	 * Run a step; a failure unrelated to HTTP must not hide what the spy saw.
	 *
	 * @param callable $step Step.
	 */
	private static function attempt( callable $step ): void {
		ob_start();
		try {
			$step();
		} catch ( Throwable $error ) {
			unset( $error );
		}
		ob_end_clean();
	}

	/**
	 * Fresh install, default settings: admin pages, front end, REST routes and due jobs make
	 * no outgoing request.
	 *
	 * @covers TC-CORE-011
	 */
	public function test_normal_operation_makes_no_outgoing_request(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		self::factory()->post->create( array( 'post_title' => 'Hello' ) );

		// wp-admin: the admin hooks and every EditorialOrbit screen.
		set_current_screen( 'dashboard' );
		$admin_provider = new AdminServiceProvider();
		$admin_provider->register( Plugin::instance()->container() );
		$admin_provider->boot();
		self::attempt( static fn() => do_action( 'admin_init' ) );
		self::attempt( static fn() => do_action( 'admin_menu' ) );
		global $submenu;
		foreach ( (array) ( $submenu ?? array() ) as $parent => $items ) {
			foreach ( (array) $items as $item ) {
				$slug = (string) ( $item[2] ?? '' );
				if ( 0 !== strpos( $slug, 'eorb-' ) ) {
					continue;
				}
				$hook = (string) get_plugin_page_hook( $slug, (string) $parent );
				self::attempt(
					static function () use ( $hook ): void {
						// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- core's admin page hooks.
						do_action( 'load-' . $hook );
						do_action( 'admin_enqueue_scripts', $hook );
						do_action( $hook );
						// phpcs:enable
					}
				);
			}
		}
		self::attempt( static fn() => do_action( 'admin_notices' ) );
		self::attempt( static fn() => do_action( 'wp_dashboard_setup' ) );
		self::attempt( static fn() => do_action( 'admin_footer' ) );

		// Front end.
		set_current_screen( 'front' );
		$this->go_to( home_url( '/' ) );
		self::attempt( static fn() => do_action( 'template_redirect' ) );
		self::attempt( static fn() => do_action( 'wp_enqueue_scripts' ) );
		self::attempt( static fn() => do_action( 'wp_head' ) );
		self::attempt( static fn() => do_action( 'wp_footer' ) );

		// Every EditorialOrbit REST route that reads, as an administrator.
		foreach ( rest_get_server()->get_routes( 'editorialorbit/v1' ) as $route => $handlers ) {
			$path = (string) preg_replace( '#\(\?P<[^>]+>[^)]+\)#', '1', $route );
			foreach ( $handlers as $handler ) {
				if ( isset( $handler['methods']['GET'] ) ) {
					self::attempt( static fn() => rest_get_server()->dispatch( new WP_REST_Request( 'GET', $path ) ) );
				}
			}
		}

		// Every due WP-Cron event and Action Scheduler job of EditorialOrbit.
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				if ( 0 !== strpos( (string) $hook, 'eorb_' ) ) {
					continue;
				}
				foreach ( (array) $events as $event ) {
					self::attempt( static fn() => do_action_ref_array( (string) $hook, (array) ( $event['args'] ?? array() ) ) );
				}
			}
		}
		if ( class_exists( ActionScheduler::class ) && ActionScheduler::is_initialized() ) {
			self::attempt( static fn() => do_action( 'action_scheduler_init' ) );
			foreach ( JobScheduler::groups() as $group ) {
				$ids = as_get_scheduled_actions(
					array(
						'group'    => $group,
						'status'   => 'pending',
						'per_page' => 50,
					),
					'ids'
				);
				foreach ( $ids as $action_id ) {
					self::attempt( static fn() => ActionScheduler::runner()->process_action( (int) $action_id, 'eorb-test' ) );
				}
			}
		}

		$this->assertSame( array(), $this->outgoing, 'EditorialOrbit made outgoing requests: ' . implode( '; ', $this->outgoing ) );
	}

	/**
	 * `EORB_DISABLE_EXTERNAL_REQUESTS`: an EditorialOrbit request is refused before it leaves;
	 * other plugins' requests are left alone; off by default.
	 *
	 * @covers TC-CORE-011
	 */
	public function test_disable_constant_blocks_our_requests_only(): void {
		remove_filter( 'pre_http_request', array( $this, 'spy' ), PHP_INT_MIN );
		$switch = new ExternalRequests( static fn( string $name ) => ExternalRequests::CONSTANT === $name ? true : null );
		add_filter( 'pre_http_request', array( $switch, 'filter' ), PHP_INT_MIN, 3 );
		add_filter( 'pre_http_request', array( $this, 'spy' ), PHP_INT_MIN + 1, 3 );

		$ours = wp_remote_get( 'https://example.org/', array( 'user-agent' => ExternalRequests::USER_AGENT ) );
		$this->assertInstanceOf( WP_Error::class, $ours );
		$this->assertSame( ExternalRequests::ERROR_CODE, $ours->get_error_code() );

		$theirs = wp_remote_get( 'https://example.org/', array( 'user-agent' => 'SomethingElse/1.0' ) );
		$this->assertNotInstanceOf( WP_Error::class, $theirs );

		remove_filter( 'pre_http_request', array( $switch, 'filter' ), PHP_INT_MIN );
		remove_filter( 'pre_http_request', array( $this, 'spy' ), PHP_INT_MIN + 1 );

		$provider = new SecurityServiceProvider();
		$provider->register( Plugin::instance()->container() );
		$this->assertFalse( Plugin::instance()->container()->get( ExternalRequests::class )->disabled(), 'Off by default.' );
	}
}
