<?php
/**
 * Signed preview links (M1-T93, M1-T94).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Previews;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Previews\PreviewLink;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * HMAC-SHA256 over `post_id.exp` with `wp_salt( 'auth' )`, `eorb_preview_link_ttl`, expiry and
 * tampering.
 *
 * @covers TC-WF-035d
 * @covers TC-WF-034e
 */
final class PreviewLinkTest extends TestCase {

	private const NOW = 1_780_000_000;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_salt' )->justReturn( 'test-auth-salt' );
		Functions\when( 'home_url' )->justReturn( 'https://lumen.test/' );
		Functions\when( 'add_query_arg' )->alias(
			static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args )
		);
	}

	private function link(): PreviewLink {
		return new PreviewLink( static fn(): int => self::NOW );
	}

	public function test_ttl_filter_sets_expiry_and_signature_is_hmac_of_post_and_exp(): void {
		Filters\expectApplied( 'eorb_preview_link_ttl' )->once()->with( 3600 )->andReturn( 600 );

		$link = $this->link()->create( 42 );

		$this->assertSame( self::NOW + 600, $link['expires'] );
		parse_str( (string) substr( $link['url'], (int) strpos( $link['url'], '?' ) + 1 ), $query );
		$this->assertSame( '42', $query['eorb_preview'] );
		$this->assertSame( (string) ( self::NOW + 600 ), $query['eorb_exp'] );
		$this->assertSame( hash_hmac( 'sha256', '42.' . ( self::NOW + 600 ), 'test-auth-salt' ), $query['eorb_sig'] );
		$this->assertStringStartsWith( 'https://lumen.test/?', $link['url'] );
	}

	public function test_default_ttl_is_one_hour_and_filter_is_clamped(): void {
		$this->assertSame( 3600, $this->link()->ttl() );

		Filters\expectApplied( 'eorb_preview_link_ttl' )->andReturn( 5 );
		$this->assertSame( PreviewLink::MIN_TTL, $this->link()->ttl() );
	}

	public function test_valid_expired_and_tampered_links(): void {
		$link = $this->link();
		$exp  = self::NOW + 60;
		$sig  = PreviewLink::sign( 42, $exp );

		$this->assertSame( PreviewLink::VALID, $link->verify( '42', (string) $exp, $sig ) );
		$this->assertSame( PreviewLink::INVALID, $link->verify( '43', (string) $exp, $sig ), 'another post' );
		$this->assertSame( PreviewLink::INVALID, $link->verify( '42', (string) ( $exp + 3600 ), $sig ), 'longer expiry' );
		$this->assertSame( PreviewLink::INVALID, $link->verify( '42', (string) $exp, substr( $sig, 0, 63 ) . ( 'a' === $sig[63] ? 'b' : 'a' ) ), 'changed signature' );
		$this->assertSame( PreviewLink::INVALID, $link->verify( '42', (string) $exp, strtoupper( $sig ) ) );
		$this->assertSame( PreviewLink::INVALID, $link->verify( null, null, null ) );
		$this->assertSame( PreviewLink::INVALID, $link->verify( array( '42' ), (string) $exp, $sig ) );

		$old = self::NOW - 61 * 60 + 3600; // Created 61 minutes ago with a 1-hour link.
		$this->assertSame( PreviewLink::EXPIRED, $link->verify( '42', (string) $old, PreviewLink::sign( 42, $old ) ) );
	}
}
