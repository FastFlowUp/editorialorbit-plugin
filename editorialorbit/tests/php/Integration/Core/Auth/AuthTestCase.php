<?php
/**
 * Shared set-up for the sign-in integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Auth;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Plugin;
use WP_UnitTestCase;

/**
 * Uses Core\Auth (and module `sign_in`, which the bootstrap turns on) as the plugin booted them, so the real
 * wp-login hooks run. Each test starts from a clean client address and request state.
 */
abstract class AuthTestCase extends WP_UnitTestCase {

	/**
	 * REMOTE_ADDR before the test.
	 *
	 * @var mixed
	 */
	private $remote_addr;

	public function set_up(): void {
		parent::set_up();

		$this->remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		$this->from_ip( '198.51.100.10' );
		delete_option( AuthSettings::OPTION );
		delete_option( Lockout::INDEX_OPTION );

		$this->assertTrue( $this->container()->has( Lockout::class ), 'Core\\Auth should be registered.' );
		$this->container()->get( Lockout::class )->end_request();
	}

	public function tear_down(): void {
		if ( null === $this->remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->remote_addr;
		}

		$this->container()->get( Lockout::class )->end_request();
		parent::tear_down();
	}

	/**
	 * The plugin container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}

	/**
	 * Make the next requests come from an address.
	 *
	 * @param string $ip Address.
	 */
	protected function from_ip( string $ip ): void {
		$_SERVER['REMOTE_ADDR'] = $ip;
	}

	/**
	 * `auth.*` activity rows, newest first.
	 *
	 * @param string $action Action filter, or '' for all.
	 * @return array<int, object>
	 */
	protected function auth_rows( string $action = '' ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'eorb_activity';
		$sql   = '' === $action
			? $wpdb->prepare( "SELECT * FROM {$table} WHERE object_type = %s ORDER BY id DESC", AuthEvents::OBJECT_TYPE ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
			: $wpdb->prepare( "SELECT * FROM {$table} WHERE object_type = %s AND action = %s ORDER BY id DESC", AuthEvents::OBJECT_TYPE, $action ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- prepared above; test read of our own table.
		return (array) $wpdb->get_results( $sql );
	}
}
