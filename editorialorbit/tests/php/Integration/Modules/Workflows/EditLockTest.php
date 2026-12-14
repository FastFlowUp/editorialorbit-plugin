<?php
/**
 * The soft edit lock of the Write tab (M1-T80).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Plugin;

/**
 * `POST|DELETE /tasks/{id}/content/lock`: the first person editing holds the lock, the next one
 * sees who it is (and the holder sees who reads along), a heartbeat older than 60 s expires,
 * Take over moves it, leaving releases it, and the lock never blocks a save (the conflict
 * check does that).
 *
 * @covers TC-WF-024d
 * @covers TC-WF-024e
 */
final class EditLockTest extends WorkflowsTestCase {

	public function test_first_heartbeat_takes_the_lock_and_the_second_sees_who_is_editing(): void {
		$ana = $this->sign_in( 'editor' );
		wp_update_user(
			array(
				'ID'           => $ana,
				'display_name' => 'Ana Reyes',
			)
		);
		$id = $this->make_task();

		$first = $this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertSame( $ana, $first->get_data()['editing']['user']['id'] );
		$this->assertSame( array(), $first->get_data()['others'] );
		$this->assertSame( 1, $first->get_data()['version'] );

		$maya   = $this->sign_in( 'editor' );
		$second = $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_data();
		$this->assertSame( $ana, $second['editing']['user']['id'], 'Ana keeps the lock.' );
		$this->assertSame( 'Ana Reyes', $second['editing']['user']['name'] );
		$this->assertSame( array( $ana ), array_column( $second['others'], 'id' ) );

		$get = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data();
		$this->assertSame( $ana, $get['editing']['user']['id'], 'GET /content says who is editing.' );

		wp_set_current_user( $ana );
		$again = $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_data();
		$this->assertSame( $ana, $again['editing']['user']['id'] );
		$this->assertSame( array( $maya ), array_column( $again['others'], 'id' ), 'The holder sees who reads along.' );
	}

	public function test_an_expired_heartbeat_frees_the_lock(): void {
		$ana = $this->sign_in( 'editor' );
		$id  = $this->make_task();
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );

		$this->set_heartbeat( $id, $ana, gmdate( 'Y-m-d H:i:s', time() - 61 ) );

		$this->assertNull( $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['editing'], 'Older than 60 s: nobody is editing.' );

		$maya = $this->sign_in( 'editor' );
		$data = $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_data();
		$this->assertSame( $maya, $data['editing']['user']['id'] );
	}

	public function test_a_fresh_heartbeat_is_kept_until_60_seconds(): void {
		$ana = $this->sign_in( 'editor' );
		$id  = $this->make_task();
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$this->set_heartbeat( $id, $ana, gmdate( 'Y-m-d H:i:s', time() - 45 ) );

		$this->sign_in( 'editor' );
		$this->assertSame( $ana, $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_data()['editing']['user']['id'] );
	}

	public function test_take_over_moves_the_lock_and_the_holder_finds_out(): void {
		$ana = $this->sign_in( 'editor' );
		$id  = $this->make_task();
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );

		$maya  = $this->sign_in( 'editor' );
		$taken = $this->call( 'POST', '/tasks/' . $id . '/content/lock', array( 'take_over' => true ) )->get_data();
		$this->assertSame( $maya, $taken['editing']['user']['id'] );

		wp_set_current_user( $ana );
		$ana_beat = $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_data();
		$this->assertSame( $maya, $ana_beat['editing']['user']['id'], 'Ana\'s next heartbeat doesn\'t take it back.' );
		$this->assertSame( $maya, $ana_beat['others'][0]['id'] );
	}

	public function test_leaving_releases_only_your_own_lock(): void {
		$ana = $this->sign_in( 'editor' );
		$id  = $this->make_task();
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );

		$maya = $this->sign_in( 'editor' );
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$this->assertFalse( $this->call( 'DELETE', '/tasks/' . $id . '/content/lock' )->get_data()['released'] );

		wp_set_current_user( $ana );
		$this->assertSame( $ana, $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['editing']['user']['id'] );
		$released = $this->call( 'DELETE', '/tasks/' . $id . '/content/lock' );
		$this->assertSame( 200, $released->get_status() );
		$this->assertTrue( $released->get_data()['released'] );
		$this->assertNull( $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['editing'] );

		wp_set_current_user( $maya );
		$this->assertSame( $maya, $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_data()['editing']['user']['id'] );
	}

	public function test_the_lock_never_changes_the_content_version(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );

		$this->assertSame( 1, $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['version'] );
	}

	/**
	 * The lock is soft: a reader's save isn't refused for the lock, but a stale one is still a
	 * conflict and the holder's save is kept (TC-WF-024e).
	 */
	public function test_saves_are_checked_by_version_not_by_the_lock(): void {
		$ana = $this->sign_in( 'editor' );
		$id  = $this->make_task();
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$doc = ContentControllerTest::fixture( 'heading' );

		$this->sign_in( 'editor' );
		$this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$first = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => 1,
			)
		);
		$this->assertSame( 200, $first->get_status() );

		wp_set_current_user( $ana );
		$second = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'eorb_conflict', $second->get_data()['code'] );
		$this->assertSame( 2, $second->get_data()['data']['version'] );
		$this->assertSame( 2, $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_data()['version'], 'The heartbeat tells readers the saved version.' );
	}

	public function test_people_who_cant_edit_cant_hold_the_lock(): void {
		$this->sign_in( 'editor' );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$id          = $this->make_task( array( 'assignee_id' => $contributor ) );

		wp_set_current_user( $contributor );
		$this->assertSame( 403, $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', '/tasks/' . $id . '/content/lock' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 404, $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/tasks/' . $id . '/content/lock' )->get_status() );
	}

	public function test_detached_post_has_no_lock(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->call( 'GET', '/tasks/' . $id . '/content' );
		$repo = Plugin::instance()->container()->get( ContentRepository::class );
		$repo->update(
			(int) $repo->find_by_task( $id )?->id,
			array(
				'detached_at'   => '2026-12-01 10:00:00',
				'detached_by'   => get_current_user_id(),
				'detach_reason' => 'Needs a page builder.',
			)
		);

		$response = $this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_detached', $response->get_data()['code'] );
	}

	public function test_lock_route_is_listed_with_both_methods(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$route  = '/editorialorbit/v1/tasks/(?P<id>\d+)/content/lock';

		$this->assertArrayHasKey( $route, $routes );
		$methods = array();
		foreach ( $routes[ $route ] as $handler ) {
			$methods = array_merge( $methods, array_keys( $handler['methods'] ) );
		}
		$this->assertContains( 'POST', $methods );
		$this->assertContains( 'DELETE', $methods );
	}

	/**
	 * Move a task's heartbeat in time.
	 *
	 * @param int    $task_id Task.
	 * @param int    $user_id Holder.
	 * @param string $at      UTC database date.
	 */
	private function set_heartbeat( int $task_id, int $user_id, string $at ): void {
		$repo = Plugin::instance()->container()->get( ContentRepository::class );
		$repo->update(
			(int) $repo->find_by_task( $task_id )?->id,
			array(
				'editing_user_id' => $user_id,
				'editing_at'      => $at,
			)
		);
	}
}
