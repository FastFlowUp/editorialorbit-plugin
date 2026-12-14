<?php
/**
 * Which Settings tabs a user sees (IA §1.3).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Settings;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SET-001: an item shows only when its module is on and the
 * user has its capability; empty groups are hidden.
 */
final class SettingsRegistryTest extends TestCase {

	/**
	 * Capabilities the user holds.
	 *
	 * @var list<string>
	 */
	private array $caps = array();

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
		Functions\when( 'user_can' )->alias( fn( $user, string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/**
	 * A registry where the listed modules are on.
	 *
	 * @param array $modules Modules on.
	 * @phpstan-param list<string> $modules
	 */
	private static function registry( array $modules ): SettingsRegistry {
		return new SettingsRegistry( static fn( string $module ): bool => in_array( $module, $modules, true ) );
	}

	/**
	 * Default modules: the items of those modules, in IA order. Import and License aren't
	 * listed (R382); Brand rules is, now that it's built (Governance).
	 *
	 * @covers TC-SET-001b
	 */
	public function test_admin_sees_the_items_of_default_modules(): void {
		$this->caps = SettingsRegistry::SETTINGS_CAPS;

		$visible = self::registry( array( 'plan', 'workflows', 'briefs', 'library', 'feeds', 'sign_in' ) )->visible_tabs( 1 );

		$this->assertSame( array( 'general', 'brand-rules', 'fields', 'templates', 'steps', 'sites', 'users', 'modules', 'activity', 'sign-in' ), array_keys( $visible ) );
	}

	/**
	 * Every module on: every item, grouped Workspace · Publishing · Intelligence · Admin.
	 *
	 * @covers TC-SET-001
	 */
	public function test_admin_sees_everything_grouped(): void {
		$this->caps = SettingsRegistry::SETTINGS_CAPS;
		$modules    = array( 'plan', 'workflows', 'briefs', 'plan_pro', 'library', 'storage', 'ai', 'analytics', 'feeds', 'focused_admin', 'sites', 'sso', 'agents', 'images', 'sign_in' );

		$boot = self::registry( $modules )->boot_data( 1 );

		$this->assertSame( array( 'workspace', 'publishing', 'intelligence', 'admin' ), array_column( $boot['groups'], 'key' ) );
		$this->assertSame( array( 'general', 'brand-rules', 'fields', 'templates', 'steps' ), array_column( $boot['groups'][0]['tabs'], 'key' ) );
		$this->assertSame( array( 'users', 'modules', 'activity', 'sign-in', 'sso', 'branding' ), array_column( $boot['groups'][3]['tabs'], 'key' ) );
		$this->assertSame( 'general', $boot['first_tab'] );
		$this->assertTrue( $boot['images_on'], 'Sites & feeds may ask for the image sizes (R953).' );
		$this->assertFalse( self::registry( array( 'plan', 'sites' ) )->boot_data( 1 )['images_on'], 'Image optimisation off: no request for its sizes.' );
		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=eorb-settings&tab=fields', $boot['groups'][0]['tabs'][2]['url'] );
		$this->assertSame(
			array(
				'workflows' => 'steps',
				'metadata'  => 'fields',
				'hubs'      => 'sites',
			),
			$boot['redirects']
		);
	}

	/**
	 * Capabilities decide: without `eorb_manage_integrations` the Publishing integrations and the
	 * whole Intelligence group disappear.
	 *
	 * @covers TC-SET-001c
	 */
	public function test_capabilities_hide_items_and_groups(): void {
		$this->caps = array( 'eorb_manage_settings' );
		$modules    = array( 'plan', 'workflows', 'storage', 'ai', 'analytics', 'sites', 'images' );

		$boot = self::registry( $modules )->boot_data( 1 );

		$this->assertSame( array( 'workspace', 'publishing', 'admin' ), array_column( $boot['groups'], 'key' ) );
		$this->assertSame( array( 'images' ), array_column( $boot['groups'][1]['tabs'], 'key' ) );
		$this->assertNotContains( 'steps', array_column( $boot['groups'][0]['tabs'], 'key' ) );
	}

	/**
	 * No Settings capability: nothing to show.
	 */
	public function test_no_caps_no_tabs(): void {
		$registry = self::registry( array( 'plan' ) );

		$this->assertSame( array(), $registry->boot_data( 1 )['groups'] );
		$this->assertNull( $registry->boot_data( 1 )['first_tab'] );
		$this->assertFalse( $registry->user_can_open_settings( 1 ) );
	}

	/**
	 * An add-on adds an item through `eorb_settings_tabs`; broken items are dropped.
	 */
	public function test_filter_adds_items(): void {
		$this->caps = array( 'eorb_manage_settings' );
		Filters\expectApplied( 'eorb_settings_tabs' )->andReturnUsing(
			static function ( array $tabs ): array {
				$tabs['x-extra'] = array(
					'title'      => 'Extra',
					'group'      => 'workspace',
					'capability' => 'eorb_manage_settings',
					'module'     => null,
					'order'      => 15,
					'script'     => 'editorialorbit-settings-x',
				);
				$tabs['Bad Key'] = array( 'title' => 'Bad' );
				return $tabs;
			}
		);

		$visible = self::registry( array() )->visible_tabs( 1 );

		$this->assertSame( array( 'general', 'x-extra', 'fields', 'users', 'modules', 'activity' ), array_keys( $visible ) );
		$this->assertSame( 'editorialorbit-settings-x', $visible['x-extra']['script'] );
	}

	/**
	 * Option names use underscores.
	 */
	public function test_option_name(): void {
		$this->assertSame( 'eorb_settings_brand_rules', SettingsRegistry::option_name( 'brand-rules' ) );
	}
}
