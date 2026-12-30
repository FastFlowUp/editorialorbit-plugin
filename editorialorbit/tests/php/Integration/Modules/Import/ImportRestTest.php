<?php
/**
 * The `/import` routes, the job, dry runs, reports and clean-up (M2-T14, M2-T16;
 * EO-IMP-005, EO-IMP-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Import\RunAs;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Uploads a fixture in chunks numbered from 1 (R417), as `editorialorbit-importer push` does.
 */
final class ImportRestTest extends ImportTestCase {

	/**
	 * Send a request.
	 *
	 * @param string               $method  Method.
	 * @param string               $path    Path under the namespace.
	 * @param array<string, mixed> $body    JSON body.
	 * @param string|null          $raw     Raw body instead.
	 * @param array<string, mixed> $headers Headers.
	 */
	private function send( string $method, string $path, array $body = array(), ?string $raw = null, array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( null !== $raw ) {
			$request->set_body( $raw );
			$request->set_header( 'Content-Type', 'application/octet-stream' );
		} elseif ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, (string) $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Upload a bundle; returns the job ID.
	 *
	 * @param string               $zip     Bundle.
	 * @param array<string, mixed> $options Extra POST fields.
	 * @param bool                 $start   Also start it.
	 */
	private function upload( string $zip, array $options = array(), bool $start = true ): int {
		$bytes    = (string) file_get_contents( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$chunk    = 4096;
		$response = $this->send(
			'POST',
			'/import',
			$options + array(
				'filename'       => basename( $zip ),
				'size'           => strlen( $bytes ),
				'sha256'         => hash( 'sha256', $bytes ),
				'chunk_size'     => $chunk,
				'run_as_user_id' => $this->admin,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 'uploading', $data['status'] );
		$this->assertSame( (int) ceil( strlen( $bytes ) / $chunk ), $data['chunks_expected'] );

		foreach ( str_split( $bytes, $chunk ) as $index => $part ) {
			$put = $this->send( 'PUT', '/import/' . $data['id'] . '/chunks/' . ( $index + 1 ), array(), $part, array( 'X-EO-Chunk-Sha256' => hash( 'sha256', $part ) ) );
			$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		}
		if ( $start ) {
			$started = $this->send( 'POST', '/import/' . $data['id'] . '/start' );
			$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
			$this->assertSame( 'validating', $started->get_data()['status'] );
		}

		return (int) $data['id'];
	}

	/**
	 * Run the job until the run is over; returns the statuses seen.
	 *
	 * @param int $id Job.
	 * @return list<string>
	 */
	private function work( int $id ): array {
		$seen = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$run = $this->runs()->find( $id );
			$this->assertNotNull( $run );
			$seen[] = $run->status;
			if ( $run->is_finished() ) {
				break;
			}
			$this->imports()->step( $run, microtime( true ) + ( 0 === $i ? 0.0 : 60.0 ) );
		}

		return array_values( array_unique( $seen ) );
	}

	/**
	 * Chunked upload runs to done with reports.
	 *
	 * @covers TC-IMP-005
	 * @covers TC-IMP-005b
	 */
	public function test_chunked_upload_runs_to_done_with_reports(): void {
		$id   = $this->upload( self::fixture( 'valid.zip' ) );
		$seen = $this->work( $id );
		$this->assertSame( 'validating', $seen[0] );
		$this->assertContains( 'importing', $seen );
		$this->assertSame( 'done', end( $seen ) );

		$job = $this->send( 'GET', '/import/' . $id )->get_data();
		$this->assertSame( 'done', $job['status'] );
		$this->assertFalse( $job['dry_run'] );
		$this->assertSame( 20, $job['progress']->tasks['total'] ?? $job['progress']['tasks']['total'] );
		$this->assertStringContainsString( 'format=json', $job['report']['json_url'] );
		$this->assertStringContainsString( 'format=html', $job['report']['html_url'] );

		$json = $this->send( 'GET', '/import/' . $id . '/report', array( 'format' => 'json' ) );
		$this->assertSame( 200, $json->get_status() );
		$this->assertSame( $id, $json->get_data()['import_id'] );

		$list = $this->send( 'GET', '/import' )->get_data();
		$this->assertSame( $id, $list[0]['id'] );
	}

	/**
	 * Editor is refused.
	 *
	 * @covers TC-IMP-005d
	 * @covers TC-IMP-008d
	 */
	public function test_editor_is_refused(): void {
		$id = $this->upload( self::fixture( 'valid.zip' ), array(), false );
		$this->sign_in( 'editor' );
		foreach ( array( array( 'POST', '/import' ), array( 'GET', '/import/' . $id ), array( 'GET', '/import/' . $id . '/report' ), array( 'GET', '/import' ) ) as $call ) {
			$response = $this->send( $call[0], $call[1], 'GET' === $call[0] ? array( 'format' => 'html' ) : array() );
			$this->assertSame( 403, $response->get_status(), $call[1] );
			$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code() );
		}
	}

	/**
	 * Signed out request is refused.
	 *
	 * @covers TC-IMP-005e
	 */
	public function test_signed_out_request_is_refused(): void {
		wp_set_current_user( 0 );
		$response = $this->send( 'POST', '/import', array( 'run_as_user_id' => 1 ) );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );
		$this->assertSame( 0, $this->runs()->count() );
	}

