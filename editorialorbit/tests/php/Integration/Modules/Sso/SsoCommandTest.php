<?php
/**
 * `wp editorialorbit sso …` (M6-T12).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Sso\Cli\SsoCommand;
use EditorialOrbit\Modules\Sso\SsoSettings;
use RuntimeException;
use WP_CLI;
use WP_User;

require_once dirname( __DIR__, 3 ) . '/Unit/Core/Cli/Fixtures/wp-cli.php';

/**
 * EO-SSO-008: the server-side way back in. The WP-CLI stand-in records the output.
 */
final class SsoCommandTest extends SsoTestCase {

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		WP_CLI::$lines = array();
	}

	/**
	 * The command.
	 */
	private function command(): SsoCommand {
		return new SsoCommand( fn(): Container => $this->container() );
	}

	/**
	 * The latest activity row for an action.
	 *
	 * @param string $action Action.
	 * @return array<string, mixed>
	 */
	private function logged( string $action ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}eorb_activity WHERE action = %s ORDER BY id DESC LIMIT 1", $action ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.

		return is_array( $row ) ? $row : array();
	}

	/**
	 * `require off` switches Require SSO off and logs it with actor "WP-CLI".
	 *
	 * @covers TC-SSO-008g
	 */
	public function test_require_off(): void {
		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'boss',
			)
		);
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $admin ) );
		update_option( SsoSettings::OPTION, array( 'require_sso' => true ) );
		$this->connection();
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'editor1',
				'user_pass'  => 'editor-pass',
			)
		);
		$this->assertNotInstanceOf( WP_User::class, wp_authenticate( 'editor1', 'editor-pass' ), 'Passwords are refused first.' );

		$this->command()->status();
		$this->assertContains( 'line: Require single sign-on: on', WP_CLI::$lines );
		$this->assertContains( 'line: Emergency admin: boss', WP_CLI::$lines );

		$this->command()->require( array( 'off' ) );

		$this->assertStringStartsWith( 'success: Require single sign-on is off.', (string) end( WP_CLI::$lines ) );
		$this->assertFalse( $this->container()->get( SsoSettings::class )->require_sso_stored() );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'editor1', 'editor-pass' ), 'Passwords work again.' );

		$row = $this->logged( 'sso.require_changed' );
		$this->assertSame( 'WP-CLI', $row['actor_label'] );
		$this->assertSame( '0', (string) $row['actor_id'] );
		$this->assertSame( 'cli', $row['source'] );
	}

	/**
	 * `require` without `off` changes nothing; `emergency-admin` takes administrators only.
	 *
	 * @covers TC-SSO-008g
	 */
	public function test_require_needs_off_and_emergency_admin(): void {
		update_option( SsoSettings::OPTION, array( 'require_sso' => true ) );
		try {
			$this->command()->require( array( 'on' ) );
			$this->fail( 'require on ran' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'require off', $error->getMessage() );
		}
		$this->assertTrue( $this->container()->get( SsoSettings::class )->require_sso_stored() );

		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'editor2',
			)
		);
		try {
			$this->command()->emergency_admin( array( 'editor2' ) );
			$this->fail( 'An editor became the emergency admin' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Choose an administrator.', $error->getMessage() );
		}

		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'second-admin',
			)
		);
		$this->command()->emergency_admin( array( 'second-admin' ) );
		$this->assertSame( $admin, $this->container()->get( SsoSettings::class )->emergency_admin_id() );
		$this->assertSame( 'WP-CLI', $this->logged( 'sso.emergency_admin_changed' )['actor_label'] );
	}
}
