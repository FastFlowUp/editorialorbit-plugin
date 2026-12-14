<?php
/**
 * `GET /tasks` costs the same whatever the number of matching tasks and people (M1-T58).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;

/**
 * Someone who sees every task gets one page read from the database, not every match; the
 * people on the page are read together.
 */
final class TaskListBudgetTest extends WorkflowsTestCase {

	/**
	 * Make tasks planned tomorrow, assigned in turn to the given people.
	 *
	 * @param int        $count  How many.
	 * @param array<int> $people Assignees.
	 * @param string     $prefix Title prefix (the tests search by it).
	 * @return list<int> Task IDs.
	 */
	private function tasks( int $count, array $people, string $prefix = 'Budget task' ): array {
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$ids[] = $this->make_task(
				array(
					'title'       => sprintf( '%s %03d', $prefix, count( $ids ) ),
					'planned_at'  => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS + $i * 60 ),
					'assignee_id' => $people[ $i % count( $people ) ],
					'create_post' => false,
				)
			);
		}

		return $ids;
	}

	/**
	 * With 40 matching tasks over 8 assignees, one page of 10 reads only its 10 task rows; the
	 * query count stays the same as with 12 tasks.
	 *
	 * @covers TC-PLAN-001n
	 */
	public function test_a_page_reads_only_its_own_rows(): void {
		$admin  = $this->sign_in( 'administrator' );
		$people = array_merge( array( $admin ), self::factory()->user->create_many( 7, array( 'role' => 'author' ) ) );
		$page   = array(
			'per_page' => 10,
			'orderby'  => 'title',
			'order'    => 'desc',
			'search'   => 'Budget task',
		);

		$this->tasks( 12, array_slice( $people, 0, 2 ) );
		[ $small ] = $this->measure( $page, $people );

		$this->tasks( 28, $people );
		[ $large, $sql ] = $this->measure( $page, $people );

		$rows = 0;
		foreach ( $sql as $query ) {
			if ( 1 === preg_match( '/FROM `[a-z0-9_]*eorb_tasks` WHERE id IN \(([^)]*)\)/', $query, $match ) ) {
				$rows = max( $rows, count( explode( ',', $match[1] ) ) );
			}
		}
		$this->assertLessThanOrEqual( 10, $rows, 'Only the page is read from eorb_tasks' );
		$this->assertLessThanOrEqual( $small + 4, $large, sprintf( '%d queries with 12 tasks, %d with 40', $small, $large ) );
	}

	/**
	 * Queries of one `GET /tasks` with cold user caches: count and SQL.
	 *
	 * @param array<string, mixed> $params Request.
	 * @param array<int, int>      $people Users whose caches are emptied first.
	 * @return array{0: int, 1: list<string>}
	 */
	private function measure( array $params, array $people ): array {
		global $wpdb;

		foreach ( $people as $id ) {
			clean_user_cache( $id );
		}
		$seen    = array();
		$capture = static function ( $query ) use ( &$seen ) {
			$seen[] = (string) $query;
			return $query;
		};
		add_filter( 'query', $capture );
		$before   = $wpdb->num_queries;
		$response = $this->call( 'GET', '/tasks', $params );
		$count    = $wpdb->num_queries - $before;
		remove_filter( 'query', $capture );

		$this->assertSame( 200, $response->get_status() );

		return array( $count, $seen );
	}

	/**
	 * Paging by ID gives the same tasks in the same order as before: page 3 of 10 is the 21st
	 * to 30th task of the whole sorted list.
	 *
	 * @covers TC-PLAN-001n
	 */
	public function test_pages_follow_the_sort_order(): void {
		$admin = $this->sign_in( 'administrator' );
		$ids   = $this->tasks( 35, array( $admin ), 'Sort check' );
		$query = array(
			'orderby' => 'title',
			'order'   => 'desc',
			'search'  => 'Sort check',
		);

		$all  = wp_list_pluck( $this->call( 'GET', '/tasks', $query + array( 'per_page' => 100 ) )->get_data(), 'id' );
		$page = $this->call(
			'GET',
			'/tasks',
			$query + array(
				'per_page' => 10,
				'page'     => 3,
			)
		);

		$this->assertSame( array_reverse( $ids ), $all );
		$this->assertSame( array_slice( $all, 20, 10 ), wp_list_pluck( $page->get_data(), 'id' ) );
		$this->assertSame( '4', (string) $page->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * Someone who sees only some tasks still gets a page of the tasks they can see, counted
	 * after the visibility check.
	 *
	 * @covers TC-PLAN-001n
	 */
	public function test_a_writer_pages_through_only_their_tasks(): void {
		$admin  = $this->sign_in( 'administrator' );
		$writer = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->tasks( 6, array( $admin ), 'Writer check' );
		$mine = $this->tasks( 7, array( $writer ), 'Writer check' );

		wp_set_current_user( $writer );
		$response = $this->call(
			'GET',
			'/tasks',
			array(
				'per_page' => 5,
				'page'     => 2,
				'orderby'  => 'title',
				'search'   => 'Writer check',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 7, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( array_slice( $mine, 5 ), wp_list_pluck( $response->get_data(), 'id' ) );
	}
}
