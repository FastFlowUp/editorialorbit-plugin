<?php
/**
 * Settings › Storage & CDN, secrets and Test connection (EO-STO-001…004).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Storage;

use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Modules\Storage\StorageTab;

/**
 * `/settings/storage` and `/storage/test`.
 */
final class StorageSettingsTest extends StorageTestCase {

	/**
	 * Field validation; nothing stored on failure.
	 *
	 * @covers TC-STO-001b
	 */
	public function test_validation(): void {
		$this->sign_in( 'administrator' );
		foreach ( array( array( 'bucket' => 'ab' ), array( 'bucket' => str_repeat( 'a', 64 ) ), array( 'endpoint' => 'http://minio:9000' ) ) as $values ) {
			$response = $this->call( 'PUT', '/settings/storage', array( 'values' => $values ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $values ) );
			$this->assertSame( 'rest_invalid_param', $response->as_error()->get_error_code() );
		}
		$this->assertSame( 'Enter an https:// URL.', $this->call( 'PUT', '/settings/storage', array( 'values' => array( 'endpoint' => 'http://minio:9000' ) ) )->as_error()->get_error_data()['params']['endpoint'] );
		$this->assertFalse( get_option( StorageTab::OPTION ) );
	}

	/**
	 * Valid values are stored; a blank prefix becomes the default.
	 *
	 * @covers TC-STO-001c
	 */
	public function test_valid_save_defaults_prefix(): void {
		$this->sign_in( 'administrator' );
		$response = $this->call(
			'PUT',
			'/settings/storage',
			array(
				'values' => array(
					'bucket'      => 'eo-test',
					'endpoint'    => FakeS3::ENDPOINT,
					'region'      => 'auto',
					'path_prefix' => '',
					'path_style'  => true,
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wp-content/uploads/', $response->get_data()['values']['path_prefix'] );
	}

	/**
	 * EditorialOrbit Cloud can't be chosen; offload needs a passing test.
	 *
	 * @covers TC-STO-001d
	 * @covers TC-STO-001e
	 */
	public function test_cloud_refused_and_test_required(): void {
		$this->sign_in( 'administrator' );
		$this->assertSame( 400, $this->call( 'PUT', '/settings/storage', array( 'values' => array( 'provider' => 'cloud' ) ) )->get_status() );

		$this->configure( array(), false );
		$toggle = $this->call( 'PUT', '/settings/storage', array( 'values' => array( 'offload_enabled' => true ) ) );
		$this->assertSame( 400, $toggle->get_status() );
		$this->assertSame( 'Run Test connection first.', $toggle->as_error()->get_error_data()['params']['offload_enabled'] );

		$bulk = $this->call( 'POST', '/storage/bulk-offload', array( 'action' => 'start' ) );
		$this->assertSame( 409, $bulk->get_status() );
		$this->assertSame( 'eorb_test_required', $bulk->as_error()->get_error_code() );
	}

	/**
	 * Constants lock their fields, secrets masked; constant wins, then saved again when removed.
	 *
	 * @covers TC-STO-002
	 * @covers TC-STO-002b
	 * @covers TC-STO-002c
	 */
	public function test_constants_win(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'bucket' => 'eo-saved' ), false );

		$this->constants = array(
			'EORB_S3_KEY'      => 'AKIACONSTANTKEY0001',
			'EORB_S3_SECRET'   => 'constant-secret-value-0002',
			'EORB_S3_BUCKET'   => 'eo-const',
			'EORB_S3_ENDPOINT' => FakeS3::ENDPOINT,
			'EORB_CDN_URL'     => FakeS3::CDN,
		);
		$data            = $this->call( 'GET', '/settings/storage' )->get_data();
		$this->assertSame( 'EORB_S3_BUCKET', $data['locked']['bucket'] );
		$this->assertSame( 'eo-const', $data['values']['bucket'] );
		$this->assertSame( FakeS3::CDN, $data['values']['cdn_url'] );
		$this->assertTrue( $data['secrets']['access_key']['locked'] );
		$this->assertSame( '0001', $data['secrets']['access_key']['last4'] );
		$this->assertStringNotContainsString( 'AKIACONSTANTKEY0001', (string) wp_json_encode( $data ) );

		$this->assertSame( 'eo-const', $this->storage()->config()->bucket );
		$locked = $this->call( 'PUT', '/settings/storage', array( 'values' => array( 'bucket' => 'other-bucket' ) ) );
		$this->assertSame( 409, $locked->get_status() );

		unset( $this->constants['EORB_S3_BUCKET'] );
		$this->assertSame( 'eo-saved', $this->storage()->config()->bucket );
	}

	/**
	 * Saved secrets are encrypted, write-only and masked; omitting them keeps them.
	 *
	 * @covers TC-STO-003
	 * @covers TC-STO-003b
	 * @covers TC-STO-003c
	 */
	public function test_secrets_are_encrypted_and_write_only(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array(), false );

		$stored = get_option( StorageTab::OPTION );
		$this->assertStringStartsWith( 'eo1:', $stored['access_key'] );
		$this->assertStringNotContainsString( self::KEY, (string) wp_json_encode( $stored ) );
		$this->assertSame( self::SECRET, ( new Crypto() )->decrypt( $stored['secret'] ) );

		$data = $this->call( 'GET', '/settings/storage' )->get_data();
		$this->assertSame( '3F9A', $data['secrets']['access_key']['last4'] );
		$this->assertSame( 'x2Lq', $data['secrets']['secret']['last4'] );
		$this->assertArrayNotHasKey( 'secret', $data['values'] );
		$this->assertStringNotContainsString( self::SECRET, (string) wp_json_encode( $data ) );

		$this->call(
			'PUT',
			'/settings/storage',
			array(
				'values' => array(
					'secret' => '',
					'bucket' => 'eo-test',
				),
			)
		);
		$this->assertSame( self::SECRET, $this->storage()->config()->secret, 'An empty secret keeps the saved one.' );
	}

