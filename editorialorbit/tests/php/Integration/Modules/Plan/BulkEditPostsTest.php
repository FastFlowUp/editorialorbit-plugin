<?php
/**
 * Bulk edit of posts: categories and tags, status within the workflow, author, custom fields,
 * the preview and background runs (M9-T05).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\PostMetaFields;
use EditorialOrbit\Core\Labels\LabelsServiceProvider;
use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Plan\Tasks\BulkEditService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;

/**
 * EO-PLAN-041.
 */
final class BulkEditPostsTest extends WorkflowsTestCase {

	/**
	 * Current time for the undo window.
	 *
	 * @var int
	 */
	private int $now = 0;

	public function set_up(): void {
		parent::set_up();
		ActivityControllerTest::boot_providers( array( LabelsServiceProvider::class ) );
		$container = Plugin::instance()->container();
		if ( ! $container->has( FieldService::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		$container->get( FieldRepository::class )->forget();
		$container->get( LabelTypeRepository::class )->flush();

		$this->now = time();
		$container->get( BulkEditService::class )->set_clock( fn(): int => $this->now );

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
	 * A label type mapped to Categories.
	 */
	private function categories_label(): void {
		Plugin::instance()->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => 'Categories',
				'slug'         => 'categories',
				'map_taxonomy' => 'category',
				'object_types' => array( 'post', 'task' ),
			)
		);
		foreach ( array( 'News', 'Guides', 'Pricing' ) as $name ) {
			wp_insert_term( $name, 'category' );
		}
	}

	/**
	 * `POST` to a bulk route.
	 *
	 * @param string               $path    Route after `/tasks/bulk`.
	 * @param int[]                $ids     Task IDs.
	 * @param array<string, mixed> $changes Changes.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function post( string $path, array $ids, array $changes ): array {
		$response = $this->call(
			'POST',
			'/tasks/bulk' . $path,
			array(
				'ids'     => $ids,
				'changes' => $changes,
			)
		);

		return array( $response->get_status(), (array) $response->get_data() );
	}

	/**
	 * The category slugs of a task's post.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function categories_of( int $task_id ): array {
		$post_id = (int) $this->task( $task_id )->post_id;
		$terms   = wp_get_object_terms( $post_id, 'category', array( 'fields' => 'slugs' ) );
		$terms   = is_array( $terms ) ? array_map( 'strval', $terms ) : array();
		sort( $terms );

		return $terms;
	}

	/**
	 * Set replaces a type's terms, add and remove change them; Undo puts them back.
	 *
	 * @covers TC-PLAN-041a
	 */
	public function test_set_add_and_remove_categories(): void {
		$this->sign_in( 'editor' );
		$this->categories_label();
		$a = $this->make_task();
		$b = $this->make_task();
		wp_set_object_terms( (int) $this->task( $a )->post_id, array( 'news' ), 'category' );

		[ $status, $data ] = $this->post( '', array( $a, $b ), array( 'labels_set' => array( 'categories' => array( 'guides', 'pricing' ) ) ) );

		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $a, $b ), $data['updated'] );
		$this->assertSame( array( 'guides', 'pricing' ), $this->categories_of( $a ) );
		$this->assertSame( array( 'guides', 'pricing' ), $this->categories_of( $b ) );

