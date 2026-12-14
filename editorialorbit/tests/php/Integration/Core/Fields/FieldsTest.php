<?php
/**
 * Pro custom fields: definitions, values on tasks and campaigns, Plan filters, required at a
 * step and ACF (EO-SET-007, M1-T21).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Fields;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Core\Fields\AcfBridge;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\Rest\FieldsController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Through the REST API, as the screens use it.
 *
 * @covers \EditorialOrbit\Core\Fields\FieldService
 * @covers \EditorialOrbit\Core\Fields\FieldValues
 * @covers \EditorialOrbit\Core\Fields\TaskFields
 * @covers \EditorialOrbit\Core\Fields\Rest\FieldsController
 */
final class FieldsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();

		if ( ! $this->container()->has( FieldsController::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldValues::class )->forget();
		$this->container()->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Every type can be added with its options, and is listed.
	 *
	 * @covers TC-SET-007
	 */
	public function test_every_type_is_saved_and_listed(): void {
		$types = array( 'text', 'textarea', 'number', 'checkbox', 'date', 'dropdown', 'multi_select', 'image', 'url' );
		foreach ( $types as $type ) {
			$response = $this->call(
				'POST',
				'/fields',
				array(
					'key'         => 'f_' . $type,
					'label'       => ucfirst( $type ) . ' field',
					'type'        => $type,
					'helper_text' => 'Help for ' . $type,
					'char_limit'  => 50,
					'choices'     => array( 'EMEA', 'APAC' ),
					'targets'     => array(
						'post_types' => array( 'post' ),
						'campaigns'  => true,
					),
				)
			);
			$this->assertSame( 201, $response->get_status(), $type . ': ' . wp_json_encode( $response->get_data() ) );
			$data = $response->get_data();
			$this->assertSame( $type, $data['type'] );
			$this->assertSame( in_array( $type, array( 'text', 'textarea', 'url' ), true ) ? 50 : null, $data['char_limit'], $type );
			$this->assertSame( in_array( $type, array( 'dropdown', 'multi_select' ), true ) ? array( 'EMEA', 'APAC' ) : array(), $data['choices'], $type );
			$this->assertSame(
				array(
					'post_types' => array( 'post' ),
					'campaigns'  => true,
				),
				$data['targets']
			);
		}

		$list = $this->call( 'GET', '/fields', array( 'context' => 'edit' ) )->get_data();
		$this->assertSame( array_map( static fn( string $t ): string => 'f_' . $t, $types ), array_column( $list, 'key' ) );
		$this->assertSame( 0, $list[0]['value_count'] );

		$campaign_fields = $this->call( 'GET', '/fields', array( 'object_type' => 'campaign' ) )->get_data();
		$this->assertCount( 9, $campaign_fields );
		$this->assertCount( 0, $this->call( 'GET', '/fields', array( 'object_type' => 'task', 'post_type' => 'page' ) )->get_data() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
	}

	/**
	 * Keys are `a-z0-9_` and unique.
	 *
	 * @covers TC-SET-007b
	 */
	public function test_bad_and_duplicate_keys_are_refused(): void {
		$bad = $this->call( 'POST', '/fields', self::field( array( 'key' => 'Target-Market' ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertArrayHasKey( 'key', $bad->get_data()['data']['params'] );

		$this->assertSame( 201, $this->call( 'POST', '/fields', self::field() )->get_status() );
		$again = $this->call( 'POST', '/fields', self::field() );
		$this->assertSame( 400, $again->get_status() );
		$this->assertSame( 'A field with this key already exists.', $again->get_data()['data']['params']['key'] );
	}

	/**
	 * Every problem is reported at once.
	 */
	public function test_validation_reports_every_field(): void {
		$response = $this->call(
			'POST',
			'/fields',
			array(
				'key'     => 'x',
				'label'   => '',
				'type'    => 'dropdown',
				'choices' => array(),
				'targets' => array( 'post_types' => array() ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertEqualsCanonicalizing( array( 'label', 'choices', 'targets' ), array_keys( $response->get_data()['data']['params'] ) );
	}

	/**
	 * Writes need `eorb_manage_settings`; reads `eorb_view_plan`; signed out is 401.
	 */
	public function test_permissions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/fields', self::field() )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/fields', array( 'context' => 'edit' ) )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', '/fields' )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/fields' )->get_status() );
	}

	/**
	 * Values are set on a task through `PATCH /tasks/{id}` and come back typed; bad values
	 * refuse the whole write.
	 *
	 * @covers TC-SET-007
	 */
	public function test_task_values_are_written_read_and_checked(): void {
		$this->make_field( self::field() );
		$this->make_field(
			array(
				'key'        => 'tagline',
				'label'      => 'Tagline',
				'type'       => 'text',
				'char_limit' => 10,
				'targets'    => array( 'post_types' => array( 'post' ) ),
			)
		);
		$this->make_field(
			array(
				'key'     => 'launch',
				'label'   => 'Launch date',
				'type'    => 'date',
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		$this->make_field(
			array(
				'key'     => 'words',
				'label'   => 'Word goal',
				'type'    => 'number',
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		$task_id = $this->make_task();

		$response = $this->call(
			'PATCH',
			'/tasks/' . $task_id,
			array(
				'fields' => array(
					'target_market' => 'EMEA',
					'tagline'       => 'Short one',
					'launch'        => '2026-03-31',
					'words'         => '1200',
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertEquals(
			(object) array(
				'target_market' => 'EMEA',
				'tagline'       => 'Short one',
				'launch'        => '2026-03-31',
				'words'         => 1200,
			),
			$response->get_data()['fields']
		);

		$read = $this->call( 'GET', '/tasks/' . $task_id );
		$this->assertSame( 'EMEA', ( (array) $read->get_data()['fields'] )['target_market'] );

		$bad = $this->call(
			'PATCH',
			'/tasks/' . $task_id,
			array(
				'title'  => 'Changed title',
				'fields' => array(
					'target_market' => 'Mars',
					'tagline'       => 'Far too long for ten',
					'nope'          => 'x',
				),
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertEqualsCanonicalizing( array( 'fields.target_market', 'fields.tagline', 'fields.nope' ), array_keys( $bad->get_data()['data']['params'] ) );
		$this->assertSame( 'Pricing explainer', $this->call( 'GET', '/tasks/' . $task_id )->get_data()['title'], 'A refused write changes nothing.' );

		$cleared = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'fields' => array( 'target_market' => null ) ) );
		$this->assertNull( ( (array) $cleared->get_data()['fields'] )['target_market'] );
	}

	/**
	 * A turned-off field is hidden from tasks and keeps its value; a field for another post
	 * type can't be written.
	 */
	public function test_inactive_and_other_post_type_fields(): void {
		$field   = $this->make_field( self::field() );
		$task_id = $this->make_task();
		$this->call( 'PATCH', '/tasks/' . $task_id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );

		$this->call( 'PATCH', '/fields/' . $field['id'], array( 'is_active' => false ) );
		$this->assertArrayNotHasKey( 'target_market', (array) $this->call( 'GET', '/tasks/' . $task_id )->get_data()['fields'] );
		$this->assertSame( 400, $this->call( 'PATCH', '/tasks/' . $task_id, array( 'fields' => array( 'target_market' => 'EMEA' ) ) )->get_status() );

		$this->call( 'PATCH', '/fields/' . $field['id'], array( 'is_active' => true ) );
		$this->assertSame( 'APAC', ( (array) $this->call( 'GET', '/tasks/' . $task_id )->get_data()['fields'] )['target_market'] );

		$this->call( 'PATCH', '/fields/' . $field['id'], array( 'targets' => array( 'post_types' => array( 'page' ) ) ) );
		$refused = $this->call( 'PATCH', '/tasks/' . $task_id, array( 'fields' => array( 'target_market' => 'EMEA' ) ) );
		$this->assertSame( 400, $refused->get_status() );
	}

	/**
	 * "Show by default" (R257) is off for new fields, is kept in `targets` JSON, is listed by
	 * `GET /fields` and survives other changes.
	 */
	public function test_show_by_default_is_saved_in_targets_and_listed(): void {
		global $wpdb;

		$field = $this->make_field( self::field() );
		$this->assertFalse( $field['show_by_default'] );

		$changed = $this->call( 'PATCH', '/fields/' . $field['id'], array( 'show_by_default' => true ) );
		$this->assertSame( 200, $changed->get_status() );
		$this->assertTrue( $changed->get_data()['show_by_default'] );

		$targets = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT targets FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_fields', $field['id'] ) ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads what was stored.
		$this->assertTrue( $targets['show_by_default'] );
		$this->assertSame( array( 'post' ), $targets['post_types'] );

		// Changing where it appears keeps the setting.
		$this->call( 'PATCH', '/fields/' . $field['id'], array( 'targets' => array( 'post_types' => array( 'post', 'page' ) ) ) );
		$listed = $this->call(
			'GET',
			'/fields',
			array(
				'object_type' => 'task',
				'post_type'   => 'post',
			)
		)->get_data();
		$this->assertTrue( array_column( $listed, 'show_by_default', 'key' )['target_market'] );

		$this->assertFalse( $this->call( 'PATCH', '/fields/' . $field['id'], array( 'show_by_default' => false ) )->get_data()['show_by_default'] );

		$on = $this->make_field(
			array(
				'key'             => 'region',
				'label'           => 'Region',
				'type'            => 'text',
				'targets'         => array( 'post_types' => array( 'post' ) ),
				'show_by_default' => true,
			)
		);
		$this->assertTrue( $on['show_by_default'] );
	}

	/**
	 * The type can't change once values exist, except dropdown → multi-select.
	 */
	public function test_type_is_locked_once_values_exist(): void {
		$field   = $this->make_field( self::field() );
		$task_id = $this->make_task();
		$this->call( 'PATCH', '/tasks/' . $task_id, array( 'fields' => array( 'target_market' => 'EMEA' ) ) );

		$this->assertSame( 400, $this->call( 'PATCH', '/fields/' . $field['id'], array( 'type' => 'text' ) )->get_status() );

		$changed = $this->call( 'PATCH', '/fields/' . $field['id'], array( 'type' => 'multi_select' ) );
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( 1, $changed->get_data()['value_count'] );
		$this->assertSame( array( 'EMEA' ), ( (array) $this->call( 'GET', '/tasks/' . $task_id )->get_data()['fields'] )['target_market'] );
	}

	/**
	 * Deleting a field removes its values.
	 */
	public function test_delete_removes_values(): void {
		$field   = $this->make_field( self::field() );
		$task_id = $this->make_task();
		$this->call( 'PATCH', '/tasks/' . $task_id, array( 'fields' => array( 'target_market' => 'EMEA' ) ) );

		$deleted = $this->call( 'DELETE', '/fields/' . $field['id'] );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertSame( 1, $deleted->get_data()['values_removed'] );
		$this->assertSame( 404, $this->call( 'DELETE', '/fields/' . $field['id'] )->get_status() );
		$this->assertSame( array(), $this->container()->get( \EditorialOrbit\Core\Fields\FieldValueRepository::class )->for_objects( 'task', array( $task_id ) ) );
	}

	/**
	 * A field with "Show in filters" is offered by `GET /tasks/filters` and filters `GET /tasks`.
	 *
	 * @covers TC-SET-007h
	 */
	public function test_show_in_filters_offers_a_plan_filter_that_narrows_tasks(): void {
		$this->make_field( self::field( array( 'show_in_filters' => array( 'plan' ) ) ) );
		$this->make_field(
			array(
				'key'             => 'launch',
				'label'           => 'Launch date',
				'type'            => 'date',
				'targets'         => array( 'post_types' => array( 'post' ) ),
				'show_in_filters' => array( 'plan' ),
			)
		);
		$this->make_field(
			array(
				'key'             => 'notes',
				'label'           => 'Notes',
				'type'            => 'textarea',
				'targets'         => array( 'post_types' => array( 'post' ) ),
				'show_in_filters' => array( 'plan' ),
			)
		);

		$filters = $this->call( 'GET', '/tasks/filters' )->get_data();
		$this->assertSame( array( 'target_market', 'launch' ), array_column( $filters['fields'], 'key' ), 'Long text is never a filter.' );
		$this->assertSame( array( 'EMEA', 'APAC' ), $filters['fields'][0]['choices'] );

		$emea  = $this->make_task( 'EMEA launch' );
		$apac  = $this->make_task( 'APAC launch' );
		$blank = $this->make_task( 'No market' );
		$this->call(
			'PATCH',
			'/tasks/' . $emea,
			array(
				'fields' => array(
					'target_market' => 'EMEA',
					'launch'        => '2026-02-10',
				),
			)
		);
		$this->call(
			'PATCH',
			'/tasks/' . $apac,
			array(
				'fields' => array(
					'target_market' => 'APAC',
					'launch'        => '2026-06-01',
				),
			)
		);

		$this->assertSame( array( $emea ), $this->task_ids( array( 'field' => array( 'target_market:EMEA' ) ) ) );
		$this->assertEqualsCanonicalizing( array( $emea, $apac ), $this->task_ids( array( 'field' => array( 'target_market:EMEA', 'target_market:APAC' ) ) ) );
		$this->assertSame( array( $apac ), $this->task_ids( array( 'field' => array( 'launch:2026-05-01..2026-12-31' ) ) ) );
		$this->assertSame( array(), $this->task_ids( array( 'field' => array( 'target_market:EMEA', 'launch:2026-05-01..' ) ) ) );
		$this->assertContains( $blank, $this->task_ids( array() ) );
	}

	/**
	 * Multi-select filters match one item of the list.
	 */
	public function test_multi_select_filter_matches_any_item(): void {
		$this->make_field(
			self::field(
				array(
					'type'            => 'multi_select',
					'show_in_filters' => array( 'plan' ),
				)
			)
		);
		$both = $this->make_task( 'Both' );
		$one  = $this->make_task( 'One' );
		$this->call( 'PATCH', '/tasks/' . $both, array( 'fields' => array( 'target_market' => array( 'EMEA', 'APAC' ) ) ) );
		$this->call( 'PATCH', '/tasks/' . $one, array( 'fields' => array( 'target_market' => array( 'APAC' ) ) ) );

		$this->assertSame( array( $both ), $this->task_ids( array( 'field' => array( 'target_market:EMEA' ) ) ) );
		$this->assertEqualsCanonicalizing( array( $both, $one ), $this->task_ids( array( 'field' => array( 'target_market:APAC' ) ) ) );
	}

	/**
	 * A field required at a step blocks submitting it while empty.
	 *
	 * @covers TC-SET-007d
	 */
	public function test_required_field_at_a_step_blocks_completion(): void {
		$this->make_field( self::field() );

		$workflow = $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Fields test ' . wp_generate_password( 4, false ),
				'steps' => array(
					array(
						'name'            => 'Draft',
						'assignees'       => array( array( 'type' => 'author' ) ),
						'actions'         => array( 'writeEditContent' ),
						'required_fields' => array( 'fields' => array( 'target_market' ) ),
					),
					array(
						'name'        => 'Approval',
						'is_approval' => true,
						'assignees'   => array(
							array(
								'type'  => 'role',
								'value' => 'eorb_approver',
							),
						),
						'actions'     => array( 'approve' ),
					),
				),
			)
		);
		$this->assertSame( 201, $workflow->get_status(), (string) wp_json_encode( $workflow->get_data() ) );

		$id   = (int) $workflow->get_data()['id'];
		$pick = static fn(): int => $id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Needs a market' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		$blocked = $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' );
		$this->assertSame( 409, $blocked->get_status(), (string) wp_json_encode( $blocked->get_data() ) );
		$this->assertSame( 'eorb_transition_invalid', $blocked->get_data()['code'] );
		$this->assertContains(
			array(
				'type'  => 'field',
				'key'   => 'target_market',
				'label' => 'Target market',
			),
			$blocked->get_data()['data']['missing']
		);

		$this->call( 'PATCH', '/tasks/' . $task->id, array( 'fields' => array( 'target_market' => 'EMEA' ) ) );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' )->get_status() );
	}

	/**
	 * "Use ACF field" reads and writes the ACF field on the task's post, with no row of ours.
	 *
	 * @covers TC-SET-007e
	 */
	public function test_acf_field_is_read_and_written_through_acf(): void {
		require_once __DIR__ . '/acf-stub.php';
		$this->assertTrue( $this->container()->get( AcfBridge::class )->is_active() );

		$this->make_field( self::field( array( 'acf_field_key' => 'target_market' ) ) );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'With a post' ) );
		$this->assertNotNull( $task->post_id );

		$response = $this->call( 'PATCH', '/tasks/' . $task->id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->assertSame( 'APAC', get_field( 'target_market', (int) $task->post_id ) );
		$this->assertSame( array(), $this->container()->get( \EditorialOrbit\Core\Fields\FieldValueRepository::class )->for_objects( 'task', array( $task->id ) ) );

		update_field( 'target_market', 'EMEA', (int) $task->post_id );
		$this->container()->get( FieldValues::class )->forget();
		$this->assertSame( 'EMEA', ( (array) $this->call( 'GET', '/tasks/' . $task->id )->get_data()['fields'] )['target_market'] );
	}

	/**
	 * Without Pro's bridge (the free plugin alone), `fields` on a task write is ignored and
	 * nothing is stored.
	 *
	 * @covers TC-SET-007g
	 */
	public function test_free_alone_ignores_fields(): void {
		$this->make_field( self::field() );
		$task_id = $this->make_task();

		remove_all_filters( 'rest_dispatch_request' );
		remove_all_filters( 'rest_request_after_callbacks' );
		remove_all_filters( 'eorb_task_rest_response' );

		$response = $this->call(
			'PATCH',
			'/tasks/' . $task_id,
			array(
				'title'  => 'Free only',
				'fields' => array( 'target_market' => 'EMEA' ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'fields', $response->get_data() );
		$this->assertSame( array(), $this->container()->get( \EditorialOrbit\Core\Fields\FieldValueRepository::class )->for_objects( 'task', array( $task_id ) ) );
	}

	/**
	 * Campaigns take `fields` on create and change, and return them.
	 *
	 * @covers TC-SET-007
	 */
	public function test_campaign_values(): void {
		if ( ! isset( rest_get_server()->get_routes( 'editorialorbit/v1' )['/editorialorbit/v1/campaigns'] ) ) {
			$this->markTestSkipped( 'Plan Pro is not loaded.' );
		}
		$this->make_field(
			self::field(
				array(
					'targets' => array(
						'post_types' => array(),
						'campaigns'  => true,
					),
				)
			)
		);

		$created = $this->call(
			'POST',
			'/campaigns',
			array(
				'title'  => 'Spring launch',
				'fields' => array( 'target_market' => 'EMEA' ),
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$id = (int) $created->get_data()['id'];
		$this->assertSame( 'EMEA', ( (array) $created->get_data()['fields'] )['target_market'] );

		$this->assertSame( 400, $this->call( 'PATCH', '/campaigns/' . $id, array( 'fields' => array( 'target_market' => 'Mars' ) ) )->get_status() );
		$this->call( 'PATCH', '/campaigns/' . $id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );
		$this->assertSame( 'APAC', ( (array) $this->call( 'GET', '/campaigns/' . $id )->get_data()['fields'] )['target_market'] );
	}

	/**
	 * A dropdown field on Posts and campaigns.
	 *
	 * @param array<string, mixed> $overrides Changes.
	 * @return array<string, mixed>
	 */
	private static function field( array $overrides = array() ): array {
		return $overrides + array(
			'key'     => 'target_market',
			'label'   => 'Target market',
			'type'    => 'dropdown',
			'choices' => array( 'EMEA', 'APAC' ),
			'targets' => array(
				'post_types' => array( 'post' ),
				'campaigns'  => true,
			),
		);
	}

	/**
	 * Add a field through the API.
	 *
	 * @param array<string, mixed> $input Field.
	 * @return array<string, mixed>
	 */
	private function make_field( array $input ): array {
		$response = $this->call( 'POST', '/fields', $input );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * A Posts task without a post.
	 *
	 * @param string $title Title.
	 */
	private function make_task( string $title = 'Pricing explainer' ): int {
		return $this->container()->get( TaskService::class )->create(
			array(
				'title'       => $title,
				'create_post' => false,
			)
		)->id;
	}

	/**
	 * IDs from `GET /tasks`.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return list<int>
	 */
	private function task_ids( array $params ): array {
		$response = $this->call( 'GET', '/tasks', $params + array( 'per_page' => 100 ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array_map( 'intval', array_column( $response->get_data(), 'id' ) );
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Query or JSON body params.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
