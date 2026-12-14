<?php
/**
 * Approval record: CSV, PDF, preview, permissions and the bulk export (M3-T43, M3-T44;
 * EO-WF-038).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Governance;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Modules\Governance\ApprovalRecord\ApprovalRecordBuilder;
use EditorialOrbit\Modules\Governance\ApprovalRecord\ApprovalRecordService;
use EditorialOrbit\Modules\Governance\ApprovalRecord\CsvRenderer;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Tests.
 *
 * @covers \EditorialOrbit\Modules\Governance\ApprovalRecord\ApprovalRecordController
 * @covers \EditorialOrbit\Modules\Governance\ApprovalRecord\ApprovalRecordBuilder
 * @covers \EditorialOrbit\Modules\Governance\ApprovalRecord\ApprovalRecordService
 * @covers \EditorialOrbit\Modules\Governance\ApprovalRecord\CsvRenderer
 * @covers \EditorialOrbit\Modules\Governance\ApprovalRecord\PdfRenderer
 * @covers \EditorialOrbit\Modules\Governance\ApprovalRecord\PdfWriter
 */
final class ApprovalRecordTest extends WP_UnitTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Approver.
	 *
	 * @var int
	 */
	private int $approver = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin    = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Ada Admin',
			)
		);
		$this->approver = self::factory()->user->create(
			array(
				'role'         => 'eorb_approver',
				'display_name' => 'Maya Chen',
			)
		);
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * CSV: one row per decision with person, role, times, version and fingerprint; the
	 * override row has its reason; the export is logged.
	 *
	 * @covers TC-WF-038b
	 */
	public function test_csv_rows_per_decision(): void {
		$task = $this->approved_task();
		$this->container()->get( ActivityLogger::class )->log(
			'gate.overridden',
			'task',
			$task->id,
			array(
				'actor_id' => $this->admin,
				'meta'     => array( 'reason' => 'Breaking news, legal on the phone' ),
			)
		);

		$response = $this->call( 'GET', '/tasks/' . $task->id . '/approval-record', array( 'format' => 'csv' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'text/csv', (string) $response->get_headers()['Content-Type'] );
		$this->assertStringContainsString( 'approval-record-TSK-' . $task->id . '.csv', (string) $response->get_headers()['Content-Disposition'] );

		$lines = array_values( array_filter( explode( "\r\n", (string) $response->get_data()['bytes'] ) ) );
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $lines[0] );
		$rows     = array_map( 'str_getcsv', array_slice( $lines, 1 ) );
		$approved = array_values( array_filter( $rows, static fn( array $row ): bool => 'Approved' === $row[5] ) );
		$this->assertCount( 1, $approved );
		$this->assertSame( 'Maya Chen', $approved[0][6] );
		$this->assertSame( 'Approver', $approved[0][7] );
		$this->assertStringEndsWith( 'UTC', $approved[0][9] );
		$this->assertMatchesRegularExpression( '/^\d+$/', $approved[0][10] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $approved[0][11] );

		$override = array_values( array_filter( $rows, static fn( array $row ): bool => 'Emergency override' === $row[5] ) );
		$this->assertSame( 'Breaking news, legal on the phone', $override[0][12] );
		$this->assertSame( 1, $this->activity_count( 'approval_record.exported' ) );
	}

	/**
	 * The PDF is built without any outgoing request and has the footer and page numbers.
	 *
	 * @covers TC-WF-038
	 * @covers TC-WF-038c
	 */
	public function test_pdf_makes_no_request(): void {
		$task     = $this->approved_task();
		$requests = 0;
		$recorder = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'pre_http_request', $recorder );
		$response = $this->call(
			'GET',
			'/tasks/' . $task->id . '/approval-record',
			array(
				'format'  => 'pdf',
				'include' => array( 'comments', 'checks', 'ai_use', 'changes' ),
			)
		);
		remove_filter( 'pre_http_request', $recorder );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $requests );
		$pdf = (string) $response->get_data()['bytes'];
		$this->assertStringStartsWith( '%PDF-1.4', $pdf );
		$this->assertStringEndsWith( "%%EOF\n", $pdf );
		$this->assertStringContainsString( 'Created by EditorialOrbit from the Activity log on', $pdf );
		$this->assertStringContainsString( '(Page 1 of 1)', $pdf );
		$this->assertStringContainsString( 'TSK-' . $task->id, $pdf );
		$this->assertStringContainsString( 'Maya Chen', $pdf );
	}

	/**
	 * Without `eorb_view_activity`, or without access to the task: 403.
	 *
	 * @covers TC-WF-038d
	 */
	public function test_permissions(): void {
		$task   = $this->approved_task();
		$writer = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $writer )->remove_cap( 'eorb_view_activity' );
		$user = get_userdata( $writer );
		$user->add_cap( 'eorb_view_activity', false );
		wp_set_current_user( $writer );
		$this->assertSame( 403, $this->call( 'GET', '/tasks/' . $task->id . '/approval-record', array( 'format' => 'csv' ) )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/tasks/' . $task->id . '/approval-record', array( 'format' => 'csv' ) )->get_status() );
	}

	/**
	 * A task with no decisions: the preview is empty and the CSV still has the task's row.
	 *
	 * @covers TC-WF-038f
	 */
	public function test_no_decisions(): void {
		$task    = $this->task_on_workflow();
		$preview = $this->call( 'GET', '/tasks/' . $task->id . '/approval-record', array( 'format' => 'json' ) );
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( array(), $preview->get_data()['decisions'] );
		$this->assertSame( 0, $this->activity_count( 'approval_record.exported' ) );

		$csv = (string) $this->call( 'GET', '/tasks/' . $task->id . '/approval-record', array( 'format' => 'csv' ) )->get_data()['bytes'];
		$this->assertStringContainsString( 'Nothing approved yet', $csv );
	}

	/**
	 * Same data and time → the same bytes; the activity rows used have no edit route.
	 *
	 * @covers TC-WF-038g
	 */
	public function test_reproducible(): void {
		$task    = $this->approved_task();
		$builder = $this->container()->get( ApprovalRecordBuilder::class );
		$now     = 1793000000;
		$first   = CsvRenderer::render( $builder->build( $task, array( 'checks' ), $this->admin, $now ) );
		$second  = CsvRenderer::render( $builder->build( $task, array( 'checks' ), $this->admin, $now ) );
		$this->assertSame( $first, $second );

		$routes = rest_get_server()->get_routes();
		foreach ( array_keys( $routes ) as $route ) {
			$this->assertDoesNotMatchRegularExpression( '#^/editorialorbit/v1/activity(-log)?/\(\?P<id>#', $route );
		}
	}

	/**
	 * A task with 200 activity entries exports in well under 10 seconds.
	 *
	 * @covers TC-WF-038h
	 */
	public function test_large_task_is_fast(): void {
		$task   = $this->approved_task();
		$logger = $this->container()->get( ActivityLogger::class );
		for ( $i = 0; $i < 200; $i++ ) {
			$logger->log(
				'step.completed',
				'task',
				$task->id,
				array( 'after' => array( 'step' => 'Draft ' . $i ) )
			);
		}
		$start    = microtime( true );
		$response = $this->call(
			'GET',
			'/tasks/' . $task->id . '/approval-record',
			array(
				'format'  => 'pdf',
				'include' => array( 'comments', 'checks', 'ai_use', 'changes' ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertLessThan( 10.0, microtime( true ) - $start );
		$this->assertStringContainsString( '(Page 2 of', (string) $response->get_data()['bytes'] );
	}

	/**
	 * Bulk export: CSV of every matching task, zip of PDFs, 7 days, listed; bad dates refused.
	 *
	 * @covers TC-WF-038e
	 */
	public function test_bulk_export(): void {
		$first  = $this->approved_task();
		$second = $this->approved_task();
		$today  = wp_date( 'Y-m-d' );

		$this->assertSame( 400, $this->call( 'POST', '/activity/approval-records', array( 'from' => 'soon' ) )->get_status() );

		$queued = $this->call(
			'POST',
			'/activity/approval-records',
			array(
				'from'   => $today,
				'to'     => $today,
				'format' => 'csv',
			)
		);
		$this->assertSame( 202, $queued->get_status() );
		$id = (int) $queued->get_data()['export_id'];
		$this->container()->get( ApprovalRecordService::class )->run_batch( $id );

		$export = $this->container()->get( ExportRepository::class )->find( $id );
		$this->assertNotNull( $export );
		$this->assertSame( 'done', $export['status'] );
		$this->assertSame( 'approval_record', $export['type'] );
		$this->assertGreaterThan( time() + 6 * DAY_IN_SECONDS, strtotime( (string) $export['expires_at'] . ' UTC' ) );
		$path = $this->container()->get( ExportService::class )->path( (string) $export['file_path'] );
		$this->assertNotNull( $path );
		$csv = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test read.
		$this->assertStringContainsString( 'TSK-' . $first->id, $csv );
		$this->assertStringContainsString( 'TSK-' . $second->id, $csv );

		$listed = $this->call( 'GET', '/activity/approval-records' )->get_data();
		$this->assertSame( $id, $listed[0]['id'] );
		$this->assertNotNull( $listed[0]['download_url'] );

		if ( class_exists( \ZipArchive::class ) ) {
			$zip_id = (int) $this->call(
				'POST',
				'/activity/approval-records',
				array(
					'from'   => $today,
					'to'     => $today,
					'format' => 'pdf_zip',
				)
			)->get_data()['export_id'];
			$this->container()->get( ApprovalRecordService::class )->run_batch( $zip_id );
			$zip_row = $this->container()->get( ExportRepository::class )->find( $zip_id );
			$this->assertNotNull( $zip_row );
			$this->assertSame( 'done', $zip_row['status'] );
			$archive = new \ZipArchive();
			$this->assertTrue( $archive->open( (string) $this->container()->get( ExportService::class )->path( (string) $zip_row['file_path'] ) ) );
			$this->assertSame( 3, $archive->count() );
			$archive->close();
		}
	}

	// Helpers.

	/**
	 * A task submitted and approved by Maya.
	 */
	private function approved_task(): Task {
		$task = $this->task_on_workflow();
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' )->get_status() );
		wp_set_current_user( $this->approver );
		$this->container()->get( WorkflowService::class )->approve( $this->task( $task->id ) );
		wp_set_current_user( $this->admin );

		return $this->task( $task->id );
	}

	/**
	 * A task on a Draft → Approval set, with a saved doc.
	 */
	private function task_on_workflow(): Task {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Record ' . wp_generate_password( 4, false ),
				'steps' => array(
					array(
						'name'      => 'Draft',
						'assignees' => array( array( 'type' => 'author' ) ),
						'actions'   => array( 'writeEditContent' ),
					),
					array(
						'name'        => 'Legal',
						'is_approval' => true,
						'assignees'   => array(
							array(
								'type'  => 'role',
								'value' => 'eorb_approver',
							),
						),
						'actions'     => array( 'approve' ),
					),
				),
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$workflow = (int) $response->get_data()['id'];
		$pick     = static fn(): int => $workflow;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task     = $this->container()->get( TaskService::class )->create( array( 'title' => 'Introducing Lumen 3.0' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		$content = $this->call( 'GET', '/tasks/' . $task->id . '/content' );
		$this->call(
			'PUT',
			'/tasks/' . $task->id . '/content',
			array(
				'doc'              => array(
					'type'    => 'doc',
					'content' => array(
						array(
							'type'    => 'paragraph',
							'content' => array(
								array(
									'type' => 'text',
									'text' => 'Lumen 3.0 is here.',
								),
							),
						),
					),
				),
				'expected_version' => $content->get_data()['version'],
			)
		);

		return $this->task( $task->id );
	}

	/**
	 * Activity entries of an action.
	 *
	 * @param string $action Action.
	 */
	private function activity_count( string $action ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action = %s', $wpdb->prefix . 'eorb_activity', $action ) );
	}

	/**
	 * A REST call.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path.
	 * @param array<string, mixed> $params Params.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_ensure_response( rest_get_server()->dispatch( $request ) );
	}

	/**
	 * A fresh task.
	 *
	 * @param int $task_id Task.
	 */
	private function task( int $task_id ): Task {
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$task = $repository->get( $task_id );
		$this->assertNotNull( $task );

		return $task;
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
