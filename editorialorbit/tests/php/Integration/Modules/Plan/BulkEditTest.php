<?php
/**
 * Bulk edit with Undo and labels on tasks (M1-T29, M1-T68).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Labels\LabelsServiceProvider;
use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Plan\Tasks\BulkEditService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;

/**
 * EO-PLAN-005, EO-PLAN-006, EO-PLAN-007 (back end).
 */
final class BulkEditTest extends PlanTestCase {

	/**
	 * Current time for the undo window.
	 *
	 * @var int
	 */
	private int $now = 0;

	public function set_up(): void {
		parent::set_up();
		ActivityControllerTest::boot_providers( array( LabelsServiceProvider::class ) );
		Plugin::instance()->container()->get( LabelTypeRepository::class )->flush();

		$this->now = time();
		Plugin::instance()->container()->get( BulkEditService::class )->set_clock( fn(): int => $this->now );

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
		parent::tear_down();
	}

	/**
	 * A label type for tasks and posts with some terms.
	 *
	 * @param string   $slug  Type slug.
	 * @param string[] $terms Term names.
	 */
	private function label_type( string $slug, array $terms ): void {
		$type = Plugin::instance()->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => ucfirst( str_replace( '_', ' ', $slug ) ),
				'slug'         => $slug,
				'object_types' => array( 'post', 'task' ),
			)
		);
		foreach ( $terms as $term ) {
			wp_insert_term( $term, $type->taxonomy );
		}
	}

	/**
	 * `POST /tasks/bulk`.
	 *
	 * @param int[]                $ids     Task IDs.
	 * @param array<string, mixed> $changes Changes.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function bulk( array $ids, array $changes ): array {
		$response = $this->call(
			'POST',
			'/tasks/bulk',
			array(
				'ids'     => $ids,
				'changes' => $changes,
			)
		);

		return array( $response->get_status(), (array) $response->get_data() );
	}

	/**
	 * Set the assignee, shift dates and undo; everything goes back.
	 *
	 * @covers TC-PLAN-006
	 * @covers TC-PLAN-006d
	 */
	public function test_bulk_edit_and_undo(): void {
		$editor = $this->sign_in( 'editor' );
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$a      = $this->make_task( array( 'planned_at' => '2030-11-10T09:00:00Z' ) );
		$b      = $this->make_task( array( 'planned_at' => '2030-11-12T09:00:00Z' ) );
		$c      = $this->make_task();

		[ $status, $data ] = $this->bulk(
			array( $a, $b, $c ),
			array(
				'assignee_id' => $other,
				'shift_days'  => 3,
				'status'      => 'in-review',
			)
		);

		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $a, $b, $c ), $data['updated'] );
		$this->assertSame( array(), $data['failed'] );
		$this->assertIsString( $data['undo_token'] );
		$this->assertIsString( $data['undo_expires_at'] );

		$task = $this->repository()->get( $a );
		$this->assertNotNull( $task );
		$this->assertSame( $other, $task->assignee_id );
		$this->assertSame( '2030-11-13 09:00:00', $task->planned_at );
		$this->assertSame( 'in-review', $task->status );
		$this->assertNull( $this->repository()->get( $c )?->planned_at, 'Tasks without a date keep none.' );
		$this->assertContains( 'task.bulk_edited', $this->actions( $a ) );

		$this->now += 20;
		$undo       = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );

		$this->assertSame( 200, $undo->get_status(), (string) wp_json_encode( $undo->get_data() ) );
		$this->assertSame( array( $a, $b, $c ), $undo->get_data()['restored'] );
		$task = $this->repository()->get( $a );
		$this->assertNotNull( $task );
		$this->assertNull( $task->assignee_id );
		$this->assertSame( '2030-11-10 09:00:00', $task->planned_at );
		$this->assertSame( 'draft', $task->status );
		$this->assertSame( '2030-11-12 09:00:00', $this->repository()->get( $b )?->planned_at );
		$this->assertContains( 'task.bulk_undone', $this->actions( $a ) );
		unset( $editor );

		// A token works once.
		$again = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$this->assertSame( 410, $again->get_status() );
	}

	/**
	 * Tasks the user can't edit are reported with why; the others are saved.
	 *
	 * @covers TC-PLAN-006b
	 */
	public function test_partial_failure_reports_each_task(): void {
		$this->sign_in( 'editor' );
		$hidden      = $this->make_task( array( 'create_post' => false ) );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$assigned    = $this->make_task( array( 'assignee_id' => $contributor ) );

		wp_set_current_user( $contributor );
		$own = array(
			$this->make_task( array( 'create_post' => false ) ),
			$this->make_task( array( 'create_post' => false ) ),
			$this->make_task( array( 'create_post' => false ) ),
		);

		[ $status, $data ] = $this->bulk( array_merge( $own, array( $hidden, $assigned ) ), array( 'shift_days' => 1 ) );

		$this->assertSame( 200, $status );
		$this->assertSame( array(), $data['updated'], 'Tasks without a planned date have nothing to shift.' );

		[ $status, $data ] = $this->bulk( array_merge( $own, array( $hidden, $assigned ) ), array( 'assignee_id' => $contributor ) );
		$this->assertSame( 200, $status );
		$this->assertSame( $own, $data['updated'] );
		$this->assertCount( 2, $data['failed'] );
		$this->assertSame( array( $hidden, $assigned ), array_column( $data['failed'], 'id' ) );
		$this->assertSame( array( 'eorb_not_found', 'rest_forbidden' ), array_column( $data['failed'], 'code' ) );
		foreach ( $data['failed'] as $failure ) {
			$this->assertNotSame( '', $failure['message'] );
		}
	}

	/**
	 * A status the task can't take (no linked post past Draft) fails that task only.
	 *
	 * @covers TC-PLAN-006c
	 */
	public function test_rule_failure_keeps_the_others(): void {
		$this->sign_in( 'editor' );
		$with_post = $this->make_task();
		$no_post   = $this->make_task( array( 'create_post' => false ) );

		[ $status, $data ] = $this->bulk( array( $with_post, $no_post ), array( 'status' => 'in-review' ) );

		$this->assertSame( 200, $status );
		$this->assertSame( array( $with_post ), $data['updated'] );
		$this->assertSame( $no_post, $data['failed'][0]['id'] );
		$this->assertSame( 'eorb_transition_invalid', $data['failed'][0]['code'] );
		$this->assertSame( 'draft', $this->repository()->get( $no_post )?->status );
	}

	/**
	 * Undo after 30 seconds is refused and nothing is restored.
	 *
	 * @covers TC-PLAN-006e
	 */
	public function test_undo_expires(): void {
		$this->sign_in( 'editor' );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$task  = $this->make_task();

		[ , $data ] = $this->bulk( array( $task ), array( 'assignee_id' => $other ) );
		$this->now += 31;

		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );

		$this->assertSame( 410, $undo->get_status() );
		$this->assertSame( 'eorb_undo_expired', $undo->get_data()['code'] );
		$this->assertSame( $other, $this->repository()->get( $task )?->assignee_id );
	}

	/**
	 * Someone else's undo token is refused.
	 *
	 * @covers TC-PLAN-006f
	 */
	public function test_undo_is_for_the_same_user(): void {
		$this->sign_in( 'editor' );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$task  = $this->make_task();

		[ , $data ] = $this->bulk( array( $task ), array( 'assignee_id' => $other ) );

		wp_set_current_user( $other );
		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );

		$this->assertSame( 403, $undo->get_status() );
		$this->assertSame( $other, $this->repository()->get( $task )?->assignee_id );
	}

	/**
	 * Approved can't be set in bulk (R910: Scheduled and Published can, per task, through the
	 * approval check, EO-PLAN-041).
	 *
	 * @covers TC-PLAN-006h
	 */
	public function test_gated_statuses_are_refused(): void {
		$this->sign_in( 'administrator' );
		$task = $this->make_task();

		foreach ( array( 'approved' ) as $blocked ) {
			[ $status, $data ] = $this->bulk( array( $task ), array( 'status' => $blocked ) );
			$this->assertSame( 400, $status, $blocked );
			$this->assertSame( 'rest_invalid_param', $data['code'] );
			$this->assertArrayHasKey( 'status', $data['data']['params'] );
		}
		$this->assertSame( 'draft', $this->repository()->get( $task )?->status );
	}

	/**
	 * More than 500 IDs, or a shift past a year, is refused.
	 *
	 * @covers TC-PLAN-006i
	 */
	public function test_limits(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		[ $status, $data ] = $this->bulk( range( 1, 501 ), array( 'shift_days' => 1 ) );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( 'ids', $data['data']['params'] );

		[ $status, $data ] = $this->bulk( array( $task ), array( 'shift_days' => 400 ) );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( 'shift_days', $data['data']['params'] );

		[ $status, $data ] = $this->bulk( array( $task ), array() );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( 'changes', $data['data']['params'] );
	}

	/**
	 * With campaigns turned off, a campaign change is reported, the other changes are saved.
	 *
	 * @covers TC-PLAN-006k
	 */
	public function test_campaign_change_with_campaigns_off(): void {
		remove_all_filters( 'eorb_bulk_edit_changes' ); // The campaigns module adds `campaign_id`.
		$this->sign_in( 'editor' );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$task  = $this->make_task();

		[ $status, $data ] = $this->bulk(
			array( $task ),
			array(
				'assignee_id' => $other,
				'campaign_id' => 4,
			)
		);

		$this->assertSame( 200, $status );
		$this->assertSame( array( $task ), $data['updated'] );
		$this->assertSame( 'eorb_module_off', $data['failed'][0]['code'] );
		$this->assertSame( $other, $this->repository()->get( $task )?->assignee_id );
	}

	/**
	 * Labels: every type in the filters, added and removed in bulk, on the Task shape and
	 * filterable with `label[]`; Undo puts them back.
	 *
	 * @covers TC-PLAN-007c
	 * @covers TC-PLAN-007h
	 */
	public function test_labels_in_filters_bulk_and_query(): void {
		$this->sign_in( 'administrator' );
		$this->label_type( 'content_pillar', array( 'Pricing', 'Product' ) );
		$this->label_type( 'audience', array( 'SMB', 'Enterprise' ) );

		$filters = $this->call( 'GET', '/tasks/filters' )->get_data();
		$types   = array_column( $filters['label_types'], null, 'slug' );
		$this->assertEqualsCanonicalizing( array( 'audience', 'content_pillar' ), array_keys( $types ) );
		$this->assertEqualsCanonicalizing( array( 'enterprise', 'smb' ), array_column( $types['audience']['terms'], 'slug' ) );

		$with_post = $this->make_task();
		$no_post   = $this->make_task( array( 'create_post' => false ) );
		$plain     = $this->make_task();

		[ $status, $data ] = $this->bulk(
			array( $with_post, $no_post ),
			array( 'labels_add' => array( 'content_pillar' => array( 'pricing' ) ) )
		);
		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $with_post, $no_post ), $data['updated'] );

		$ids = fn( array $params ): array => array_column( $this->call( 'GET', '/tasks', $params )->get_data(), 'id' );
		$this->assertEqualsCanonicalizing( array( $with_post, $no_post ), $ids( array( 'label' => array( 'content_pillar:pricing' ) ) ) );
		$this->assertSame( array(), $ids( array( 'label' => array( 'content_pillar:product' ) ) ) );
		$this->assertSame( array(), $ids( array( 'label' => array( 'content_pillar:pricing', 'audience:smb' ) ) ) );
		$this->assertContains( $plain, $ids( array() ) );

		$task = $this->call( 'GET', '/tasks/' . $no_post )->get_data();
		$this->assertSame( array( 'content_pillar' => array( 'pricing' ) ), (array) $task['labels'] );

		[ , $data ] = $this->bulk( array( $with_post ), array( 'labels_remove' => array( 'content_pillar' => array( 'pricing' ) ) ) );
		$this->assertSame( array( $no_post ), $ids( array( 'label' => array( 'content_pillar:pricing' ) ) ) );

		$this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$this->assertEqualsCanonicalizing( array( $with_post, $no_post ), $ids( array( 'label' => array( 'content_pillar:pricing' ) ) ) );

		[ $status ] = $this->bulk( array( $with_post ), array( 'labels_add' => array( 'content_pillar' => array( 'nope' ) ) ) );
		$this->assertSame( 400, $status, 'Unknown terms are refused.' );
	}

	/**
	 * The list sorts by the asked column and refuses unknown ones.
	 *
	 * @covers TC-PLAN-005c
	 * @covers TC-PLAN-005d
	 */
	public function test_sorting(): void {
		$this->sign_in( 'editor' );
		$b = $this->make_task( array( 'title' => 'Beta' ) );
		$a = $this->make_task( array( 'title' => 'Alpha' ) );

		$ids = fn( string $order ): array => array_values(
			array_intersect(
				array_column(
					$this->call(
						'GET',
						'/tasks',
						array(
							'orderby' => 'title',
							'order'   => $order,
						)
					)->get_data(),
					'id'
				),
				array( $a, $b )
			)
		);
		$this->assertSame( array( $a, $b ), $ids( 'asc' ) );
		$this->assertSame( array( $b, $a ), $ids( 'desc' ) );

		$bogus = $this->call( 'GET', '/tasks', array( 'orderby' => 'bogus' ) );
		$this->assertSame( 400, $bogus->get_status() );
		$this->assertSame( 'rest_invalid_param', $bogus->get_data()['code'] );
	}
}
