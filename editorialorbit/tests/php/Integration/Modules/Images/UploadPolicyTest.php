<?php
/**
 * Allowed formats, the largest upload and safe SVG (images.md §3, §8; EO-IMG-002, EO-IMG-011).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Modules\Images\SvgSanitizer;
use EditorialOrbit\Modules\Images\SvgSupport;
use EditorialOrbit\Modules\Images\UploadPolicy;

/**
 * Image optimisation tests.
 *
 * @covers \EditorialOrbit\Modules\Images\UploadPolicy
 * @covers \EditorialOrbit\Modules\Images\SvgSanitizer
 */
final class UploadPolicyTest extends ImagesTestCase {

	/**
	 * Write a file.
	 *
	 * @param string $name  Name.
	 * @param string $bytes Content.
	 */
	private function file( string $name, string $bytes ): string {
		$path = ImageFixtures::path( $name );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test.

		return $path;
	}

	/**
	 * Unticked formats are refused with the allowed list.
	 *
	 * @covers TC-IMG-002
	 */
	public function test_unticked_formats_are_refused_with_the_allowed_list(): void {
		$this->as_admin();
		$this->settings(
			array(
				'formats' => array(
					'jpeg' => true,
					'png'  => true,
					'webp' => true,
					'avif' => false,
					'gif'  => true,
					'svg'  => false,
					'heic' => false,
				),
			)
		);
		$result = $this->upload( ImageFixtures::png( 'ok.png', 40, 40 ) );
		$this->assertIsInt( $result );

		$this->settings(
			array(
				'formats' => array(
					'jpeg' => true,
					'png'  => false,
					'webp' => true,
					'avif' => false,
					'gif'  => true,
					'svg'  => false,
					'heic' => false,
				),
			)
		);
		$refused = $this->upload( ImageFixtures::png( 'no.png', 40, 40 ) );
		$this->assertSame( 'This site doesn\'t accept PNG files. Allowed: JPEG, WebP, GIF.', $refused );
		$this->assertArrayNotHasKey( 'png', get_allowed_mime_types() );

		// The media modal and the uploader send refused formats on, so people read this sentence
		// rather than WordPress's "This file cannot be processed by the web server.".
		$plupload   = array( 'filters' => array( 'mime_types' => array( array( 'extensions' => 'jpg,jpeg,webp,gif,pdf' ) ) ) );
		$extensions = explode( ',', apply_filters( 'plupload_default_settings', $plupload )['filters']['mime_types'][0]['extensions'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		foreach ( array( 'png', 'heic', 'avif', 'jpg', 'pdf' ) as $ext ) {
			$this->assertContains( $ext, $extensions );
		}
	}

	/**
	 * Images over the limit are refused before processing.
	 *
	 * @covers TC-IMG-002c
	 */
	public function test_images_over_the_limit_are_refused_before_processing(): void {
		$this->as_admin();
		$this->settings( array( 'max_upload_mb' => 1 ) );
		$big = ImageFixtures::png( 'big.png', 1200, 1200 );
		$this->assertGreaterThan( MB_IN_BYTES, filesize( $big ) );

		$editors = 0;
		$spy     = static function ( $list ) use ( &$editors ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.listFound -- descriptive parameter name.
			++$editors;
			return $list;
		};
		add_filter( 'wp_image_editors', $spy );
		$refused = $this->upload( $big );
		remove_filter( 'wp_image_editors', $spy );

		$this->assertMatchesRegularExpression( '/^This image is \d+ MB\. The limit is 1 MB\.$/', (string) $refused );
		$this->assertSame( 0, $editors );

		// Other files keep WordPress's own limit.
		$notes = $this->file( 'notes.txt', str_repeat( 'a', 2 * MB_IN_BYTES ) );
		$file  = $this->container()->get( UploadPolicy::class )->prefilter(
			array(
				'name'     => 'notes.txt',
				'tmp_name' => $notes,
				'size'     => filesize( $notes ),
				'error'    => 0,
			)
		);
		$this->assertSame( 0, $file['error'] );
	}

	/**
	 * Mismatched content is refused and the list never widens.
	 *
	 * @covers TC-IMG-002e
	 */
	public function test_mismatched_content_is_refused_and_the_list_never_widens(): void {
		$this->as_admin();
		$refused = $this->upload( $this->file( 'photo.jpg', '<?php echo "x";' ) );
		$this->assertIsString( $refused );

		$fake_heic = $this->container()->get( UploadPolicy::class )->check_filetype(
			array(
				'ext'             => 'heic',
				'type'            => 'image/heic',
				'proper_filename' => false,
			),
			ImageFixtures::jpeg_gps( 'photo.heic', 40, 40 ),
			'photo.heic',
			array( 'heic' => 'image/heic' )
		);
		$this->assertFalse( $fake_heic['type'] );

		$html_svg = $this->container()->get( UploadPolicy::class )->check_filetype(
			array(
				'ext'             => 'svg',
				'type'            => 'image/svg+xml',
				'proper_filename' => false,
			),
			$this->file( 'logo.svg', '<html><body>hi</body></html>' ),
			'logo.svg',
			array( 'svg' => 'image/svg+xml' )
		);
		$this->assertFalse( $html_svg['type'] );

		// With SVG off nobody gets an svg MIME type.
		$this->assertNotContains( 'image/svg+xml', get_allowed_mime_types() );
	}

	/**
	 * Svg uploads are sanitised for the chosen roles.
	 *
	 * @covers TC-IMG-011c
	 * @covers TC-IMG-011d
	 * @covers TC-IMG-011e
	 * @covers TC-IMG-011f
	 * @covers TC-IMG-001u
	 * @covers TC-IMG-001v
	 */
	public function test_svg_uploads_are_sanitised_for_the_chosen_roles(): void {
		$this->settings(
			array(
				'formats' => array(
					'jpeg' => true,
					'png'  => true,
					'webp' => true,
					'avif' => false,
					'gif'  => true,
					'svg'  => true,
					'heic' => false,
				),
			)
		);
		$hostile = $this->file( 'hostile.svg', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 240 80" onload="alert(1)"><script>alert(2)</script><use xlink:href="https://evil.example/s.svg#a"/><rect width="240" height="80" fill="#123"/></svg>' );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertIsString( $this->upload( $hostile ) );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$id = $this->upload_ok( $hostile );

		$stored = (string) file_get_contents( get_attached_file( $id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test.
		$this->assertStringNotContainsString( '<script', $stored );
		$this->assertStringNotContainsString( 'onload', $stored );
		$this->assertStringNotContainsString( 'evil.example', $stored );
		$this->assertStringContainsString( '<rect', $stored );

		$src = wp_get_attachment_image_src( $id, 'full' );
		$this->assertSame( array( 240, 80 ), array( $src[1], $src[2] ) );
		$js = wp_prepare_attachment_for_js( $id );
		$this->assertSame( 240, $js['width'] );
		$this->assertSame( array(), wp_get_attachment_metadata( $id )['sizes'] );
		$this->assertTrue( SvgSupport::is_svg( $id ) );

		foreach ( array( '<svg xmlns="http://www.w3.org/2000/svg"><rect', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' ) as $i => $bad ) {
			$this->assertSame( 'This SVG has content we can\'t make safe.', $this->upload( $this->file( "bad-$i.svg", $bad ) ) );
		}
	}

	/**
	 * Sanitiser removes hostile parts and keeps safe ones.
	 *
	 * @covers TC-IMG-011
	 */
	public function test_sanitiser_removes_hostile_parts_and_keeps_safe_ones(): void {
		$svg = new SvgSanitizer();
		$out = (string) $svg->sanitize(
			'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10" preserveAspectRatio="xMidYMid">'
			. '<defs><linearGradient id="g"><stop offset="0"/></linearGradient><clipPath id="c"><rect width="5" height="5"/></clipPath><mask id="m"><rect width="5" height="5"/></mask></defs>'
			. '<style>@import url(https://evil.example/x.css); rect{fill:url(https://evil.example/x.png)} circle{fill:url(#g)}</style>'
			. '<script>alert(1)</script><foreignObject><div>x</div></foreignObject>'
			. '<rect width="10" height="10" onclick="x()" onmouseover="y()" fill="url(#g)"/>'
			. '<a xlink:href="javascript:alert(1)"><circle r="2"/></a>'
			. '<image href="data:text/html;base64,PHNjcmlwdD4=" width="1" height="1"/>'
			. '<image href="data:image/png;base64,iVBORw0KGgo=" width="1" height="1"/>'
			. '<use href="#icon"/></svg>'
		);

		foreach ( array( '<script', 'foreignObject', 'onclick', 'onmouseover', 'javascript:', 'data:text/html', '@import', 'evil.example' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $out, $gone );
		}
		foreach ( array( 'data:image/png', '#icon', 'linearGradient', 'clipPath', 'mask', 'viewBox', 'preserveAspectRatio' ) as $kept ) {
			$this->assertStringContainsString( $kept, $out, $kept );
		}
		$this->assertStringNotContainsString( "\n", $out );
	}

	/**
	 * Entities are never expanded.
	 *
	 * @covers TC-IMG-011b
	 */
	public function test_entities_are_never_expanded(): void {
		$svg     = new SvgSanitizer();
		$started = microtime( true );
		$bomb    = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;&b;&b;">]><svg xmlns="http://www.w3.org/2000/svg"><text>&c;</text></svg>';
		$this->assertNull( $svg->sanitize( $bomb ) );
		$this->assertNull( $svg->sanitize( '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>' ) );
		$this->assertLessThan( 2.0, microtime( true ) - $started );
	}
}