		[ , $removed ] = $this->post( '', array( $a ), array( 'labels_remove' => array( 'categories' => array( 'pricing' ) ) ) );
		$this->assertSame( array( 'guides' ), $this->categories_of( $a ) );

		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $removed['undo_token'] ) );
		$this->assertSame( 200, $undo->get_status() );
		$this->assertSame( array( 'guides', 'pricing' ), $this->categories_of( $a ) );

		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$this->assertSame( 200, $undo->get_status() );
		$this->assertSame( array( 'news' ), $this->categories_of( $a ) );
		$this->assertSame( array( 'uncategorized' ), $this->categories_of( $b ) );

		[ $status, $data ] = $this->post( '', array( $a ), array( 'labels_set' => array( 'categories' => array( 'no-such-term' ) ) ) );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( 'labels_set', $data['data']['params'] );
	}

	/**
	 * Publishing in bulk publishes approved tasks and reports the others "Needs approval".
	 *
	 * @covers TC-PLAN-041b
	 */
	public function test_publish_keeps_the_approval_check(): void {
		$this->sign_in( 'administrator' );
		$approved = $this->make_task();
		$waiting  = $this->make_task();
		$this->approve( $approved );

		[ $status, $data ] = $this->post( '', array( $approved, $waiting ), array( 'status' => 'published' ) );

		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $approved ), $data['updated'] );
		$this->assertSame( $waiting, $data['failed'][0]['id'] );
		$this->assertSame( 'eorb_publish_gate', $data['failed'][0]['code'] );
		$this->assertSame( 'Needs approval before publishing', $data['failed'][0]['message'] );
		$this->assertSame( 'published', $this->task( $approved )->status );
		$this->assertSame( 'publish', get_post_status( (int) $this->task( $approved )->post_id ) );
		$this->assertSame( 'draft', $this->task( $waiting )->status );

		// Undo can't unpublish: the published task is reported, not changed.
		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$this->assertSame( 200, $undo->get_status() );
		$this->assertSame( 'eorb_published_locked', $undo->get_data()['failed'][0]['code'] );
		$this->assertSame( 'published', $this->task( $approved )->status );
	}

	/**
	 * Approved is never set in bulk; Scheduled and Published need the publish right.
	 *
	 * @covers TC-PLAN-041g
	 * @covers TC-PLAN-006h
	 */
	public function test_status_rules(): void {
		$this->sign_in( 'administrator' );
		$task = $this->make_task();

		[ $status, $data ] = $this->post( '', array( $task ), array( 'status' => 'approved' ) );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( 'status', $data['data']['params'] );

		$this->sign_in( 'author' );
		$own = $this->make_task();
		foreach ( array( 'scheduled', 'published' ) as $wanted ) {
			[ $status, $data ] = $this->post( '', array( $own ), array( 'status' => $wanted ) );
			$this->assertSame( 400, $status, $wanted );
			$this->assertSame( 'Only people who can publish can schedule or publish tasks.', $data['data']['params']['status'] );
		}
		$this->assertSame( 'draft', $this->task( $own )->status );
	}

	/**
	 * The author changes on the linked post and Undo restores it; a person who can't edit
	 * others' posts is refused per task; a task without a post is reported.
	 *
	 * @covers TC-PLAN-041c
	 */
	public function test_change_author(): void {
		$editor = $this->sign_in( 'editor' );
		$writer = self::factory()->user->create( array( 'role' => 'author' ) );
		$a      = $this->make_task();
		$none   = $this->make_task( array( 'create_post' => false ) );

		[ $status, $data ] = $this->post( '', array( $a, $none ), array( 'author_id' => $writer ) );

		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $a ), $data['updated'] );
		$this->assertSame( 'eorb_no_post', $data['failed'][0]['code'] );
		$this->assertSame( $writer, (int) get_post_field( 'post_author', (int) $this->task( $a )->post_id ) );

		$this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$this->assertSame( $editor, (int) get_post_field( 'post_author', (int) $this->task( $a )->post_id ) );

		[ $status, $data ] = $this->post( '', array( $a ), array( 'author_id' => 999999 ) );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( 'author_id', $data['data']['params'] );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		[ , $data ] = $this->post( '', array( $a ), array( 'author_id' => $subscriber ) );
		$this->assertSame( 'eorb_author_invalid', $data['failed'][0]['code'] );
	}

	/**
	 * Custom field values go through the fields service; a field not used on the task's type
	 * is reported for that task; Undo restores the old values.
	 *
	 * @covers TC-PLAN-041d
	 */
	public function test_set_custom_fields(): void {
		$this->sign_in( 'editor' );
		$service = Plugin::instance()->container()->get( FieldService::class );
		$service->create(
			array(
				'key'     => 'region',
				'label'   => 'Region',
				'type'    => 'dropdown',
				'choices' => array( 'UK', 'DE' ),
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		$service->create(
			array(
				'key'     => 'page_only',
				'label'   => 'Page only',
				'type'    => 'text',
				'targets' => array( 'post_types' => array( 'page' ) ),
			)
		);
		Plugin::instance()->container()->get( FieldRepository::class )->forget();
		$task   = $this->make_task();
		$values = Plugin::instance()->container()->get( FieldValues::class );

		[ $status, $data ] = $this->post( '', array( $task ), array( 'fields' => array( 'region' => 'DE' ) ) );
		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( array( $task ), $data['updated'] );
		$values->forget();
		$this->assertSame( 'DE', $values->values_for( 'task', $task, 'post', $this->task( $task )->post_id )['region'] );

		$this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );
		$values->forget();
		$this->assertNull( $values->values_for( 'task', $task, 'post', $this->task( $task )->post_id )['region'] );

		[ $status, $data ] = $this->post( '', array( $task ), array( 'fields' => array( 'region' => 'FR' ) ) );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( 'fields.region', $data['data']['params'] );

		[ $status, $data ] = $this->post( '', array( $task ), array( 'fields' => array( 'page_only' => 'x' ) ) );
		$this->assertSame( 200, $status );
		$this->assertSame( array(), $data['updated'] );
		$this->assertSame( 'eorb_field_invalid', $data['failed'][0]['code'] );
	}

	/**
	 * Undo of a bulk edit that changed the author and a custom field: the post's last revision
	 * holds the restored value, not the undone one (custom fields are restored before the
	 * author change makes its revision).
	 *
	 * @covers TC-PLAN-041i
	 */
	public function test_undo_leaves_the_last_revision_with_the_restored_values(): void {
		$this->sign_in( 'editor' );
		$writer  = self::factory()->user->create( array( 'role' => 'author' ) );
		$service = Plugin::instance()->container()->get( FieldService::class );
		$service->create(
			array(
				'key'     => 'region',
				'label'   => 'Region',
				'type'    => 'text',
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		Plugin::instance()->container()->get( FieldRepository::class )->forget();
		delete_option( FieldRepository::META_MAP_OPTION );
		Plugin::instance()->container()->get( PostMetaFields::class )->register();
		$this->assertTrue( in_array( 'region', wp_post_revision_meta_keys( 'post' ), true ), 'The field is kept with revisions.' );

		$task    = $this->make_task();
		$post_id = (int) $this->task( $task )->post_id;
		update_post_meta( $post_id, 'region', 'APAC' );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'A first version.',
			)
		);
		$first = (int) array_key_first( wp_get_post_revisions( $post_id, array( 'posts_per_page' => 1 ) ) );
		$this->assertSame( 'APAC', get_post_meta( $first, 'region', true ), 'The revision before the bulk edit holds the value.' );

		[ $status, $data ] = $this->post(
			'',
			array( $task ),
			array(
				'author_id' => $writer,
				'fields'    => array( 'region' => 'Americas' ),
			)
		);
		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( 'Americas', get_post_meta( $post_id, 'region', true ) );

		$this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $data['undo_token'] ) );

		$this->assertSame( 'APAC', get_post_meta( $post_id, 'region', true ) );
		$latest = (int) array_key_first( wp_get_post_revisions( $post_id, array( 'posts_per_page' => 1 ) ) );
		$this->assertGreaterThan( 0, $latest );
		$this->assertSame( 'APAC', get_post_meta( $latest, 'region', true ), 'The last revision shows the restored value.' );
	}

	/**
	 * The preview counts what would change and what would be refused, and changes nothing.
	 *
	 * @covers TC-PLAN-041e
	 */
	public function test_preview_counts_without_changing(): void {
		$this->sign_in( 'administrator' );
		$approved = $this->make_task();
		$waiting  = $this->make_task();
		$this->approve( $approved );

		[ $status, $data ] = $this->post( '/preview', array( $approved, $waiting, 999999 ), array( 'status' => 'published' ) );

		$this->assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( 3, $data['total'] );
		$this->assertSame( 1, $data['will_change'] );
		$this->assertSame( 2, $data['blocked'] );
		$this->assertSame( 1, $data['needs_approval'] );
		$this->assertFalse( $data['background'] );
		$this->assertSame( 'approved', $this->task( $approved )->status );
		$this->assertSame( 'draft', $this->task( $waiting )->status );

		[ , $data ] = $this->post( '/preview', array( $approved ), array( 'status' => 'approved' ) );
		$this->assertSame( 'rest_invalid_param', $data['code'] );
	}

	/**
	 * More than 50 tasks run in the background in batches; the job reports progress and
	 * per-task results; Undo starts when it's done.
	 *
	 * @covers TC-PLAN-041f
	 */
	public function test_large_selection_runs_in_the_background(): void {
		$this->sign_in( 'editor' );
		$assignee = self::factory()->user->create( array( 'role' => 'editor' ) );
		$ids      = array();
		for ( $i = 0; $i < BulkEditService::SYNC_LIMIT + 5; $i++ ) {
			$ids[] = $this->make_task( array( 'create_post' => false ) );
		}

		$response = $this->call(
			'POST',
			'/tasks/bulk',
			array(
				'ids'     => $ids,
				'changes' => array( 'assignee_id' => $assignee ),
			)
		);
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$job = (array) $response->get_data();
		$this->assertSame( 'queued', $job['status'] );
		$this->assertSame( count( $ids ), $job['total'] );
		$this->assertNull( $this->repository()->get( $ids[0] )?->assignee_id, 'Nothing changes before the job runs.' );

		$bulk = Plugin::instance()->container()->get( BulkEditService::class );
		$bulk->run_job( array( 'job_id' => $job['job_id'] ) );
		$progress = (array) $this->call( 'GET', '/tasks/bulk/jobs/' . $job['job_id'] )->get_data();
		$this->assertSame( 'running', $progress['status'] );
		$this->assertSame( BulkEditService::BATCH, $progress['done'] );
		$this->assertNull( $progress['undo_token'] );

		for ( $i = 0; $i < 5 && 'done' !== $progress['status']; $i++ ) {
			$bulk->run_job( array( 'job_id' => $job['job_id'] ) );
			$progress = $bulk->job( $job['job_id'] );
		}
		$this->assertSame( 'done', $progress['status'] );
		$this->assertCount( count( $ids ), $progress['updated'] );
		$this->assertIsString( $progress['undo_token'] );
		$this->repository()->forget();
		$this->assertSame( $assignee, $this->repository()->get( $ids[54] )?->assignee_id );

		$undo = $this->call( 'POST', '/tasks/bulk/undo', array( 'undo_token' => $progress['undo_token'] ) );
		$this->assertSame( 200, $undo->get_status() );
		$this->assertCount( count( $ids ), $undo->get_data()['restored'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/tasks/bulk/jobs/' . $job['job_id'] )->get_status() );
	}

	/**
	 * The dialog's options: statuses without Approved, publish statuses marked, authors,
	 * label types with their taxonomy, custom fields.
	 *
	 * @covers TC-PLAN-041e
	 */
	public function test_options(): void {
		$this->sign_in( 'editor' );
		$this->categories_label();

		$data  = (array) $this->call( 'GET', '/tasks/bulk/options' )->get_data();
		$slugs = array_column( $data['statuses'], 'slug' );

		$this->assertNotContains( 'approved', $slugs );
		$this->assertNotContains( 'needs-changes', $slugs );
		$this->assertContains( 'published', $slugs );
		$this->assertContains( 'category', array_column( $data['label_types'], 'taxonomy' ) );
		$this->assertNotEmpty( $data['authors'] );
		$this->assertSame( BulkEditService::SYNC_LIMIT, $data['sync_limit'] );
	}
}
