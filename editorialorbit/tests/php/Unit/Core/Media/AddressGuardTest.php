<?php
/**
 * The address rules of "Add an image from a link" (security.md §5b, EO-WF-044).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Media;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Media\AddressGuard;
use EditorialOrbit\Core\Media\RemoteMediaFetcher;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Pure checks: literal IP forms, every blocked range, the scheme, credential and port rules,
 * and that one blocked address among many refuses the host.
 *
 * @covers \EditorialOrbit\Core\Media\AddressGuard
 */
final class AddressGuardTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $component = -1 ) => parse_url( $url, $component ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- the fake.
		Functions\when( '__' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://newsroom.example' );
		Functions\when( 'site_url' )->justReturn( 'https://newsroom.example' );
	}

	/**
	 * A guard whose resolver answers from a table.
	 *
	 * @param array<string, list<string>> $answers Host => addresses.
	 */
	private static function guard( array $answers ): AddressGuard {
		return new AddressGuard( static fn( string $host ): array => $answers[ $host ] ?? array() );
	}

	/**
	 * The error code a check throws, or '' when it passes.
	 *
	 * @param AddressGuard $guard Guard.
	 * @param string       $url   Address.
	 */
	private static function code( AddressGuard $guard, string $url ): string {
		try {
			$guard->check( $url );
		} catch ( RestError $error ) {
			return $error->error_code();
		}

		return '';
	}

	/**
	 * Decimal, octal, hex and short IPv4 forms become dotted addresses.
	 *
	 * @covers TC-WF-044b
	 */
	public function test_literal_ipv4_forms_are_normalised(): void {
		$this->assertSame( '127.0.0.1', AddressGuard::literal_ip( '2130706433' ) );
		$this->assertSame( '127.0.0.1', AddressGuard::literal_ip( '0177.0.0.1' ) );
		$this->assertSame( '127.0.0.1', AddressGuard::literal_ip( '0x7f.0.0.1' ) );
		$this->assertSame( '127.0.0.1', AddressGuard::literal_ip( '127.1' ) );
		$this->assertSame( '10.0.0.5', AddressGuard::literal_ip( '10.0.0.5' ) );
		$this->assertSame( '169.254.169.254', AddressGuard::literal_ip( '0xa9fea9fe' ) ); // phpcs:ignore PHPCompatibility.Miscellaneous.ValidIntegers.HexNumericStringFound -- a host name, not a number.
		$this->assertSame( '::1', AddressGuard::literal_ip( '::1' ) );
		$this->assertSame( '0.0.0.0', AddressGuard::literal_ip( '0999.1.1.1' ), 'A broken octal part is unusable, so it is blocked.' );
		$this->assertNull( AddressGuard::literal_ip( 'press.northwind.example' ) );
	}

	/**
	 * Every blocked range, and public addresses that pass.
	 *
	 * @covers TC-WF-044b
	 */
	public function test_blocked_ranges(): void {
		$blocked = array( '10.0.0.5', '127.0.0.1', '169.254.169.254', '172.16.4.2', '192.168.1.20', '100.64.0.1', '0.0.0.0', '224.0.0.1', '255.255.255.255', '240.0.0.1', '198.18.0.1', '::1', '::', 'fd00::1', 'fc00::1', 'fe80::1', 'ff02::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::127.0.0.1', '64:ff9b::a9fe:a9fe', '2002:7f00:1::1', '2001:db8::1', 'not-an-ip' );
		foreach ( $blocked as $ip ) {
			$this->assertTrue( AddressGuard::is_blocked_ip( $ip ), $ip );
		}

		$public = array( '93.184.216.34', '8.8.8.8', '172.32.0.1', '100.128.0.1', '2606:4700:4700::1111', '::ffff:93.184.216.34', '2002:5db8:d822::1' );
		foreach ( $public as $ip ) {
			$this->assertFalse( AddressGuard::is_blocked_ip( $ip ), $ip );
		}
	}

	/**
	 * One private answer among many refuses the host.
	 *
	 * @covers TC-WF-044b
	 */
	public function test_hosts_that_point_inside_are_refused(): void {
		$guard = self::guard(
			array(
				'intranet.northwind.example' => array( '192.168.1.20' ),
				'mixed.northwind.example'    => array( '93.184.216.34', '10.0.0.1' ),
				'v6.northwind.example'       => array( '2606:4700:4700::1111', 'fd00::5' ),
				'press.northwind.example'    => array( '93.184.216.34' ),
			)
		);

		foreach ( array( 'http://10.0.0.5/a.png', 'http://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/a.png', 'http://[fd00::1]/a.png', 'http://2130706433/a.png', 'http://0x7f.1/a.png', 'http://localhost/a.png', 'http://media.localhost/a.png', 'https://intranet.northwind.example/a.png', 'https://mixed.northwind.example/a.png', 'https://v6.northwind.example/a.png', 'https://newsroom.example/a.png', 'http://[::ffff:7f00:1]/a.png' ) as $url ) {
			$this->assertSame( 'eorb_url_blocked', self::code( $guard, $url ), $url );
		}

		$checked = $guard->check( 'https://press.northwind.example/lumen-rollout.png' );
		$this->assertSame( 'press.northwind.example', $checked['host'] );
		$this->assertSame( 443, $checked['port'] );
		$this->assertSame( '93.184.216.34', $checked['pin'] );
		$this->assertSame( 'eorb_remote_failed', self::code( $guard, 'https://nowhere.northwind.example/a.png' ), 'A host without an address.' );
	}

	/**
	 * Only http and https on 80 and 443, without credentials.
	 *
	 * @covers TC-WF-044g
	 */
	public function test_schemes_credentials_and_ports_are_refused(): void {
		$guard = self::guard( array( 'press.northwind.example' => array( '93.184.216.34' ) ) );

		foreach ( array( 'file:///etc/passwd', 'ftp://x/a.png', 'gopher://x', 'https://user:pass@press.northwind.example/a.png', 'https://user@press.northwind.example/a.png', 'https://press.northwind.example:8443/a.png', 'http://press.northwind.example:22/a.png', 'javascript:alert(1)', '//press.northwind.example/a.png', 'https://press.northwind.example/a b.png', 'https://' . str_repeat( 'a', 2050 ) . '.example/', '' ) as $url ) {
			$this->assertSame( 'eorb_url_invalid', self::code( $guard, $url ), $url );
		}

		$this->assertSame( '', self::code( $guard, 'https://press.northwind.example:443/a.png?x=1' ) );
		$this->assertSame( '', self::code( $guard, 'http://press.northwind.example:80/a.png' ) );
	}

	/**
	 * A filter can refuse a public address; it can't allow a private one.
	 */
	public function test_the_filter_only_refuses(): void {
		$guard = self::guard( array( 'press.northwind.example' => array( '93.184.216.34' ) ) );

		Filters\expectApplied( 'eorb_remote_media_allowed_url' )->once()->andReturn( false );
		$this->assertSame( 'eorb_url_blocked', self::code( $guard, 'https://press.northwind.example/a.png' ) );
		$this->assertSame( 'eorb_url_blocked', self::code( $guard, 'http://10.0.0.5/a.png' ), 'Refused before the filter runs.' );
	}

	/**
	 * The pin entry keeps the host and brackets IPv6.
	 *
	 * @covers TC-WF-044d
	 */
	public function test_the_pin_keeps_the_host_and_brackets_ipv6(): void {
		$this->assertSame( 'press.northwind.example:443:93.184.216.34', RemoteMediaFetcher::resolve_entry( 'press.northwind.example', 443, '93.184.216.34' ) );
		$this->assertSame( 'press.northwind.example:80:[2606:4700:4700::1111]', RemoteMediaFetcher::resolve_entry( 'press.northwind.example', 80, '2606:4700:4700::1111' ) );
	}
}
