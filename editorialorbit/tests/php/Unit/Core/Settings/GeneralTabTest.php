<?php
/**
 * General tab: the admin alerts listed under Notifications (M1-T19).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Settings;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Notifications\EventTypes;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SET-004: admin alerts are listed as always on, only those that apply on the site.
 */
final class GeneralTabTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\stubs(
			array(
				'admin_url'   => static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path,
				'esc_url_raw' => static fn( string $url ): string => $url,
				'get_option'  => static fn(): bool => false,
			)
		);
	}

	/**
	 * Every admin alert of notifications.md §4 says what it needs.
	 */
	public function test_every_admin_alert_is_mapped(): void {
		$this->assertEqualsCanonicalizing( EventTypes::ADMIN_ALERTS, array_keys( GeneralTab::ADMIN_ALERT_NEEDS ) );
	}

	/**
	 * With no module on: only the alerts that need none; user events never appear.
	 *
	 * @covers TC-SET-004g
	 */
	public function test_without_modules_lists_only_core_alerts(): void {
		$alerts = GeneralTab::admin_alerts( static fn(): bool => false );

		$this->assertSame( array( 'import_finished', 'instance_changed' ), array_column( $alerts, 'key' ) );
		$this->assertSame( 'Import finished', $alerts[0]['label'] );
	}

	/**
	 * Alerts follow their modules; there is no license, so no license alert (ADR-024).
	 *
	 * @covers TC-SET-004g
	 */
	public function test_lists_alerts_of_modules_that_are_on(): void {
		$on   = array( 'sso', 'sites' );
		$keys = array_column( GeneralTab::admin_alerts( static fn( string $module ): bool => in_array( $module, $on, true ) ), 'key' );

		$this->assertContains( 'publishing_paused', $keys );
		$this->assertContains( 'sso_emergency_login', $keys );
		$this->assertNotContains( 'license_changed', $keys );
		$this->assertContains( 'import_finished', $keys );
		$this->assertNotContains( 'storage_errors', $keys );
		$this->assertNotContains( 'agent_connected', $keys );
		$this->assertNotContains( 'assigned', $keys );
	}

	/**
	 * The Settings boot data carries the list only when the user can open General.
	 */
	public function test_boot_data_has_alerts_for_general_only(): void {
		$caps = array( 'eorb_manage_settings' );
		Functions\when( 'user_can' )->alias(
			static function ( $user, string $cap ) use ( &$caps ): bool {
				return in_array( $cap, $caps, true );
			}
		);
		$registry = new SettingsRegistry( static fn(): bool => false );

		$this->assertSame( array( 'import_finished', 'instance_changed' ), array_column( $registry->boot_data( 1 )['admin_alerts'], 'key' ) );

		$caps = array( 'eorb_manage_workflows' );
		$this->assertSame( array(), $registry->boot_data( 1 )['admin_alerts'] );
	}
}
