<?php
/**
 * The AI-assisted filter and the AI share column (M3-T46, EO-AI-015 AC4).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Ai;

use EditorialOrbit\Modules\Analytics\Reports\ReportBuilder;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;

/**
 * Plan › List AI-assisted filter, report filters and the AI share column.
 *
 * @covers \EditorialOrbit\Modules\Governance\Provenance\ProvenanceServiceProvider
 * @covers \EditorialOrbit\Modules\Governance\Provenance\ProvenanceRepository
 * @covers \EditorialOrbit\Modules\Plan\Reports\ReportFilters
 * @covers \EditorialOrbit\Modules\Analytics\Reports\ReportBuilder
 */
final class AiAssistedListTest extends AiTestCase {

	/**
	 * `GET /tasks/filters` says whether to offer the filter; the report filters and the task CSV
	 * of the report builder carry it, with the AI share column.
	 *
	 * @covers TC-AI-015d
	 */
	public function test_filter_flag_report_filter_and_csv_column(): void {
		$this->ai_on();
		$task  = $this->new_task( 'Written with help' );
		$plain = $this->new_task( 'Written alone' );
		$this->assert_status(
			204,
			$this->call(
				'POST',
				'/ai/decisions',
				array(
					'feature'  => 'seo',
					'decision' => 'accepted',
					'task_id'  => $task->id,
					'part'     => 'seo_title',
					'chars'    => 40,
				)
			)
		);
		global $wpdb;
		// The share is recomputed from the editor's marks; set one for the column.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->update( $wpdb->prefix . 'eorb_tasks', array( 'ai_share' => 18 ), array( 'id' => $task->id ) );

		$this->assertTrue( $this->call( 'GET', '/tasks/filters' )->get_data()['ai_assisted'] );

		$yes = ReportFilters::from_params( array( 'ai_assisted' => 'yes' ) );
		$no  = ReportFilters::from_params( array( 'ai_assisted' => 'no' ) );
		$any = ReportFilters::from_params( array( 'ai_assisted' => 'maybe' ) );
		$this->assertTrue( $yes->ai_assisted );
		$this->assertFalse( $no->ai_assisted );
		$this->assertNull( $any->ai_assisted );
		$this->assertTrue( $yes->has_filters() );
		$this->assertSame( 'no', $no->to_array()['ai_assisted'] );
		$this->assertTrue( $yes->with_range( '2026-01-01', '2026-01-31' )->ai_assisted );

		if ( ! $this->container()->has( ReportBuilder::class ) ) {
			return;
		}
		$builder = $this->container()->get( ReportBuilder::class );
		$today   = wp_date( 'Y-m-d' );
		$params  = static fn( string $assisted ): array => array(
			'entity'  => 'tasks',
			'columns' => array( 'title', 'ai_assisted', 'ai_share' ),
			'filters' => array(
				'from'        => $today,
				'to'          => $today,
				'ai_assisted' => $assisted,
			),
		);
		$this->assertSame( array( 'Title', 'AI-assisted', 'AI share' ), $builder->columns_for( $params( 'yes' ) ) );
		$rows    = $builder->rows( $params( 'yes' ), null, 100, $this->admin )['rows'];
		$this->assertContains( array( 'Written with help', 'Yes', '18%' ), $rows );
		$this->assertNotContains( 'Written alone', array_column( $rows, 0 ) );
		$rows = $builder->rows( $params( 'no' ), null, 100, $this->admin )['rows'];
		$this->assertContains( array( 'Written alone', 'No', '0%' ), $rows );
		$this->assertNotContains( 'Written with help', array_column( $rows, 0 ) );
		unset( $plain );
	}
}
