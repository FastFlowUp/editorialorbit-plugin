<?php
/**
 * Watch a task: toggle, auto-watch and follower notifications (M1-T73).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Watchers;

use EditorialOrbit\Modules\Plan\Tasks\Task;

/**
 * EO-PLAN-036.
 */
final class WatchControllerTest extends TaskExtrasTestCase {

	/**
	 * `eorb_task_watched` calls: [task ID, user ID, watching, source].
	 *
	 * @var list<array{0: int, 1: int, 2: bool, 3: string}>
	 */
	private array $watched = array();

	public function set_up(): void {
		parent::set_up();

		$this->watched = array();
		add_action(
			'eorb_task_watched',
			function ( string $type, int $id, int $user, bool $watching, string $source ): void {
				$this->watched[] = array( $id, $user, $watching, $source );
			},
			10,
			5
		);
	}

	/**
	 * Watch, then stop: count +1 then −1, both logged, shape and watchers list follow.
	 *
	 * @covers TC-PLAN-036
	 */
	public function test_watch_and_stop_watching(): void {
		$this->sign_in( 'administrator' );
		$task = $this->make_task( array( 'create_post' => false ) );

		$editor2 = $this->sign_in( 'editor' );
		$this->assertSame( 1, $this->call( 'GET', "/tasks/$task" )->get_data()['watcher_count'] ); // The creator.

		$on = $this->call( 'PUT', "/tasks/$task/watch" );
		$this->assertSame( 200, $on->get_status() );
		$this->assertSame(
			array(
				'watching'      => true,
				'watcher_count' => 2,
			),
			$on->get_data()
		);
		$shape = $this->call( 'GET', "/tasks/$task", array( 'include' => array( 'watchers' ) ) )->get_data();
		$this->assertTrue( $shape['watching'] );
		$this->assertSame( 2, $shape['watcher_count'] );
		$this->assertContains( $editor2, array_column( $shape['watchers'], 'id' ) );

		$list = $this->call( 'GET', "/tasks/$task/watchers" )->get_data();
		$this->assertSame( array( 'auto', 'manual' ), array_column( $list, 'source' ) );
		$this->assertArrayHasKey( 'avatar', $list[1] );

		$this->assertSame( 2, $this->call( 'PUT', "/tasks/$task/watch" )->get_data()['watcher_count'] ); // Idempotent.

		$off = $this->call( 'DELETE', "/tasks/$task/watch" );
		$this->assertSame(
			array(
				'watching'      => false,
				'watcher_count' => 1,
			),
			$off->get_data()
		);

		$actions = $this->actions( $task );
		$this->assertSame( 1, count( array_keys( $actions, 'task.watched', true ) ) );
		$this->assertSame( 1, count( array_keys( $actions, 'task.unwatched', true ) ) );
		$this->assertContains( array( $task, $editor2, true, 'manual' ), $this->watched );
		$this->assertContains( array( $task, $editor2, false, 'off' ), $this->watched );
	}

	/**
	 * Creator, assignee and @mentioned users watch automatically; after stopping, an auto-watch
	 * event doesn't add them back.
	 *
	 * @covers TC-PLAN-036c
	 */
	public function test_auto_watch_creator_assignee_and_mentioned(): void {
		$writer2 = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor3 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$creator = $this->sign_in( 'author' );

		$task = $this->make_task(
			array(
				'create_post' => false,
				'assignee_id' => $writer2,
			)
		);

		do_action(
			'eorb_comment_created',
			(object) array(
				'task_id'     => $task,
				'object_type' => 'task',
				'object_id'   => $task,
				'origin'      => 'ui',
			),
			array( $editor3 )
		);

		$ids = array_column( $this->call( 'GET', "/tasks/$task/watchers" )->get_data(), 'source', 'id' );
		ksort( $ids );
		$expected = array(
			$creator => 'auto',
			$writer2 => 'auto',
			$editor3 => 'auto',
		);
		ksort( $expected );
		$this->assertSame( $expected, $ids );
		$this->assertNotContains( 'task.watched', $this->actions( $task ) ); // Only the toggle is logged.

		wp_set_current_user( $writer2 );
		$this->assertFalse( $this->call( 'DELETE', "/tasks/$task/watch" )->get_data()['watching'] );

		wp_set_current_user( $creator );
		$this->service()->update( $this->require( $task ), array( 'assignee_id' => null ) );
		$this->service()->update( $this->require( $task ), array( 'assignee_id' => $writer2 ) );

		wp_set_current_user( $writer2 );
		$this->assertFalse( $this->call( 'GET', "/tasks/$task" )->get_data()['watching'] );

		add_filter( 'eorb_auto_watch_events', static fn(): array => array( 'created' ) );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		do_action( 'eorb_comment_created', (object) array( 'task_id' => $task ), array( $other ) );
		$this->assertNotContains( $other, array_column( $this->call( 'GET', "/tasks/$task/watchers" )->get_data(), 'id' ) );
	}

