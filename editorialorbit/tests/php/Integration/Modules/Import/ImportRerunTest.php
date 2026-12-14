<?php
/**
 * Re-runs, conflicts, resume and partial failures (M2-T10, M2-T15; EO-IMP-004, EO-IMP-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

/**
 * Imports `valid.zip` and variants of it more than once.
 */
final class ImportRerunTest extends ImportTestCase {

	/**
	 * Second run creates nothing.
	 *
	 * @covers TC-IMP-006
	 * @covers TC-IMP-006d
	 */
	public function test_second_run_creates_nothing(): void {
		$this->import( self::fixture( 'valid.zip' ) );
		$before = $this->counts();

		$run    = $this->import( self::fixture( 'valid.zip' ) );
		$after  = $this->counts();
		$report = $this->report( $run );

		$this->assertSame( ImportRun::DONE, $run->status );
		unset( $before['activity_import'], $after['activity_import'] );
		$this->assertSame( $before, $after );
		foreach ( array( 'campaigns', 'tasks', 'workflows', 'assets', 'comments', 'briefs', 'labels', 'fields', 'teams' ) as $entity ) {
			$this->assertSame( 0, $report['totals'][ $entity ]['created'], $entity );
			$this->assertSame( 0, $report['totals'][ $entity ]['failed'], $entity );
		}
		$this->assertSame( 80, $report['totals']['history']['skipped'] );
	}

	/**
	 * Local edit wins unless overwrite.
	 *
	 * @covers TC-IMP-006b
	 */
	public function test_local_edit_wins_unless_overwrite(): void {
		$this->import( self::fixture( 'valid.zip' ) );
		$task_id = (int) $this->local( 'tasks', 't03' );
		$tasks   = $this->container()->get( TaskRepository::class );
		$tasks->update( $task_id, array( 'title' => 'Edited here' ) );

		$run = $this->import( self::fixture( 'valid.zip' ) );
		$tasks->forget();
		$this->assertSame( 'Edited here', $tasks->get( $task_id )?->title );
		$conflicts = $this->report( $run )['conflicts'];
		$this->assertContains(
			array(
				'entity'    => 'tasks',
				'source_id' => 't03',
				'local_id'  => $task_id,
			),
			$conflicts
		);

		$this->import( self::fixture( 'valid.zip' ), array( 'overwrite' => true ) );
		$tasks->forget();
		$this->assertSame( 'Task 3', $tasks->get( $task_id )?->title );
	}

	/**
	 * Record removed from source is left and listed.
	 *
	 * @covers TC-IMP-006c
	 */
	public function test_record_removed_from_source_is_left_and_listed(): void {
		$this->import( self::fixture( 'valid.zip' ) );
		$dir = $this->unzip_fixture( 'valid.zip' );
		self::rewrite(
			$dir,
			'campaigns.json',
			static function ( array $data ): array {
				$data['records'] = array_values( array_filter( $data['records'], static fn( array $record ): bool => 'c07' !== $record['source_id'] ) );
				return $data;
			}
		);
		// Tasks no longer link the removed campaign; the manifest count drops by one.
		self::rewrite(
			$dir,
			'tasks.json',
			static function ( array $data ): array {
				foreach ( $data['records'] as $index => $record ) {
					$data['records'][ $index ]['linked_campaign_source_ids'] = array_values( array_diff( $record['linked_campaign_source_ids'] ?? array(), array( 'c07' ) ) );
				}
				return $data;
			}
		);
		$manifest                        = json_decode( (string) file_get_contents( $dir . '/manifest.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$manifest['counts']['campaigns'] = 6;
		file_put_contents( $dir . '/manifest.json', (string) wp_json_encode( $manifest ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		self::zip_dir( $dir, $dir . '.zip' );

		$local = (int) $this->local( 'campaigns', 'c07' );
		$run   = $this->import( $dir . '.zip' );
		$this->assertSame( ImportRun::DONE, $run->status, (string) wp_json_encode( $this->report( $run )['validation'] ) );
		$this->assertSame( $local, $this->local( 'campaigns', 'c07' ) );
		$this->assertContains(
			array(
				'entity'    => 'campaigns',
				'source_id' => 'c07',
				'local_id'  => $local,
			),
			$this->report( $run )['missing_in_source']
		);
	}

	/**
	 * Interrupted run resumes from its checkpoint.
	 *
	 * @covers TC-IMP-004c
	 */
	public function test_interrupted_run_resumes_from_its_checkpoint(): void {
		$made = $this->imports()->create_cli( self::fixture( 'valid.zip' ), $this->admin, array() );
		$run  = $this->imports()->runner()->prepare( $made['run'] );
		// One batch per call (deadline already passed), until the campaigns phase is behind us:
		// then the process "dies".
		for ( $i = 0; $i < 50 && 'assets' !== ( $run->checkpoint['phase'] ?? '' ); $i++ ) {
			$run = $this->imports()->runner()->advance( $run, 1.0 );
		}
		$this->assertSame( ImportRun::IMPORTING, $run->status );
		$this->assertSame( 'assets', $run->checkpoint['phase'] );
		$campaigns = $this->counts()['campaigns'];
		$this->assertSame( 0, $this->counts()['tasks'] );

		$again = $this->imports()->create_cli( self::fixture( 'valid.zip' ), $this->admin, array() );
		$this->assertTrue( $again['resumed'] );
		$this->assertSame( $run->id, $again['run']->id );
		$done = $this->imports()->runner()->advance( $this->imports()->runner()->prepare( $again['run'] ) );

		$this->assertSame( ImportRun::DONE, $done->status );
		$this->assertSame( $campaigns, $this->counts()['campaigns'], 'No duplicate campaigns.' );
		$this->assertSame( 20, $this->counts()['tasks'] );
	}

	/**
	 * One failed task is reported.
	 *
	 * @covers TC-IMP-004d
	 */
	public function test_one_failed_task_is_reported(): void {
		$dir = $this->unzip_fixture( 'valid.zip' );
		self::rewrite(
			$dir,
			'tasks.json',
			static function ( array $data ): array {
				$data['records'][15]['post_type'] = 'landing';
				return $data;
			}
		);
		self::zip_dir( $dir, $dir . '.zip' );

		$run    = $this->import( $dir . '.zip' );
		$report = $this->report( $run );
		$this->assertSame( ImportRun::DONE, $run->status );
		$this->assertSame( 1, $report['totals']['tasks']['failed'] );
		$this->assertSame( 'eorb_post_type_not_gated', $report['failures'][0]['code'] );
		$this->assertSame( 't16', $report['failures'][0]['source_id'] );
	}
}
