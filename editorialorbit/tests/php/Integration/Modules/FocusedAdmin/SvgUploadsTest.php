<?php
/**
 * SVG logos and favicons are cleaned before WordPress stores them.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\FocusedAdmin;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Modules\FocusedAdmin\SvgSanitizer;
use EditorialOrbit\Modules\FocusedAdmin\SvgUploads;
use WP_UnitTestCase;

/**
 * EO-ADM-006 and EO-ADM-007 (SVG files).
 */
final class SvgUploadsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
	}

	/**
	 * Scripts, event handlers, foreign objects and outside links are removed; drawing stays.
	 *
	 * @covers TC-ADM-006e
	 */
	public function test_sanitizer_removes_active_content(): void {
		$dirty = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10" onload="alert(1)">'
			. '<script>alert(1)</script>'
			. '<foreignObject><iframe src="https://evil.example"></iframe></foreignObject>'
			. '<a href="javascript:alert(1)"><rect width="5" height="5"/></a>'
			. '<use xlink:href="https://evil.example/x.svg#a"/>'
			. '<circle cx="5" cy="5" r="4" fill="url(#g)" style="fill:url(https://evil.example/x)" onclick="alert(1)"/>'
			. '<linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient>'
			. '</svg>';

		$clean = (string) SvgSanitizer::sanitize( $dirty );

		$this->assertStringContainsString( '<circle', $clean );
		$this->assertStringContainsString( 'fill="url(#g)"', $clean );
		$this->assertStringContainsString( 'viewBox="0 0 10 10"', $clean );
		foreach ( array( '<script', 'onload', 'onclick', 'foreignObject', 'iframe', 'javascript:', 'evil.example', '<a' ) as $bad ) {
			$this->assertStringNotContainsString( $bad, $clean, $bad );
		}
		$this->assertSame( $clean, SvgSanitizer::sanitize( $clean ), 'cleaning twice changes nothing' );
	}

	/**
	 * DOCTYPE and entities (XXE, billion laughs) and non-SVG files are refused.
	 *
	 * @covers TC-ADM-006e
	 */
	public function test_sanitizer_refuses_entities_and_other_files(): void {
		$this->assertNull( SvgSanitizer::sanitize( '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg>&x;</svg>' ) );
		$this->assertNull( SvgSanitizer::sanitize( '<html><body>hi</body></html>' ) );
		$this->assertNull( SvgSanitizer::sanitize( 'not xml' ) );
	}

	/**
	 * Only people who manage settings may upload SVG; the upload is rewritten in place.
	 *
	 * @covers TC-ADM-006e
	 * @covers TC-SET-012b
	 */
	public function test_uploads(): void {
		$uploads = new SvgUploads();

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertArrayNotHasKey( 'svg', $uploads->mimes( array(), $author ) );
		$this->assertSame( 'image/svg+xml', $uploads->mimes( array(), $admin )['svg'] );

		$tmp = wp_tempnam( 'logo.svg' );
		file_put_contents( $tmp, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$file = $uploads->prefilter(
			array(
				'name'     => 'logo.svg',
				'tmp_name' => $tmp,
				'size'     => 100,
			)
		);
		$this->assertArrayNotHasKey( 'error', $file );
		$stored = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$this->assertStringNotContainsString( 'script', $stored );
		$this->assertSame( strlen( $stored ), $file['size'] );

		$type = $uploads->filetype(
			array(
				'ext'             => false,
				'type'            => false,
				'proper_filename' => false,
			),
			$tmp,
			'logo.svg',
			array( 'svg' => 'image/svg+xml' )
		);
		$this->assertSame( 'image/svg+xml', $type['type'] );

		file_put_contents( $tmp, '<!DOCTYPE svg><svg/>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$refused = $uploads->prefilter(
			array(
				'name'     => 'bad.svg',
				'tmp_name' => $tmp,
			)
		);
		$this->assertArrayHasKey( 'error', $refused );
		unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test clean-up.
	}
}
