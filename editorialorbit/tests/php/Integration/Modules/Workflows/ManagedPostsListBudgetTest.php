<?php
/**
 * The Posts list reads the tasks of its rows together (M1-T58, EO-WF-030).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostsList;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Url;
use WP_Query;

/**
 * After the column headers, each row's edit link, row actions and EditorialOrbit column run
 * no query of their own, however many managed posts are on the page.
 */
final class ManagedPostsListBudgetTest extends WorkflowsTestCase {

	public function tear_down(): void {
		$this->list()->end_scope();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * The list helper.
	 */
	private function list(): ManagedPostsList {
		return Plugin::instance()->container()->get( ManagedPostsList::class );
	}

	/**
	 * Tasks with linked posts, as the current user.
	 *
	 * @param int $count How many.
	 * @return array<int, int> Post ID => task ID.
	 */
	private function posts( int $count ): array {
		$out = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$task_id = $this->make_task( array( 'title' => 'Row ' . $i ) );
			$post_id = (int) $this->task( $task_id )->post_id;
			update_post_meta( $post_id, '_eorb_managed', '1' );
			$out[ $post_id ] = $task_id;
		}

		return $out;
	}

	/**
	 * Queries to render the rows of a Posts list page: headers first (they read the page's
	 * tasks), then per row the edit link, row actions and column.
	 *
	 * @param array<int, int> $rows Post ID => task ID.
	 */
	private function render( array $rows ): int {
		global $wpdb, $wp_query;

		Plugin::instance()->container()->get( TaskRepository::class )->forget();
		$this->list()->end_scope();
		$wp_query        = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the list table reads the main query.
		$wp_query->posts = array_map( 'get_post', array_keys( $rows ) );
		// The list table reads the page's post meta itself.
		update_postmeta_cache( array_keys( $rows ) );

		$this->list()->columns(
			array(
				'title' => 'Title',
				'date'  => 'Date',
			),
			'post'
		);

		$before = $wpdb->num_queries;
		foreach ( $rows as $post_id => $task_id ) {
			$this->assertSame( Url::task( $task_id, 'write' ), get_edit_post_link( $post_id, 'raw' ) );
			$actions = $this->list()->row_actions( array( 'edit' => '<a href="post.php">Edit</a>' ), get_post( $post_id ) );
			$this->assertStringContainsString( 'Edit in EditorialOrbit', $actions['edit'] );
			$this->assertStringContainsString( 'Managed', $this->list()->column_text( $post_id ) );
		}

		return $wpdb->num_queries - $before;
	}

	/**
	 * Three rows or twelve: the rows add no queries once the headers have read the page.
	 *
	 * @covers TC-WF-030e
	 */
	public function test_rows_run_no_query_of_their_own(): void {
		$this->sign_in( 'editor' );
		set_current_screen( 'edit-post' );

		$few  = $this->render( $this->posts( 3 ) );
		$many = $this->render( $this->posts( 12 ) );

		$this->assertLessThanOrEqual( 3, $few, 'Three rows' );
		$this->assertLessThanOrEqual( $few + 3, $many, sprintf( '%d queries for 3 rows, %d for 15', $few, $many ) );
	}

	/**
	 * A task write in the same request forgets what was read: the next row reads again.
	 *
	 * @covers TC-WF-030e
	 */
	public function test_a_write_forgets_the_rows(): void {
		$this->sign_in( 'editor' );
		set_current_screen( 'edit-post' );
		$rows = $this->posts( 2 );
		$this->render( $rows );

		$post_id    = array_key_first( $rows );
		$repository = Plugin::instance()->container()->get( TaskRepository::class );
		$repository->update( $rows[ $post_id ], array( 'post_id' => null ) );

		$this->assertNull( $repository->find_by_post( $post_id ) );
	}
}
