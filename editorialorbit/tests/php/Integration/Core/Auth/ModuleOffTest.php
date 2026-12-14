<?php
/**
 * Sign-in attempt limits with the Sign-in page module switched off (R86).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Auth;

use EditorialOrbit\Core\Activity\ActivityServiceProvider;
use EditorialOrbit\Core\Auth\AuthServiceProvider;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Modules\ModulesServiceProvider;
use EditorialOrbit\Modules\SignIn\Login\LoginScreen;
use EditorialOrbit\Modules\SignIn\SignInServiceProvider;
use EditorialOrbit\Plugin;
use WP_Error;
use WP_User;

/**
 * EO-AUTH-001: "Given the module is switched off … nothing from EditorialOrbit is loaded on it
 * except lockout (EO-AUTH-007)". The limits are Core (R86), so they run without module `sign_in`.
 */
final class ModuleOffTest extends AuthTestCase {

	/**
	 * Core\Auth is one of the plugin's core providers, not part of the module.
	 *
	 * @covers TC-AUTH-001f
	 */
	public function test_auth_is_a_core_provider(): void {
		$classes = array_map( 'get_class', Plugin::instance()->providers() );

		$this->assertContains( AuthServiceProvider::class, $classes );
		$this->assertLessThan(
			array_search( ModulesServiceProvider::class, $classes, true ),
			array_search( AuthServiceProvider::class, $classes, true ),
			'Core\\Auth registers before the modules load.'
		);
	}

	/**
	 * With every module off (so `sign_in` too), a plugin booted from Core alone still locks
	 * the account after 5 wrong passwords and refuses the right one; the branded page is absent.
	 *
	 * @covers TC-AUTH-001f
	 * @covers TC-AUTH-007
	 */
	public function test_lockout_enforced_with_sign_in_module_off(): void {
		$this->unhook_booted_auth();

		$switches = array_fill_keys( array_keys( ModuleRegistry::with_built_ins()->defaults() ), false );
		update_option( ModuleLoader::OPTION, $switches );

		$plugin = new Plugin(
			new Container(),
			array( ActivityServiceProvider::class, AuthServiceProvider::class, ModulesServiceProvider::class )
		);
		$plugin->boot();
		$container = $plugin->container();

		$this->assertFalse( $container->get( ModuleLoader::class )->is_effective( 'sign_in' ) );
		$this->assertNotContains( SignInServiceProvider::class, array_map( 'get_class', $plugin->providers() ) );
		$this->assertFalse( $container->has( LoginScreen::class ) );
		$this->assertFalse( $this->hooked_by( 'login_body_class', 'EditorialOrbit\\Modules\\SignIn\\' ) );

		self::factory()->user->create(
			array(
				'user_login' => 'author1',
				'user_pass'  => 'right-pass-123',
				'role'       => 'author',
			)
		);

		$lockout = $container->get( Lockout::class );
		$lockout->end_request();
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertInstanceOf( WP_Error::class, wp_authenticate( 'author1', 'wrong-' . $i ) );
		}

		$lock = $lockout->current_lock();
		$this->assertNotNull( $lock );
		$this->assertSame( 'account_ip', $lock['scope'] );

		$lockout->end_request();
		$this->assertSame( Lockout::ERROR_CODE, wp_authenticate( 'author1', 'right-pass-123' )->get_error_code() );

		$lockout->end_request();
		$this->from_ip( '198.51.100.99' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'author1', 'right-pass-123' ) );
		$lockout->end_request();

		$this->assertCount( 1, $this->auth_rows( 'auth.locked_out' ) );
	}

	/**
	 * Take off the hooks of the plugin booted for the suite, so only the test's plugin counts.
	 * WP_UnitTestCase restores every hook after the test.
	 */
	private function unhook_booted_auth(): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && is_object( $function[0] ) && $this->is_auth_class( get_class( $function[0] ) ) ) {
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}

	/**
	 * Whether a hook has a callback from a namespace.
	 *
	 * @param string $hook      Hook name.
	 * @param string $prefix    Namespace prefix.
	 */
	private function hooked_by( string $hook, string $prefix ): bool {
		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return false;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && is_object( $function[0] ) && str_starts_with( get_class( $function[0] ), $prefix ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * A class from Core\Auth or the Sign-in page module.
	 *
	 * @param string $class_name Class name.
	 */
	private function is_auth_class( string $class_name ): bool {
		return str_starts_with( $class_name, 'EditorialOrbit\\Core\\Auth\\' ) || str_starts_with( $class_name, 'EditorialOrbit\\Modules\\SignIn\\' );
	}
}
