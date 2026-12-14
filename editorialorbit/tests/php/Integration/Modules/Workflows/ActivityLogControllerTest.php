<?php
/**
 * The site-wide Activity log: list, filters, CSV export and access (EO-WF-017, M1-T46).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\Jobs\ExportCsvJob;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Workflows\ActivityLog\ActivityLogController;
use EditorialOrbit\Modules\Workflows\ActivityLog\ActivityLogExport;
use EditorialOrbit\Modules\Workflows\ActivityLog\ActivityLogFeature;
use EditorialOrbit\Modules\Workflows\MultiStepExtension;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * `GET /activity-log`, `GET /activity-log/filters`, `POST /activity-log/export` and the
 * `activity_log` CSV, with both plugins loaded.
 */
final class ActivityLogControllerTest extends WP_UnitTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();

		( new RoleInstaller( new Capabilities() ) )->install();

		if ( ! $this->container()->has( ActivityLogController::class ) ) {
			Plugin::instance()->add_provider( new MultiStepExtension() );
		}
		$this->container()->get( ExportService::class )->register_type( ActivityLogExport::TYPE, $this->container()->get( ActivityLogExport::class ) );

		$this->clear_log();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Maya Chen',
			)
		);
	}

	public function tear_down(): void {
		as_unschedule_all_actions( ExportService::JOB );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Entries from all tasks, newest first, 50 per page, with the task's title and type.
	 *
	 * @covers TC-WF-017
	 */
	public function test_it_lists_every_entry_newest_first_fifty_per_page(): void {
		$task = $this->make_task( 'Launch FAQ' );
		$this->clear_log();
		for ( $i = 0; $i < 120; $i++ ) {
			$this->entry( 'task.updated', $i, array( 'task_id' => $task ) );
		}

		wp_set_current_user( $this->admin );
		$response = $this->call( 'GET', '/activity-log' );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertCount( 50, $data );
		$this->assertSame( '120', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '3', $response->get_headers()['X-WP-TotalPages'] );

		$times  = array_column( $data, 'created_at' );
		$sorted = $times;
		rsort( $sorted );
		$this->assertSame( $sorted, $times );

		$first = $data[0];
		$this->assertSame( 'Updated the task', $first['label'] );
		$this->assertSame( 'task', $first['type'] );
		$this->assertSame( 'Task', $first['type_label'] );
		$this->assertSame( 'Launch FAQ', $first['task']['title'] );
		$this->assertSame( 'TSK-' . $task, $first['task']['ref'] );
		$this->assertSame( 'Maya Chen', $first['actor']['name'] );

		$last = $this->call( 'GET', '/activity-log', array( 'page' => 3 ) )->get_data();
		$this->assertCount( 20, $last );
	}

	/**
	 * Each filter, and a date range, returns only matching entries.
	 *
	 * @covers TC-WF-017b
	 */
	public function test_each_filter_returns_only_matching_entries(): void {
		$leo      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$launch   = $this->make_task( 'Launch FAQ' );
		$pricing  = $this->make_task( 'Pricing explainer' );
		$campaign = 77;
		$this->container()->get( TaskRepository::class )->update( $pricing, array( 'campaign_id' => $campaign ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test set-up: a run of workflow 987654 for the launch task.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_workflow_runs',
			array(
				'task_id'             => $launch,
				'workflow_id'         => 987654,
				'workflow_version_id' => 1,
				'started_at'          => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		$this->clear_log();
		$approved = $this->entry( 'step.approved', 10, array( 'task_id' => $launch ) );
		$override = $this->entry(
			'gate.overridden',
			20,
			array(
				'task_id'  => $pricing,
				'actor_id' => $leo,
				'meta'     => '{"reason":"Outage notice"}',
			)
		);
		$saved    = $this->entry(
			'settings.saved',
			30,
			array(
				'object_type' => 'setting',
				'actor_id'    => 0,
			)
		);
		$camp     = $this->entry(
			'campaign.updated',
			40,
			array(
				'object_type' => 'campaign',
				'campaign_id' => $campaign,
			)
		);
		$old      = $this->entry( 'task.created', 60 * 24 * 40, array( 'task_id' => $launch ) );

		wp_set_current_user( $this->admin );

		$ids = fn( array $params ): array => array_column( $this->call( 'GET', '/activity-log', $params )->get_data(), 'id' );

		$this->assertSame( array( $approved, $override, $saved, $camp, $old ), $ids( array() ) );
		$this->assertSame( array( $override ), $ids( array( 'user' => array( $leo ) ) ) );
		$this->assertSame( array( $saved ), $ids( array( 'user' => array( 0 ) ) ) );
		$this->assertSame( array( $approved ), $ids( array( 'action' => array( 'step.approved' ) ) ) );
		$this->assertSame( array( $override ), $ids( array( 'type' => array( 'publishing' ) ) ) );
		$this->assertSame( array( $approved ), $ids( array( 'type' => array( 'steps' ) ) ) );
		$this->assertSame( array( $saved, $camp ), $ids( array( 'type' => array( 'settings', 'campaign' ) ) ) );
		$this->assertSame( array( $approved, $old ), $ids( array( 'workflow' => array( 987654 ) ) ) );
		$this->assertSame( array( $override, $camp ), $ids( array( 'campaign' => array( $campaign ) ) ) );
		$this->assertSame( array( $override ), $ids( array( 'q' => 'pricing' ) ) );
		$this->assertSame( array( $approved ), $ids( array( 'q' => 'Approved' ) ) );

		$from = wp_date( 'Y-m-d', time() - 7 * DAY_IN_SECONDS );
		$this->assertSame( array( $approved, $override, $saved, $camp ), $ids( array( 'from' => $from ) ) );
		$to = wp_date( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
		$this->assertSame( array( $old ), $ids( array( 'to' => $to ) ) );

		// System entries read "EditorialOrbit"; the override keeps its reason.
		$entries = $this->call( 'GET', '/activity-log' )->get_data();
		$this->assertSame( array( 'label' => 'EditorialOrbit' ), $entries[2]['actor'] );
		$this->assertSame( 'Outage notice', $entries[1]['meta']['reason'] );
		$this->assertSame( 'Published without approval', $entries[1]['label'] );

		$this->assertSame( 400, $this->call( 'GET', '/activity-log', array( 'type' => array( 'nope' ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/activity-log', array( 'from' => 'yesterday-ish' ) )->get_status() );

		$filters = $this->call( 'GET', '/activity-log/filters' )->get_data();
		$this->assertContains( $leo, array_column( $filters['people'], 'id' ) );
		$this->assertContains( 'EditorialOrbit', array_column( $filters['people'], 'name' ) );
		$this->assertSame( array( 'task', 'campaign', 'steps', 'publishing', 'template', 'settings', 'sign_in' ), array_column( $filters['types'], 'key' ) );
		$this->assertSame( 0, $filters['retention_days'] ); // R137: Forever until an admin picks a period.
	}

	/**
	 * The export: `202 {export_id}`, the job writes the filtered rows, formula cells escaped.
	 *
	 * @covers TC-WF-017c
	 */
	public function test_export_queues_a_csv_of_the_filtered_entries(): void {
		$task = $this->make_task( '=HYPERLINK("http://evil.test","Click")' );
		$this->clear_log();
		$this->entry( 'step.approved', 5000, array( 'task_id' => $task ) );
		$this->entry( 'settings.saved', 6, array( 'object_type' => 'setting' ) );
		for ( $i = 0; $i < 1005; $i++ ) {
			$this->entry( 'task.updated', 10 + $i, array( 'task_id' => $task ) );
		}

		wp_set_current_user( $this->admin );
		$response = $this->call( 'POST', '/activity-log/export', array( 'type' => array( 'task', 'steps' ) ) );
		$this->assertSame( 202, $response->get_status() );
		$export_id = (int) $response->get_data()['export_id'];
		$this->assertGreaterThan( 0, $export_id );

		$job = $this->container()->get( ExportCsvJob::class );
		$this->assertSame( 'queued', $job->run( array( 'export_id' => $export_id ) ) );
		$this->assertSame( 'done', $job->run( array( 'export_id' => $export_id ) ) );

		$export = $this->call( 'GET', '/exports/' . $export_id )->get_data();
		$this->assertSame( 'done', $export['status'] );
		$this->assertSame( 1006, $export['row_count'] );
		$this->assertNotEmpty( $export['download_url'] );

		$exports = $this->container()->get( ExportService::class );
		$row     = $exports->find( $export_id );
		$this->assertNotNull( $row );
		$csv   = (string) file_get_contents( (string) $exports->path( (string) $row['file_path'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the test file.
		$lines = array_map( 'str_getcsv', explode( "\n", trim( substr( $csv, 3 ) ) ) );

		$this->assertCount( 1007, $lines );
		$this->assertSame( 'Date and time', $lines[0][0] );
		$this->assertSame( 'Updated the task', $lines[1][2] );
		$this->assertSame( 'TSK-' . $task, $lines[1][4] );
		$this->assertSame( '\'=HYPERLINK("http://evil.test","Click")', $lines[1][5] );
		$this->assertSame( 'Approved', $lines[1006][2] );
		$this->assertNotContains( 'settings.saved', array_column( $lines, 8 ) );

		$file = $this->call( 'GET', '/exports/' . $export_id . '/file' );
		$this->assertSame( 200, $file->get_status() );
		$this->assertStringStartsWith( 'attachment; filename="activity-log-', $file->get_headers()['Content-Disposition'] );
	}

	/**
	 * Without `eorb_manage_settings` the routes refuse; signed out is 401.
	 *
	 * @covers TC-WF-017d
	 */
	public function test_people_without_manage_settings_are_refused(): void {
		$this->entry( 'task.created', 1, array() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( array( 'GET', '/activity-log' ), array( 'GET', '/activity-log/filters' ), array( 'POST', '/activity-log/export' ) ) as $call ) {
			$response = $this->call( $call[0], $call[1] );
			$this->assertSame( 403, $response->get_status(), $call[1] );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'], $call[1] );
		}

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/activity-log' )->get_status() );
	}

	/**
	 * No route edits or deletes an entry, and every Activity log route checks permissions.
	 *
	 * @covers TC-WF-017f
	 * @covers TC-CORE-SEC-01
	 */
	public function test_entries_are_append_only_and_every_route_checks_permissions(): void {
		$id = $this->entry( 'task.created', 1, array() );
		wp_set_current_user( $this->admin );

		foreach ( array( 'PUT', 'PATCH', 'DELETE' ) as $method ) {
			$this->assertSame( 404, $this->call( $method, '/activity-log/' . $id )->get_status(), $method );
			$this->assertNotSame( 200, $this->call( $method, '/activity-log' )->get_status(), $method );
		}

		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$found  = 0;
		foreach ( $routes as $route => $handlers ) {
			if ( 0 !== strpos( $route, '/editorialorbit/v1/activity-log' ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				++$found;
				$this->assertNotEmpty( $handler['permission_callback'], $route );
				$this->assertNotSame( '__return_true', $handler['permission_callback'], $route );
				$this->assertSame( array(), array_intersect( array_keys( $handler['methods'] ), array( 'PUT', 'PATCH', 'DELETE' ) ), $route );
			}
		}
		$this->assertSame( 3, $found );
	}

	/**
	 * The Settings item loads Pro's section script.
	 */
	public function test_the_settings_item_points_at_the_pro_section_script(): void {
		$tabs = apply_filters( 'eorb_settings_tabs', array( 'activity' => array( 'title' => 'Activity log' ) ) );
		$this->assertSame( ActivityLogFeature::SCRIPT, $tabs['activity']['script'] ?? null );
	}

	/**
	 * Write one entry `$minutes_ago` minutes ago, as the administrator unless `actor_id` is set.
	 *
	 * @param string               $action      Action.
	 * @param int                  $minutes_ago Age in minutes.
	 * @param array<string, mixed> $columns     Other columns.
	 */
	private function entry( string $action, int $minutes_ago, array $columns ): int {
		$object_type = isset( $columns['object_type'] ) ? (string) $columns['object_type'] : 'task';
		unset( $columns['object_type'] );

		return $this->container()->get( ActivityRepository::class )->insert(
			$columns + array(
				'object_type' => $object_type,
				'object_id'   => isset( $columns['task_id'] ) ? (int) $columns['task_id'] : 1,
				'action'      => $action,
				'actor_id'    => $this->admin,
				'source'      => 'ui',
				'created_at'  => gmdate( 'Y-m-d H:i:s', time() - $minutes_ago * 60 ),
			)
		);
	}

	/**
	 * Empty the log (rolled back after the test), e.g. after creating tasks, which log too.
	 */
	private function clear_log(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}eorb_activity" );
	}

	/**
	 * A task without a post.
	 *
	 * @param string $title Title.
	 */
	private function make_task( string $title ): int {
		return $this->container()->get( TaskService::class )->create(
			array(
				'title'       => $title,
				'create_post' => false,
			)
		)->id;
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Query or JSON body params.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
