<?php
/**
 * Every image version to storage and the CDN (EO-IMG-009, M3-T58): Image optimisation and
 * Storage & CDN together, against the fake S3 service.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Storage;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Modules\Images\Capabilities;
use EditorialOrbit\Modules\Images\ImagesServiceProvider;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\ImageState;
use EditorialOrbit\Modules\Images\Optimiser;
use EditorialOrbit\Modules\Images\Pipeline;
use EditorialOrbit\Modules\Images\Rest\ImagesController;
use EditorialOrbit\Modules\Storage\Cdn\CdnRewriter;
use EditorialOrbit\Modules\Storage\Jobs\CopyBackJob;
use EditorialOrbit\Modules\Storage\Offload\OffloadService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Images\ImageFixtures;
use EditorialOrbit\Tests\Integration\Modules\Images\ImagesTestCase;

/**
 * Offload waits for the versions, records each file, deletes replaced ones, copies them back,
 * and `<picture>` serves them from the CDN.
 *
 * @covers \EditorialOrbit\Modules\Storage\Offload\OffloadService
 * @covers \EditorialOrbit\Modules\Storage\Offload\AttachmentHooks
 * @covers \EditorialOrbit\Modules\Storage\Cdn\CdnRewriter
 */
final class ImageVersionsTest extends StorageTestCase {

	/**
	 * Attachments made here.
	 *
	 * @var list<int>
	 */
	private array $made = array();

