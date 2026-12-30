<?php
/**
 * The light "EditorialOrbit" admin colour scheme against WordPress (M1-T63).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\ColorScheme;
use EditorialOrbit\Core\Admin\ColorSchemeServiceProvider;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\CapabilitiesServiceProvider;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use WP_UnitTestCase;

/**
 * EO-CORE-014 (R29).
 */
final class ColorSchemeTest extends WP_UnitTestCase {

	/**
	 * The scheme under test.
	 *
	 * @var ColorScheme
	 */
	private ColorScheme $scheme;

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->add_provider( new CapabilitiesServiceProvider() );
		( new RoleInstaller( new Capabilities() ) )->install();

		// WP_UnitTestCase restores hooks after each test: boot the provider again when it exists.
		ActivityControllerTest::boot_providers( array( ColorSchemeServiceProvider::class ) );
		$this->scheme = Plugin::instance()->container()->get( ColorScheme::class );

		// Off until an administrator turns it on (R1002).
		update_option( ColorScheme::SETTINGS_OPTION, array( ColorScheme::SETTING_KEY => true ) );
	}

	public function tear_down(): void {
		global $_wp_admin_css_colors;
		unset( $_wp_admin_css_colors[ ColorScheme::SLUG ] );
		delete_option( ColorScheme::SETTINGS_OPTION );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The scheme is offered in the profile, with the token swatches and icon colours.
	 *
	 * @covers TC-CORE-014
	 */
	public function test_scheme_is_registered_with_token_colours(): void {
		global $_wp_admin_css_colors;

		if ( ! is_readable( EORB_PATH . 'build/admin-scheme.css' ) ) {
			$this->markTestSkipped( 'Run `npm run build -w editorialorbit` first.' );
		}

		$this->scheme->register_scheme();

		$this->assertArrayHasKey( 'editorialorbit', $_wp_admin_css_colors );
		$scheme = $_wp_admin_css_colors['editorialorbit'];
		$this->assertSame( 'EditorialOrbit', $scheme->name );
		$this->assertStringContainsString( 'build/admin-scheme.css', $scheme->url );
		$this->assertSame( array( '#FFFFFF', '#F7F8FA', '#6D3FD6', '#0F172A' ), $scheme->colors );
		$this->assertSame(
			array(
				'base'    => '#848E9E',
				'focus'   => '#6D3FD6',
				'current' => '#6D3FD6',
			),
			$scheme->icon_colors
		);
	}

	/**
	 * The compiled stylesheet makes the menu and admin bar light and sets the theme colour.
	 *
	 * @covers TC-CORE-014
	 */
	public function test_stylesheet_is_light_and_violet(): void {
		$file = EORB_PATH . 'build/admin-scheme.css';
		if ( ! is_readable( $file ) ) {
			$this->markTestSkipped( 'Run `npm run build -w editorialorbit` first.' );
		}

		$css = strtolower( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local build file.

		$this->assertMatchesRegularExpression( '/#adminmenuwrap[^{]*\{background:#fff(fff)?\}/', $css );
		$this->assertMatchesRegularExpression( '/#wpadminbar\{background:#fff(fff)?;/', $css );
		$this->assertStringContainsString( 'body.admin-color-editorialorbit', $css );
		$this->assertMatchesRegularExpression( '/--wp-admin-theme-color:\s*#6d3fd6/', $css );
		$this->assertMatchesRegularExpression( '/--wp-admin-theme-color-darker-10:\s*#592fbc/', $css );
		$this->assertMatchesRegularExpression( '/--wp-admin-theme-color-darker-20:\s*#4a2999/', $css );
		$this->assertMatchesRegularExpression( '/inset 3px 0 0 #6d3fd6/', $css );
	}

	/**
	 * A new Approver gets the scheme; a new Administrator keeps the WordPress default.
	 *
	 * @covers TC-CORE-014b
	 */
	public function test_new_approver_gets_the_scheme_admin_does_not(): void {
		$approver = self::factory()->user->create( array( 'role' => Capabilities::APPROVER_ROLE ) );
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->assertSame( 'editorialorbit', get_user_meta( $approver, 'admin_color', true ) );
		$this->assertTrue( ColorScheme::never_chose( (string) get_user_meta( $admin, 'admin_color', true ) ) );
		$this->assertNotSame( 'editorialorbit', get_user_option( 'admin_color', $admin ) );
	}

	/**
	 * On sign-in, an editorial role that never chose a scheme gets it; a chosen scheme stays.
	 *
	 * @covers TC-CORE-014b
	 */
	public function test_sign_in_applies_only_when_never_chosen(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$picked = self::factory()->user->create( array( 'role' => 'editor' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		update_user_meta( $author, 'admin_color', 'fresh' );
		update_user_meta( $picked, 'admin_color', 'midnight' );
		update_user_meta( $admin, 'admin_color', 'fresh' );
		update_user_meta( $reader, 'admin_color', 'fresh' );

		foreach ( array( $author, $picked, $admin, $reader ) as $id ) {
			$user = get_userdata( $id );
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook under test.
		}

		$this->assertSame( 'editorialorbit', get_user_meta( $author, 'admin_color', true ) );
		$this->assertSame( 'midnight', get_user_meta( $picked, 'admin_color', true ) );
		$this->assertSame( 'fresh', get_user_meta( $admin, 'admin_color', true ) );
		$this->assertSame( 'fresh', get_user_meta( $reader, 'admin_color', true ) );
	}

	/**
	 * Until their first sign-in, an editorial user still sees the scheme; others don't.
	 *
	 * @covers TC-CORE-014b
	 */
	public function test_read_time_default_before_first_sign_in(): void {
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_user_meta( $contributor, 'admin_color', 'fresh' );
		update_user_meta( $admin, 'admin_color', 'fresh' );

		$this->assertSame( 'editorialorbit', get_user_option( 'admin_color', $contributor ) );
		$this->assertSame( 'fresh', get_user_option( 'admin_color', $admin ) );
	}

	/**
	 * Switched off (the default): new editorial users keep the WordPress default; users who picked it keep it.
	 *
	 * @covers TC-CORE-014c
	 */
	public function test_switch_off_stops_the_default_and_keeps_choices(): void {
		$writer1 = self::factory()->user->create( array( 'role' => 'author' ) );
		update_user_meta( $writer1, 'admin_color', 'editorialorbit' );

		delete_option( ColorScheme::SETTINGS_OPTION );
		$this->assertFalse( ColorScheme::default_enabled(), 'Off on a new site.' );

		$writer3 = self::factory()->user->create( array( 'role' => 'author' ) );
		$user    = get_userdata( $writer3 );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook under test.
		$user = get_userdata( $writer1 );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook under test.

		$this->assertNotSame( 'editorialorbit', get_user_meta( $writer3, 'admin_color', true ) );
		$this->assertNotSame( 'editorialorbit', get_user_option( 'admin_color', $writer3 ) );
		$this->assertSame( 'editorialorbit', get_user_meta( $writer1, 'admin_color', true ) );
	}

	/**
	 * Editorial roles: Approver and roles with `eorb_view_plan`, never Administrator.
	 *
	 * @covers TC-CORE-014b
	 */
	public function test_editorial_roles(): void {
		$roles = array(
			Capabilities::APPROVER_ROLE => true,
			'editor'                    => true,
			'author'                    => true,
			'contributor'               => true,
			'administrator'             => false,
			'subscriber'                => false,
		);

		foreach ( $roles as $role => $expected ) {
			$user = get_userdata( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( $expected, ColorScheme::is_editorial_user( $user ), $role );
		}
	}
}
