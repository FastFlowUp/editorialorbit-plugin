<?php
/**
 * Single-key shortcuts can be turned off in the profile (EO-CORE-006, M1-T64, WCAG 2.1.4).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\Menu;
use EditorialOrbit\Core\Admin\Screen;
use EditorialOrbit\Core\Admin\ScreenRegistry;
use EditorialOrbit\Core\Admin\ShortcutsPreference;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Plugin;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * The profile checkbox saves `eorb_shortcuts`; screens get it as `boot.user.shortcuts`.
 */
final class ShortcutsPreferenceTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
	}

	public function tear_down(): void {
		unset( $_POST[ ShortcutsPreference::NONCE ], $_POST[ ShortcutsPreference::FIELD ] );
		parent::tear_down();
	}

	/**
	 * On by default; off once the profile checkbox is cleared; boot data follows.
	 *
	 * @covers TC-CORE-006i
	 */
	public function test_profile_turns_shortcuts_off_and_boot_data_follows(): void {
		$user = self::factory()->user->create( array( 'role' => 'eorb_writer' ) );
		wp_set_current_user( $user );

		$this->assertTrue( ShortcutsPreference::enabled( $user ) );
		$this->assertTrue( $this->boot()['user']['shortcuts'] );

		$this->post( '0' );
		( new ShortcutsPreference() )->save( $user );

		$this->assertFalse( ShortcutsPreference::enabled( $user ) );
		$this->assertSame( ShortcutsPreference::OFF, get_user_meta( $user, ShortcutsPreference::META, true ) );
		$this->assertFalse( $this->boot()['user']['shortcuts'] );

		$this->post( '1' );
		( new ShortcutsPreference() )->save( $user );
		$this->assertTrue( ShortcutsPreference::enabled( $user ) );
		$this->assertSame( '', get_user_meta( $user, ShortcutsPreference::META, true ), 'On leaves no meta behind.' );
	}

	/**
	 * A bad nonce, or someone who can't edit the user, saves nothing.
	 *
	 * @covers TC-CORE-006i
	 */
	public function test_save_needs_a_nonce_and_the_right_to_edit(): void {
		$writer = self::factory()->user->create( array( 'role' => 'eorb_writer' ) );
		$other  = self::factory()->user->create( array( 'role' => 'eorb_writer' ) );
		wp_set_current_user( $writer );

		$_POST[ ShortcutsPreference::NONCE ] = 'nope';
		$_POST[ ShortcutsPreference::FIELD ] = '0';
		( new ShortcutsPreference() )->save( $writer );
		$this->assertTrue( ShortcutsPreference::enabled( $writer ) );

		$this->post( '0' );
		( new ShortcutsPreference() )->save( $other );
		$this->assertTrue( ShortcutsPreference::enabled( $other ), 'A writer cannot change another user.' );
	}

	/**
	 * The section shows on the profile of people with EditorialOrbit capabilities.
	 *
	 * @covers TC-CORE-006i
	 */
	public function test_section_renders_for_editorial_users_only(): void {
		$writer = self::factory()->user->create( array( 'role' => 'eorb_writer' ) );
		wp_set_current_user( $writer );

		ob_start();
		( new ShortcutsPreference() )->render( get_userdata( $writer ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Use single-key shortcuts', $html );
		$this->assertStringContainsString( 'checked', $html );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );
		ob_start();
		( new ShortcutsPreference() )->render( get_userdata( $subscriber ) );
		$this->assertSame( '', trim( (string) ob_get_clean() ) );
	}

	/**
	 * Post the checkbox with a valid nonce.
	 *
	 * @param string $value `1` on, `0` off.
	 */
	private function post( string $value ): void {
		$_POST[ ShortcutsPreference::NONCE ] = wp_create_nonce( ShortcutsPreference::ACTION );
		$_POST[ ShortcutsPreference::FIELD ] = $value;
	}

	/**
	 * Boot data of the Plan screen for the current user.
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
}
