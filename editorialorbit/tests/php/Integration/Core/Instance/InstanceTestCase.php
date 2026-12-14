<?php
/**
 * Shared set-up for the instance tests: an original recorded at https://lumen.com.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use ActionScheduler_QueueRunner;
use EditorialOrbit\Core\Instance\CloneGuard;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Instance\JobGate;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * Starts every test as the original Lumen site, recorded at `https://lumen.com` in
 * `production` (wp-env's test site is `local`, so the environment is forced through
 * `eorb_instance_environment`, core.md test-case open question 6).
 */
abstract class InstanceTestCase extends RestTestCase {

	/**
	 * The forced environment (null: whatever WordPress says).
	 *
	 * @var string|null
	 */
	protected ?string $environment = 'production';

	/**
	 * Outgoing EditorialOrbit requests seen: URLs.
	 *
	 * @var list<string>
	 */
	protected array $sent = array();

	/**
	 * `eorb_safe_mode_changed` calls.
	 *
	 * @var list<array{0: bool, 1: string}>
	 */
	protected array $changes = array();

	/**
	 * This site's address for the test (wp-env fixes `WP_HOME`, so `home` is filtered).
	 *
	 * @var string
	 */
	protected string $home = 'https://lumen.com';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'eorb_instance_environment', array( $this, 'force_environment' ) );
		add_filter( 'pre_http_request', array( $this, 'spy' ), 99, 3 );
		add_action( 'eorb_safe_mode_changed', array( $this, 'record_change' ), 10, 2 );
		add_filter( 'option_home', array( $this, 'home' ), 999 );
		add_filter( 'option_siteurl', array( $this, 'home' ), 999 );
		// Core's update checks on `admin_init` reach for the network; the hooks are restored after each test.
		foreach ( array( '_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes', 'wp_maybe_auto_update' ) as $callback ) {
			remove_action( 'admin_init', $callback );
		}

		delete_option( InstanceService::OPTION );
		$this->move_to( 'https://lumen.com' );
		$this->service()->ensure();
	}

	public function tear_down(): void {
		remove_filter( 'eorb_instance_environment', array( $this, 'force_environment' ) );
		remove_filter( 'pre_http_request', array( $this, 'spy' ), 99 );
		remove_action( 'eorb_safe_mode_changed', array( $this, 'record_change' ), 10 );
		remove_filter( 'option_home', array( $this, 'home' ), 999 );
		remove_filter( 'option_siteurl', array( $this, 'home' ), 999 );
		foreach ( JobScheduler::groups() as $group ) {
			as_unschedule_all_actions( '', array(), $group );
		}
		parent::tear_down();
	}

	/**
	 * `eorb_instance_environment`.
	 *
	 * @param mixed $environment Detected.
	 * @return mixed
	 */
	public function force_environment( $environment ) {
		return $this->environment ?? $environment;
	}

	/**
	 * `pre_http_request` p99: record what reached the network, answer 200 so nothing leaves.
	 *
	 * @param mixed  $preempt Earlier result.
	 * @param mixed  $args    Args.
	 * @param string $url     URL.
	 * @return mixed
	 */
	public function spy( $preempt, $args, $url ) {
		if ( false !== $preempt ) {
			return $preempt;
		}
		$this->sent[] = $url;

		return array(
			'headers'  => array(),
			'body'     => '{}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * `eorb_safe_mode_changed`.
	 *
	 * @param bool   $on     On.
	 * @param string $reason Reason.
	 */
	public function record_change( $on, $reason ): void {
		$this->changes[] = array( (bool) $on, (string) $reason );
	}

	/**
	 * `option_home` and `option_siteurl` p999.
	 *
	 * @return string
	 */
	public function home(): string {
		return $this->home;
	}

	/**
	 * Change this site's address (`home` and `siteurl`).
	 *
	 * @param string $url Address.
	 */
	protected function move_to( string $url ): void {
		$this->home = $url;
	}

	/**
	 * An administrator opens a wp-admin page: CloneGuard's `admin_init` p1 callback runs
	 * (the rest of `admin_init` sends headers, which the test runner can't).
	 */
	protected function admin_page(): void {
		$this->assertSame( 1, has_action( 'admin_init', array( $this->guard(), 'on_admin_init' ) ) );
		$this->guard()->on_admin_init();
	}

	/**
	 * The identity service.
	 */
	protected function service(): InstanceService {
		return Plugin::instance()->container()->get( InstanceService::class );
	}

	/**
	 * The guard.
	 */
	protected function guard(): CloneGuard {
		return Plugin::instance()->container()->get( CloneGuard::class );
	}

	/**
	 * The job gate.
	 */
	protected function gate(): JobGate {
		return Plugin::instance()->container()->get( JobGate::class );
	}

	/**
	 * The stored option.
	 *
	 * @return array<string, mixed>
	 */
	protected function stored(): array {
		$stored = get_option( InstanceService::OPTION );
		$this->assertIsArray( $stored );

		return $stored;
	}

	/**
	 * Instance activity entries, oldest first: `[action, meta, source, actor_id, before, after]`.
	 *
	 * @return list<array{action: string, meta: array<string, mixed>, source: string, actor_id: int, before: mixed, after: mixed}>
	 */
	protected function activity(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT action, meta, source, actor_id, before_value, after_value FROM %i WHERE object_type = %s ORDER BY id', $wpdb->prefix . 'eorb_activity', 'instance' ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'action'   => (string) $row['action'],
				'meta'     => (array) json_decode( (string) $row['meta'], true ),
				'source'   => (string) $row['source'],
				'actor_id' => (int) $row['actor_id'],
				'before'   => json_decode( (string) $row['before_value'], true ),
				'after'    => json_decode( (string) $row['after_value'], true ),
			),
			(array) $rows
		);
	}

	/**
	 * Notifications of a type: `[user_id, data, email_status]`.
	 *
	 * @param string $event Event type.
	 * @return list<array{user_id: int, data: array<string, mixed>, email_status: string}>
	 */
	protected function notifications( string $event ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, data, email_status FROM %i WHERE event_type = %s ORDER BY id', $wpdb->prefix . 'eorb_notifications', $event ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'user_id'      => (int) $row['user_id'],
				'data'         => (array) json_decode( (string) $row['data'], true ),
				'email_status' => (string) $row['email_status'],
			),
			(array) $rows
		);
	}

	/**
	 * Put the site in safe mode as a staging copy at `https://staging.lumen.com`.
	 */
	protected function become_staging_copy(): void {
		$this->move_to( 'https://staging.lumen.com' );
		$this->environment = 'staging';
		$this->guard()->check();
		$this->assertTrue( $this->service()->in_safe_mode() );
	}

	/**
	 * Run one Action Scheduler action the way the queue runner does.
	 *
	 * @param int $action_id Action ID.
	 */
	protected function process( int $action_id ): void {
		ActionScheduler_QueueRunner::instance()->process_action( $action_id, 'test' );
	}

	/**
	 * Pending actions of a hook: ID => `[args, scheduled timestamp]`.
	 *
	 * @param string $hook Hook.
	 * @return array<int, array{args: array<mixed>, at: int}>
	 */
	protected function pending( string $hook ): array {
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'status'   => 'pending',
				'per_page' => -1,
			)
		);
		$pending = array();
		foreach ( $actions as $id => $action ) {
			$date           = $action->get_schedule()->get_date();
			$pending[ $id ] = array(
				'args' => $action->get_args(),
				'at'   => null === $date ? 0 : $date->getTimestamp(),
			);
		}

		return $pending;
	}
}
