<?php
/**
 * Screen boot data Home starts from (M1-T77, rest-api.md §1.5): first name, avatar and the
 * screen capabilities.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\Menu;
use EditorialOrbit\Core\Admin\Screen;
use EditorialOrbit\Core\Admin\ScreenRegistry;
use EditorialOrbit\Plugin;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * EO-PLAN-010, EO-PLAN-038 (greeting, role-aware blocks).
 */
final class HomeBootDataTest extends WP_UnitTestCase {

	/**
	 * Boot data of the Home screen for the current user.
	 *
	 * @return array<string, mixed>
	 */
	private function boot(): array {
		$container = Plugin::instance()->container();
		$menu      = $container->has( Menu::class )
			? $container->get( Menu::class )
			: new Menu( $container->get( ScreenRegistry::class ), $container->get( AssetLoader::class ) );

		$method = new ReflectionMethod( Menu::class, 'boot_data' );
		$method->setAccessible( true );

		return $method->invoke( $menu, new Screen( 'eorb-home', 'Home', 'eorb_view_plan', 'plan', 'home' ) );
	}

	/**
	 * The greeting uses the first name; without one, the first word of the display name.
	 *
	 * @covers TC-PLAN-038
	 */
	public function test_user_has_first_name_and_avatar(): void {
		$user = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'first_name'   => 'Daniel',
				'display_name' => 'Daniel Okafor',
			)
		);
		wp_set_current_user( $user );

		$boot = $this->boot();
		$this->assertSame( $user, $boot['user']['id'] );
		$this->assertSame( 'Daniel Okafor', $boot['user']['name'] );
		$this->assertSame( 'Daniel', $boot['user']['firstName'] );
		$this->assertStringStartsWith( 'http', $boot['user']['avatar'] );

		$plain = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Priya Raman',
			)
		);
		wp_set_current_user( $plain );
		$this->assertSame( 'Priya', $this->boot()['user']['firstName'] );
	}

	/**
	 * `can` follows the user's capabilities: approvers approve, only admins manage settings.
	 *
	 * @covers TC-PLAN-038b
	 * @covers TC-PLAN-038c
	 */
	public function test_can_follows_capabilities(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin = $this->boot()['can'];
		$this->assertSame( Menu::BOOT_CAPS, array_keys( $admin ) );
		$this->assertTrue( $admin['manage_settings'] );
		$this->assertTrue( $admin['approve'] );
		$this->assertTrue( $admin['view_plan'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'eorb_approver' ) ) );
		$approver = $this->boot()['can'];
		$this->assertTrue( $approver['approve'] );
		$this->assertFalse( $approver['manage_settings'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array(), array_filter( $this->boot()['can'] ) );
	}
}
