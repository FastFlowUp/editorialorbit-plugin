<?php
/**
 * Reports › Team (operations): KPIs, chart templates, question charts (M4-T01, T25, T26).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

/**
 * EO-ANA-001, EO-ANA-015, EO-ANA-016.
 */
final class OperationsReportTest extends AnalyticsTestCase {

	/**
	 * A task, with UTC dates.
	 *
	 * @param array<string, string|int|null> $data Columns.
	 */
	private function task( array $data ): int {
		return $this->container()->get( TaskRepository::class )->insert(
			$data + array(
				'title'      => 'Task',
				'status'     => 'draft',
				'created_by' => 1,
				'created_at' => '2026-10-01 09:00:00',
			)
		);
	}

	/**
	 * A workflow version with N steps and a run of it for a task.
	 *
	 * @param int $task  Task.
	 * @param int $steps Steps.
	 */
	private function run_with_steps( int $task, int $steps ): void {
		global $wpdb;
		$version = 1000 + $steps;
		$exists  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_version_id = %d', $wpdb->prefix . 'eorb_steps', $version ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		for ( $i = $exists; $i < $steps; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
				$wpdb->prefix . 'eorb_steps',
				array(
					'workflow_version_id' => $version,
					'position'            => $i,
					'step_key'            => 'step_' . $i,
					'name'                => 'Step ' . $i,
				)
			);
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
			$wpdb->prefix . 'eorb_workflow_runs',
			array(
				'task_id'             => $task,
				'workflow_id'         => $steps,
				'workflow_version_id' => $version,
				'status'              => 'completed',
				'started_at'          => '2026-10-01 09:00:00',
			)
		);
	}

	/**
	 * Late and on-time tasks give the average delay of late tasks only, the on-time rate and
	 * average steps per task, with the previous period alongside.
	 *
	 * @covers TC-ANA-001q
	 * @covers TC-ANA-001
	 */
	public function test_kpis(): void {
		$late = array( 2, 4, 6 );
		foreach ( $late as $i => $days ) {
			$id = $this->task(
				array(
					'status'       => 'published',
					'planned_at'   => '2026-10-10 12:00:00',
					'published_at' => gmdate( 'Y-m-d 12:00:00', (int) strtotime( '2026-10-10 +' . $days . ' days' ) ),
				)
			);
			$this->run_with_steps( $id, 0 === $i ? 2 : 4 );
		}
		foreach ( array( 1, 2 ) as $n ) {
			$id = $this->task(
				array(
					'status'       => 'published',
					'planned_at'   => '2026-10-20 12:00:00',
					'published_at' => '2026-10-19 12:00:00',
				)
			);
			$this->run_with_steps( $id, 2 === $n ? 2 : 4 );
		}
		$this->task( array( 'status' => 'in-review' ) );

		$this->sign_in( 'editor' );
		$response = $this->call( 'GET', '/reports/operations', array( 'compare' => 'previous' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$kpis = $data['kpis'];

		$this->assertSame( 5, $kpis['tasks_completed'] );
		$this->assertSame( 4.0, $kpis['avg_task_delay_days'] );
		$this->assertSame( 3.2, $kpis['avg_steps_per_task'] );
		$this->assertSame( 0.4, $kpis['on_time_rate'] );
		$this->assertArrayHasKey( 'previous', $kpis );
		$this->assertSame( 0, $kpis['previous']['tasks_completed'] );
		$this->assertSame( '2026-08-02', $data['range']['from'], 'Last 90 days by default.' );
		$this->assertFalse( $data['empty'] );
		$this->assertSame( array( 'in-review' ), array_column( $data['tasks_by_status'], 'key' ) );
		$this->assertNotContains( 'requests_by_status', array_keys( $data['templates'] ) );
	}

	/**
	 * Workflows with 2 and 4 steps average 3 steps per task.
	 *
	 * @covers TC-ANA-001q
	 */
	public function test_average_steps(): void {
		foreach ( array( 2, 4 ) as $steps ) {
			$id = $this->task(
				array(
					'status'       => 'published',
					'published_at' => '2026-10-19 12:00:00',
				)
			);
			$this->run_with_steps( $id, $steps );
		}
		$this->sign_in( 'editor' );
		$this->assertSame( 3.0, $this->call( 'GET', '/reports/operations' )->get_data()['kpis']['avg_steps_per_task'] );
	}

	/**
	 * Nothing published in the range: `empty`, not zeros as data.
	 *
	 * @covers TC-ANA-001g
	 */
	public function test_empty_range(): void {
		$this->sign_in( 'editor' );
		$data = $this->call( 'GET', '/reports/operations' )->get_data();
		$this->assertTrue( $data['empty'] );
		$this->assertNull( $data['kpis']['on_time_rate'] );
		$chart = $this->call( 'GET', '/reports/operations/charts/tasks_completed' )->get_data();
		$this->assertTrue( $chart['empty'] );
	}

	/**
	 * Who may read Team reports.
	 *
	 * @covers TC-ANA-001k
	 * @covers TC-ANA-001l
	 */
	public function test_capabilities(): void {
		$this->sign_in( 'contributor' );
		$this->assertSame( 403, $this->call( 'GET', '/reports/operations' )->get_status() );
		foreach ( array( 'eorb_approver', 'author' ) as $role ) {
			$this->sign_in( $role );
			$this->assertSame( 200, $this->call( 'GET', '/reports/operations' )->get_status(), $role );
		}
	}

	/**
	 * Bad ranges are refused.
	 *
	 * @covers TC-ANA-001m
	 */
	public function test_bad_ranges(): void {
		$this->sign_in( 'editor' );
		$bad = $this->call(
			'GET',
			'/reports/operations',
			array(
				'from' => '2026-10-10',
				'to'   => '2026-10-01',
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'rest_invalid_param', $bad->get_data()['code'] );
		$this->assertSame( 400, $this->call( 'GET', '/reports/operations', array( 'from' => 'abc' ) )->get_status() );
	}

	/**
	 * No outgoing HTTP request for Team reports.
	 *
	 * @covers TC-ANA-001h
	 */
	public function test_no_outgoing_requests(): void {
		$outgoing = 0;
		add_filter(
			'pre_http_request',
			static function ( $preempt ) use ( &$outgoing ) {
				++$outgoing;
				return $preempt;
			},
			0
		);
		$this->task(
			array(
				'status'       => 'published',
				'published_at' => '2026-10-19 12:00:00',
			)
		);
		$this->sign_in( 'editor' );
		$this->call( 'GET', '/reports/operations' );
		foreach ( array( 'tasks_by_status', 'tasks_completed', 'on_time', 'lead_time', 'step_lead_time', 'asset_uploads' ) as $template ) {
			$this->assertSame( 200, $this->call( 'GET', '/reports/operations/charts/' . $template )->get_status(), $template );
		}
		$this->assertSame( 0, $outgoing );
		$this->assertSame( array(), $this->google->requests );
	}

	/**
	 * "Requests by status" isn't a template (R41).
	 *
	 * @covers TC-ANA-015d
	 */
	public function test_requests_by_status_is_not_offered(): void {
		$this->sign_in( 'editor' );
		$this->assertSame( 404, $this->call( 'GET', '/reports/operations/charts/requests_by_status' )->get_status() );
	}

	/**
	 * A chart exports as CSV through the export queue.
	 *
	 * @covers TC-ANA-015b
	 */
	public function test_chart_export(): void {
		$this->task(
			array(
				'status'       => 'published',
				'published_at' => '2026-10-19 12:00:00',
			)
		);
		$user     = $this->sign_in( 'editor' );
		$response = $this->call( 'POST', '/reports/operations/charts/tasks_completed/export', array( 'interval' => 'month' ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$export = $this->container()->get( ExportRepository::class )->find( (int) $response->get_data()['export_id'] );
		$this->assertNotNull( $export );
		$this->assertSame( 'ops_chart', $export['type'] );
		$this->assertSame( $user, $export['user_id'] );

		$table = \EditorialOrbit\Modules\Plan\Reports\OpsChartExport::table( $this->call( 'GET', '/reports/operations/charts/tasks_completed', array( 'interval' => 'month' ) )->get_data() );
		$this->assertSame( array( 'Date', 'Tasks completed' ), $table[0] );
		$this->assertContains( array( '2026-10-01', 1 ), $table );
	}

	/**
	 * Question charts: produced per label value, then the tasks for one value; a new label type
	 * is listed without configuration.
	 *
	 * @covers TC-ANA-016b
	 * @covers TC-ANA-016c
	 */
	public function test_question_charts(): void {
		$this->sign_in( 'administrator' );
		$type = $this->call(
			'POST',
			'/label-types',
			array(
				'name'         => 'Audience',
				'slug'         => 'audience',
				'object_types' => array( 'post', 'task' ),
			)
		)->get_data();
		$dev  = wp_insert_term( 'Developers', $type['taxonomy'] );
		$mkt  = wp_insert_term( 'Marketers', $type['taxonomy'] );
		$this->assertIsArray( $dev );
		$this->assertIsArray( $mkt );
		$terms = $this->container()->get( ObjectTermsRepository::class );
		foreach ( array( (int) $dev['term_taxonomy_id'], (int) $dev['term_taxonomy_id'], (int) $mkt['term_taxonomy_id'] ) as $i => $tt ) {
			$task = $this->task(
				array(
					'title'        => 'Piece ' . $i,
					'status'       => 'published',
					'published_at' => '2026-10-19 12:00:00',
				)
			);
			$terms->set( 'task', $task, $type['taxonomy'], array( $tt ) );
		}

		$this->assertContains( 'audience', array_column( $this->call( 'GET', '/reports/operations' )->get_data()['label_types'], 'slug' ) );

		$per = $this->call(
			'GET',
			'/reports/operations/questions',
			array(
				'question'   => 'produced_per_label',
				'label_type' => 'audience',
			)
		)->get_data();
		$this->assertSame( array( 'Developers', 'Marketers' ), array_column( $per['rows'], 'label' ) );
		$this->assertSame( array( 2, 1 ), array_column( $per['rows'], 'count' ) );

		$for = $this->call(
			'GET',
			'/reports/operations/questions',
			array(
				'question'   => 'produced_for_value',
				'label_type' => 'audience',
				'term'       => (int) $dev['term_taxonomy_id'],
			)
		)->get_data();
		$this->assertCount( 2, $for['tasks'] );
		$this->assertSame( 'Developers', $for['term']['label'] );

		$region = $this->call(
			'POST',
			'/label-types',
			array(
				'name'         => 'Region',
				'slug'         => 'region',
				'object_types' => array( 'task' ),
			)
		);
		$this->assertSame( 201, $region->get_status() );
		$this->assertContains( 'Region', array_column( $this->call( 'GET', '/reports/operations' )->get_data()['label_types'], 'name' ) );
	}
}
