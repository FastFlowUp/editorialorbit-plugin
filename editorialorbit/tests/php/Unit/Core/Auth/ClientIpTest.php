<?php
/**
 * ClientIp: REMOTE_ADDR, trusted proxies, X-Forwarded-For and IPv6 grouping.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Auth;

use EditorialOrbit\Core\Auth\Limits\ClientIp;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-AUTH-007 (client IP behind a proxy).
 */
final class ClientIpTest extends TestCase {

	/**
	 * Without `EORB_TRUSTED_PROXIES`, the header is ignored; with the proxy listed, the client
	 * behind it is used; a spoofed header from an untrusted address is ignored.
	 *
	 * @covers TC-AUTH-007d
	 */
	public function test_forwarded_for_only_from_trusted_proxies(): void {
		$server = array(
			'REMOTE_ADDR'          => '10.0.0.1',
			'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
		);

		$this->assertSame( '10.0.0.1', ( new ClientIp( $server ) )->get() );
		$this->assertSame( '1.2.3.4', ( new ClientIp( $server, '10.0.0.1' ) )->get() );

		$spoofed = array(
			'REMOTE_ADDR'          => '203.0.113.9',
			'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
		);
		$this->assertSame( '203.0.113.9', ( new ClientIp( $spoofed, '10.0.0.1' ) )->get() );
	}

	/**
	 * The walk goes right to left and skips every trusted hop, CIDR ranges included.
	 *
	 * @covers TC-AUTH-007d
	 */
	public function test_rightmost_untrusted_hop_wins(): void {
		$server = array(
			'REMOTE_ADDR'          => '10.0.0.1',
			'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 1.2.3.4, 10.0.0.7',
		);

		$this->assertSame( '1.2.3.4', ( new ClientIp( $server, '10.0.0.0/24' ) )->get() );
	}

	/**
	 * A malformed hop ends the walk at the proxy; a missing REMOTE_ADDR gives the unknown address.
	 */
	public function test_malformed_values(): void {
		$server = array(
			'REMOTE_ADDR'          => '10.0.0.1',
			'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
		);

		$this->assertSame( '10.0.0.1', ( new ClientIp( $server, '10.0.0.1' ) )->get() );
		$this->assertSame( ClientIp::UNKNOWN, ( new ClientIp( array() ) )->get() );
	}

	/**
	 * IPv6 addresses count by their /64 prefix; IPv4 as they are.
	 */
	public function test_ipv6_grouped_by_64(): void {
		$this->assertSame( '2001:db8:1:2::/64', ClientIp::group( '2001:db8:1:2:aaaa:bbbb:cccc:dddd' ) );
		$this->assertSame( ClientIp::group( '2001:db8:1:2::1' ), ClientIp::group( '2001:db8:1:2:ffff::9' ) );
		$this->assertSame( '192.0.2.10', ClientIp::group( '192.0.2.10' ) );
	}

	/**
	 * IPv4-mapped IPv6 (dual-stack servers) counts as the IPv4 address and matches IPv4 proxies.
	 */
	public function test_ipv4_mapped_addresses_are_unmapped(): void {
		$this->assertSame( '198.51.100.7', ( new ClientIp( array( 'REMOTE_ADDR' => '::ffff:198.51.100.7' ) ) )->get() );

		$server = array(
			'REMOTE_ADDR'          => '::ffff:10.0.0.1',
			'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
		);
		$this->assertSame( '203.0.113.9', ( new ClientIp( $server, '10.0.0.0/8' ) )->get() );
	}

	/**
	 * Lists show a partly hidden address only.
	 */
	public function test_mask_hides_the_host_part(): void {
		$this->assertSame( '192.0.2.x', ClientIp::mask( '192.0.2.10' ) );
		$this->assertSame( '2001:db8:1:2::/64', ClientIp::mask( '2001:db8:1:2::5' ) );
	}

	/**
	 * CIDR matching for both families.
	 */
	public function test_in_range(): void {
		$this->assertTrue( ClientIp::in_range( '173.245.48.5', '173.245.48.0/20' ) );
		$this->assertFalse( ClientIp::in_range( '173.245.64.1', '173.245.48.0/20' ) );
		$this->assertTrue( ClientIp::in_range( '2400:cb00::1', '2400:cb00::/32' ) );
		$this->assertFalse( ClientIp::in_range( '1.2.3.4', '2400:cb00::/32' ) );
		$this->assertFalse( ClientIp::in_range( '1.2.3.4', '1.2.3.0/abc' ) );
	}
}
