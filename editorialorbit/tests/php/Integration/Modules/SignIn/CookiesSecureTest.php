<?php
/**
 * Sign-in cookies are Secure on an HTTPS site even when the request reached PHP over HTTP (R725).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Modules\SignIn\Support\Cookies;
use WP_UnitTestCase;

/**
 * Cookies::secure().
 *
 * @covers \EditorialOrbit\Modules\SignIn\Support\Cookies
 */
final class CookiesSecureTest extends WP_UnitTestCase {

	/**
	 * HTTP site, HTTP request: not Secure. HTTPS site behind a TLS-ending proxy: Secure.
	 */
	public function test_secure_follows_the_site_address(): void {
		unset( $_SERVER['HTTPS'] );
		$this->assertFalse( is_ssl() );

		$http = static fn(): string => 'http://example.test';
		add_filter( 'home_url', $http );
		$this->assertFalse( Cookies::secure() );
		remove_filter( 'home_url', $http );

		$https = static fn(): string => 'https://example.test';
		add_filter( 'home_url', $https );
		$this->assertTrue( Cookies::secure() );
		remove_filter( 'home_url', $https );
	}
}
