<?php
/**
 * Saved reports and the CSV report builder (M4-T28, M4-T29).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Analytics\Reports\ReportBuilder;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

/**
 * EO-ANA-018, EO-ANA-021, EO-ANA-022.
 */
final class SavedReportsTest extends AnalyticsTestCase {

	/**
	 * Save, list, reopen; names over 80 characters are refused; filters are kept.
	 *
	 * @covers TC-ANA-018
	 * @covers TC-ANA-022c
	 */
	public function test_save_and_list(): void {
		$this->sign_in( 'editor' );
		$state = array(
			'range'    => 'last_28_days',
			'compare'  => 'previous',
			'category' => array( 3 ),
		);
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'/reports/saved',
				array(
					'name'   => str_repeat( 'x', 81 ),
					'screen' => 'overview',
					'state'  => $state,
				)
			)->get_status()
		);
		$created = $this->call(
			'POST',
			'/reports/saved',
			array(
				'name'   => 'EMEA monthly',
				'screen' => 'overview',
				'state'  => $state,
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$list = $this->call( 'GET', '/reports/saved' )->get_data();
		$this->assertSame( array( 'EMEA monthly' ), array_column( $list, 'name' ) );
		$this->assertSame( array( 3 ), ( (array) $list[0]['state'] )['category'] );
		$this->assertTrue( $list[0]['is_owner'] );
	}

	/**
	 * Shared with Editors: they open and duplicate it, read-only.
	 *
	 * @covers TC-ANA-018b
	 */
	public function test_sharing_is_read_only(): void {
		$this->sign_in( 'administrator' );
		$id = (int) $this->call(
			'POST',
			'/reports/saved',
			array(
				'name'         => 'Launch week',
				'screen'       => 'content',
				'state'        => array( 'range' => 'last_7_days' ),
				'shared_roles' => array( 'editor' ),
			)
		)->get_data()['id'];

		$this->sign_in( 'editor' );
		$this->assertSame( array( 'Launch week' ), array_column( $this->call( 'GET', '/reports/saved' )->get_data(), 'name' ) );
		$this->assertSame( 403, $this->call( 'PATCH', '/reports/saved/' . $id, array( 'name' => 'Mine now' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', '/reports/saved/' . $id )->get_status() );
		$copy = $this->call( 'POST', '/reports/saved/' . $id . '/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$this->assertSame( 'Copy of Launch week', $copy->get_data()['name'] );

		$this->sign_in( 'author' );
		$this->assertSame( 404, $this->call( 'DELETE', '/reports/saved/' . $id )->get_status() );
	}

	/**
	 * A relative range is computed from today when the report opens.
	 *
	 * @covers TC-ANA-018c
	 */
	public function test_relative_range(): void {
		$filters = ReportFilters::from_array( array( 'range' => 'last_28_days' ) );
		$this->assertSame( '2026-10-03', $filters->from );
		$this->assertSame( self::TODAY, $filters->to );
	}

	/**
	 * A tasks export with label and field columns, saved as a definition and run again.
	 *
	 * @covers TC-ANA-021
	 * @covers TC-ANA-021c
	 * @covers TC-ANA-021e
	 */
	public function test_builder_and_definitions(): void {
		$this->sign_in( 'administrator' );
		$this->call(
			'POST',
			'/label-types',
			array(
				'name'         => 'Audience',
				'slug'         => 'audience',
				'object_types' => array( 'task' ),
			)
		);
		$this->container()->get( TaskRepository::class )->insert(
			array(
				'title'      => 'Weekly piece',
				'status'     => 'draft',
				'created_by' => 1,
				'created_at' => '2026-10-20 10:00:00',
			)
		);

		$response = $this->call(
			'POST',
			'/reports/exports',
			array(
				'entity'          => 'tasks',
				'columns'         => array( 'ref', 'title', 'label:audience' ),
				'from'            => '2026-10-01',
				'to'              => '2026-10-30',
				'name'            => 'Weekly tasks',
				'save_definition' => true,
			)
		);
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$export = $this->container()->get( ExportRepository::class )->find( (int) $response->get_data()['export_id'] );
		$this->assertSame( 'report_csv', $export['type'] ?? null );

		$builder = $this->container()->get( ReportBuilder::class );
		$params  = json_decode( (string) $export['params'], true );
		$this->assertSame( array( 'Task', 'Title', 'Label: Audience' ), $builder->columns_for( $params ) );
		$rows = $builder->rows( $params, null, 100, get_current_user_id() );
		$this->assertSame( 'Weekly piece', $rows['rows'][0][1] );

		$list = $this->call( 'GET', '/reports/exports' )->get_data();
		$this->assertSame( array( 'Weekly tasks' ), array_column( $list['definitions'], 'name' ) );
		$this->assertCount( 1, $list['exports'] );
		$this->assertArrayNotHasKey( 'schedule', $list['definitions'][0] );

		$again = $this->call( 'POST', '/reports/exports', array( 'report_id' => $list['definitions'][0]['report_id'] ) );
		$this->assertSame( 202, $again->get_status() );
		$this->assertCount( 2, $this->call( 'GET', '/reports/exports' )->get_data()['exports'] );
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'/reports/exports',
				array(
					'entity'  => 'tasks',
					'columns' => array( 'nope' ),
				)
			)->get_status()
		);
	}

	/**
	 * Unreadable posts are left out; activity needs `eorb_manage_settings`.
	 *
	 * @covers TC-ANA-021d
	 */
	public function test_builder_read_rules(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->post( 'public-post', array( 'post_date' => '2026-10-10 10:00:00' ) );
		$this->post(
			'private-post',
			array(
				'post_status' => 'private',
				'post_author' => $admin,
				'post_date'   => '2026-10-10 10:00:00',
			)
		);

		$author = $this->sign_in( 'author' );
		$this->assertSame( 403, $this->call( 'POST', '/reports/exports', array( 'entity' => 'activity' ) )->get_status() );
		$builder = $this->container()->get( ReportBuilder::class );
		$rows    = $builder->rows(
			array(
				'entity'  => 'posts',
				'columns' => array( 'title' ),
				'filters' => array(
					'from' => '2026-10-01',
					'to'   => '2026-10-30',
				),
			),
			null,
			100,
			$author
		);
		$this->assertSame( array( array( 'Public Post' ) ), $rows['rows'] );
	}

	/**
	 * "Posts with metrics" lists an older post that has numbers in the range, not only posts
	 * published in it (R667).
	 *
	 * @covers TC-ANA-022c
	 */
	public function test_posts_export_includes_older_posts_with_metrics(): void {
		$old = $this->post( 'evergreen-post', array( 'post_date' => '2025-01-10 10:00:00' ) );
		$this->post( 'quiet-old-post', array( 'post_date' => '2025-01-11 10:00:00' ) );
		$rows              = MetricsRepository::zero();
		$rows['pageviews'] = 42;
		$this->container()->get( MetricsRepository::class )->replace_day( 'ga4', '2026-10-12', array( $old => $rows ) );

		$admin   = $this->sign_in( 'administrator' );
		$builder = $this->container()->get( ReportBuilder::class );
		$result  = $builder->rows(
			array(
				'entity'  => 'posts',
				'columns' => array( 'title' ),
				'filters' => array(
					'from' => '2026-10-01',
					'to'   => '2026-10-30',
				),
			),
			null,
			100,
			$admin
		);
		$this->assertSame( array( array( 'Evergreen Post' ) ), $result['rows'] );
	}
}
