<?php
/**
 * AuthEvents: fixed reasons and reference codes.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Auth;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Tests\Unit\TestCase;
use WP_Error;

/**
 * EO-AUTH-008.
 */
final class AuthEventsTest extends TestCase {

	/**
	 * Load a minimal WP_Error when WordPress isn't loaded.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		if ( ! class_exists( WP_Error::class ) ) {
			require_once __DIR__ . '/Fixtures/WpError.php';
		}
	}

	/**
	 * Every failure maps to one of the fixed reason codes; core's "unknown user" and
	 * "wrong password" both become `bad_credentials`.
	 *
	 * @covers TC-AUTH-008
	 */
	public function test_reasons_are_fixed_codes(): void {
		$this->assertSame( 'bad_credentials', AuthEvents::reason_for( new WP_Error( 'invalid_username', 'x' ) ) );
		$this->assertSame( 'bad_credentials', AuthEvents::reason_for( new WP_Error( 'incorrect_password', 'x' ) ) );
		$this->assertSame( 'bad_credentials', AuthEvents::reason_for( new WP_Error( 'invalid_email', 'x' ) ) );
		$this->assertSame( 'locked_out', AuthEvents::reason_for( new WP_Error( 'eorb_locked_out', 'x' ) ) );
		$this->assertSame( 'method_off', AuthEvents::reason_for( new WP_Error( 'eorb_method_off', 'x' ) ) );
		$this->assertSame( 'bad_credentials', AuthEvents::reason_for( new WP_Error( 'some_plugin_secret_reason', 'x' ) ) );
	}

	/**
	 * Reference codes read `AUTH-` and 8 characters without look-alikes.
	 *
	 * @covers TC-AUTH-008b
	 */
	public function test_reference_codes(): void {
		for ( $i = 0; $i < 50; $i++ ) {
			$code = AuthEvents::reference();
			$this->assertMatchesRegularExpression( '/^AUTH-[A-HJKMNP-Z2-9]{8}$/', $code );
			$this->assertTrue( AuthEvents::is_reference( $code ) );
		}

		$this->assertFalse( AuthEvents::is_reference( 'AUTH-0000000O' ) );
		$this->assertFalse( AuthEvents::is_reference( '<script>' ) );
	}
}
