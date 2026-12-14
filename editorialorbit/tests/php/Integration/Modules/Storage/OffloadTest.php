<?php
/**
 * Offload, CDN rewrite, bulk, failures, copy back and WP Offload Media (EO-STO-005…010).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Storage;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Storage\Cdn\CdnRewriter;
use EditorialOrbit\Modules\Storage\Jobs\BulkOffloadJob;
use EditorialOrbit\Modules\Storage\Jobs\CopyBackJob;
use EditorialOrbit\Modules\Storage\Offload\OffloadService;
use EditorialOrbit\Modules\Storage\StorageGuard;
use EditorialOrbit\Modules\Storage\StorageService;
use EditorialOrbit\Modules\Storage\StorageTab;

/**
 * The offload lifecycle against the fake S3 service.
 */
final class OffloadTest extends StorageTestCase {

	/**
	 * The offload service.
	 */
	private function offload(): OffloadService {
		return $this->get( OffloadService::class );
	}

	/**
	 * Every local path of an attachment.
	 *
	 * @param int $id Attachment.
	 * @return list<string>
	 */
	private function local_files( int $id ): array {
		return array_values( wp_list_pluck( $this->offload()->files( $id, '' ), 'path' ) );
	}

	/**
	 * Original and every size go up; local files stay; the upload request made no S3 call.
	 *
	 * @covers TC-STO-005
	 * @covers TC-STO-005f
	 */
	public function test_offload_keep_local(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$this->s3->log = array();

		$id = $this->upload();
		$this->assertSame( 0, $this->s3->count( 'PUT' ), 'The upload request made no S3 call.' );
		$this->assertNotEmpty( $this->get( JobScheduler::class )->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' ) );
		$this->assertSame( 'queued', $this->assets()->find( $id )['offload_state'] );

		$this->offload()->run( array( 'attachment_id' => $id ) );
		$row   = $this->assets()->find( $id );
		$files = $this->offload()->files( $id, 'wp-content/uploads/' );
		$this->assertSame( 'offloaded', $row['offload_state'] );
		$this->assertSame( 's3', $row['provider'] );
		$this->assertSame( 1, $row['local_present'] );
		foreach ( $files as $file ) {
			$this->assertArrayHasKey( 'eo-test/' . $file['key'], $this->s3->objects );
			$this->assertFileExists( $file['path'] );
		}

		$this->get( SettingsRepository::class )->save( StorageTab::KEY, array( 'offload_enabled' => false ), get_current_user_id() );
		$other = $this->attachment( 'not-offloaded.png' );
		$this->assertSame( array(), $this->get( JobScheduler::class )->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $other ), 'storage' ) );
	}

	/**
	 * Remove-local deletes local files only after every size is confirmed; a dropped size keeps them.
	 *
	 * @covers TC-STO-005b
	 * @covers TC-STO-005c
	 */
	public function test_remove_local(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );

		$id = $this->upload();
		$this->offload()->offload( $id );
		$this->assertSame( 0, $this->assets()->find( $id )['local_present'] );
		foreach ( $this->local_files( $id ) as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertFalse( $this->call( 'GET', '/assets/' . $id )->get_data()['offload']['local_present'] );

		$second              = $this->upload();
		$files               = $this->offload()->files( $second, 'wp-content/uploads/' );
		$this->s3->fail_keys = array( end( $files )['key'] );
		$this->offload()->offload( $second );
		$this->assertSame( 'failed', $this->assets()->find( $second )['offload_state'] );
		foreach ( $this->local_files( $second ) as $path ) {
			$this->assertFileExists( $path );
		}
	}

	/**
	 * Deleting an attachment deletes its objects, twice harmlessly.
	 *
	 * @covers TC-STO-005e
	 */
	public function test_delete_remote_objects(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$id = $this->upload();
		$this->offload()->offload( $id );
		$this->assertNotEmpty( $this->s3->objects );

		wp_delete_attachment( $id, true );
		$pending = $this->get( JobScheduler::class )->pending( OffloadService::JOB_DELETE, array(), 'storage' ); // Long payloads live in AS extended args, so no LIKE filter.
		$this->assertNotEmpty( $pending );
		$payload = reset( $pending )['payload'];
		$this->offload()->run_delete( $payload );
		$this->assertSame( array(), $this->s3->objects );
		$this->offload()->run_delete( $payload );
		$this->assertSame( array(), $this->s3->objects );
	}

	/**
	 * Bulk offload in batches of 25, skipping offloaded ones; pause and resume.
	 *
	 * @covers TC-STO-006
	 * @covers TC-STO-006b
	 * @covers TC-STO-006c
	 */
	public function test_bulk_offload(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$this->get( SettingsRepository::class )->save( StorageTab::KEY, array( 'offload_enabled' => false ), get_current_user_id() );
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$ids[] = $this->attachment( 'bulk-' . $i . '.png' );
			$path  = wp_upload_dir()['basedir'] . '/eorb-bulk-' . $i . '.jpg';
			copy( DIR_TESTDATA . '/images/canola.jpg', $path );
			update_attached_file( end( $ids ), $path );
		}
		$this->get( SettingsRepository::class )->save( StorageTab::KEY, array( 'offload_enabled' => true ), get_current_user_id() );
		$this->offload()->offload( $ids[0] );
		$puts_before = $this->s3->count( 'PUT' );

		$started = $this->call( 'POST', '/storage/bulk-offload', array( 'action' => 'start' ) )->get_data()['bulk'];
		$this->assertSame( 'running', $started['state'] );

		$job = $this->get( BulkOffloadJob::class );
		$job->run( array( 'after_id' => 0 ) );
		$this->assertSame( 25, $job->status()['done'] );

		$this->call( 'POST', '/storage/bulk-offload', array( 'action' => 'pause' ) );
		$job->run( array( 'after_id' => $job->status()['after_id'] ) );
		$this->assertSame( 25, $job->status()['done'], 'Paused: nothing more runs.' );

		$this->call( 'POST', '/storage/bulk-offload', array( 'action' => 'resume' ) );
		$job->run( array( 'after_id' => $job->status()['after_id'] ) );
		$status = $this->call( 'GET', '/storage/status' )->get_data()['bulk'];
		$this->assertSame( 'done', $status['state'] );
		$this->assertSame( 29, $status['done'], 'The already offloaded one was skipped.' );
		$this->assertSame( $puts_before + 29, $this->s3->count( 'PUT' ) );
	}

	/**
	 * CDN rewrite of attachment URLs, srcset and content HTML; the bucket URL without a CDN;
	 * not-offloaded files keep local URLs; the database is never edited.
	 *
	 * @covers TC-STO-007
	 * @covers TC-STO-007b
	 * @covers TC-STO-007c
	 * @covers TC-STO-007d
	 */
	public function test_cdn_rewrite(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'cdn_url' => FakeS3::CDN ) );
		$id    = $this->upload();
		$local = $this->upload();
		$this->offload()->offload( $id );
		$this->assets()->upsert( $local, array( 'offload_state' => 'none' ) );
		$this->get( CdnRewriter::class )->flush();

		$attached = (string) get_post_meta( $id, '_wp_attached_file', true );
		$this->assertSame( FakeS3::CDN . '/wp-content/uploads/' . $attached, wp_get_attachment_url( $id ) );
		$srcset = (string) wp_get_attachment_image_srcset( $id, 'medium' );
		$this->assertStringNotContainsString( wp_upload_dir()['baseurl'], $srcset );
		$this->assertStringContainsString( FakeS3::CDN, $srcset );

		$uploads = wp_upload_dir()['baseurl'];
		remove_all_filters( 'wp_get_attachment_url' );
		$html = '<p><img class="wp-image-' . $id . '" src="' . $uploads . '/' . $attached . '"><img src="' . $uploads . '/' . get_post_meta( $local, '_wp_attached_file', true ) . '"></p>';
		$post = self::factory()->post->create( array( 'post_content' => $html ) );
		$out  = $this->get( CdnRewriter::class )->rewrite_html( $html );
		$this->assertStringContainsString( FakeS3::CDN . '/wp-content/uploads/' . $attached, $out );
		$this->assertStringContainsString( $uploads . '/' . get_post_meta( $local, '_wp_attached_file', true ), $out, 'Not offloaded: local URL kept.' );
		$this->assertSame( $html, get_post_field( 'post_content', $post ), 'The database is not edited.' );

		$this->get( SettingsRepository::class )->save( StorageTab::KEY, array( 'cdn_url' => '' ), get_current_user_id() );
		$this->get( CdnRewriter::class )->flush();
		$this->assertStringContainsString( FakeS3::ENDPOINT . '/eo-test/wp-content/uploads/', $this->get( CdnRewriter::class )->rewrite_html( $html ) );
	}

	/**
	 * Failures keep local files and retry with backoff; 5 retries list it; one digest a day.
	 *
	 * @covers TC-STO-008
	 * @covers TC-STO-008b
	 */
	public function test_failure_retries_and_digest(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );
		$id                  = $this->upload();
		$this->s3->fail_keys = array_values( wp_list_pluck( $this->offload()->files( $id, 'wp-content/uploads/' ), 'key' ) );

		$jobs   = $this->get( JobScheduler::class );
		$delays = array();
		for ( $attempt = 1; $attempt <= 6; $attempt++ ) {
			$before = time();
			$this->offload()->run(
				array(
					'attachment_id' => $id,
					'attempt'       => $attempt,
				)
			);
			$pending = $jobs->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' );
			if ( array() !== $pending ) {
				$delays[] = (int) round( ( reset( $pending )['timestamp'] - $before ) / 60 );
				$jobs->unschedule_matching( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' );
			}
		}
		$this->assertSame( array( 1, 5, 30, 120, 720 ), $delays );
		foreach ( $this->local_files( $id ) as $path ) {
			$this->assertFileExists( $path );
		}

		$errors = $this->call( 'GET', '/storage/errors' )->get_data();
		$this->assertSame( $id, $errors[0]['attachment_id'] );
		$this->assertSame( 5, $errors[0]['attempts'] );

		$notifier = $this->get( Notifier::class );
		$sent     = array();
		add_filter(
			'eorb_notification_recipients',
			static function ( $ids, $type ) use ( &$sent ) {
				$sent[] = $type;
				return $ids;
			},
			10,
			2
		);
		do_action( 'eorb_daily_digest_run', '2026-12-06', $notifier );
		do_action( 'eorb_daily_digest_run', '2026-12-07', $notifier );
		$this->assertSame( array( 'storage_errors' ), $sent );
	}

	/**
	 * Ten auth errors in a row pause offloading; resume needs a passing test after the pause.
	 *
	 * @covers TC-STO-008c
	 * @covers TC-STO-008d
	 */
	public function test_auth_pause_and_resume(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$ids = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$ids[] = $this->upload();
		}
		$this->s3->fail_all = 'InvalidAccessKeyId';
		foreach ( array_slice( $ids, 0, 9 ) as $id ) {
			$this->offload()->offload( $id );
		}
		$this->assertEmpty( StorageService::state()['paused'] ?? false, '9 failures don\'t pause.' );
		$this->offload()->offload( $ids[9] );
		$status = $this->call( 'GET', '/storage/status' )->get_data();
		$this->assertTrue( $status['paused'] );
		$this->assertSame( 'auth', $status['paused_reason'] );

		$new = $this->upload();
		$this->assertSame( 'paused', $this->offload()->offload( $new ), 'New uploads stay local.' );

		$this->assertSame( 409, $this->call( 'POST', '/storage/resume' )->get_status() );
		$this->s3->fail_all = null;
		sleep( 1 );
		$this->assertTrue( $this->call( 'POST', '/storage/test' )->get_data()['passed'] );
		$this->assertSame( array( 'paused' => false ), $this->call( 'POST', '/storage/resume' )->get_data() );
		$this->assertNotEmpty( $this->get( JobScheduler::class )->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $new ), 'storage' ) );
	}

	/**
	 * Retry from the Errors list; unknown IDs are 404.
	 *
	 * @covers TC-STO-008e
	 * @covers TC-STO-008f
	 */
	public function test_retry(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$id                 = $this->upload();
		$this->s3->fail_all = 'InternalError';
		$this->offload()->offload( $id, 6 );
		$this->s3->fail_all = null;

		$this->assertSame( 'offloaded', $this->call( 'POST', '/storage/errors/' . $id . '/retry' )->get_data()['state'] );
		$this->assertSame( array(), $this->call( 'GET', '/storage/errors' )->get_data() );
		$this->assertSame( 404, $this->call( 'POST', '/storage/errors/999999/retry' )->get_status() );
	}

	/**
	 * Copy back restores local files; switching off is refused while files are bucket-only.
	 *
	 * @covers TC-STO-009
	 * @covers TC-STO-009b
	 * @covers TC-STO-009d
	 * @covers TC-STO-009f
	 * @covers TC-STO-009g
	 */
	public function test_copy_back_and_switch_off(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );
		$ids = array( $this->upload(), $this->upload() );
		foreach ( $ids as $id ) {
			$this->offload()->offload( $id );
		}
		$this->assertSame( 2, $this->assets()->count_local_only() );

		$refused = $this->call( 'PUT', '/modules', array( 'modules' => array( 'storage' => false ) ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'eorb_storage_local_only', $refused->as_error()->get_error_code() );
		$this->assertSame( 2, $refused->as_error()->get_error_data()['count'] );

		$via_library = $this->call(
			'PUT',
			'/modules',
			array(
				'modules' => array( 'library' => false ),
				'confirm' => true,
			)
		);
		$this->assertSame( 'eorb_storage_local_only', $via_library->as_error()->get_error_code(), 'R16 can\'t be bypassed through a dependency.' );

		$started = $this->call( 'POST', '/storage/copy-back', array( 'action' => 'start' ) )->get_data()['copy_back'];
		$this->assertSame( 'running', $started['state'] );
		$this->get( CopyBackJob::class )->run( array( 'after_id' => 0 ) );
		$this->assertSame( 0, $this->assets()->count_local_only() );
		foreach ( $ids as $id ) {
			$this->assertSame( 'offloaded', $this->assets()->find( $id )['offload_state'] );
			foreach ( $this->local_files( $id ) as $path ) {
				$this->assertFileExists( $path );
			}
		}

		$gets = $this->s3->count( 'GET' );
		$this->assets()->upsert( $ids[0], array( 'local_present' => 0 ) );
		$this->get( CopyBackJob::class )->start();
		$this->get( CopyBackJob::class )->run( array( 'after_id' => 0 ) );
		$this->assertSame( $gets, $this->s3->count( 'GET' ), 'Files already on disk with the right size are skipped.' );
	}

	/**
	 * The refusal counts files the way people read numbers ("1,284 files"), as the Modules
	 * screen's "Turn off Storage & CDN?" dialog shows it.
	 *
	 * @covers TC-SET-008f
	 */
	public function test_the_refusal_names_the_count_with_thousands_separators(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		for ( $i = 0; $i < 1284; $i++ ) {
			$this->assets()->upsert(
				9100000 + $i,
				array(
					'offload_state' => 'offloaded',
					'local_present' => 0,
				)
			);
		}

		$refused = $this->call( 'PUT', '/modules', array( 'modules' => array( 'storage' => false ) ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( '1,284 files exist only in your bucket. Their URLs will break.', $refused->as_error()->get_error_message() );
		$this->assertSame( 1284, $refused->as_error()->get_error_data()['count'] );
	}

	/**
	 * "Turn off anyway" with confirm.
	 *
	 * @covers TC-STO-009d
	 */
	public function test_turn_off_anyway(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );
		$id = $this->upload();
		$this->offload()->offload( $id );

		$response = $this->call(
			'PUT',
			'/modules',
			array(
				'modules' => array( 'storage' => false ),
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertNotNull( $this->assets()->find( $id ), 'eorb_assets_meta is kept.' );
	}

	/**
	 * Copy back first, then the module turns off.
	 *
	 * @covers TC-STO-009c
	 */
	public function test_copy_back_first(): void {
		$this->sign_in( 'administrator' );
		$this->configure( array( 'offload_mode' => 'remove_local' ) );
		$id = $this->upload();
		$this->offload()->offload( $id );

		$response = $this->call(
			'PUT',
			'/modules',
			array(
				'modules'         => array( 'storage' => false ),
				'copy_back_first' => true,
			)
		);
		$this->assertSame( 202, $response->get_status() );
		$this->get( CopyBackJob::class )->run( array( 'after_id' => 0 ) );
		$this->assertFalse( ! empty( get_option( 'eorb_modules' )['storage'] ) );
		foreach ( $this->local_files( $id ) as $path ) {
			$this->assertFileExists( $path );
		}
	}

	/**
	 * A new bucket: existing files keep the old one, new uploads go to the new one.
	 *
	 * @covers TC-STO-009e
	 */
	public function test_bucket_change(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		$old = $this->upload();
		$this->offload()->offload( $old );

		$this->get( SettingsRepository::class )->save( StorageTab::KEY, array( 'bucket' => 'eo-next' ), get_current_user_id() );
		$this->storage()->flush();
		$new = $this->upload();
		$this->offload()->offload( $new );
		$this->get( CdnRewriter::class )->flush();

		$this->assertSame( 'eo-test', $this->assets()->find( $old )['bucket'] );
		$this->assertSame( 'eo-next', $this->assets()->find( $new )['bucket'] );
		$this->assertStringContainsString( '/eo-test/', wp_get_attachment_url( $old ) );
		$this->assertStringContainsString( '/eo-next/', wp_get_attachment_url( $new ) );
	}

	/**
	 * WP Offload Media: refused on, paused when it appears, resumed when it goes.
	 *
	 * @covers TC-STO-010
	 * @covers TC-STO-010b
	 * @covers TC-STO-010c
	 */
	public function test_wp_offload_media(): void {
		$this->sign_in( 'administrator' );
		$this->configure();
		add_filter( 'eorb_storage_conflicting_plugin', '__return_true' );

		$guard = $this->get( StorageGuard::class );
		$error = $guard->enable_error( null, 'storage' );
		$this->assertSame( 'eorb_conflicting_plugin', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );

		$guard->check_conflict();
		$this->assertTrue( (bool) get_option( StorageGuard::CONFLICT_OPTION ) );
		$id = $this->upload();
		$this->assertSame( 'paused', $this->offload()->offload( $id ) );
		$this->assertFalse( $this->get( CdnRewriter::class )->is_active() );

		remove_filter( 'eorb_storage_conflicting_plugin', '__return_true' );
		$guard->check_conflict();
		$this->assertFalse( (bool) get_option( StorageGuard::CONFLICT_OPTION ) );
		$this->assertNotEmpty( $this->get( JobScheduler::class )->pending( OffloadService::JOB_OFFLOAD, array( 'attachment_id' => $id ), 'storage' ), 'Paused files are queued again.' );
	}
}
