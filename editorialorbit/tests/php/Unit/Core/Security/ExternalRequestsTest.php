<?php
/**
 * `EORB_DISABLE_EXTERNAL_REQUESTS` (EO-CORE-011).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Security;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The filter refuses only EditorialOrbit's own requests, only while the constant is on.
 */
final class ExternalRequestsTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( '__' )->returnArg();
		if ( ! class_exists( 'WP_Error' ) ) {
			require_once dirname( __DIR__ ) . '/Auth/Fixtures/WpError.php';
		}
	}

	/**
	 * A switch with the constant set to a value (null: undefined).
	 *
	 * @param mixed $value Constant value.
	 */
	private static function with( $value ): ExternalRequests {
		return new ExternalRequests( static fn( string $name ) => ExternalRequests::CONSTANT === $name ? $value : null );
	}

	/**
	 * Off unless the constant is set.
	 *
	 * @covers TC-CORE-011
	 */
	public function test_off_by_default(): void {
		$switch = self::with( null );

		$this->assertFalse( $switch->disabled() );
		$this->assertFalse( $switch->filter( false, array( 'user-agent' => 'EditorialOrbit' ), 'https://example.org/' ) );
	}

	/**
	 * With the constant on, every EditorialOrbit user agent is refused.
	 *
	 * @covers TC-CORE-011
	 */
	public function test_blocks_our_user_agents_when_on(): void {
		$switch = self::with( true );

		$this->assertTrue( $switch->disabled() );
		foreach ( array( 'EditorialOrbit', 'EditorialOrbit/1.0; https://lumen.example', 'EditorialOrbit-Pro/1.0; https://lumen.example' ) as $agent ) {
			$result = $switch->filter( false, array( 'user-agent' => $agent ), 'https://example.org/' );
			$this->assertInstanceOf( \WP_Error::class, $result, $agent );
			$this->assertSame( ExternalRequests::ERROR_CODE, $result->get_error_code() );
		}
	}

	public function test_leaves_other_requests_and_earlier_answers_alone(): void {
		$switch = self::with( 'true' );

		$this->assertFalse( $switch->filter( false, array( 'user-agent' => 'WordPress/6.6' ), 'https://api.wordpress.org/' ) );
		$this->assertFalse( $switch->filter( false, array(), 'https://example.org/' ) );
		$earlier = array( 'body' => 'cached' );
		$this->assertSame( $earlier, $switch->filter( $earlier, array( 'user-agent' => 'EditorialOrbit' ), 'https://example.org/' ) );
	}

	public function test_false_values_keep_requests_on(): void {
		foreach ( array( false, 'false', '0', 0, '' ) as $value ) {
			$this->assertFalse( self::with( $value )->disabled(), var_export( $value, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- assertion message.
		}
	}
}
