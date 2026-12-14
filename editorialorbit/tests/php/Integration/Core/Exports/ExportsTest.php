<?php
/**
 * On-demand CSV exports: the job, the escaping and `/exports/{id}` (M1-T46).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Exports;

use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Core\Exports\Jobs\ExportCsvJob;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * A fake export type stands in for Pro's Activity log: the job writes its rows in batches of
 * 1,000, escapes formula-leading cells, and only the person who asked may read the file.
 *
 * @covers TC-WF-017c
 */
final class ExportsTest extends RestTestCase {

	/**
	 * The service under test.
	 *
	 * @var ExportService
	 */
	private ExportService $exports;

	public function set_up(): void {
		parent::set_up();
		$this->exports = Plugin::instance()->container()->get( ExportService::class );
		$this->exports->register_type( 'test_rows', new ExportsTestType() );
	}

	public function tear_down(): void {
		as_unschedule_all_actions( ExportService::JOB );
		parent::tear_down();
	}

	public function test_the_job_writes_every_row_in_batches_and_escapes_formulas(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id    = $this->exports->request( $admin, 'test_rows', array( 'rows' => 2500 ), 'Test' );

		$this->assertNotFalse( as_next_scheduled_action( ExportService::JOB, array( array( 'export_id' => $id ) ), 'editorialorbit-core' ) );

		$job    = Plugin::instance()->container()->get( ExportCsvJob::class );
		$status = array();
		for ( $run = 0; $run < 5; $run++ ) {
			$status[] = $job->run( array( 'export_id' => $id ) );
			if ( ExportRepository::STATUS_DONE === end( $status ) ) {
				break;
			}
		}
		$this->assertSame( array( 'queued', 'queued', 'done' ), $status );

		// Once done, a late run changes nothing.
		$this->assertSame( 'done', $job->run( array( 'export_id' => $id ) ) );

		$export = $this->exports->find( $id );
		$this->assertNotNull( $export );
		$this->assertSame( 2500, $export['row_count'] );
		$this->assertStringEndsWith( '.csv', (string) $export['file_path'] );
		$this->assertSame( 32 + 4, strlen( (string) $export['file_path'] ) );

		$path = (string) $this->exports->path( (string) $export['file_path'] );
		$csv  = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the test file.
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );

		$lines = array_map( 'str_getcsv', explode( "\n", trim( substr( $csv, 3 ) ) ) );
		$this->assertCount( 2501, $lines );
		$this->assertSame( array( 'Row', 'Text', 'Number' ), $lines[0] );
		$this->assertSame( array( '1', "'=HYPERLINK(\"http://x\")", '-5' ), $lines[1] );
		$this->assertSame( "'+1", $lines[2][1] );
		$this->assertSame( "'-1", $lines[3][1] );
		$this->assertSame( "'@SUM(A1)", $lines[4][1] );
		$this->assertSame( 'Plain, with "quotes"', $lines[5][1] );
		$this->assertSame( '2500', $lines[2500][0] );

