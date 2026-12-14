<?php
/**
 * Cloud routes answer 401/403 before 400 (R721): no `required` args WordPress would check first.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

/**
 * Permission first, then the body.
 *
 * @covers \EditorialOrbit\Modules\Cloud\Rest\CloudController
 * @covers \EditorialOrbit\Modules\Cloud\Rest\PushController
 */
final class CloudPermissionOrderTest extends CloudTestCase {

	/**
	 * Signed out with an empty body: 401, never 400.
	 */
	public function test_signed_out_gets_401_before_400(): void {
		wp_set_current_user( 0 );
		foreach ( array( array( 'POST', '/cloud/connect' ), array( 'PATCH', '/cloud/services' ), array( 'GET', '/cloud/challenge' ), array( 'POST', '/cloud/push' ) ) as $call ) {
			$this->assertSame( 401, $this->rest( $call[0], $call[1] )->get_status(), implode( ' ', $call ) );
		}
	}

	/**
	 * A subscriber: 403 before 400.
	 */
	public function test_subscriber_gets_403_before_400(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( array( array( 'POST', '/cloud/connect' ), array( 'PATCH', '/cloud/services' ) ) as $call ) {
			$this->assertSame( 403, $this->rest( $call[0], $call[1] )->get_status(), implode( ' ', $call ) );
		}
	}

	/**
	 * An administrator without the fields: 400 from the callback.
	 */
	public function test_admin_without_fields_gets_400(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$connect = $this->rest( 'POST', '/cloud/connect' );
		$this->assertSame( 400, $connect->get_status() );
		$this->assertSame( 'rest_invalid_param', $connect->get_data()['code'] ?? '' );
		$this->assertSame( 400, $this->rest( 'PATCH', '/cloud/services' )->get_status() );
	}
}
