<?php
/**
 * `eorb_cleanup` sweeps with a fake repository.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Jobs;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Jobs\CleanupJob;
use EditorialOrbit\Core\Jobs\CleanupRepository;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Read notifications older than 90 days go in batches; expired export files are deleted only
 * inside the exports folder and their rows are kept.
 */
final class CleanupJobTest extends TestCase {

	/**
	 * Temporary uploads folder.
	 *
	 * @var string
	 */
	private string $uploads;

	protected function set_up(): void {
		parent::set_up();

		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.

		$this->uploads = sys_get_temp_dir() . '/eorb-cleanup-' . uniqid();
		mkdir( $this->uploads . '/editorialorbit/exports', 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.

		Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => $this->uploads ) );
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( (string) $path, '/' ) . '/' );
		Functions\when( 'path_is_absolute' )->alias( static fn( $path ) => str_starts_with( (string) $path, '/' ) );
		Functions\when( 'wp_delete_file' )->alias( static fn( $file ) => unlink( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test double.
	}

	protected function tear_down(): void {
		foreach ( (array) glob( $this->uploads . '/{,*/,*/*/}*', GLOB_BRACE ) as $file ) {
			if ( is_file( (string) $file ) ) {
				unlink( (string) $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
			}
		}
		parent::tear_down();
	}

	public function test_read_notifications_are_deleted_in_batches_older_than_90_days(): void {
		$repository                       = new FakeCleanupRepository();
		$repository->notification_batches = array( 1000, 1000, 12 );

		$result = ( new CleanupJob( $repository ) )->run();

		$this->assertSame( 2012, $result['notifications'] );
		$this->assertCount( 3, $repository->notification_cutoffs );

		$cutoff = strtotime( $repository->notification_cutoffs[0] . ' UTC' );
		$this->assertEqualsWithDelta( time() - 90 * 86400, $cutoff, 5 );
	}

	public function test_expired_export_files_are_deleted_inside_the_exports_folder_only(): void {
		$inside  = $this->uploads . '/editorialorbit/exports/a1b2.csv';
		$outside = $this->uploads . '/keep-me.csv';
		file_put_contents( $inside, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		file_put_contents( $outside, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		$repository                = new FakeCleanupRepository();
		$repository->expired_files = array(
			array(
				'id'        => 4,
				'file_path' => 'a1b2.csv',
			),
			array(
				'id'        => 5,
				'file_path' => '../../keep-me.csv',
			),
		);

		$result = ( new CleanupJob( $repository ) )->run();

		$this->assertFileDoesNotExist( $inside );
		$this->assertFileExists( $outside );
		$this->assertSame( 2, $result['export_files'] );
		$this->assertSame( array( 4, 5 ), $repository->cleared );
	}
}

/**
 * Cleanup repository that touches no database.
 */
final class FakeCleanupRepository extends CleanupRepository {

	/**
	 * Rows each delete call reports.
	 *
	 * @var array<int, int>
	 */
	public array $notification_batches = array();

	/**
	 * Cut-offs the job asked for.
	 *
	 * @var array<int, string>
	 */
	public array $notification_cutoffs = array();

	/**
	 * Expired export rows to return once.
	 *
	 * @var array<int, array{id: int, file_path: string}>
	 */
	public array $expired_files = array();

	/**
	 * Export IDs whose file was cleared.
	 *
	 * @var array<int, int>
	 */
	public array $cleared = array();

	public function __construct() {
		// No database.
	}

	public function delete_read_notifications( string $before, int $limit ): int {
		$this->notification_cutoffs[] = $before;

		return (int) array_shift( $this->notification_batches );
	}

	public function expired_export_files( string $now, int $limit ): array {
		$rows                = $this->expired_files;
		$this->expired_files = array();

		return $rows;
	}

	public function clear_export_file( int $export_id ): void {
		$this->cleared[] = $export_id;
	}
}
