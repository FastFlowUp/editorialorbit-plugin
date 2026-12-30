<?php
/**
 * Files the plugin adds to the Media Library itself live in its own uploads folder (R998).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Media;

use EditorialOrbit\Core\Media\MediaFolder;
use EditorialOrbit\Core\Media\RemoteMediaStore;
use WP_UnitTestCase;

/**
 * MediaFolder and the temporary folder of link previews.
 */
final class MediaFolderTest extends WP_UnitTestCase {

	/**
	 * Imported files and edited images go to `uploads/editorialorbit/media/{Y}/{m}`, which is open.
	 *
	 * @covers TC-IMP-007f
	 */
	public function test_media_folder_is_ours_and_public(): void {
		$uploads = wp_upload_dir( null, false );
		$folder  = MediaFolder::open( (int) strtotime( '2025-03-09 UTC' ) );

		$this->assertNotNull( $folder );
		$this->assertSame( $uploads['basedir'] . '/editorialorbit/media/2025/03', $folder['path'] );
		$this->assertSame( $uploads['baseurl'] . '/editorialorbit/media/2025/03', $folder['url'] );
		$this->assertDirectoryExists( $folder['path'] );
		$rules = (string) file_get_contents( $uploads['basedir'] . '/editorialorbit/media/.htaccess' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$this->assertStringContainsString( 'Require all granted', $rules );
	}

	/**
	 * Link previews wait in a closed folder under the plugin's own.
	 *
	 * @covers TC-WF-044i
	 */
	public function test_temporary_folder_is_ours_and_closed(): void {
		$uploads = wp_upload_dir( null, false );
		$folder  = ( new RemoteMediaStore() )->folder();

		$this->assertSame( wp_normalize_path( $uploads['basedir'] . '/editorialorbit/tmp' ), $folder );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $folder . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
	}
}
