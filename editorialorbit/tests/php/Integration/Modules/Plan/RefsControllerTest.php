<?php
/**
 * Reference IDs and `GET /refs/{ref}` (M1-T69, EO-PLAN-032).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

/**
 * EO-PLAN-032.
 */
final class RefsControllerTest extends PlanTestCase {

	/**
	 * Refs follow the task ID sequence and are never reused after archive; the filter can
	 * change them.
	 *
	 * @covers TC-PLAN-032
	 */
	public function test_refs_are_never_reused(): void {
		$this->sign_in( 'administrator' );

		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->make_task( array( 'create_post' => false ) );
		}
		$this->assertSame( 200, $this->call( 'DELETE', '/tasks/' . $ids[4] )->get_status() );

		$new = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Sixth',
				'create_post' => false,
			)
		)->get_data();

		$this->assertGreaterThan( $ids[4], $new['id'] );
		$this->assertSame( 'TSK-' . $new['id'], $new['ref'] );
		$this->assertSame( 'TSK-' . $ids[0], $this->call( 'GET', '/tasks/' . $ids[0] )->get_data()['ref'] );

		add_filter( 'eorb_task_ref', static fn( string $ref ): string => 'X' . $ref );
		$this->assertSame( 'XTSK-' . $new['id'], $this->call( 'GET', '/tasks/' . $new['id'] )->get_data()['ref'] );
	}

	/**
	 * A task reference opens the task page; unknown or hidden ones are 404.
	 *
	 * @covers TC-PLAN-032c
	 */
	public function test_resolve_task_ref(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$response = $this->call( 'GET', '/refs/TSK-' . $task );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'task', $response->get_data()['type'] );
		$this->assertSame( $task, $response->get_data()['id'] );
		$this->assertStringContainsString( 'page=eorb-task', $response->get_data()['url'] );

		$this->assertSame( 200, $this->call( 'GET', '/refs/tsk-' . $task )->get_status() );

		$missing = $this->call( 'GET', '/refs/TSK-999999' );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'eorb_not_found', $missing->get_data()['code'] );
		$this->assertSame( 'No task or campaign TSK-999999', $missing->get_data()['message'] );

		$this->assertSame( 404, $this->call( 'GET', '/refs/not-a-ref' )->get_status() );

		$this->sign_in( 'contributor' );
		$this->assertSame( 404, $this->call( 'GET', '/refs/TSK-' . $task )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/refs/TSK-' . $task )->get_status() );
	}

	/**
	 * Campaign references need Pro: Free answers 404.
	 *
	 * @covers TC-PLAN-032d
	 */
	public function test_campaign_ref_is_404_in_free(): void {
		$this->sign_in( 'administrator' );

		$response = $this->call( 'GET', '/refs/CPN-3' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'eorb_not_found', $response->get_data()['code'] );
	}
}
