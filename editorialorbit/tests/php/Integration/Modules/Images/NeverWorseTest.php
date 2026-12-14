<?php
/**
 * Never worse than the upload, and IPTC read before details are removed (EO-IMG-004, EO-IMG-005).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Modules\Images\ImageState;

/**
 * Upload pipeline edge cases.
 *
 * @covers \EditorialOrbit\Modules\Images\Pipeline
 * @covers \EditorialOrbit\Modules\Images\MetadataStripper
 */
final class NeverWorseTest extends ImagesTestCase {

	/**
	 * A heavily compressed upload: the re-encoded main file and sizes come out bigger than their
	 * sources, so the sources are kept and nothing gets bigger.
	 *
	 * @covers TC-IMG-004b
	 */
	public function test_bigger_results_keep_their_sources(): void {
		$this->as_admin();
		// A stand-in for an editor whose saved files are bigger than their sources: the upload
		// is crushed (and not resized, so its bytes stay the main file) and sizes are saved at
		// the highest quality.
		$best   = static fn() => 100;
		add_filter( 'wp_editor_set_quality', $best, 99 );
		$path   = ImageFixtures::jpeg_gps( 'crushed.jpg', 2000, 1400, 1, 2 );
		$upload = (int) filesize( $path );
		$id     = $this->upload_ok( $path );
		remove_filter( 'wp_editor_set_quality', $best, 99 );

		$state = ImageState::get( $id );
		$this->assertNotNull( $state );
		$this->assertNotSame( array(), $state['kept_source'], (string) wp_json_encode( $state ) );
		$this->assertLessThanOrEqual( $state['before_bytes'], $state['after_bytes'], 'Never worse than the upload.' );
		$this->assertLessThanOrEqual( $upload, $state['after_bytes'] );

		$files = $this->files( $id );
		$main  = (int) filesize( $files['main'] );
		foreach ( (array) $files['meta']['sizes'] as $name => $size ) {
			$this->assertLessThanOrEqual( $main, (int) filesize( dirname( $files['main'] ) . '/' . $size['file'] ), "Size $name is never bigger than the main file." );
		}
		foreach ( array_diff( $state['kept_source'], array( 'full' ) ) as $dropped ) {
			$this->assertArrayNotHasKey( $dropped, (array) $files['meta']['sizes'], "The bigger $dropped is dropped; the main file serves it." );
		}
	}

	/**
	 * A heavily compressed upload over the resize limit: the resized `-scaled` main file comes out
	 * bigger than the upload, so the smaller upload is kept as the main file (R820).
	 *
	 * @covers TC-IMG-004b
	 */
	public function test_a_bigger_resized_main_file_keeps_the_upload(): void {
		$this->as_admin();
		$this->settings(
			array(
				'resize' => array(
					'on'         => true,
					'max_width'  => 1200,
					'max_height' => 1200,
				),
			)
		);
		$best   = static fn() => 100;
		add_filter( 'wp_editor_set_quality', $best, 99 );
		$path   = ImageFixtures::jpeg_gps( 'crushed-wide.jpg', 1800, 1200, 1, 1 );
		$upload = (int) filesize( $path );
		$id     = $this->upload_ok( $path );
		remove_filter( 'wp_editor_set_quality', $best, 99 );

		$state = ImageState::get( $id );
		$this->assertNotNull( $state );
		$this->assertContains( 'full', $state['kept_source'], (string) wp_json_encode( $state ) );
		$this->assertFalse( $state['resized'] );
		$this->assertLessThanOrEqual( $upload, $state['after_bytes'], 'Never bigger than the upload.' );

		$files = $this->files( $id );
		$this->assertStringNotContainsString( '-scaled', wp_basename( $files['main'] ) );
		$this->assertArrayNotHasKey( 'original_image', $files['meta'] );
		$this->assertSame( 1800, (int) $files['meta']['width'] );
		$this->assertSame( 1200, (int) $files['meta']['height'] );
		$this->assertLessThanOrEqual( $upload, (int) filesize( $files['main'] ), 'The main file is the upload (details removed).' );
		$this->assertSame( array(), (array) glob( $files['dir'] . '/crushed-wide*-scaled.*' ), 'The bigger resized file is deleted.' );
	}

	/**
	 * IPTC caption and credit fill in the attachment before the details are removed; no IPTC is
	 * left in the files.
	 *
	 * @covers TC-IMG-005c
	 */
	public function test_iptc_is_read_before_it_is_removed(): void {
		$this->as_admin();
		$path = ImageFixtures::jpeg_gps( 'iptc.jpg', 1600, 1000 );
		$iptc = '';
		foreach (
			array(
				'2#120' => 'Launch day at the Lumen office',
				'2#110' => 'Photo: Maya Chen',
				'2#116' => '© Lumen 2026',
			) as $tag => $value
		) {
			list( $record, $dataset ) = explode( '#', $tag );
			$iptc                    .= chr( 0x1C ) . chr( (int) $record ) . chr( (int) $dataset ) . pack( 'n', strlen( $value ) ) . $value;
		}
		$embedded = iptcembed( $iptc, $path );
		$this->assertIsString( $embedded );
		file_put_contents( $path, $embedded ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		// Through `POST /wp/v2/media`, which fills the caption from the file's details as the
		// Media Library does.
		$request = new \WP_REST_Request( 'POST', '/wp/v2/media' );
		$request->set_header( 'Content-Type', 'image/jpeg' );
		$request->set_header( 'Content-Disposition', 'attachment; filename="iptc.jpg"' );
		$request->set_body( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$id                  = (int) $response->get_data()['id'];
		$this->attachments[] = $id;
		$this->assertSame( 'Launch day at the Lumen office', wp_get_attachment_caption( $id ) );
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( 'Photo: Maya Chen', $meta['image_meta']['credit'] ?? '' );

		$files = $this->files( $id );
		$paths = array( $files['main'] );
		foreach ( (array) $files['meta']['sizes'] as $size ) {
			$paths[] = dirname( $files['main'] ) . '/' . $size['file'];
		}
		foreach ( $paths as $file ) {
			$info = array();
			getimagesize( $file, $info );
			$this->assertArrayNotHasKey( 'APP13', $info, wp_basename( $file ) . ' has no IPTC.' );
		}
	}
}