	/**
	 * Editors can't reach the tab or the routes.
	 *
	 * @covers TC-STO-003f
	 */
	public function test_editor_is_refused(): void {
		$this->sign_in( 'editor' );
		$this->assertSame( 403, $this->call( 'GET', '/settings/storage' )->get_status() );
		$this->assertSame( 403, $this->call( 'PUT', '/settings/storage', array( 'values' => array() ) )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/storage/test' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/storage/status' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/storage/errors' )->get_status() );
	}

	/**
	 * A passing test: put, read, public URL, delete; the object is gone afterwards.
	 *
	 * @covers TC-STO-004
	 * @covers TC-STO-004d
	 */
	public function test_connection_steps(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array(), false );

		$result = $this->call( 'POST', '/storage/test' )->get_data();
		$this->assertTrue( $result['passed'] );
		$this->assertSame( array( 'put', 'get', 'public_url', 'delete' ), wp_list_pluck( $result['steps'], 'step' ) );
		$this->assertSame( array(), $this->s3->objects, 'The test object is deleted.' );

		$this->call( 'PUT', '/settings/storage', array( 'values' => array( 'cdn_url' => FakeS3::CDN ) ) );
		$this->storage()->flush();
		$with_cdn = $this->call( 'POST', '/storage/test' )->get_data();
		$cdn      = $with_cdn['steps'][3];
		$this->assertSame( 'cdn', $cdn['step'] );
		$this->assertSame( 200, $cdn['http_status'] );

		$this->s3->cdn_status = 403;
		$failing              = $this->call( 'POST', '/storage/test' )->get_data();
		$this->assertFalse( $failing['passed'] );
		$this->assertSame( 403, $failing['steps'][3]['http_status'] );
		$this->assertNotEmpty( $failing['steps'][3]['hint'] );
	}

	/**
	 * Failures name the provider's code with a hint, never 502; later steps are skipped.
	 *
	 * @covers TC-STO-004b
	 * @covers TC-STO-004c
	 */
	public function test_connection_failures(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array(), false );

		foreach ( array( 'SignatureDoesNotMatch', 'NoSuchBucket', 'AccessDenied' ) as $code ) {
			$this->s3->fail_all = $code;
			$response           = $this->call( 'POST', '/storage/test' );
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data();
			$this->assertFalse( $data['passed'] );
			$this->assertSame( $code, $data['steps'][0]['code'] );
			$this->assertNotEmpty( $data['steps'][0]['hint'] );
			$this->assertSame( 'skipped', $data['steps'][1]['code'] );
		}

		$this->s3->fail_all = null;
		$dns                = $this->call( 'POST', '/storage/test', array( 'values' => array( 'endpoint' => 'https://no-such-host.invalid' ) ) )->get_data();
		$this->assertFalse( $dns['passed'] );
		$this->assertContains( $dns['steps'][0]['code'], array( 'dns_failure', 'http_error' ) );
	}

	/**
	 * Unsaved values are tested with the saved secrets; nothing is saved.
	 *
	 * @covers TC-STO-004e
	 */
	public function test_unsaved_values(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array(), false );

		$result = $this->call( 'POST', '/storage/test', array( 'values' => array( 'bucket' => 'other' ) ) )->get_data();
		$this->assertTrue( $result['passed'] );
		$this->assertStringContainsString( '/other/', $this->s3->log[0][1] );
		$this->assertSame( 'eo-test', get_option( StorageTab::OPTION )['bucket'] );
	}
}
