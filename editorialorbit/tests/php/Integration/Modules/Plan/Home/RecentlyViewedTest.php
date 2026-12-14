<?php
/**
 * `POST /me/recent` and the `recent` list of `GET /home` (EO-PLAN-039).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Home;

use EditorialOrbit\Modules\Plan\Home\RecentlyViewed;

/**
 * Last 10 distinct items, newest first; archived and hidden items left out.
 */
final class RecentlyViewedTest extends HomeTestCase {

	/**
	 * Open 12 distinct tasks, one twice: the last 10 distinct, newest first, with ref, title, time.
	 *
	 * @covers TC-PLAN-039
	 */
	public function test_recent_keeps_last_ten_distinct_newest_first(): void {
		$me  = $this->sign_in( 'author' );
		$ids = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$ids[] = $this->task(
				array(
					'created_by' => $me,
					'title'      => "Task $i",
				)
			);
		}

		foreach ( $ids as $id ) {
			$this->assertSame( 204, $this->call( 'POST', '/me/recent', array( 'type' => 'task', 'id' => $id ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		}
		$this->call( 'POST', '/me/recent', array( 'type' => 'task', 'id' => $ids[3] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.

		$recent = $this->call( 'GET', '/home', array( 'tab' => 'my_work' ) )->get_data()['recent'];

		$this->assertCount( RecentlyViewed::MAX, $recent );
		$this->assertSame( array( $ids[3], $ids[11], $ids[10], $ids[9], $ids[8], $ids[7], $ids[6], $ids[5], $ids[4], $ids[2] ), array_map( 'intval', wp_list_pluck( $recent, 'id' ) ) );
		$this->assertSame( 'task', $recent[0]['type'] );
		$this->assertSame( 'TSK-' . $ids[3], $recent[0]['ref'] );
		$this->assertSame( 'Task 4', $recent[0]['title'] );
		$this->assertNotEmpty( $recent[0]['viewed_at'] );
		$this->assertSame( 'post', $recent[0]['post_type'] );
		$this->assertSame( 'Post', $recent[0]['post_type_label'] );
	}

	/**
	 * An archived task and one I lost access to are left out.
	 *
	 * @covers TC-PLAN-039b
	 */
	public function test_archived_and_hidden_items_are_left_out(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$me     = $this->sign_in( 'author' );

		$kept     = $this->task( array( 'created_by' => $me ) );
		$archived = $this->task( array( 'created_by' => $me ) );
		$hidden   = $this->task(
			array(
				'created_by'  => $editor,
				'assignee_id' => $me,
			)
		);
		foreach ( array( $kept, $archived, $hidden ) as $id ) {
			$this->assertSame( 204, $this->call( 'POST', '/me/recent', array( 'type' => 'task', 'id' => $id ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		}

		$this->repository()->update( $archived, array( 'archived_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->repository()->update( $hidden, array( 'assignee_id' => null ) );

		$recent = $this->call( 'GET', '/home', array( 'tab' => 'my_work' ) )->get_data()['recent'];

		$this->assertSame( array( $kept ), array_map( 'intval', wp_list_pluck( $recent, 'id' ) ) );
	}

	/**
	 * Opening an archived task (the task page still shows it) records the view without a 404;
	 * the card leaves it out while it stays archived.
	 *
	 * @covers TC-PLAN-039b
	 */
	public function test_an_archived_task_view_is_recorded_but_not_listed(): void {
		$me       = $this->sign_in( 'administrator' );
		$archived = $this->task( array( 'created_by' => $me ) );
		$this->repository()->update( $archived, array( 'archived_at' => gmdate( 'Y-m-d H:i:s' ) ) );

		$this->assertSame( 204, $this->call( 'POST', '/me/recent', array( 'type' => 'task', 'id' => $archived ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array(), $this->call( 'GET', '/home', array( 'tab' => 'my_work' ) )->get_data()['recent'] );

		$this->repository()->update( $archived, array( 'archived_at' => null ) );
		$this->assertSame( array( $archived ), array_map( 'intval', wp_list_pluck( $this->call( 'GET', '/home', array( 'tab' => 'my_work' ) )->get_data()['recent'], 'id' ) ) );
	}

	/**
	 * Bad input: 400; something I can't see: 404; signed out: 401.
	 *
	 * @covers TC-PLAN-039b
	 */
	public function test_invalid_or_hidden_items_are_refused(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$hidden = $this->task( array( 'created_by' => $editor ) );

		$this->assertSame( 401, $this->call( 'POST', '/me/recent', array( 'type' => 'task', 'id' => $hidden ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.

		$this->sign_in( 'author' );
		$this->assertSame( 400, $this->call( 'POST', '/me/recent', array( 'type' => 'report', 'id' => 1 ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( 400, $this->call( 'POST', '/me/recent', array( 'type' => 'task' ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/me/recent', array( 'type' => 'task', 'id' => $hidden ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( 404, $this->call( 'POST', '/me/recent', array( 'type' => 'campaign', 'id' => 999999 ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
	}
}
