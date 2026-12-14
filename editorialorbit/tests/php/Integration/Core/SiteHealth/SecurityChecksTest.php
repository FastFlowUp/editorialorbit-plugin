<?php
/**
 * Site Health security checks (M6-T33, EO-SEC-008).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\SiteHealth;

use EditorialOrbit\Core\SiteHealth\SecurityChecks;
use EditorialOrbit\Modules\Sso\SiteHealth\SsoChecks;
use EditorialOrbit\Modules\Sso\SsoSettings;
use WP_UnitTestCase;

/**
 * Direct and loopback checks, the 12-hour cache and our admin page headers.
 */
final class SecurityChecksTest extends WP_UnitTestCase {

	/**
	 * Loopback requests seen.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $requests = array();

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		delete_transient( SecurityChecks::CACHE );
		$this->requests = array();
		unset( $_SERVER['HTTPS'] );
		parent::tear_down();
	}

	/**
	 * Answer loopback requests with given headers and status.
	 *
	 * @param array<string, string> $headers Headers.
	 * @param int                   $status  Status.
	 */
	private function loopback( array $headers, int $status = 200 ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $headers, $status ) {
				unset( $pre );
				$this->requests[] = array( (string) ( $args['method'] ?? 'GET' ), (string) $url );
				return array(
					'headers'  => $headers,
					'body'     => '',
					'response' => array(
						'code'    => $status,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	/**
	 * Admin over plain HTTP is Critical.
	 *
	 * @covers TC-SEC-008
	 */
	public function test_https_admin(): void {
		$result = SecurityChecks::https_admin();
		if ( defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN ) {
			$this->assertSame( 'good', $result['status'] );
			return;
		}
		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( 'Your admin pages aren\'t served over HTTPS', $result['label'] );
		$this->assertStringContainsString( 'FORCE_SSL_ADMIN', $result['description'] );

		$_SERVER['HTTPS'] = 'on';
		$this->assertSame( 'good', SecurityChecks::https_admin()['status'] );
	}

	/**
	 * Missing headers: one Recommended result with suggested values, one request, cached.
	 *
	 * @covers TC-SEC-008b
	 */
	public function test_headers_listed_and_cached(): void {
		$this->loopback( array( 'content-type' => 'text/html' ) );

		$first  = SecurityChecks::headers_result();
		$second = SecurityChecks::headers_result();

		$this->assertSame( 'recommended', $first['status'] );
		$this->assertStringContainsString( 'X-Content-Type-Options: nosniff', $first['description'] );
		$this->assertStringContainsString( 'Referrer-Policy: strict-origin-when-cross-origin', $first['description'] );
		$this->assertStringContainsString( 'X-Frame-Options: SAMEORIGIN', $first['description'] );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->requests, 'One loopback request, then the 12-hour cache.' );

		$this->assertSame(
			array( 'Strict-Transport-Security' => 'max-age=31536000' ),
			SecurityChecks::missing_headers(
				array(
					'x-content-type-options'  => 'nosniff',
					'referrer-policy'         => 'no-referrer',
					'content-security-policy' => "frame-ancestors 'self'",
				),
				true
			)
		);
	}

	/**
	 * Our admin pages send the three headers; other pages don't.
	 *
	 * @covers TC-SEC-008c
	 */
	public function test_admin_headers(): void {
		$this->assertSame(
			array(
				'X-Frame-Options'        => 'SAMEORIGIN',
				'X-Content-Type-Options' => 'nosniff',
				'Referrer-Policy'        => 'strict-origin-when-cross-origin',
			),
			SecurityChecks::admin_headers()
		);
		set_current_screen( 'dashboard' );
		$_GET['page'] = 'eorb-home';
		$this->assertTrue( SecurityChecks::is_our_admin_page() );
		$_GET['page'] = 'other-plugin';
		$this->assertFalse( SecurityChecks::is_our_admin_page() );
		unset( $_GET['page'] );
		set_current_screen( 'front' );
	}

	/**
	 * File editing, error display in production and the encryption key.
	 *
	 * @covers TC-SEC-008d
	 */
	public function test_constants_checks(): void {
		$this->assertSame( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ? 'good' : 'recommended', SecurityChecks::file_edit()['status'] );
		$this->assertContains( SecurityChecks::debug_display()['status'], array( 'good', 'recommended' ) );

		$this->assertSame( 'good', SecurityChecks::encryption_key()['status'], 'No secret saved: nothing to say.' );
		update_option( 'eorb_settings_sites', array( 'master_keys' => array( 'secret_key' => 'eo1:abc' ) ) );
		$expected = defined( 'EORB_ENCRYPTION_KEY' ) ? 'good' : 'recommended';
		$this->assertSame( $expected, SecurityChecks::encryption_key()['status'] );
		delete_option( 'eorb_settings_sites' );
	}

	/**
	 * A readable export folder is Critical.
	 *
	 * @covers TC-SEC-008e
	 */
	public function test_protected_dirs(): void {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'editorialorbit/exports/';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . 'probe.csv', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$this->loopback( array(), 200 );

		$result = SecurityChecks::protected_dirs_result();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'uploads/editorialorbit/exports/', $result['description'] );
		$this->assertSame( 'HEAD', $this->requests[0][0] );
		unlink( $dir . 'probe.csv' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.

		delete_transient( SecurityChecks::CACHE );
		remove_all_filters( 'pre_http_request' );
		$this->loopback( array(), 403 );
		$this->assertSame( 'good', SecurityChecks::protected_dirs_result()['status'] );
	}

	/**
	 * Require SSO off with an active connection, and an untried emergency admin.
	 *
	 * @covers TC-SEC-008f
	 */
	public function test_sso_checks(): void {
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => self::factory()->user->create( array( 'role' => 'administrator' ) ) ) );
		$result = SsoChecks::emergency_admin();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '180 days', $result['description'] );

		update_option( SsoChecks::LAST_EMERGENCY, time() - DAY_IN_SECONDS );
		add_filter( 'eorb_sso_two_factor_active', '__return_true' );
		$this->assertSame( 'good', SsoChecks::emergency_admin()['status'] );

		$this->assertContains( SsoChecks::sso_require()['status'], array( 'good', 'recommended' ) );
		update_option( SsoSettings::OPTION, array( 'require_sso' => true ) );
		$this->assertSame( 'good', SsoChecks::sso_require()['status'], 'Required, or nothing set up.' );
		delete_option( SsoSettings::OPTION );
		delete_option( SsoChecks::LAST_EMERGENCY );
		delete_option( 'eorb_settings_auth' );
	}

	/**
	 * The checks add nothing to the front end.
	 *
	 * @covers TC-SEC-008g
	 */
	public function test_nothing_on_front_end(): void {
		$tests = SecurityChecks::tests( array() );
		$this->assertArrayHasKey( 'eorb_sec_https_admin', $tests['direct'] );
		$this->assertSame( 'eo-sec-headers', $tests['async']['eorb_sec_headers']['test'] );

		ob_start();
		wp_head();
		$head = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'eorb_sec', $head );
		$this->assertStringNotContainsString( 'eo-sec', $head );
		$this->assertFalse( SecurityChecks::is_our_admin_page() );
	}
}
