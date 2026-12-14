<?php
/**
 * RateLimiter: salted keys, fixed windows and the limits filter.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Auth;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-AUTH-007.
 */
final class RateLimiterTest extends TestCase {

	/**
	 * Fake transient store.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = array();

	/**
	 * Current fake time.
	 *
	 * @var int
	 */
	private int $now = 1_800_000_000;

	protected function set_up(): void {
		parent::set_up();

		$this->store = array();

		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->store[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->store[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( string $key ): bool {
				unset( $this->store[ $key ] );
				return true;
			}
		);
	}

	/**
	 * A limiter on the fake clock.
	 */
	private function limiter(): RateLimiter {
		return new RateLimiter( fn(): int => $this->now );
	}

	/**
	 * Stored names are salted SHA-256 hashes: no raw IP address or email in them.
	 *
	 * @covers TC-AUTH-007g
	 */
	public function test_keys_are_salted_hashes(): void {
		$limiter = $this->limiter();
		$limiter->hit( 'ua', 'name:maya@lumen.com|203.0.113.7', 900 );
		$limiter->hit( 'ip', '203.0.113.7', 900 );

		$this->assertCount( 2, $this->store );

		foreach ( array_keys( $this->store ) as $key ) {
			$this->assertMatchesRegularExpression( '/^eorb_auth_rl_(ua|ip)_[a-f0-9]{64}$/', $key );
			$this->assertStringNotContainsString( '203.0.113.7', $key );
			$this->assertStringNotContainsString( 'maya', $key );
		}

		$this->assertSame( hash( 'sha256', '203.0.113.7test-salt' ), substr( $limiter->key( 'ip', '203.0.113.7' ), strlen( 'eorb_auth_rl_ip_' ) ) );

		foreach ( $this->store as $value ) {
			$this->assertSame( array( 'count', 'start' ), array_keys( $value ) );
		}
	}

	/**
	 * Counts grow within a window and start again after it.
	 */
	public function test_fixed_window(): void {
		$limiter = $this->limiter();

		$this->assertSame( 1, $limiter->hit( 'ua', 'x', 900 ) );
		$this->assertSame( 2, $limiter->hit( 'ua', 'x', 900 ) );

		$this->now += 899;
		$this->assertSame( 3, $limiter->hit( 'ua', 'x', 900 ) );

		$this->now += 1;
		$this->assertSame( 1, $limiter->hit( 'ua', 'x', 900 ) );

		$limiter->clear( 'ua', 'x' );
		$this->assertSame( 0, $limiter->count( 'ua', 'x' ) );
	}

	/**
	 * Named limits: forgot password allows 3 an hour per account; the 4th is refused.
	 */
	public function test_attempt_against_a_named_limit(): void {
		$limiter = $this->limiter();

		$this->assertTrue( $limiter->attempt( 'lost_password_account', 'user:7' ) );
		$this->assertTrue( $limiter->attempt( 'lost_password_account', 'user:7' ) );
		$this->assertTrue( $limiter->attempt( 'lost_password_account', 'user:7' ) );
		$this->assertTrue( $limiter->is_exhausted( 'lost_password_account', 'user:7' ) );
		$this->assertFalse( $limiter->attempt( 'lost_password_account', 'user:7' ) );

		$this->now += 3600;
		$this->assertTrue( $limiter->attempt( 'lost_password_account', 'user:7' ) );
	}

	/**
	 * The filter can lower a limit but never raise it above four times the default.
	 */
	public function test_filter_caps_limits(): void {
		Filters\expectApplied( 'eorb_auth_rate_limits' )->once()->andReturnUsing(
			static function ( array $limits ): array {
				$limits['login_ip']['limit']           = 5;
				$limits['sign_in_link_email']['limit'] = 1000;
				return $limits;
			}
		);

		$limits = $this->limiter()->limits();

		$this->assertSame( 5, $limits['login_ip']['limit'] );
		$this->assertSame( 12, $limits['sign_in_link_email']['limit'] );
		$this->assertSame( 3, $limits['lost_password_account']['limit'] );
	}
}
