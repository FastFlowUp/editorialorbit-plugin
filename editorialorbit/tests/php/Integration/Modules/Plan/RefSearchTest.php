<?php
/**
 * The reference search in the admin bar (M1-T69, EO-PLAN-032).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Refs\RefResolver;
use EditorialOrbit\Modules\Plan\Refs\RefSearch;
use EditorialOrbit\Plugin;
use WP_Admin_Bar;

/**
 * EO-PLAN-032: typing `TSK-41` in the admin bar search and pressing Enter opens the task.
 */
final class RefSearchTest extends PlanTestCase {

	/**
	 * The search, from the container (or built when the Plan module didn't load it).
	 */
	private function search(): RefSearch {
		$container = Plugin::instance()->container();
		if ( $container->has( RefSearch::class ) ) {
			return $container->get( RefSearch::class );
		}

		return new RefSearch( new RefResolver( $this->repository() ) );
	}

	/**
	 * A task reference goes to the task page; unknown, hidden or malformed ones go nowhere.
	 *
	 * @covers TC-PLAN-032c
	 */
	public function test_typed_reference_opens_the_task(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$target = $this->search()->target( ' tsk-' . $task . ' ' );
		$this->assertNotNull( $target );
		$this->assertStringContainsString( 'page=eorb-task', $target );
		$this->assertStringContainsString( 'id=' . $task, $target );

		$this->assertNull( $this->search()->target( 'TSK-999999' ) );
		$this->assertNull( $this->search()->target( 'launch plan' ) );
		$this->assertSame( 'No task or campaign TSK-999999', RefResolver::not_found_message( 'tsk-999999' ) );

		$this->sign_in( 'contributor' );
		$this->assertNull( $this->search()->target( 'TSK-' . $task ) );
	}

	/**
	 * The form shows on EditorialOrbit screens for people who can see the Plan, and posts to admin-post.php.
	 *
	 * @covers TC-PLAN-032c
	 */
	public function test_admin_bar_form_for_plan_users_only(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		set_current_screen( 'dashboard' );

		$this->sign_in( 'editor' );
		$bar = new WP_Admin_Bar();
		$this->search()->add_node( $bar );
		$this->assertNull( $bar->get_node( RefSearch::NODE_ID ), 'Not on WordPress\'s own screens (R1002).' );

		$_GET['page'] = 'eorb-plan';
		$bar          = new WP_Admin_Bar();
		$this->search()->add_node( $bar );
		$node = $bar->get_node( RefSearch::NODE_ID );
		$this->assertNotNull( $node );
		$this->assertStringContainsString( 'admin-post.php', (string) $node->title );
		$this->assertStringContainsString( 'value="' . RefSearch::ACTION . '"', (string) $node->title );
		$this->assertStringContainsString( 'name="ref"', (string) $node->title );

		$this->sign_in( 'subscriber' );
		$bar = new WP_Admin_Bar();
		$this->search()->add_node( $bar );
		$this->assertNull( $bar->get_node( RefSearch::NODE_ID ) );

		unset( $_GET['page'] );
		set_current_screen( 'front' );
	}
}