	/**
	 * Bad chunk and missing chunk.
	 *
	 * @covers TC-IMP-005f
	 */
	public function test_bad_chunk_and_missing_chunk(): void {
		$bytes = (string) file_get_contents( self::fixture( 'valid.zip' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$data  = $this->send(
			'POST',
			'/import',
			array(
				'filename'       => 'valid.zip',
				'size'           => strlen( $bytes ),
				'sha256'         => hash( 'sha256', $bytes ),
				'chunk_size'     => 4096,
				'run_as_user_id' => $this->admin,
			)
		)->get_data();

		$bad = $this->send( 'PUT', '/import/' . $data['id'] . '/chunks/1', array(), substr( $bytes, 0, 4096 ), array( 'X-EO-Chunk-Sha256' => str_repeat( '0', 64 ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'eorb_chunk_checksum', $bad->as_error()->get_error_code() );

		$range = $this->send( 'PUT', '/import/' . $data['id'] . '/chunks/0', array(), 'x', array( 'X-EO-Chunk-Sha256' => hash( 'sha256', 'x' ) ) );
		$this->assertSame( 409, $range->get_status() );

		$start = $this->send( 'POST', '/import/' . $data['id'] . '/start' );
		$this->assertSame( 409, $start->get_status() );
		$this->assertSame( 'eorb_chunks_missing', $start->as_error()->get_error_code() );
	}

	/**
	 * Assembled bundle checksum mismatch.
	 *
	 * @covers TC-IMP-005g
	 */
	public function test_assembled_bundle_checksum_mismatch(): void {
		$before = $this->counts();
		$id     = $this->upload( self::fixture( 'valid.zip' ), array( 'sha256' => str_repeat( 'a', 64 ) ), false );
		$start  = $this->send( 'POST', '/import/' . $id . '/start' );
		$this->assertSame( 400, $start->get_status() );
		$this->assertSame( 'eorb_bundle_checksum', $start->as_error()->get_error_code() );
		$this->assertSame( $before, $this->counts() );
	}

	/**
	 * Run as user is required.
	 *
	 * @covers TC-IMP-005h
	 */
	public function test_run_as_user_is_required(): void {
		$response = $this->send(
			'POST',
			'/import',
			array(
				'filename'   => 'b.zip',
				'size'       => 10,
				'sha256'     => str_repeat( 'a', 64 ),
				'chunk_size' => 10,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_user_required', $response->as_error()->get_error_code() );
	}

	/**
	 * Cancel running and refuse cancel done.
	 *
	 * @covers TC-IMP-005i
	 */
	public function test_cancel_running_and_refuse_cancel_done(): void {
		$id = $this->upload( self::fixture( 'valid.zip' ) );
		$this->imports()->runner()->prepare( $this->runs()->find( $id ) ?? $this->fail( 'No run.' ) ); // Validated: now importing.
		$cancel = $this->send( 'DELETE', '/import/' . $id );
		$this->assertSame( 200, $cancel->get_status() );
		$this->assertTrue( $cancel->get_data()['cancelled'] );
		$run = $this->runs()->find( $id );
		$this->assertSame( ImportRun::CANCELLED, $run?->status );
		$this->assertNull( $run?->bundle_path );

		$done = $this->upload( self::fixture( 'valid.zip' ) );
		$this->work( $done );
		$this->assertSame( 409, $this->send( 'DELETE', '/import/' . $done )->get_status() );
	}

	/**
	 * Dry run writes nothing and plans every record.
	 *
	 * @covers TC-IMP-008
	 */
	public function test_dry_run_writes_nothing_and_plans_every_record(): void {
		$before = $this->counts();
		$id     = $this->upload( self::fixture( 'valid.zip' ), array( 'dry_run' => true ) );
		$this->work( $id );
		$after = $this->counts();
		unset( $before['import_map'], $after['import_map'] );
		$this->assertSame( $before, $after );

		$job = $this->send( 'GET', '/import/' . $id )->get_data();
		$this->assertSame( 'done', $job['status'] );
		$this->assertTrue( $job['dry_run'] );
		$this->assertTrue( $job['can_import'] );
		$report = $job['report']['data'];
		$this->assertTrue( $report['dry_run'] );
		$this->assertSame( 20, $report['totals']['tasks']['created'] );
		$this->assertSame( 7, $report['totals']['campaigns']['created'] );

		$cli = $this->import( self::fixture( 'valid.zip' ), array( 'dry_run' => true ) );
		$this->assertSame( ImportRun::DONE, $cli->status );
		$this->assertSame( 0, $this->counts()['tasks'] );

		// "Import now" turns the tested bundle into a real run.
		$real = $this->send( 'POST', '/import/' . $id . '/run' );
		$this->assertSame( 202, $real->get_status() );
		$this->work( (int) $real->get_data()['id'] );
		$this->assertSame( 20, $this->counts()['tasks'] );
	}

	/**
	 * Reports hold every section in a protected folder.
	 *
	 * @covers TC-IMP-008b
	 * @covers TC-IMP-008c
	 */
	public function test_reports_hold_every_section_in_a_protected_folder(): void {
		self::factory()->user->create( array( 'user_email' => 'ben@lumen.test' ) );
		$run = $this->import( self::fixture( 'valid.zip' ) );
		$this->assertNotNull( $run->report_path );

		$dir = dirname( (string) $run->report_path );
		$this->assertSame( 1, preg_match( '/^[0-9a-f]{32}$/', basename( $dir ) ) );
		$this->assertStringStartsWith( $this->base, $dir );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $dir . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test read.
		$this->assertFileExists( $dir . '/index.php' );

		$json = $this->report( $run );
		foreach ( array( 'totals', 'failures', 'user_mapping', 'conflicts', 'missing_in_source', 'assets', 'notices' ) as $key ) {
			$this->assertArrayHasKey( $key, $json );
		}
		$this->assertSame( 2, $json['user_mapping']['matched'] );
		$this->assertCount( 6, $json['user_mapping']['unmatched'] );
		$this->assertNotEmpty( $json['user_mapping']['role_suggestions'] );

		$html = (string) file_get_contents( $dir . '/report.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test read.
		foreach ( array( 'Totals', 'User mapping gaps', 'File checksums', 'chloe@lumen.test' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}

		$response = $this->send( 'GET', '/import/' . $run->id . '/report', array( 'format' => 'html' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'text/html', (string) $response->get_headers()['Content-Type'] );
	}

	/**
	 * Cleanup deletes bundles unless kept.
	 *
	 * @covers TC-IMP-008h
	 */
	public function test_cleanup_deletes_bundles_unless_kept(): void {
		$plain = $this->upload( self::fixture( 'valid.zip' ), array( 'dry_run' => true ) );
		$kept  = $this->upload( self::fixture( 'valid.zip' ), array( 'dry_run' => true, 'keep_bundle' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->work( $plain );
		$this->work( $kept );

		$this->imports()->cleanup( array( 'import_id' => $plain ) );
		$this->imports()->cleanup( array( 'import_id' => $kept ) );

		$this->assertNull( $this->runs()->find( $plain )?->bundle_path );
		$this->assertFileDoesNotExist( dirname( (string) $this->runs()->find( $plain )?->report_path ) . '/bundle.zip' );
		$this->assertFileExists( (string) $this->runs()->find( $kept )?->bundle_path );
		$this->assertFileExists( (string) $this->runs()->find( $plain )?->report_path, 'The report stays.' );
	}

	/**
	 * An import runs as the person who starts it, or as someone they manage who can do no more
	 * than they can: never as a more powerful account, and the right is checked again at work.
	 *
	 * @covers TC-IMP-005k
	 */
	public function test_an_import_never_runs_as_a_more_powerful_account(): void {
		$body     = array(
			'filename'   => 'b.zip',
			'size'       => 10,
			'sha256'     => str_repeat( 'a', 64 ),
			'chunk_size' => 4096,
		);
		$delegate = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $delegate )->add_cap( 'eorb_manage_settings' );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );

		wp_set_current_user( $delegate );
		$refused = $this->send( 'POST', '/import', $body + array( 'run_as_user_id' => $this->admin ) );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'eorb_import_user_forbidden', $refused->as_error()->get_error_code() );
		$this->assertSame( 403, $this->send( 'POST', '/import', $body + array( 'run_as_user_id' => $author ) )->get_status(), 'Not without the right to edit that person.' );
		$this->assertSame( 201, $this->send( 'POST', '/import', $body + array( 'run_as_user_id' => $delegate ) )->get_status(), 'As themselves.' );

		// Even with edit_users and promote_users, an administrator can do more than they can.
		get_userdata( $delegate )->add_cap( 'edit_users' );
		get_userdata( $delegate )->add_cap( 'promote_users' );
		$this->assertFalse( RunAs::allowed( $delegate, $this->admin ) );
		if ( ! is_multisite() ) {
			$this->assertTrue( RunAs::allowed( $delegate, $author ) );
			$this->assertTrue( RunAs::allowed( $this->admin, $author ) );
		}
	}

	/**
	 * A run whose starter lost the right stops before its next batch, and the current user is
	 * put back.
	 *
	 * @covers TC-IMP-005k
	 */
	public function test_a_run_stops_when_its_starter_loses_the_right(): void {
		$delegate = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $delegate );
		$id = $this->upload( self::fixture( 'valid.zip' ), array( 'run_as_user_id' => $delegate ) );
		( new \WP_User( $delegate ) )->set_role( 'subscriber' );
		wp_set_current_user( 0 );
		$this->work( $id );

		$run = $this->runs()->find( $id );
		$this->assertSame( 'failed', $run->status );
		$this->assertStringContainsString( 'can no longer import', (string) $run->error );
		$this->assertSame( 0, get_current_user_id() );
	}
}
