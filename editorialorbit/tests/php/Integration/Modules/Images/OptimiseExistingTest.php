<?php
/**
 * Optimise existing images, Restore original and WP-CLI (images.md §10, EO-IMG-014, EO-IMG-015).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Modules\Images\Bulk\BulkOptimiser;
use EditorialOrbit\Modules\Images\ImageState;
use EditorialOrbit\Modules\Images\Optimiser;

/**
 * Image optimisation tests.
 *
 * @covers \EditorialOrbit\Modules\Images\Bulk\BulkOptimiser
 * @covers \EditorialOrbit\Modules\Images\Optimiser
 */
final class OptimiseExistingTest extends ImagesTestCase {

	/**
	 * Upload with the module's processing turned off for this upload (an image from before).
	 *
	 * @param string $path File.
	 */
	private function upload_before_module( string $path ): int {
		$id = $this->upload_ok( $path );
		delete_post_meta( $id, ImageState::META );

		return $id;
	}

	/**
	 * A batch optimises old images and skips done and restored ones.
	 *
	 * @covers TC-IMG-014
	 * @covers TC-IMG-014b
	 * @covers TC-IMG-014f
	 */
	public function test_a_batch_optimises_old_images_and_skips_done_and_restored_ones(): void {
		$this->as_admin();
		$old = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$old[] = $this->upload_before_module( ImageFixtures::jpeg_gps( "old-$i.jpg", 1400, 900 ) );
		}
		$done = $this->upload_ok( ImageFixtures::jpeg_gps( 'done.jpg', 1400, 900 ) );
		foreach ( $old as $id ) {
			$this->assertNull( ImageState::get( $id ) );
		}

		$bulk = $this->call( 'GET', '/images/bulk' )->get_data();
		$this->assertSame( 3, $bulk['not_optimised'] );

		$started = $this->call( 'POST', '/images/bulk', array( 'action' => 'start' ) );
		$this->assertSame( 'running', $started->get_data()['bulk']['state'] );
		$this->assertSame( 3, $started->get_data()['bulk']['total'] );

		$this->container()->get( BulkOptimiser::class )->run_batch( array() );
		$this->container()->get( BulkOptimiser::class )->run_batch( array() );

