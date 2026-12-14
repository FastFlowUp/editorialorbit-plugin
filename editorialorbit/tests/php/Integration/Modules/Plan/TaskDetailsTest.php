<?php
/**
 * The Details tab's server side (M1-T71): `labels` on `PATCH /tasks/{id}`, the shared field
 * order (`GET|PUT /field-order`), the personal one (`/me/preferences`) and the current
 * step's `required_fields` on the run.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Labels\LabelsServiceProvider;
use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Modules\Plan\Rest\FieldOrderController;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;
use ReflectionProperty;
use WP_REST_Request;

/**
 * Details tab routes.
 */
final class TaskDetailsTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();
		ActivityControllerTest::boot_providers( array( LabelsServiceProvider::class ) );
		Plugin::instance()->container()->get( LabelTypeRepository::class )->flush();
		delete_option( FieldOrderController::OPTION );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		foreach ( get_taxonomies() as $taxonomy ) {
			if ( str_starts_with( (string) $taxonomy, LabelType::TAXONOMY_PREFIX ) ) {
				unregister_taxonomy( (string) $taxonomy );
			}
		}
		Plugin::instance()->container()->get( LabelTypeRepository::class )->flush();
		delete_option( FieldOrderController::OPTION );
		parent::tear_down();
	}

	/**
	 * A label type for tasks and posts with some terms.
	 *
	 * @param string   $slug   Type slug.
	 * @param string[] $terms  Term names.
	 * @param bool     $single One label only.
	 */
	private function label_type( string $slug, array $terms, bool $single = false ): void {
		$type = Plugin::instance()->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => ucfirst( str_replace( '_', ' ', $slug ) ),
				'slug'         => $slug,
				'object_types' => array( 'post', 'task' ),
				'single_value' => $single,
			)
		);
		foreach ( $terms as $term ) {
			wp_insert_term( $term, $type->taxonomy );
		}
	}

	/**
	 * Set, replace and clear labels with `PATCH /tasks/{id}`; bad labels refuse the whole
	 * write and change nothing.
	 *
	 * @covers TC-PLAN-034
	 */
	public function test_labels_on_patch(): void {
		$this->sign_in( 'editor' );
		$this->label_type( 'audience', array( 'SMB', 'Enterprise' ) );
		$this->label_type( 'pillar', array( 'Pricing', 'Product' ), true );
		$id = $this->make_task();

		$set = $this->call(
			'PATCH',
			'/tasks/' . $id,
			array(
				'labels' => array(
					'audience' => array( 'smb', 'enterprise' ),
					'pillar'   => array( 'pricing' ),
				),
			)
		);
		$this->assertSame( 200, $set->get_status() );
		$labels = (array) $set->get_data()['labels'];
		$this->assertEqualsCanonicalizing( array( 'smb', 'enterprise' ), $labels['audience'] );
		$this->assertSame( array( 'pricing' ), $labels['pillar'] );
		$this->assertContains( 'task.updated', $this->actions( $id ) );

		// Only the named type changes; [] clears it.
		$cleared = $this->call( 'PATCH', '/tasks/' . $id, array( 'labels' => array( 'audience' => array() ) ) );
		$this->assertSame( 200, $cleared->get_status() );
		$labels = (array) $cleared->get_data()['labels'];
		$this->assertArrayNotHasKey( 'audience', $labels );
		$this->assertSame( array( 'pricing' ), $labels['pillar'] );

		$bad = $this->call(
			'PATCH',
			'/tasks/' . $id,
			array(
				'title'  => 'Renamed',
				'labels' => array(
					'pillar' => array( 'pricing', 'product' ),
					'nope'   => array( 'x' ),
				),
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'rest_invalid_param', $bad->get_data()['code'] );
		$this->assertArrayHasKey( 'labels.pillar', $bad->get_data()['data']['params'] );
		$this->assertArrayHasKey( 'labels.nope', $bad->get_data()['data']['params'] );
		$this->assertSame( 'Q4 pricing explainer', $this->repository()->get( $id )->title ?? null, 'Nothing changes.' );

		$unknown_term = $this->call( 'PATCH', '/tasks/' . $id, array( 'labels' => array( 'audience' => array( 'nobody' ) ) ) );
		$this->assertSame( 400, $unknown_term->get_status() );
	}

	/**
	 * `POST /tasks` keeps the labels it is given (rest-api.md §3), checked like a PATCH, and
	 * logs only `task.created`: a new task's labels are not a change.
	 *
	 * @covers TC-PLAN-014d
	 */
	public function test_labels_on_create(): void {
		$this->sign_in( 'editor' );
		$this->label_type( 'audience', array( 'SMB', 'Enterprise' ) );

		$created = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Labelled from the start',
				'post_type'   => 'post',
				'create_post' => false,
				'labels'      => array( 'audience' => array( 'smb' ) ),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$id = (int) $created->get_data()['id'];
		$this->assertSame( array( 'smb' ), ( (array) $created->get_data()['labels'] )['audience'] ?? null );

		$read = $this->call( 'GET', '/tasks/' . $id );
		$this->assertSame( array( 'smb' ), ( (array) $read->get_data()['labels'] )['audience'] ?? null );
		$this->assertNotContains( 'task.updated', $this->actions( $id ) );

		$bad = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Wrong label',
				'post_type'   => 'post',
				'create_post' => false,
				'labels'      => array( 'audience' => array( 'nobody' ) ),
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertArrayHasKey( 'labels.audience', $bad->get_data()['data']['params'] );
	}

	/**
	 * Settings managers save the order everyone sees; others can't, and keep their own
	 * order in `eorb_task_page_prefs.field_order`.
	 *
	 * @covers TC-PLAN-034d
	 */
	public function test_shared_and_personal_field_order(): void {
		$writer = $this->sign_in( 'author' );
		$this->assertSame( array(), $this->call( 'GET', '/field-order', array( 'post_type' => 'post' ) )->get_data()['order'] );
		$this->assertSame(
			403,
			$this->call(
				'PUT',
				'/field-order',
				array(
					'post_type' => 'post',
					'order'     => array( 'field:tagline' ),
				)
			)->get_status()
		);

		$mine = $this->call( 'PATCH', '/me/preferences', array( 'task_page' => array( 'field_order' => array( 'post' => array( 'field:tagline', 'label:audience' ) ) ) ) );
		$this->assertSame( 200, $mine->get_status() );
		$this->assertSame( array( 'field:tagline', 'label:audience' ), ( new UserPreferences() )->task_page( $writer )['field_order']['post'] );
		$this->assertSame( 400, $this->call( 'PATCH', '/me/preferences', array( 'task_page' => array( 'field_order' => array( 'post' => array( 'Tagline!' ) ) ) ) )->get_status() );
		$this->call( 'PATCH', '/me/preferences', array( 'task_page' => array( 'field_order' => array( 'post' => array() ) ) ) );
		$this->assertArrayNotHasKey( 'post', ( new UserPreferences() )->task_page( $writer )['field_order'], 'An empty list goes back to the shared order.' );

		$this->sign_in( 'administrator' );
		$saved = $this->call(
			'PUT',
			'/field-order',
			array(
				'post_type' => 'post',
				'order'     => array( 'label:audience', 'field:tagline', 'label:audience' ),
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( array( 'label:audience', 'field:tagline' ), $saved->get_data()['order'] );
		$this->assertSame( array( 'post' => array( 'label:audience', 'field:tagline' ) ), get_option( FieldOrderController::OPTION ) );

		wp_set_current_user( $writer );
		$this->assertSame( array( 'label:audience', 'field:tagline' ), $this->call( 'GET', '/field-order', array( 'post_type' => 'post' ) )->get_data()['order'], 'Everyone reads the shared order.' );

		$this->sign_in( 'administrator' );
		$this->assertSame(
			400,
			$this->call(
				'PUT',
				'/field-order',
				array(
					'post_type' => 'nope',
					'order'     => array(),
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->call(
				'PUT',
				'/field-order',
				array(
					'post_type' => 'post',
					'order'     => array( 'thing:x' ),
				)
			)->get_status()
		);
		$this->call(
			'PUT',
			'/field-order',
			array(
				'post_type' => 'post',
				'order'     => array(),
			)
		);
		$this->assertSame( array(), get_option( FieldOrderController::OPTION ), 'An empty order goes back to the default.' );
	}

	/**
	 * Each step of `include[]=run` carries its `required_fields` (EO-WF-020).
	 *
	 * @covers TC-WF-020b
	 */
	public function test_run_steps_carry_required_fields(): void {
		global $wpdb;

		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$run = $this->get_run( $id );
		$this->assertSame(
			array(
				'labels' => array(),
				'fields' => array(),
			),
			$run['steps'][0]['required_fields']
		);

		$step_id = (int) $run['steps'][0]['id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up: the builder's editor is M1-T98.
		$wpdb->update( $wpdb->prefix . 'eorb_steps', array( 'required_fields' => '{"labels":["audience"],"fields":["target_market"]}' ), array( 'id' => $step_id ) );
		// Step rows are cached per request (versions don't change once published).
		$cache = new ReflectionProperty( WorkflowRepository::class, 'steps_cache' );
		$cache->setAccessible( true );
		$cache->setValue( Plugin::instance()->container()->get( WorkflowRepository::class ), array() );

		$run = $this->get_run( $id );
		$this->assertSame(
			array(
				'labels' => array( 'audience' ),
				'fields' => array( 'target_market' ),
			),
			$run['steps'][0]['required_fields']
		);
	}

	/**
	 * The task's run with `include[]=run`.
	 *
	 * @param int $task_id Task.
	 * @return array<string, mixed>
	 */
	private function get_run( int $task_id ): array {
		$request = new WP_REST_Request( 'GET', '/editorialorbit/v1/tasks/' . $task_id );
		$request->set_query_params( array( 'include' => array( 'run' ) ) );

		return (array) rest_get_server()->dispatch( $request )->get_data()['run'];
	}
}
