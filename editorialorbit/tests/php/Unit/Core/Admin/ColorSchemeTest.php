<?php
/**
 * The colour scheme's pure rules: "never chose" and the settings switch.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Admin;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Admin\ColorScheme;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-CORE-014. Roles, sign-in and the profile picker are in the integration suite.
 *
 * @covers \EditorialOrbit\Core\Admin\ColorScheme
 */
final class ColorSchemeTest extends TestCase {

	/**
	 * Before WordPress 7.0 only an empty value and `fresh` mean "never chose".
	 *
	 * @covers TC-CORE-014b
	 */
	public function test_never_chose_before_wordpress_7(): void {
		Functions\when( 'get_bloginfo' )->justReturn( '6.6.2' );

		$this->assertTrue( ColorScheme::never_chose( '' ) );
		$this->assertTrue( ColorScheme::never_chose( 'fresh' ) );
		$this->assertFalse( ColorScheme::never_chose( 'modern' ) );
		$this->assertFalse( ColorScheme::never_chose( 'midnight' ) );
		$this->assertFalse( ColorScheme::never_chose( 'editorialorbit' ) );
	}

	/**
	 * From WordPress 7.0 core writes `modern`; older users still carry `fresh`.
	 *
	 * @covers TC-CORE-014b
	 */
	public function test_never_chose_from_wordpress_7(): void {
		Functions\when( 'get_bloginfo' )->justReturn( '7.1.5' );

		$this->assertTrue( ColorScheme::never_chose( 'modern' ) );
		$this->assertTrue( ColorScheme::never_chose( 'fresh' ) );
		$this->assertFalse( ColorScheme::never_chose( 'light' ) );
		$this->assertFalse( ColorScheme::never_chose( 'editorialorbit' ) );
	}

	/**
	 * The switch defaults to off (settings-schema.md §2) and follows the stored value.
	 *
	 * @covers TC-CORE-014c
	 */
	public function test_default_enabled_reads_the_general_settings(): void {
		Functions\expect( 'get_option' )->with( 'eorb_settings_general', array() )->andReturn( array(), array( 'color_scheme_default' => false ), array( 'color_scheme_default' => true ), 'junk' );

		$this->assertFalse( ColorScheme::default_enabled() );
		$this->assertFalse( ColorScheme::default_enabled() );
		$this->assertTrue( ColorScheme::default_enabled() );
		$this->assertFalse( ColorScheme::default_enabled() );
	}

	/**
	 * The four hooks of hooks.md are added.
	 */
	public function test_register_adds_the_hooks(): void {
		$scheme = new ColorScheme( '/nowhere/', 'https://example.test/build/', '1.0.0' );
		$scheme->register();

		$this->assertNotFalse( has_action( 'admin_init', array( $scheme, 'register_scheme' ) ) );
		$this->assertNotFalse( has_filter( 'get_user_option_admin_color', array( $scheme, 'filter_admin_color' ) ) );
		$this->assertNotFalse( has_action( 'user_register', array( $scheme, 'user_registered' ) ) );
		$this->assertNotFalse( has_action( 'wp_login', array( $scheme, 'logged_in' ) ) );
	}

	/**
	 * Without a built stylesheet nothing is registered, so nobody can pick a scheme without CSS.
	 */
	public function test_no_stylesheet_no_scheme(): void {
		Functions\expect( 'wp_admin_css_color' )->never();

		( new ColorScheme( '/nowhere/', 'https://example.test/build/', '1.0.0' ) )->register_scheme();

		$this->addToAssertionCount( 1 );
	}
}