	/**
	 * A watcher gets `watched_task_changed` for a comment, status change, step change,
	 * scheduling and publishing; the actor doesn't.
	 *
	 * @covers TC-PLAN-036b
	 */
	public function test_watchers_are_notified(): void {
		$editor2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$admin   = $this->sign_in( 'administrator' );

		$events = array(
			'comment'   => static function ( Task $task ): void {
				do_action(
					'eorb_comment_created',
					(object) array(
						'task_id' => $task->id,
						'origin'  => 'ui',
					),
					array()
				);
			},
			'status'    => static function ( Task $task ): void {
				do_action( 'eorb_task_status_changed', $task, 'draft', 'in-review', 'ui' );
			},
			'step'      => static function ( Task $task ): void {
				do_action(
					'eorb_step_started',
					(object) array(
						'task_id' => $task->id,
						'name'    => 'Approval',
					),
					(object) array( 'task_id' => $task->id )
				);
			},
			'scheduled' => static function ( Task $task ): void {
				do_action( 'eorb_task_status_changed', $task, 'approved', 'scheduled', 'ui' );
			},
			'published' => static function ( Task $task ): void {
				do_action( 'eorb_task_status_changed', $task, 'scheduled', 'published', 'ui' );
			},
		);

		foreach ( $events as $name => $fire ) {
			// One task per event: Notifier treats a second notice about the same task within seconds as the same event.
			wp_set_current_user( $admin );
			$task = $this->make_task(
				array(
					'title'       => "Task $name",
					'create_post' => false,
				)
			);
			wp_set_current_user( $editor2 );
			$this->call( 'PUT', "/tasks/$task/watch" );

			wp_set_current_user( $admin );
			$fire( $this->require( $task ) );

			$this->assertSame( array( 'watched_task_changed' ), $this->notifications( $editor2, $task ), $name );
			$this->assertSame( array(), $this->notifications( $admin, $task ), "actor, $name" );
		}
	}

	/**
	 * A watcher who can no longer view the task isn't notified.
	 *
	 * @covers TC-PLAN-036d
	 */
	public function test_watcher_without_access_is_not_notified(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->sign_in( 'administrator' );
		$task = $this->make_task( array( 'assignee_id' => $author ) ); // Linked draft post by the admin.

		wp_set_current_user( $author );
		$this->assertTrue( $this->call( 'GET', "/tasks/$task" )->get_data()['watching'] );

		$this->sign_in( 'administrator' );
		$this->service()->update( $this->require( $task ), array( 'assignee_id' => null ) );
		$this->assertFalse( user_can( $author, 'eorb_view_task', $task ) );
		$before = $this->notifications( $author, $task ); // Earlier notices, sent while the author could still view it.

		do_action( 'eorb_task_status_changed', $this->require( $task ), 'draft', 'in-review', 'ui' );

		$this->assertSame( $before, $this->notifications( $author, $task ) );
	}

	/**
	 * Signed out 401; a task the user can't see 404.
	 */
	public function test_permissions(): void {
		$this->sign_in( 'administrator' );
		$task = $this->make_task();

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'PUT', "/tasks/$task/watch" )->get_status() );

		$this->sign_in( 'contributor' );
		$this->assertSame( 404, $this->call( 'PUT', "/tasks/$task/watch" )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', "/tasks/$task/watchers" )->get_status() );
	}

	/**
	 * A task that must exist, freshly read.
	 *
	 * @param int $id Task ID.
	 */
	private function require( int $id ): Task {
		$this->repository()->forget( $id );
		$task = $this->repository()->get( $id );
		$this->assertInstanceOf( Task::class, $task );

		return $task;
	}
}