		$this->assertTrue( is_readable( dirname( $path ) . '/index.php' ) );
		$this->assertTrue( is_readable( dirname( $path ) . '/.htaccess' ) );
	}

	public function test_only_the_requester_reads_the_export_and_its_file(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id    = $this->finished_export( $admin );

		wp_set_current_user( $admin );
		$response = $this->call( 'GET', '/exports/' . $id );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'done', $data['status'] );
		$this->assertSame( 3, $data['row_count'] );
		$this->assertStringContainsString( 'exports%2F' . $id . '%2Ffile', str_replace( '/', '%2F', (string) $data['download_url'] ) );
		$this->assertStringContainsString( '_wpnonce=', (string) $data['download_url'] );

		$file = $this->call( 'GET', '/exports/' . $id . '/file' );
		$this->assertSame( 200, $file->get_status() );
		$headers = $file->get_headers();
		$this->assertSame( 'text/csv; charset=utf-8', $headers['Content-Type'] );
		$this->assertSame( 'attachment; filename="test-rows.csv"', $headers['Content-Disposition'] );

		// Another administrator: 404, so export IDs don't leak.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 404, $this->call( 'GET', '/exports/' . $id )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/exports/' . $id . '/file' )->get_status() );

		// No export capability at all: 403 (authors can export Library collections, so a subscriber). Signed out: 401.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/exports/' . $id )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/exports/' . $id . '/file' )->get_status() );
	}

	public function test_polling_runs_a_batch_that_waited_too_long_for_the_queue(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id    = $this->exports->request( $admin, 'test_rows', array( 'rows' => 3 ), 'Test' );

		wp_set_current_user( $admin );
		// Just queued: the poll leaves it to Action Scheduler.
		$this->assertSame( 'queued', $this->call( 'GET', '/exports/' . $id )->get_data()['status'] );

		// WP-Cron never came: the batch is a minute late, so the poll runs it.
		as_unschedule_all_actions( ExportService::JOB );
		as_schedule_single_action( time() - 60, ExportService::JOB, array( array( 'export_id' => $id ) ), 'editorialorbit-core' );

		$data = $this->call( 'GET', '/exports/' . $id )->get_data();
		$this->assertSame( 'done', $data['status'] );
		$this->assertSame( 3, $data['row_count'] );
		$this->assertFalse( as_has_scheduled_action( ExportService::JOB, array( array( 'export_id' => $id ) ) ) );
	}

	public function test_an_expired_file_answers_410(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id    = $this->finished_export( $admin );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->update( $wpdb->prefix . 'eorb_exports', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $id ) );

		wp_set_current_user( $admin );
		$this->assertSame( 'expired', $this->call( 'GET', '/exports/' . $id )->get_data()['status'] );
		$response = $this->call( 'GET', '/exports/' . $id . '/file' );
		$this->assertSame( 410, $response->get_status() );
		$this->assertSame( 'eorb_export_expired', $response->get_data()['code'] );
	}

	public function test_a_person_without_the_type_capability_cannot_ask_and_a_lost_capability_fails_the_job(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		try {
			$this->exports->request( $editor, 'test_rows', array(), 'Test' );
			$this->fail( 'An editor asked for an admin export.' );
		} catch ( \EditorialOrbit\Core\Rest\RestError $error ) {
			$this->assertSame( 'rest_forbidden', $error->error_code() );
		}

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id    = $this->exports->request( $admin, 'test_rows', array( 'rows' => 3 ), 'Test' );
		get_userdata( $admin )->set_role( 'editor' );

		$this->assertSame( 'failed', Plugin::instance()->container()->get( ExportCsvJob::class )->run( array( 'export_id' => $id ) ) );
		$this->assertNull( $this->exports->find( $id )['file_path'] ?? null );
	}

	/**
	 * A finished three-row export.
	 *
	 * @param int $user_id Requester.
	 */
	private function finished_export( int $user_id ): int {
		$id = $this->exports->request( $user_id, 'test_rows', array( 'rows' => 3 ), 'Test' );
		$this->assertSame( 'done', Plugin::instance()->container()->get( ExportCsvJob::class )->run( array( 'export_id' => $id ) ) );

		return $id;
	}
}

/**
 * Rows `1…n`; the first few hold formula-like text.
 */
final class ExportsTestType implements ExportType {

	/**
	 * Admins only.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * Header.
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array( 'Row', 'Text', 'Number' );
	}

	/**
	 * File name.
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	public function file_name( array $params ): string {
		return 'test-rows.csv';
	}

	/**
	 * Rows after the cursor.
	 *
	 * @param array<string, mixed> $params  Parameters.
	 * @param string|null          $cursor  Cursor.
	 * @param int                  $limit   Batch size.
	 * @param int                  $user_id Requester.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		$total = isset( $params['rows'] ) ? (int) $params['rows'] : 0;
		$start = null === $cursor ? 0 : (int) $cursor;
		$texts = array( '=HYPERLINK("http://x")', '+1', '-1', '@SUM(A1)', 'Plain, with "quotes"' );
		$rows  = array();

		$end = min( $total, $start + $limit );
		for ( $i = $start; $i < $end; $i++ ) {
			$rows[] = array( $i + 1, $texts[ $i ] ?? 'Row ' . ( $i + 1 ), -5 );
		}

		$next = $start + count( $rows );

		return array(
			'rows'   => $rows,
			'cursor' => $next < $total ? (string) $next : null,
		);
	}
}
