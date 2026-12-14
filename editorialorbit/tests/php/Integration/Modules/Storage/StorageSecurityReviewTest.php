<?php
/**
 * Fixes from the Storage & CDN part of the M3-T30 security review (R976,
 * docs/05-qa/storage-brand-rules-security-review.md).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Storage;

use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Modules\Storage\Offload\OffloadService;
use EditorialOrbit\Modules\Storage\S3\StorageAddress;

/**
 * Unsaved test values, reserved addresses, the kill switch and paths outside uploads.
 */
final class StorageSecurityReviewTest extends StorageTestCase {

	/**
	 * Every address the site tried to call (seen before core's own URL check).
	 *
	 * @var list<array{url: string, agent: string}>
	 */
	private array $calls = array();

	public function set_up(): void {
		parent::set_up();
		StorageAddress::flush();
		$this->calls = array();
		add_filter( 'pre_http_request', array( $this, 'spy' ), 0, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'spy' ), 0 );
		StorageAddress::flush();
		parent::tear_down();
	}

	/**
	 * `pre_http_request` spy.
	 *
	 * @param mixed  $pre  Short-circuit.
	 * @param mixed  $args Arguments.
	 * @param string $url  Address.
	 * @return mixed
	 */
	public function spy( $pre, $args, $url ) {
		$this->calls[] = array(
			'url'   => (string) $url,
			'agent' => is_array( $args ) ? (string) ( $args['user-agent'] ?? '' ) : '',
		);

		return $pre;
	}

	/**
	 * The offload service.
	 */
	private function offload(): OffloadService {
		return $this->get( OffloadService::class );
	}

	/**
	 * Hosts the site tried to call.
	 *
	 * @return list<string>
	 */
	private function hosts(): array {
		return array_map( static fn( array $c ): string => (string) wp_parse_url( $c['url'], PHP_URL_HOST ), $this->calls );
	}

	/**
	 * Unsaved values pass the same checks as saving them: an http CDN address, a region that
	 * rewrites the host, a bucket with a slash are refused before any request.
	 *
	 * @covers TC-STO-004e
	 */
	public function test_unsaved_values_are_checked_like_saved_ones(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array(), false );
		$this->calls = array();

		foreach ( array(
			array( 'cdn_url' => 'http://169.254.169.254/latest/meta-data/?x=' ),
			array( 'region' => '@evil.example/' ),
			array( 'bucket' => 'a/../b' ),
			array( 'endpoint' => 'http://minio.eo.test' ),
		) as $values ) {
			$response = $this->call( 'POST', '/storage/test', array( 'values' => $values ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $values ) );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}
		$this->assertSame( array(), $this->calls, 'Nothing was requested.' );
	}

	/**
	 * An https address on a reserved network (the metadata address, IPv6 loopback, carrier-grade
	 * NAT) is never called, as the endpoint or as the CDN address.
	 *
	 * @covers TC-STO-004b
	 */
	public function test_reserved_addresses_are_never_called(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array(), false );

		$this->calls = array();
		$result      = $this->call( 'POST', '/storage/test', array( 'values' => array( 'cdn_url' => 'https://169.254.169.254' ) ) )->get_data();
		$this->assertFalse( $result['passed'] );
		$this->assertSame( 'address_refused', $result['steps'][3]['code'] );
		$this->assertNotContains( '169.254.169.254', $this->hosts() );

		foreach ( array( 'https://[::1]', 'https://100.64.0.1', 'https://0x7f.1' ) as $endpoint ) {
			$this->calls = array();
			$result      = $this->call( 'POST', '/storage/test', array( 'values' => array( 'endpoint' => $endpoint ) ) )->get_data();
			$this->assertFalse( $result['passed'], $endpoint );
			$this->assertSame( 'address_refused', $result['steps'][0]['code'], $endpoint );
			$this->assertSame( array(), $this->calls, $endpoint );
		}

		$this->assertTrue( StorageAddress::refused( 'https://169.254.169.254/' ) );
		$this->assertFalse( StorageAddress::refused( FakeS3::ENDPOINT . '/' ), 'A name that does not resolve is left to the transport.' );
	}

	/**
	 * Storage requests say they are EditorialOrbit's, so EORB_DISABLE_EXTERNAL_REQUESTS stops them.
	 */
	public function test_storage_requests_follow_the_kill_switch(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array(), false );

		$this->calls = array();
		$this->assertTrue( $this->storage()->test()['passed'] );
		$this->assertNotEmpty( $this->calls );
		foreach ( $this->calls as $call ) {
			$this->assertStringStartsWith( ExternalRequests::USER_AGENT, $call['agent'], $call['url'] );
		}

		// The fake service answers whatever ran before it, so look at what the switch decided.
		$refused = array();
		$late    = static function ( $pre, $args, $url ) use ( &$refused ) {
			if ( $pre instanceof \WP_Error && ExternalRequests::ERROR_CODE === $pre->get_error_code() ) {
				$refused[] = (string) $url;
			}
			return $pre;
		};
		$switch  = new ExternalRequests( static fn( string $name ) => ExternalRequests::CONSTANT === $name ? true : null );
		$switch->register();
		add_filter( 'pre_http_request', $late, 5, 3 );
		try {
			$this->storage()->test();
			$this->assertNotEmpty( $refused, 'The kill switch refused the storage requests.' );
			$this->assertSame( (string) wp_parse_url( FakeS3::ENDPOINT, PHP_URL_HOST ), (string) wp_parse_url( $refused[0], PHP_URL_HOST ) );
		} finally {
			remove_filter( 'pre_http_request', array( $switch, 'filter' ), 1 );
			remove_filter( 'pre_http_request', $late, 5 );
		}
	}

	/**
	 * Attachment metadata naming a file outside uploads is never read, uploaded or deleted.
	 *
	 * @covers TC-STO-005b
	 */
	public function test_paths_outside_uploads_are_ignored(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );

		$basedir = wp_upload_dir( null, false )['basedir'];
		$outside = dirname( $basedir ) . '/eorb-escape-' . wp_generate_password( 6, false ) . '.txt';
		file_put_contents( $outside, 'outside uploads' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		$id   = $this->upload();
		$meta = wp_get_attachment_metadata( $id );
		$this->assertIsArray( $meta );
		$meta['sizes']['thumbnail']['file'] = '../../' . basename( dirname( $basedir ) ) . '/' . basename( $outside );
		$meta['original_image']             = '../' . basename( $outside );
		wp_update_attachment_metadata( $id, $meta );

		$files = $this->offload()->files( $id, 'wp-content/uploads/' );
		foreach ( $files as $file ) {
			$this->assertStringNotContainsString( '..', $file['path'] );
			$this->assertStringNotContainsString( '..', $file['key'] );
		}

		$this->offload()->run( array( 'attachment_id' => $id ) );
		$this->assertFileExists( $outside, 'Remove-local left the file outside uploads alone.' );
		$this->assertNotContains( 'outside uploads', $this->s3->objects, 'The file outside uploads was not uploaded.' );
		wp_delete_file( $outside );

		$this->assertFalse( OffloadService::safe_relative( '../wp-config.php' ) );
		$this->assertFalse( OffloadService::safe_relative( '2026/12/..\\..\\x.jpg' ) );
		$this->assertFalse( OffloadService::safe_relative( '/etc/passwd' ) );
		$this->assertFalse( OffloadService::safe_relative( 'phar://x.jpg' ) );
		$this->assertTrue( OffloadService::safe_relative( '2026/12/a..b.jpg' ) );

		update_post_meta( $id, '_wp_attached_file', '../../wp-config.php' );
		$this->assertSame( array(), $this->offload()->files( $id, '' ) );
	}
}