	/**
	 * Load Image optimisation next to Storage & CDN.
	 */
	public function set_up(): void {
		parent::set_up();

		$container = Plugin::instance()->container();
		$existing  = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof ImagesServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new ImagesServiceProvider() );
		} else {
			if ( ! $container->has( ImagesController::class ) ) {
				$existing->register( $container );
			}
			$existing->boot();
		}
		self::make_effective( 'images' );
		$switches           = (array) get_option( ModuleLoader::OPTION, array() );
		$switches['images'] = true;
		update_option( ModuleLoader::OPTION, $switches );
		delete_option( ImagesSettings::OPTION );
		add_filter( 'wp_image_editors', array( ImagesTestCase::class, 'job_editors' ) );
		set_transient( Capabilities::TRANSIENT, ( new Capabilities() )->detect(), DAY_IN_SECONDS );
	}

	/**
	 * Delete the files.
	 */
	public function tear_down(): void {
		foreach ( $this->made as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->made = array();
		delete_option( ImagesSettings::OPTION );
		remove_filter( 'wp_image_editors', array( ImagesTestCase::class, 'job_editors' ) );
		parent::tear_down();
	}

	/**
	 * Upload through the Media Library path (so the Images pipeline runs).
	 *
	 * @param string $path Source file (copied).
	 */
	private function upload_image( string $path ): int {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( wp_basename( $path ) );
		copy( $path, $tmp );
		$id = media_handle_sideload(
			array(
				'name'     => wp_basename( $path ),
				'tmp_name' => $tmp,
				'size'     => filesize( $tmp ),
				'error'    => 0,
			),
			0
		);
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$this->made[] = (int) $id;

		return (int) $id;
	}

	/**
	 * The offload service.
	 */
	private function offload(): OffloadService {
		return $this->get( OffloadService::class );
	}

	/**
	 * Keys in the bucket.
	 *
	 * @return list<string>
	 */
	private function bucket_keys(): array {
		return array_values(
			array_map(
				static fn( string $key ): string => (string) substr( $key, strlen( 'eo-test/' ) ),
				array_keys( $this->s3->objects )
			)
		);
	}

	/**
	 * Every local file of the attachment (main, original, sizes, versions, kept original), as
	 * `name => path`.
	 *
	 * @param int $id Attachment.
	 * @return array<string, string>
	 */
	private function every_file( int $id ): array {
		return array_map( static fn( array $file ): string => $file['path'], $this->offload()->files( $id, '' ) );
	}

	/**
	 * Formats this server writes.
	 *
	 * @return list<string>
	 */
	private function formats(): array {
		$caps = new Capabilities();
		return array_values( array_filter( array( 'webp', 'avif' ), static fn( string $f ): bool => $caps->can_write( $f ) ) );
	}

	/**
	 * The offload waits for the background AVIF versions; then the main file, every size, every
	 * WebP and AVIF version and every image size are in the bucket, each recorded in `sizes`.
	 *
	 * @covers TC-IMG-009
	 */
	public function test_offload_waits_for_versions_and_records_every_file(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$formats = $this->formats();
		if ( ! in_array( 'webp', $formats, true ) ) {
			$this->markTestSkipped( 'This image editor writes no WebP.' );
		}
		$avif = in_array( 'avif', $formats, true );
		update_option(
			ImagesSettings::OPTION,
			array(
				'webp' => true,
				'avif' => $avif,
			)
		);
		if ( $avif ) {
			// AVIF is slow here, so it comes from `eorb_img_versions`.
			$caps                            = (array) get_transient( Capabilities::TRANSIENT );
			$caps['formats']['avif']['slow'] = true;
			set_transient( Capabilities::TRANSIENT, $caps, DAY_IN_SECONDS );
		}

		$id   = $this->upload_image( ImageFixtures::jpeg_gps( 'sto-versions.jpg', 1600, 1000 ) );
		$jobs = $this->get( JobScheduler::class );

		if ( $avif ) {
			$this->assertNotEmpty( $jobs->pending( Pipeline::VERSIONS_JOB, array( 'attachment_id' => $id ), 'images' ) );
			$this->offload()->run( array( 'attachment_id' => $id ) );
			$this->assertSame( array(), $this->s3->objects, 'Nothing moves while AVIF versions are still being made.' );
			$this->assertNotEmpty( $jobs->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' ), 'The offload is queued again.' );

			$pending = $jobs->pending( Pipeline::VERSIONS_JOB, array( 'attachment_id' => $id ), 'images' );
			$jobs->unschedule_matching( Pipeline::VERSIONS_JOB, array( 'attachment_id' => $id ), 'images' );
			$this->get( Pipeline::class )->run_versions_job( reset( $pending )['payload'] );
			$this->assertContains( 'avif', ImageState::get( $id )['formats'] ?? array() );
		}
		$this->assertNotEmpty( $jobs->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' ) );

		$this->offload()->run( array( 'attachment_id' => $id ) );
		$row = $this->assets()->find( $id );
		$this->assertSame( 'offloaded', $row['offload_state'] );

		$sizes = OffloadService::decode_sizes( $row );
		$keys  = $this->bucket_keys();
		$meta  = wp_get_attachment_metadata( $id );
		$this->assertArrayHasKey( 'full', $sizes );
		$this->assertArrayHasKey( 'full.webp', $sizes );
		foreach ( array_keys( (array) $meta['sizes'] ) as $size ) {
			$this->assertArrayHasKey( (string) $size, $sizes, "Size $size is recorded." );
		}
		foreach ( OffloadService::version_files( $meta ) as $name => $file ) {
			$this->assertArrayHasKey( $name, $sizes, "Version $name is recorded." );
			$this->assertTrue( $sizes[ $name ]['offloaded'] );
			$this->assertContains( $sizes[ $name ]['key'], $keys, "Version $file is in the bucket." );
		}
		if ( $avif ) {
			$this->assertNotEmpty( preg_grep( '/\.avif$/', $keys ), 'AVIF versions are in the bucket.' );
		}
		$this->assertNotEmpty( preg_grep( '/\.webp$/', $keys ), 'WebP versions are in the bucket.' );
		foreach ( $sizes as $name => $size ) {
			$this->assertContains( $size['key'], $keys, "$name is in the bucket." );
		}
	}

	/**
	 * Remove local copies removes the versions and the kept original after they are confirmed.
	 *
	 * @covers TC-IMG-009b
	 */
	public function test_remove_local_removes_versions_and_the_kept_original(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );
		update_option( ImagesSettings::OPTION, array( 'webp' => true ) );

		$id    = $this->upload_image( ImageFixtures::jpeg_gps( 'sto-remove.jpg', 3000, 2000 ) );
		$files = $this->every_file( $id );
		$this->assertArrayHasKey( 'original_image', $files, 'The upload was scaled, so the original is kept.' );
		foreach ( $files as $path ) {
			$this->assertFileExists( $path );
		}

		$this->offload()->offload( $id );
		$this->assertSame( 0, (int) $this->assets()->find( $id )['local_present'] );
		foreach ( $files as $name => $path ) {
			$this->assertFileDoesNotExist( $path, "$name is removed locally." );
		}
		$this->assertCount( count( $files ), OffloadService::decode_sizes( $this->assets()->find( $id ) ) );
	}

	/**
	 * Every `<source>` and the fallback `<img>` use the CDN address, also with local copies removed.
	 *
	 * @covers TC-IMG-009c
	 */
	public function test_picture_uses_the_cdn(): void {
		$this->sign_in( 'administrator' );
		$this->configure(
			array(
				'cdn_url'      => FakeS3::CDN,
				'offload_mode' => 'remove_local',
			)
		);
		update_option( ImagesSettings::OPTION, array( 'webp' => true ) );
		$id = $this->upload_image( ImageFixtures::jpeg_gps( 'sto-cdn.jpg', 1600, 1000 ) );
		$this->offload()->offload( $id );
		$this->get( CdnRewriter::class )->flush();
		wp_set_current_user( 0 );
		set_current_screen( 'front' );

		$uploads = (string) wp_upload_dir()['baseurl'];
		$post    = self::factory()->post->create();
		set_post_thumbnail( $post, $id );
		$thumb = get_the_post_thumbnail( $post, 'large' );

		// The block's src is stored with the local address.
		$local   = $uploads . '/' . dirname( (string) get_post_meta( $id, '_wp_attached_file', true ) ) . '/' . wp_basename( (string) wp_get_attachment_image_url( $id, 'large' ) );
		$stored  = '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="' . esc_url( $local ) . '" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		$content = apply_filters( 'the_content', $stored ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, rendering a post.

		foreach ( array(
			'thumbnail' => $thumb,
			'content'   => $content,
		) as $where => $html ) {
			$this->assertStringContainsString( '<picture class="eo-picture">', $html, "$where is a picture." );
			$this->assertStringContainsString( 'type="image/webp"', $html, "$where has a WebP source although the local copy is gone." );
			$this->assertStringNotContainsString( $uploads, $html, "$where has no local address." );
			$this->assertSame( 1, preg_match_all( '/<source[^>]+srcset="([^"]+)"/', $html, $m ), $where );
			foreach ( $m[1] as $srcset ) {
				foreach ( explode( ',', $srcset ) as $candidate ) {
					$this->assertStringStartsWith( FakeS3::CDN . '/', trim( $candidate ), "$where source URL uses the CDN." );
					$this->assertMatchesRegularExpression( '/\.webp(\s|$)/', trim( $candidate ) );
				}
			}
			$this->assertMatchesRegularExpression( '~<img[^>]+src="' . preg_quote( FakeS3::CDN, '~' ) . '/~', $html, "$where fallback uses the CDN." );
		}
		unset( $GLOBALS['current_screen'] );
	}

	/**
	 * Restore original and Optimise again delete the replaced files from storage and move the new
	 * ones; no stale version keys remain.
	 *
	 * @covers TC-IMG-009d
	 */
	public function test_restore_and_optimise_again_leave_no_stale_keys(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		update_option( ImagesSettings::OPTION, array( 'webp' => true ) );
		$id = $this->upload_image( ImageFixtures::jpeg_gps( 'sto-restore.jpg', 3000, 2000 ) );
		$this->offload()->offload( $id );
		$this->assertNotEmpty( preg_grep( '/-scaled/', $this->bucket_keys() ) );

		$check = function () use ( $id ): void {
			$jobs = $this->get( JobScheduler::class );
			foreach ( $jobs->pending( OffloadService::JOB_DELETE, array(), 'storage' ) as $action_id => $job ) {
				$this->offload()->run_delete( $job['payload'] );
				unset( $action_id );
			}
			$jobs->unschedule_matching( OffloadService::JOB_DELETE, array(), 'storage' );
			$this->offload()->offload( $id );

			$expected = array_values( array_map( static fn( array $f ): string => $f['key'], $this->offload()->files( $id, 'wp-content/uploads/' ) ) );
			$keys     = $this->bucket_keys();
			sort( $expected );
			sort( $keys );
			$this->assertSame( $expected, $keys, 'The bucket holds exactly the current files.' );
		};

		$this->get( Optimiser::class )->restore( $id, get_current_user_id() );
		$this->assertSame( ImageState::RESTORED, ImageState::get( $id )['state'] ?? null );
		$check();
		$this->assertSame( array(), preg_grep( '/-scaled/', $this->bucket_keys() ), 'The scaled main file is gone from storage.' );

		$this->assertTrue( $this->get( Optimiser::class )->optimise( $id, 'upload' )['ok'] );
		$check();
		$this->assertNotEmpty( preg_grep( '/-scaled/', $this->bucket_keys() ), 'The new scaled file was moved.' );
	}

	/**
	 * Copy back brings the main file, sizes, versions and the original back.
	 *
	 * @covers TC-IMG-009e
	 */
	public function test_copy_back_includes_versions(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );
		update_option( ImagesSettings::OPTION, array( 'webp' => true ) );
		$id    = $this->upload_image( ImageFixtures::jpeg_gps( 'sto-back.jpg', 3000, 2000 ) );
		$files = $this->every_file( $id );
		$this->offload()->offload( $id );
		foreach ( $files as $path ) {
			$this->assertFileDoesNotExist( $path );
		}

		$this->get( CopyBackJob::class )->start();
		$this->get( CopyBackJob::class )->run( array( 'after_id' => 0 ) );
		$this->assertNotEmpty( preg_grep( '/\.webp$/', $files ) );
		foreach ( $files as $name => $path ) {
			$this->assertFileExists( $path, "$name is copied back." );
		}
	}

	/**
	 * While Optimise existing images runs, the screen names the storage and each finished image
	 * gets one `eorb_offload_attachment`.
	 *
	 * @covers TC-IMG-014i
	 */
	public function test_a_bulk_run_moves_each_finished_image(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$this->get( \EditorialOrbit\Core\Settings\SettingsRepository::class )->save(
			\EditorialOrbit\Modules\Storage\StorageTab::KEY,
			array(
				'provider' => 'r2',
				'region'   => 'auto',
			),
			get_current_user_id()
		);
		$this->storage()->flush();
		update_option( ImagesSettings::OPTION, array( 'webp' => true ) );

		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $this->upload_image( ImageFixtures::jpeg_gps( "sto-bulk-$i.jpg", 1200, 800 ) );
		}
		$jobs = $this->get( JobScheduler::class );
		foreach ( $ids as $id ) {
			delete_post_meta( $id, ImageState::META );
			$jobs->unschedule_matching( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' );
		}

		$bulk = $this->get( \EditorialOrbit\Modules\Images\Bulk\BulkOptimiser::class );
		$bulk->act( 'start' );
		// `GET /images/bulk` answers `storage` from this filter ("New versions are moved to …").
		$this->assertSame( 'Cloudflare R2', apply_filters( 'eorb_img_storage_name', null ) );

		$bulk->run_batch( array() );
		foreach ( $ids as $id ) {
			$this->assertCount( 1, $jobs->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' ), "Image $id is moved once." );
		}
		$jobs->unschedule_matching( \EditorialOrbit\Modules\Images\Bulk\BulkOptimiser::JOB, array(), 'images' );
		delete_option( \EditorialOrbit\Modules\Images\Bulk\BulkOptimiser::OPTION );
	}
}