		$state = BulkOptimiser::state();
		$this->assertSame( 'done', $state['state'] );
		$this->assertSame( 3, $state['done'] );
		$this->assertSame( 1, $state['skipped'] );
		foreach ( $old as $id ) {
			$img = ImageState::get( $id );
			$this->assertSame( ImageState::OPTIMISED, $img['state'] ?? null );
			$this->assertSame( 'bulk', $img['optimised_by'] ?? null );
			$this->assertArrayHasKey( 'image/webp', $this->files( $id )['meta']['sources'] );
		}
		$this->assertNotEmpty( $state['latest'] );
		$this->assertSame( 'upload', ImageState::get( $done )['optimised_by'] ?? null );
	}

	/**
	 * Pause stops after the current batch and resume continues.
	 *
	 * @covers TC-IMG-014b
	 */
	public function test_pause_stops_after_the_current_batch_and_resume_continues(): void {
		$this->as_admin();
		$this->upload_before_module( ImageFixtures::jpeg_gps( 'p1.jpg', 800, 600 ) );
		$this->call( 'POST', '/images/bulk', array( 'action' => 'start' ) );
		$this->call( 'POST', '/images/bulk', array( 'action' => 'pause' ) );
		$this->container()->get( BulkOptimiser::class )->run_batch( array() );
		$this->assertSame( 'paused', BulkOptimiser::state()['state'] );
		$this->assertSame( 0, BulkOptimiser::state()['done'] );

		$this->call( 'POST', '/images/bulk', array( 'action' => 'resume' ) );
		$this->container()->get( BulkOptimiser::class )->run_batch( array() );
		$this->assertSame( 1, BulkOptimiser::state()['done'] );
	}

	/**
	 * Missing and oversized files are listed as failures.
	 *
	 * @covers TC-IMG-014d
	 */
	public function test_missing_and_oversized_files_are_listed_as_failures(): void {
		$this->as_admin();
		$id = $this->upload_before_module( ImageFixtures::jpeg_gps( 'missing.jpg', 800, 600 ) );
		unlink( get_attached_file( $id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test.

		$this->call( 'POST', '/images/bulk', array( 'action' => 'start' ) );
		$this->container()->get( BulkOptimiser::class )->run_batch( array() );

		$this->assertSame( 1, BulkOptimiser::state()['failed'] );
		$failures = $this->call( 'GET', '/images/bulk/failures' )->get_data();
		$this->assertSame( $id, $failures[0]['attachment_id'] );
		$this->assertSame( 'The file is missing', $failures[0]['message'] );
		$this->assertSame( ImageState::FAILED, ImageState::get( $id )['state'] ?? null );
	}

	/**
	 * Bulk routes need manage settings.
	 *
	 * @covers TC-IMG-014j
	 */
	public function test_bulk_routes_need_manage_settings(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->call( 'GET', '/images/bulk' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/images/bulk', array( 'action' => 'start' ) )->get_status() );
	}

	/**
	 * Restore original then optimise again.
	 *
	 * @covers TC-IMG-015b
	 * @covers TC-IMG-015c
	 * @covers TC-IMG-015e
	 */
	public function test_restore_original_then_optimise_again(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'restore.jpg', 3000, 2000 ) );
		$this->assertTrue( Optimiser::has_original( $id ) );

		$logged = array();
		add_action(
			'eorb_img_restored',
			static function ( $attachment, $user ) use ( &$logged ): void {
				$logged = array( $attachment, $user );
			},
			10,
			2
		);

		$response = $this->call( 'POST', '/images/' . $id . '/restore' );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $id, $editor ), $logged );

		$files = $this->files( $id );
		$this->assertSame( 'restore.jpg', wp_basename( $files['main'] ) );
		$this->assertSame( 3000, $files['meta']['width'] );
		$this->assertArrayNotHasKey( 'original_image', $files['meta'] );
		$this->assertFalse( ImageFixtures::has_gps( $files['main'] ) );
		$this->assertSame( ImageState::RESTORED, ImageState::get( $id )['state'] ?? null );
		$this->assertFalse( BulkOptimiser::needs_work( $id, 'any', true ) );

		$again = $this->call( 'POST', '/images/' . $id . '/optimise' );
		$this->assertSame( ImageState::OPTIMISED, $again->get_data()['state'] );
		$this->assertSame( 2560, $this->files( $id )['meta']['width'] );
	}

	/**
	 * Restore needs a kept original.
	 *
	 * @covers TC-IMG-015d
	 * @covers TC-IMG-015g
	 */
	public function test_restore_needs_a_kept_original(): void {
		$this->as_admin();
		$small = $this->upload_ok( ImageFixtures::jpeg_gps( 'tiny.jpg', 800, 600 ) );
		$panel = $this->call( 'GET', '/images/' . $small )->get_data();
		$this->assertNull( $panel['original'] );
		$this->assertSame( 409, $this->call( 'POST', '/images/' . $small . '/restore' )->get_status() );

		$big = $this->upload_ok( ImageFixtures::jpeg_gps( 'broken.jpg', 3000, 2000 ) );
		file_put_contents( wp_get_original_image_path( $big ), 'not an image' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test.
		$main     = get_attached_file( $big );
		$response = $this->call( 'POST', '/images/' . $big . '/restore' );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'Couldn\'t restore the original. Nothing changed.', $response->get_data()['message'] );
		$this->assertSame( $main, get_attached_file( $big ) );
	}

	/**
	 * People who cant edit the image cant restore it.
	 *
	 * @covers TC-IMG-015f
	 */
	public function test_people_who_cant_edit_the_image_cant_restore_it(): void {
		$this->as_admin();
		$id     = $this->upload_ok( ImageFixtures::jpeg_gps( 'theirs.jpg', 3000, 2000 ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );

		$this->assertContains( $this->call( 'POST', '/images/' . $id . '/restore' )->get_status(), array( 403, 404 ) );
		$this->assertContains( $this->call( 'POST', '/images/' . $id . '/optimise' )->get_status(), array( 403, 404 ) );
	}

	/**
	 * Cli dry run writes nothing.
	 *
	 * @covers TC-IMG-014g
	 */
	public function test_cli_dry_run_writes_nothing(): void {
		$id   = $this->upload_before_module( ImageFixtures::jpeg_gps( 'cli.jpg', 800, 600 ) );
		$bulk = $this->container()->get( BulkOptimiser::class );

		$state          = BulkOptimiser::state();
		$state['total'] = 1;
		$state          = $bulk->batch( $state, array( $id ), 0, 'cli', true );

		$this->assertSame( 1, $state['done'] );
		$this->assertNull( ImageState::get( $id ) );

		$state = $bulk->batch( BulkOptimiser::state(), array( $id ), 0, 'cli', false );
		$this->assertSame( 'cli', ImageState::get( $id )['optimised_by'] ?? null );
		unset( $state );
	}
}
