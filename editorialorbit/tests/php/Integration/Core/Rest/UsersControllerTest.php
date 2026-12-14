<?php
/**
 * GET /users.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Rest;

/**
 * People pickers: capability-gated, filtered by `can`, never leaking emails.
 */
final class UsersControllerTest extends RestTestCase {

	public function test_lists_matching_users_without_emails(): void {
		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Rae Editor',
				'user_email'   => 'rae@example.test',
			)
		);
		self::factory()->user->create(
			array(
				'role'         => 'eorb_approver',
				'display_name' => 'Rae Approver',
			)
		);
		self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Rae Subscriber',
			)
		);
		wp_set_current_user( $editor );

		$response = $this->call( 'GET', '/users', array( 'search' => 'Rae' ) );

		$this->assertSame( 200, $response->get_status() );
		$data  = $response->get_data();
		$names = wp_list_pluck( $data, 'name' );
		$this->assertContains( 'Rae Editor', $names );
		$this->assertContains( 'Rae Approver', $names );
		$this->assertNotContains( 'Rae Subscriber', $names, 'Only people with eorb_view_plan.' );
		$this->assertSame( array( 'id', 'name', 'avatar', 'roles' ), array_keys( $data[0] ) );
		$this->assertStringNotContainsString( 'rae@example.test', (string) wp_json_encode( $data ) );
	}

	public function test_can_approve_lists_only_approvers(): void {
		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Sam Editor',
			)
		);
		self::factory()->user->create(
			array(
				'role'         => 'eorb_approver',
				'display_name' => 'Sam Approver',
			)
		);
		wp_set_current_user( $editor );

		$response = $this->call(
			'GET',
			'/users',
			array(
				'search' => 'Sam',
				'can'    => 'approve',
			)
		);

		$this->assertSame( array( 'Sam Approver' ), wp_list_pluck( $response->get_data(), 'name' ) );
	}

	public function test_validation(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 400, $this->call( 'GET', '/users', array( 'search' => 'a' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/users', array() )->get_status() );
		$this->assertSame(
			400,
			$this->call(
				'GET',
				'/users',
				array(
					'search' => 'ab',
					'can'    => 'delete',
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->call(
				'GET',
				'/users',
				array(
					'search'   => 'ab',
					'per_page' => 21,
				)
			)->get_status()
		);
	}

	/**
	 * Lacking the capability is refused (REST part of EO-CORE-005 AC5).
	 */
	public function test_refused_without_view_plan(): void {
		$this->assertSame( 401, $this->call( 'GET', '/users', array( 'search' => 'ab' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$response = $this->call( 'GET', '/users', array( 'search' => 'ab' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
	}

	public function test_unknown_or_hidden_task_is_not_found(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->call(
			'GET',
			'/users',
			array(
				'search'  => 'ab',
				'task_id' => 123456,
			)
		);

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'eorb_not_found', $response->get_data()['code'] );
	}
}
