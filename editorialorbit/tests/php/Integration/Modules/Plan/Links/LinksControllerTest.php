<?php
/**
 * Depends on, Blocks and Related links (M1-T74).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Links;

use EditorialOrbit\Tests\Integration\Modules\Plan\Watchers\TaskExtrasTestCase;

/**
 * EO-PLAN-037, Plan rule 14.
 */
final class LinksControllerTest extends TaskExtrasTestCase {

	/**
	 * "41 depends on 40" shows on 41 as Depends on and on 40 as Blocks; logged and announced;
	 * the same link twice is a conflict; removing it clears both sides.
	 *
	 * @covers TC-PLAN-037
	 */
	public function test_depends_on_shows_on_both_tasks(): void {
		$this->sign_in( 'editor' );
		$t40 = $this->make_task( array( 'title' => 'Forty' ) );
		$t41 = $this->make_task( array( 'title' => 'Forty-one' ) );

		$saved = array();
		add_action(
			'eorb_task_link_saved',
			static function ( int $task_id, int $linked, string $type, bool $created ) use ( &$saved ): void {
				$saved[] = array( $task_id, $linked, $type, $created );
			},
			10,
			4
		);

		$created = $this->call(
			'POST',
			"/tasks/$t41/links",
			array(
				'linked_task_id' => $t40,
				'type'           => 'depends_on',
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$link = $created->get_data();
		$this->assertSame( $t40, $link['id'] );
		$this->assertSame( 'TSK-' . $t40, $link['ref'] );
		$this->assertSame( 'depends_on', $link['type'] );
		$this->assertFalse( $link['archived'] );
		$this->assertSame( array( array( $t41, $t40, 'depends_on', true ) ), $saved );
		$this->assertContains( 'task.link_added', $this->actions( $t41 ) );

		$on41 = $this->call( 'GET', "/tasks/$t41/links" )->get_data();
		$this->assertSame( array( $t40 ), array_column( $on41['depends_on'], 'id' ) );
		$this->assertSame( array(), $on41['blocks'] );
		$on40 = $this->call( 'GET', "/tasks/$t40/links" )->get_data();
		$this->assertSame( array( $t41 ), array_column( $on40['blocks'], 'id' ) );
		$this->assertSame( 'Draft', $on40['blocks'][0]['status_label'] );

		$this->assertSame(
			409,
			$this->call(
				'POST',
				"/tasks/$t40/links",
				array(
					'linked_task_id' => $t41,
					'type'           => 'blocks',
				)
			)->get_status()
		);

		$included = $this->call( 'GET', "/tasks/$t40", array( 'include' => array( 'links' ) ) )->get_data();
		$this->assertSame( array( $t41 ), array_column( $included['links']['blocks'], 'id' ) );

		$this->assertSame( array( 'deleted' => true ), $this->call( 'DELETE', "/tasks/$t40/links/{$link['link_id']}" )->get_data() );
		$this->assertSame( array(), $this->call( 'GET', "/tasks/$t41/links" )->get_data()['depends_on'] );
		$this->assertContains( 'task.link_removed', $this->actions( $t40 ) );
		$this->assertSame( 404, $this->call( 'DELETE', "/tasks/$t40/links/{$link['link_id']}" )->get_status() );
	}

	/**
	 * Blocks is stored as the reverse Depends on; Related shows on both tasks.
	 */
	public function test_blocks_and_related(): void {
		$this->sign_in( 'editor' );
		$a = $this->make_task( array( 'create_post' => false ) );
		$b = $this->make_task( array( 'create_post' => false ) );
		$c = $this->make_task( array( 'create_post' => false ) );

		$this->assertSame(
			201,
			$this->call(
				'POST',
				"/tasks/$a/links",
				array(
					'linked_task_id' => $b,
					'type'           => 'blocks',
				)
			)->get_status()
		);
		$this->assertSame( array( $a ), array_column( $this->call( 'GET', "/tasks/$b/links" )->get_data()['depends_on'], 'id' ) );

		$this->call(
			'POST',
			"/tasks/$a/links",
			array(
				'linked_task_id' => $c,
				'type'           => 'related',
			)
		);
		$this->assertSame( array( $c ), array_column( $this->call( 'GET', "/tasks/$a/links" )->get_data()['related'], 'id' ) );
		$this->assertSame( array( $a ), array_column( $this->call( 'GET', "/tasks/$c/links" )->get_data()['related'], 'id' ) );
		$this->assertSame(
			409,
			$this->call(
				'POST',
				"/tasks/$c/links",
				array(
					'linked_task_id' => $a,
					'type'           => 'related',
				)
			)->get_status()
		);

		$bad = $this->call(
			'POST',
			"/tasks/$a/links",
			array(
				'linked_task_id' => $a,
				'type'           => 'related',
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 400, $this->call( 'POST', "/tasks/$a/links", array( 'linked_task_id' => $b ) )->get_status() );
	}

	/**
	 * An open dependency puts "Waiting on" on the task shape and the `waiting` filter; it
	 * never blocks a status change; publishing the dependency clears it.
	 *
	 * @covers TC-PLAN-037b
	 */
	public function test_waiting_on_marker(): void {
		$this->sign_in( 'editor' );
		$t40 = $this->make_task( array( 'create_post' => false ) );
		$t41 = $this->make_task( array( 'create_post' => false ) );
		$this->call(
			'POST',
			"/tasks/$t41/links",
			array(
				'linked_task_id' => $t40,
				'type'           => 'depends_on',
			)
		);

		$this->assertSame(
			array(
				array(
					'id'  => $t40,
					'ref' => 'TSK-' . $t40,
				),
			),
			$this->call( 'GET', "/tasks/$t41" )->get_data()['waiting_on']
		);
		$this->assertSame( array( $t41 ), array_column( $this->call( 'GET', '/tasks', array( 'waiting' => 1 ) )->get_data(), 'id' ) );

		$this->assertSame( 200, $this->call( 'PATCH', "/tasks/$t41", array( 'title' => 'Still editable' ) )->get_status() );

		$this->repository()->update( $t40, array( 'status' => 'published' ) );
		$this->repository()->forget();
		$this->assertSame( array(), $this->call( 'GET', "/tasks/$t41" )->get_data()['waiting_on'] );
	}

	/**
	 * 40 depends on 41: "41 depends on 40" is refused with the plain message.
	 *
	 * @covers TC-PLAN-037c
	 */
	public function test_cycle_is_refused(): void {
		$this->sign_in( 'editor' );
		$t40 = $this->make_task( array( 'create_post' => false ) );
		$t41 = $this->make_task( array( 'create_post' => false ) );
		$this->call(
			'POST',
			"/tasks/$t40/links",
			array(
				'linked_task_id' => $t41,
				'type'           => 'depends_on',
			)
		);

		$refused = $this->call(
			'POST',
			"/tasks/$t41/links",
			array(
				'linked_task_id' => $t40,
				'type'           => 'depends_on',
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'eorb_link_cycle', $refused->get_data()['code'] );
		$this->assertSame( 'That would make the tasks depend on each other.', $refused->get_data()['message'] );

		$related = $this->call(
			'POST',
			"/tasks/$t41/links",
			array(
				'linked_task_id' => $t40,
				'type'           => 'related',
			)
		);
		$this->assertSame( 201, $related->get_status() ); // Related never makes a cycle.
	}

	/**
	 * An archived linked task shows with `archived: true`.
	 *
	 * @covers TC-PLAN-037d
	 */
	public function test_archived_link_is_flagged(): void {
		$this->sign_in( 'editor' );
		$t40 = $this->make_task( array( 'create_post' => false ) );
		$t41 = $this->make_task( array( 'create_post' => false ) );
		$this->call(
			'POST',
			"/tasks/$t41/links",
			array(
				'linked_task_id' => $t40,
				'type'           => 'related',
			)
		);

		$this->assertSame( 200, $this->call( 'DELETE', "/tasks/$t40" )->get_status() );
		$this->repository()->forget();

		$related = $this->call( 'GET', "/tasks/$t41/links" )->get_data()['related'];
		$this->assertTrue( $related[0]['archived'] );
	}

	/**
	 * Adding needs edit rights on the task and view rights on the other one.
	 */
	public function test_permissions(): void {
		$this->sign_in( 'administrator' );
		$hidden = $this->make_task();

		$this->sign_in( 'contributor' );
		$own = $this->make_task( array( 'create_post' => false ) );

		$this->assertSame(
			404,
			$this->call(
				'POST',
				"/tasks/$own/links",
				array(
					'linked_task_id' => $hidden,
					'type'           => 'depends_on',
				)
			)->get_status()
		);
		$this->assertSame( 404, $this->call( 'GET', "/tasks/$hidden/links" )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', "/tasks/$own/links" )->get_status() );
	}
}
