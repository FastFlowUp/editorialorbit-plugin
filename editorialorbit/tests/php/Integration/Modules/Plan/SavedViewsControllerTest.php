<?php
/**
 * Saved and shared views over REST (M1-T52, EO-PLAN-015).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\SavedViews\SavedViewRepository;
use EditorialOrbit\Modules\Plan\SavedViews\SavedViewService;

/**
 * `/saved-views` routes: create, list, share, change, delete, duplicate, pin and dropped filters.
 */
final class SavedViewsControllerTest extends CampaignsTestCase {

	/**
	 * A saved view through the API, as the current user.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>
	 */
	private function make_view( array $input = array() ): array {
		$response = $this->call(
			'POST',
			'/saved-views',
			$input + array(
				'name'      => 'My Q4 drafts',
				'view_type' => 'list',
				'state'     => array(
					'filters' => array( 'status' => array( 'draft' ) ),
					'sort'    => array(
						'orderby' => 'due_at',
						'order'   => 'desc',
					),
					'zoom'    => 'week',
				),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * The views the current user sees, by ID.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function listed(): array {
		$response = $this->call( 'GET', '/saved-views' );
		$this->assertSame( 200, $response->get_status() );

		return array_column( $response->get_data(), null, 'id' );
	}

	/**
	 * Save and list keeps filters sort and zoom.
	 *
	 * @covers TC-PLAN-015 (API part): the view is saved with its filters, sort and zoom and listed for its owner.
	 */
	public function test_save_and_list_keeps_filters_sort_and_zoom(): void {
		$this->sign_in( 'editor' );
		$view = $this->make_view();

		$this->assertTrue( $view['is_owner'] );
		$this->assertFalse( $view['is_shared'] );
		$this->assertFalse( $view['pinned'] );

		$listed = $this->listed();
		$this->assertArrayHasKey( $view['id'], $listed );
		$state = (array) $listed[ $view['id'] ]['state'];
		$this->assertSame( array( 'draft' ), ( (array) $state['filters'] )['status'] );
		$this->assertSame( 'desc', $state['sort']['order'] );
		$this->assertSame( 'week', $state['zoom'] );
		$this->assertSame( array(), $listed[ $view['id'] ]['dropped_filters'] );
	}

	/**
	 * Name is required and at most 80 characters.
	 *
	 * @covers TC-PLAN-015b
	 */
	public function test_name_is_required_and_at_most_80_characters(): void {
		$this->sign_in( 'editor' );

		foreach ( array( '', '   ', str_repeat( 'a', 81 ) ) as $name ) {
			$response = $this->call( 'POST', '/saved-views', array( 'name' => $name ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
			$this->assertArrayHasKey( 'name', $response->get_data()['data']['params'] );
		}

		$this->make_view( array( 'name' => str_repeat( 'a', 80 ) ) );
	}

	public function test_bad_state_is_refused(): void {
		$this->sign_in( 'editor' );

		$response = $this->call(
			'POST',
			'/saved-views',
			array(
				'name'  => 'Odd',
				'state' => array( 'sort' => array( 'orderby' => 'DROP TABLE' ) ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'state', $response->get_data()['data']['params'] );
	}

	/**
	 * Shared view is listed read only and can be duplicated.
	 *
	 * @covers TC-PLAN-015c (API part): shared by role and by user, listed read-only; duplicate makes an own copy.
	 */
	public function test_shared_view_is_listed_read_only_and_can_be_duplicated(): void {
		$person = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->sign_in( 'editor' );
		$view = $this->make_view(
			array(
				'shared_roles' => array( 'author' ),
				'shared_users' => array( $person ),
			)
		);
		$this->assertTrue( $view['is_shared'] );

		foreach ( array( $this->sign_in( 'author' ), $person ) as $user ) {
			wp_set_current_user( $user );
			$listed = $this->listed();
			$this->assertArrayHasKey( $view['id'], $listed );
			$this->assertFalse( $listed[ $view['id'] ]['is_owner'] );
			$this->assertSame( array(), $listed[ $view['id'] ]['shared_users'] );
		}

		$copy = $this->call( 'POST', '/saved-views/' . $view['id'] . '/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$this->assertTrue( $copy->get_data()['is_owner'] );
		$this->assertFalse( $copy->get_data()['is_shared'] );
		$this->assertSame( 'My Q4 drafts (copy)', $copy->get_data()['name'] );

		$renamed = $this->call( 'PATCH', '/saved-views/' . $copy->get_data()['id'], array( 'name' => 'Mine now' ) );
		$this->assertSame( 200, $renamed->get_status() );
	}

	/**
	 * Non owner cannot change or delete.
	 *
	 * @covers TC-PLAN-015d
	 */
	public function test_non_owner_cannot_change_or_delete(): void {
		$this->sign_in( 'editor' );
		$view = $this->make_view( array( 'shared_roles' => array( 'editor', 'author' ) ) );

		$this->sign_in( 'editor' );
		$this->assertSame( 403, $this->call( 'PATCH', '/saved-views/' . $view['id'], array( 'name' => 'Taken' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', '/saved-views/' . $view['id'] )->get_status() );

		$this->sign_in( 'administrator' );
		$this->assertSame( 403, $this->call( 'DELETE', '/saved-views/' . $view['id'] )->get_status() );
		$this->assertSame( 404, $this->call( 'DELETE', '/saved-views/999999' )->get_status() );
	}

	/**
	 * Owner update and delete apply to everyone.
	 *
	 * @covers TC-PLAN-015e (API part): the owner's changes reach recipients; a delete removes it for everyone.
	 */
	public function test_owner_update_and_delete_apply_to_everyone(): void {
		$owner = $this->sign_in( 'editor' );
		$view  = $this->make_view( array( 'shared_roles' => array( 'author' ) ) );

		$changed = $this->call(
			'PATCH',
			'/saved-views/' . $view['id'],
			array( 'state' => array( 'filters' => array( 'overdue' => true ) ) )
		);
		$this->assertSame( 200, $changed->get_status() );
		$this->assertTrue( $changed->get_data()['is_shared'], 'Sharing stays when only the state changes.' );

		$author = $this->sign_in( 'author' );
		$state  = (array) $this->listed()[ $view['id'] ]['state'];
		$this->assertSame( array( 'overdue' => true ), (array) $state['filters'] );

		wp_set_current_user( $owner );
		$deleted = $this->call( 'DELETE', '/saved-views/' . $view['id'] );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertTrue( $deleted->get_data()['deleted'] );

		wp_set_current_user( $author );
		$this->assertArrayNotHasKey( $view['id'], $this->listed() );
	}

	/**
	 * Deleted campaign is dropped from filters.
	 *
	 * @covers TC-PLAN-015f
	 */
	public function test_deleted_campaign_is_dropped_from_filters(): void {
		$this->sign_in( 'administrator' );
		$kept    = $this->make_campaign( array( 'title' => 'Kept' ) );
		$removed = $this->make_campaign( array( 'title' => 'Removed' ) );
		$view    = $this->make_view(
			array(
				'state' => array(
					'filters' => array(
						'campaign' => array( (string) $kept, (string) $removed ),
						'status'   => array( 'draft', 'no-such-status' ),
					),
				),
			)
		);

		$this->assertSame( 200, $this->call( 'DELETE', '/campaigns/' . $removed )->get_status() );
		$this->container()->get( \EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository::class )->forget();

		$listed  = $this->listed()[ $view['id'] ];
		$filters = (array) ( (array) $listed['state'] )['filters'];
		$this->assertSame( array( (string) $kept ), $filters['campaign'] );
		$this->assertSame( array( 'draft' ), $filters['status'] );
		$this->assertContains(
			array(
				'filter' => 'campaign',
				'value'  => (string) $removed,
			),
			$listed['dropped_filters']
		);
		$this->assertContains(
			array(
				'filter' => 'status',
				'value'  => 'no-such-status',
			),
			$listed['dropped_filters']
		);
	}

	/**
	 * View not shared with user is hidden and cannot be duplicated.
	 *
	 * @covers TC-PLAN-015g
	 */
	public function test_view_not_shared_with_user_is_hidden_and_cannot_be_duplicated(): void {
		$this->sign_in( 'editor' );
		$private = $this->make_view();
		$shared  = $this->make_view( array( 'shared_roles' => array( 'editor' ) ) );

		$this->sign_in( 'author' );
		$listed = $this->listed();
		$this->assertArrayNotHasKey( $private['id'], $listed );
		$this->assertArrayNotHasKey( $shared['id'], $listed );
		$this->assertSame( 403, $this->call( 'POST', '/saved-views/' . $private['id'] . '/duplicate' )->get_status() );
		$this->assertSame( 403, $this->call( 'PUT', '/saved-views/' . $private['id'] . '/pin' )->get_status() );
	}

	public function test_pins_are_per_person(): void {
		$this->sign_in( 'editor' );
		$view = $this->make_view( array( 'shared_roles' => array( 'author' ) ) );

		$this->sign_in( 'author' );
		$pinned = $this->call( 'PUT', '/saved-views/' . $view['id'] . '/pin' );
		$this->assertSame( 200, $pinned->get_status() );
		$this->assertTrue( $this->listed()[ $view['id'] ]['pinned'] );

		$this->assertSame( 200, $this->call( 'DELETE', '/saved-views/' . $view['id'] . '/pin' )->get_status() );
		$this->assertFalse( $this->listed()[ $view['id'] ]['pinned'] );
	}

	public function test_views_go_with_a_deleted_owner(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$owner = $this->sign_in( 'editor' );
		$view  = $this->make_view();
		wp_set_current_user( 0 );

		wp_delete_user( $owner );

		$this->assertNull( $this->container()->get( SavedViewRepository::class )->get( (int) $view['id'] ) );
	}

	public function test_state_cleaning_keeps_known_parts_only(): void {
		$clean = SavedViewService::clean_state(
			array(
				'filters'  => array(
					'dates'          => array(
						'from' => '2026-12-01',
						'to'   => '',
					),
					'label:audience' => array( 'smb', 7 ),
				),
				'per_page' => 100,
				'mode'     => 'scheduled',
				'unknown'  => 'dropped',
			)
		);

		$this->assertSame(
			array(
				'filters'  => array(
					'dates'          => array( 'from' => '2026-12-01' ),
					'label:audience' => array( 'smb', '7' ),
				),
				'mode'     => 'scheduled',
				'per_page' => 100,
			),
			$clean
		);
		$this->assertNull( SavedViewService::clean_state( array( 'per_page' => 7 ) ) );
	}

	/**
	 * Every saved view route has a permission check; signed out is 401, a subscriber 403.
	 *
	 * @covers TC-CORE-SEC-01
	 */
	public function test_routes_check_permissions(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$found  = 0;
		$this->sign_in( 'editor' );
		$view       = $this->make_view();
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		foreach ( $routes as $route => $handlers ) {
			if ( ! str_starts_with( $route, '/editorialorbit/v1/saved-views' ) ) {
				continue;
			}
			$path = (string) preg_replace( '#\(\?P<id>[^)]+\)#', (string) $view['id'], $route );
			foreach ( $handlers as $handler ) {
				$this->assertIsCallable( $handler['permission_callback'], $route );
				$this->assertNotSame( '__return_true', $handler['permission_callback'], $route );
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					++$found;
					wp_set_current_user( 0 );
					$this->assertSame( 401, $this->call( $method, substr( $path, strlen( '/editorialorbit/v1' ) ) )->get_status(), "signed out: $method $route" );
					wp_set_current_user( $subscriber );
					$this->assertSame( 403, $this->call( $method, substr( $path, strlen( '/editorialorbit/v1' ) ) )->get_status(), "subscriber: $method $route" );
				}
			}
		}

		$this->assertSame( 7, $found, 'GET, POST, PATCH, DELETE, duplicate, pin and unpin.' );
	}

	/**
	 * `&saved={id}` survives core's address bar clean-up on the Plan page, and only there.
	 */
	public function test_saved_param_is_kept_on_the_plan_page_only(): void {
		$_GET['page'] = 'eorb-plan';
		$this->assertNotContains( 'saved', wp_removable_query_args() );

		$_GET['page'] = 'eorb-home';
		$this->assertContains( 'saved', wp_removable_query_args() );
		unset( $_GET['page'] );
	}
}
