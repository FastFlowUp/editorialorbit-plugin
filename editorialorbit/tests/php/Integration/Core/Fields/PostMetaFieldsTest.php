<?php
/**
 * Custom fields as native WordPress custom fields (EO-SET-019, M9-T01): post meta on the
 * linked post, `wp/v2`, held values, adopting existing custom fields and ACF fields, and the
 * one-off move from `eorb_field_values`.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Fields;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Database\Migrations\Migration0004FieldValuesToPostMeta;
use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValueMover;
use EditorialOrbit\Core\Fields\FieldValueRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\PostMetaFields;
use EditorialOrbit\Core\Fields\Rest\FieldsController;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Through the REST API and WordPress's own functions, as integrations use them.
 *
 * @covers \EditorialOrbit\Core\Fields\FieldValues
 * @covers \EditorialOrbit\Core\Fields\PostMetaFields
 * @covers \EditorialOrbit\Core\Fields\FieldMetaRepository
 * @covers \EditorialOrbit\Core\Fields\FieldValueMover
 * @covers \EditorialOrbit\Core\Fields\AcfBridge
 * @covers \EditorialOrbit\Core\Fields\FieldService
 */
final class PostMetaFieldsTest extends WP_UnitTestCase {

	/**
	 * Meta keys registered by a test, unregistered after it.
	 *
	 * @var list<string>
	 */
	private array $registered = array();

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();

		if ( ! $this->container()->has( FieldsController::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldValues::class )->forget();
		$this->container()->get( TaskRepository::class )->forget();
		delete_option( FieldValueMover::OPTION );
		unset( $GLOBALS['eorb_test_acf_groups'] );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		foreach ( $this->registered as $key ) {
			unregister_post_meta( 'post', $key );
		}
		unset( $GLOBALS['eorb_test_acf_groups'] );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A linked task's values are native custom fields on its post, typed: a list is an
	 * array, an image the attachment ID, yes / no '1' / '0', a date Y-m-d. No row is kept.
	 *
	 * @covers TC-SET-019a
	 */
	public function test_linked_task_values_are_post_meta(): void {
		$this->make_field( self::field() );
		$this->make_field( self::field( array( 'key' => 'regions', 'label' => 'Regions', 'type' => 'multi_select', 'choices' => array( 'EMEA', 'APAC', 'LATAM' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->make_field( self::field( array( 'key' => 'sponsored', 'label' => 'Sponsored', 'type' => 'checkbox', 'choices' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->make_field( self::field( array( 'key' => 'embargo', 'label' => 'Embargo', 'type' => 'date', 'choices' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->make_field( self::field( array( 'key' => 'hero', 'label' => 'Hero', 'type' => 'image', 'choices' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->make_field( self::field( array( 'key' => 'price', 'label' => 'Price', 'type' => 'number', 'choices' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'With a post' ) );
		$this->assertNotNull( $task->post_id );
		$post_id = (int) $task->post_id;

		$response = $this->call(
			'PATCH',
			'/tasks/' . $task->id,
			array(
				'fields' => array(
					'target_market' => 'APAC',
					'regions'       => array( 'EMEA', 'LATAM' ),
					'sponsored'     => true,
					'embargo'       => '2027-03-01',
					'hero'          => $image,
					'price'         => 9.5,
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$fields = (array) $response->get_data()['fields'];
		$this->assertSame( array( 'EMEA', 'LATAM' ), $fields['regions'] );
		$this->assertTrue( $fields['sponsored'] );

		$this->assertSame( 'APAC', get_post_meta( $post_id, 'target_market', true ) );
		$this->assertSame( array( 'EMEA', 'LATAM' ), get_post_meta( $post_id, 'regions', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, 'sponsored', true ) );
		$this->assertSame( '2027-03-01', get_post_meta( $post_id, 'embargo', true ) );
		$this->assertSame( $image, (int) get_post_meta( $post_id, 'hero', true ) );
		$this->assertSame( '9.5', get_post_meta( $post_id, 'price', true ) );
		$this->assertSame( array(), $this->container()->get( FieldValueRepository::class )->for_objects( 'task', array( $task->id ) ) );

		// Cleared: the custom field goes.
		$this->call( 'PATCH', '/tasks/' . $task->id, array( 'fields' => array( 'target_market' => null ) ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'target_market' ) );

		// A value with a backslash survives (meta writes are slashed).
		$this->make_field( self::field( array( 'key' => 'path', 'label' => 'Path', 'type' => 'text', 'choices' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->call( 'PATCH', '/tasks/' . $task->id, array( 'fields' => array( 'path' => 'C:\\Drafts' ) ) );
		$this->assertSame( 'C:\\Drafts', get_post_meta( $post_id, 'path', true ) );

		// Campaigns aren't posts: their values stay in the table.
		$this->assertFalse( FieldValues::on_post( 'campaign', 5 ) );
		$this->assertFalse( FieldValues::on_post( 'task', null ) );
	}

	/**
	 * Registering the fields on every request reads an autoloaded copy, not the fields table
	 * or ACF; saving or deleting a field, or switching ACF, works it out again.
	 *
	 * @covers TC-SET-019b
	 */
	public function test_registration_reads_no_table_on_later_requests(): void {
		$field = $this->make_field( self::field() );
		$meta  = $this->container()->get( PostMetaFields::class );
		$this->container()->get( FieldRepository::class )->forget();

		$this->assertSame( array( 'target_market' ), array_column( $meta->registrations(), 'key' ) );
		$this->assertArrayHasKey( FieldRepository::META_MAP_OPTION, wp_load_alloptions() );

		// A later request: nothing cached in memory, no query.
		$this->container()->get( FieldRepository::class )->forget();
		$queries = get_num_queries();
		$this->assertSame( array( 'target_market' ), array_column( $meta->registrations(), 'key' ) );
		$this->assertSame( $queries, get_num_queries() );

		$this->call( 'PATCH', '/fields/' . $field['id'], array( 'label' => 'Market' ) );
		$this->assertFalse( get_option( FieldRepository::META_MAP_OPTION ) );
		$this->assertSame( 'Market', $meta->registrations()[0]['label'] );

		// Switching ACF on or off works the keys out again (ACF field names, R891).
		$stored        = get_option( FieldRepository::META_MAP_OPTION );
		$stored['acf'] = ! $stored['acf'];
		update_option( FieldRepository::META_MAP_OPTION, $stored, true );
		$meta->registrations();
		$this->assertNotSame( $stored['acf'], get_option( FieldRepository::META_MAP_OPTION )['acf'] );

		$this->call( 'DELETE', '/fields/' . $field['id'] );
		$this->assertSame( array(), $meta->registrations() );
	}

	/**
	 * Writing values to a task with a post deletes a held row only when there is one, so an
	 * import of thousands of posts doesn't run a delete per field and post; a held row is
	 * still removed when the value goes to the post.
	 *
	 * @covers TC-SET-019a
	 */
	public function test_writes_delete_held_rows_only_when_there_are_some(): void {
		$field = $this->make_field( self::field() );
		$this->make_field( self::field( array( 'key' => 'notes', 'label' => 'Notes', 'type' => 'text', 'choices' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$values  = $this->container()->get( FieldValues::class );
		$task    = $this->container()->get( TaskService::class )->create( array( 'title' => 'Fresh' ) );
		$deletes = 0;
		$count   = static function ( $query ) use ( &$deletes ) {
			if ( is_string( $query ) && str_starts_with( ltrim( $query ), 'DELETE' ) && str_contains( $query, 'eorb_field_values' ) ) {
				++$deletes;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$values->forget();
		$values->write(
			'task',
			$task->id,
			array(
				'target_market' => 'EMEA',
				'notes'         => 'Hello',
			),
			(int) $task->post_id
		);
		$this->assertSame( 0, $deletes, 'No held rows, no deletes.' );

		// A held row (from before the post) is removed when its value goes to the post.
		$this->container()->get( FieldValueRepository::class )->put( (int) $field['id'], 'task', $task->id, 'APAC', 'APAC', 1 );
		delete_post_meta( (int) $task->post_id, 'target_market' );
		$values->forget();
		$values->write( 'task', $task->id, array( 'target_market' => 'EMEA' ), (int) $task->post_id );
		remove_filter( 'query', $count );

		$this->assertSame( 1, $deletes );
		$this->assertArrayNotHasKey( $task->id, $this->container()->get( FieldValueRepository::class )->for_objects( 'task', array( $task->id ) ) );
		$this->assertSame( 'EMEA', get_post_meta( (int) $task->post_id, 'target_market', true ) );
	}

	/**
	 * A page of tasks reads the stored values of all its tasks in one query: the cost of
	 * `GET /tasks` doesn't grow with the page (strategy.md §7.2).
	 *
	 * @covers TC-SET-019b
	 */
	public function test_a_task_list_reads_stored_values_together(): void {
		$this->make_field( self::field() );
		$this->make_field( self::field( array( 'key' => 'notes', 'label' => 'Notes', 'type' => 'text', 'choices' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$tasks = $this->container()->get( TaskService::class );
		$add   = function ( int $count ) use ( $tasks ): void {
			for ( $i = 0; $i < $count; $i++ ) {
				$linked = $tasks->create( array( 'title' => 'Budget row' ) );
				$held   = $tasks->create(
					array(
						'title'       => 'Budget row',
						'create_post' => false,
					)
				);
				$this->call( 'PATCH', '/tasks/' . $linked->id, array( 'fields' => array( 'target_market' => 'EMEA' ) ) );
				$this->call( 'PATCH', '/tasks/' . $held->id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );
			}
		};
		$count = function (): int {
			global $wpdb;
			$this->container()->get( FieldValues::class )->forget();
			$this->container()->get( TaskRepository::class )->forget();
			$before = $wpdb->num_queries;
			$data   = $this->call(
				'GET',
				'/tasks',
				array(
					'per_page' => 50,
					'search'   => 'Budget row',
				)
			)->get_data();
			$this->assertContains( 'APAC', array_map( static fn( array $task ): mixed => ( (array) $task['fields'] )['target_market'], $data ) );

			return $wpdb->num_queries - $before;
		};

		$add( 2 );
		$few = $count();
		$add( 8 );
		$many = $count();

		$this->assertLessThanOrEqual( $few + 2, $many, sprintf( '%d queries for 4 tasks, %d for 20', $few, $many ) );
	}

	/**
	 * Fields are registered custom fields: `wp/v2` reads and writes them, with the right
	 * types, and only for people who can edit the post. EditorialOrbit reads what `wp/v2` wrote.
	 *
	 * @covers TC-SET-019b
	 */
	public function test_wp_v2_reads_and_writes_registered_fields(): void {
		$this->make_field( self::field() );
		$this->make_field( self::field( array( 'key' => 'regions', 'label' => 'Regions', 'type' => 'multi_select', 'choices' => array( 'EMEA', 'APAC' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->register();

		$this->assertTrue( registered_meta_key_exists( 'post', 'target_market', 'post' ) );
		$args = get_registered_meta_keys( 'post', 'post' )['regions'];
		$this->assertSame( 'array', $args['type'] );
		$this->assertTrue( $args['single'] );
		$this->assertSame( array( 'type' => 'string' ), $args['show_in_rest']['schema']['items'] );
		$this->assertTrue( $args['revisions_enabled'] );

		$task    = $this->container()->get( TaskService::class )->create( array( 'title' => 'Through wp/v2' ) );
		$post_id = (int) $task->post_id;
		$this->call( 'PATCH', '/tasks/' . $task->id, array( 'fields' => array( 'target_market' => 'EMEA' ) ) );

		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) );
		$this->assertSame( 200, $read->get_status() );
		$this->assertSame( 'EMEA', $read->get_data()['meta']['target_market'] );

		$write = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$write->set_header( 'Content-Type', 'application/json' );
		$write->set_body( (string) wp_json_encode( array( 'meta' => array( 'target_market' => 'APAC', 'regions' => array( 'APAC' ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( 200, rest_get_server()->dispatch( $write )->get_status() );

		$this->container()->get( FieldValues::class )->forget();
		$fields = (array) $this->call( 'GET', '/tasks/' . $task->id )->get_data()['fields'];
		$this->assertSame( 'APAC', $fields['target_market'] );
		$this->assertSame( array( 'APAC' ), $fields['regions'] );

		// Someone who can't edit the post can't change it through wp/v2.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$denied = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$denied->set_header( 'Content-Type', 'application/json' );
		$denied->set_body( (string) wp_json_encode( array( 'meta' => array( 'target_market' => 'EMEA' ) ) ) );
		$this->assertContains( rest_get_server()->dispatch( $denied )->get_status(), array( 401, 403 ) );
		$this->assertSame( 'APAC', get_post_meta( $post_id, 'target_market', true ) );
	}

	/**
	 * Field values are editorial data: `wp/v2` shows them to people who can edit the post, not
	 * to visitors or readers of a published post, unless a filter makes a field public (R921).
	 *
	 * @group security
	 * @covers TC-SET-019b
	 */
	public function test_wp_v2_hides_field_values_from_people_who_cannot_edit_the_post(): void {
		$this->make_field( self::field() );
		$this->register();

		$task    = $this->container()->get( TaskService::class )->create( array( 'title' => 'Published with notes' ) );
		$post_id = (int) $task->post_id;
		update_post_meta( $post_id, 'target_market', 'Internal: EMEA launch' );
		// Published as readers see it (the approval check isn't what this test is about).
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixture.
		clean_post_cache( $post_id );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		$read = static function ( string $context = 'view' ) use ( $post_id ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
			$request->set_query_params( array( 'context' => $context ) );
			$response = rest_get_server()->dispatch( $request );

			return array( $response->get_status(), (array) ( $response->get_data()['meta'] ?? array() ) );
		};

		// An editor reads it in any context.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'Internal: EMEA launch', $read()[1]['target_market'] ?? null );

		// A visitor and a subscriber don't.
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			list( $status, $meta ) = $read();
			$this->assertSame( 200, $status );
			$this->assertArrayNotHasKey( 'target_market', $meta, 'User ' . $user_id );
			$this->assertNotSame( 200, $read( 'edit' )[0] );
		}

		// A site may make one field public.
		$public = static fn( bool $is_public, string $key ): bool => 'target_market' === $key ? true : $is_public;
		add_filter( 'eorb_field_public_in_rest', $public, 10, 2 );
		wp_set_current_user( 0 );
		$this->assertSame( 'Internal: EMEA launch', $read()[1]['target_market'] ?? null );
		remove_filter( 'eorb_field_public_in_rest', $public, 10 );
	}

	/**
	 * A task without a post holds its values; they move to the post when one is created or
	 * linked, and the task keeps a copy when the post is unlinked.
	 *
	 * @covers TC-SET-019c
	 */
	public function test_held_values_move_to_the_post_and_back(): void {
		$this->make_field( self::field() );
		$task = $this->container()->get( TaskService::class )->create(
			array(
				'title'       => 'No post yet',
				'create_post' => false,
			)
		);
		$this->assertNull( $task->post_id );
		$this->call( 'PATCH', '/tasks/' . $task->id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );
		$this->assertCount( 1, $this->container()->get( FieldValueRepository::class )->for_objects( 'task', array( $task->id ) )[ $task->id ] ?? array() );

		$linker  = $this->container()->get( PostLinker::class );
		$linked  = $linker->create_post( $this->container()->get( TaskRepository::class )->get( $task->id ) );
		$post_id = (int) $linked->post_id;
		$this->assertSame( 'APAC', get_post_meta( $post_id, 'target_market', true ) );
		$this->assertSame( array(), $this->container()->get( FieldValueRepository::class )->for_objects( 'task', array( $task->id ) ) );

		$this->container()->get( TaskRepository::class )->forget();
		$unlinked = $linker->unlink( $this->container()->get( TaskRepository::class )->get( $task->id ), 'manual' );
		$this->assertNull( $unlinked->post_id );
		$this->assertSame( 'APAC', get_post_meta( $post_id, 'target_market', true ), 'The post keeps its custom field.' );
		$this->container()->get( FieldValues::class )->forget();
		$this->assertSame( 'APAC', $this->container()->get( FieldValues::class )->values_for( 'task', $task->id, 'post' )['target_market'] );

		// Linking a post that already has a different value keeps the post's value.
		$other = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $other, 'target_market', 'EMEA' );
		$own = $this->container()->get( TaskRepository::class )->find_by_post( $other );
		if ( null !== $own ) {
			$linker->unlink( $own, 'manual' ); // The draft got its own task (EO-WF-018).
		}
		$this->container()->get( TaskRepository::class )->forget();
		$relinked = $linker->link( $this->container()->get( TaskRepository::class )->get( $task->id ), $other, 'ui' );
		$this->assertSame( 'EMEA', get_post_meta( $other, 'target_market', true ) );
		$this->container()->get( FieldValues::class )->forget();
		$this->assertSame( 'EMEA', $this->container()->get( FieldValues::class )->values_for( 'task', $task->id, 'post', $relinked->post_id )['target_market'] );
	}

	/**
	 * "Use an existing custom field" lists the keys in use on the post types with a guessed
	 * type, leaving out WordPress's, EditorialOrbit's and ACF's reference keys; adopting one
	 * (an underscore key too) copies nothing and reads the posts' values as they are.
	 *
	 * @covers TC-SET-019d
	 */
	public function test_adopt_an_existing_custom_field(): void {
		$old = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $old, 'subtitle', 'A short line' );
		update_post_meta( $old, '_legacy_price', '12.50' );
		update_post_meta( $old, 'tags_list', array( 'news', 'sport' ) );
		update_post_meta( $old, 'Bad-Key', 'x' );
		update_post_meta( $old, '_edit_lock', '1:1' );
		update_post_meta( $old, '_eorb_managed', '1' );
		update_post_meta( $old, 'colour', 'red' );
		update_post_meta( $old, '_colour', 'field_abc' );

		$response = $this->call( 'GET', '/fields/existing', array( 'post_types' => array( 'post' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$keys = array_column( $response->get_data()['custom_fields'], null, 'key' );
		$this->assertArrayHasKey( 'subtitle', $keys );
		$this->assertArrayHasKey( '_legacy_price', $keys );
		$this->assertSame( 'number', $keys['_legacy_price']['type'] );
		$this->assertSame( 'multi_select', $keys['tags_list']['type'] );
		$this->assertSame( array( 'news', 'sport' ), $keys['tags_list']['choices'] );
		$this->assertSame( 1, $keys['subtitle']['posts'] );
		foreach ( array( 'Bad-Key', '_edit_lock', '_eorb_managed', '_colour' ) as $hidden ) {
			$this->assertArrayNotHasKey( $hidden, $keys, $hidden );
		}
		$this->assertFalse( $response->get_data()['acf']['active'] && array() !== $response->get_data()['acf']['groups'] );

		// A new field can't start with an underscore or take a reserved key; an adopted one can.
		$this->assertSame( 400, $this->call( 'POST', '/fields', self::field( array( 'key' => '_legacy_price' ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/fields', self::field( array( 'key' => 'eorb_thing' ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/fields', self::field( array( 'key' => '_edit_lock', 'source' => 'meta' ) ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.

		$field = $this->make_field(
			self::field(
				array(
					'key'     => '_legacy_price',
					'label'   => 'Price',
					'type'    => 'number',
					'choices' => array(),
					'source'  => 'meta',
				)
			)
		);
		$this->assertSame( 'meta', $field['source'] );
		$this->assertSame( '_legacy_price', $field['meta_key'] );
		$this->assertSame( 1, $field['value_count'] );
		$this->assertSame( '12.50', get_post_meta( $old, '_legacy_price', true ), 'Adopting copies nothing.' );

		$listed = array_column( $this->call( 'GET', '/fields/existing', array( 'post_types' => array( 'post' ) ) )->get_data()['custom_fields'], 'key' );
		$this->assertNotContains( '_legacy_price', $listed, 'An adopted key is no longer offered.' );

		// A task on that post reads the post's value; the protected key still works in wp/v2.
		$task = $this->container()->get( TaskRepository::class )->find_by_post( $old );
		if ( null === $task ) {
			$task = $this->container()->get( TaskService::class )->create(
				array(
					'title'       => 'Old post',
					'create_post' => false,
				)
			);
			$task = $this->container()->get( PostLinker::class )->link( $task, $old, 'ui' );
		}
		$this->container()->get( FieldValues::class )->forget();
		$this->assertSame( 12.5, ( (array) $this->call( 'GET', '/tasks/' . $task->id )->get_data()['fields'] )['_legacy_price'] );

		$this->register();
		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $old ) );
		$this->assertEquals( 12.5, $read->get_data()['meta']['_legacy_price'] );
	}

	/**
	 * ACF field groups are listed with their fields mapped to our types; adopting one takes
	 * its name, type and choices from ACF and writes the value where ACF keeps it, with ACF's
	 * reference key, a date as Ymd.
	 *
	 * @covers TC-SET-019e
	 */
	public function test_adopt_an_acf_field(): void {
		require_once __DIR__ . '/acf-stub.php';
		$GLOBALS['eorb_test_acf_groups'] = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- test stand-in for ACF.
			array(
				'key'        => 'group_story',
				'title'      => 'Story details',
				'post_types' => array( 'post' ),
				'fields'     => array(
					array(
						'key'     => 'field_market',
						'name'    => 'market',
						'label'   => 'Market',
						'type'    => 'select',
						'choices' => array(
							'emea' => 'EMEA',
							'apac' => 'APAC',
						),
					),
					array(
						'key'   => 'field_launch',
						'name'  => 'launch_day',
						'label' => 'Launch day',
						'type'  => 'date_picker',
					),
					array(
						'key'   => 'field_rows',
						'name'  => 'rows',
						'label' => 'Rows',
						'type'  => 'repeater',
					),
				),
			),
		);

		$existing = $this->call( 'GET', '/fields/existing', array( 'post_types' => array( 'post' ) ) )->get_data();
		$this->assertTrue( $existing['acf']['active'] );
		$fields = array_column( $existing['acf']['groups'][0]['fields'], null, 'name' );
		$this->assertSame( 'dropdown', $fields['market']['type'] );
		$this->assertSame( array( 'emea', 'apac' ), $fields['market']['choices'] );
		$this->assertSame( 'date', $fields['launch_day']['type'] );
		$this->assertNull( $fields['rows']['type'] );
		$this->assertFalse( $fields['rows']['adoptable'] );

		$market = $this->make_field(
			array(
				'source'        => 'acf',
				'acf_field_key' => 'field_market',
				'label'         => 'Market',
				'targets'       => array( 'post_types' => array( 'post' ) ),
			)
		);
		$this->assertSame( 'market', $market['key'] );
		$this->assertSame( 'dropdown', $market['type'] );
		$this->assertSame( array( 'emea', 'apac' ), $market['choices'] );
		$this->assertSame( 'field_market', $market['acf_field_key'] );
		$this->make_field(
			array(
				'source'        => 'acf',
				'acf_field_key' => 'field_launch',
				'label'         => 'Launch day',
				'targets'       => array( 'post_types' => array( 'post' ) ),
			)
		);
		$this->assertSame( 400, $this->call( 'POST', '/fields', array( 'source' => 'acf', 'acf_field_key' => 'field_rows', 'label' => 'Rows', 'targets' => array( 'post_types' => array( 'post' ) ) ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.

		$task    = $this->container()->get( TaskService::class )->create( array( 'title' => 'ACF story' ) );
		$post_id = (int) $task->post_id;
		$this->call(
			'PATCH',
			'/tasks/' . $task->id,
			array(
				'fields' => array(
					'market'     => 'apac',
					'launch_day' => '2027-04-09',
				),
			)
		);
		$this->assertSame( 'apac', get_field( 'market', $post_id ) );
		$this->assertSame( 'field_market', get_post_meta( $post_id, '_market', true ) );
		$this->assertSame( '20270409', get_post_meta( $post_id, 'launch_day', true ) );

		update_post_meta( $post_id, 'launch_day', '20270410' );
		$this->container()->get( FieldValues::class )->forget();
		$this->assertSame( '2027-04-10', ( (array) $this->call( 'GET', '/tasks/' . $task->id )->get_data()['fields'] )['launch_day'] );
	}

	/**
	 * The one-off move: rows of linked tasks become custom fields in batches, rows of tasks
	 * without a post and of campaigns stay, a post's different value is kept, and running it
	 * again changes nothing.
	 *
	 * @covers TC-SET-019f
	 */
	public function test_move_from_the_table_is_batched_and_idempotent(): void {
		$field   = $this->make_field( self::field() );
		$rows    = $this->container()->get( FieldValueRepository::class );
		$tasks   = $this->container()->get( TaskService::class );
		$linked  = $tasks->create( array( 'title' => 'Linked' ) );
		$clash   = $tasks->create( array( 'title' => 'Clash' ) );
		$no_post = $tasks->create(
			array(
				'title'       => 'No post',
				'create_post' => false,
			)
		);

		// As the table held them before version 4.
		$rows->put( (int) $field['id'], 'task', $linked->id, 'APAC', 'APAC', 1 );
		$rows->put( (int) $field['id'], 'task', $clash->id, 'APAC', 'APAC', 1 );
		$rows->put( (int) $field['id'], 'task', $no_post->id, 'EMEA', 'EMEA', 1 );
		$rows->put( (int) $field['id'], 'campaign', 77, 'EMEA', 'EMEA', 1 );
		update_post_meta( (int) $clash->post_id, 'target_market', 'EMEA' );

		// Before the move the task still shows its value (read falls back to the row).
		$this->assertSame( 'APAC', $this->container()->get( FieldValues::class )->values_for( 'task', $linked->id, 'post', $linked->post_id )['target_market'] );

		( new Migration0004FieldValuesToPostMeta() )->up();
		$this->assertSame( 'queued', get_option( FieldValueMover::OPTION )['state'] );
		$this->assertSame( 2, get_option( FieldValueMover::OPTION )['total'] );

		$mover = $this->container()->get( FieldValueMover::class );
		$mover->run();
		$status = $mover->status();
		$this->assertSame( 'done', $status['state'] );
		$this->assertSame( 1, $status['moved'] );
		$this->assertSame( 1, $status['kept'] );
		$this->assertSame( 0, $status['left'] );

		$this->assertSame( 'APAC', get_post_meta( (int) $linked->post_id, 'target_market', true ) );
		$this->assertSame( 'EMEA', get_post_meta( (int) $clash->post_id, 'target_market', true ) );
		$left = $rows->for_objects( 'task', array( $linked->id, $clash->id, $no_post->id ) );
		$this->assertArrayNotHasKey( $linked->id, $left );
		$this->assertArrayHasKey( $clash->id, $left, 'A clashing value is kept, not deleted.' );
		$this->assertArrayHasKey( $no_post->id, $left );
		$this->assertArrayHasKey( 77, $rows->for_objects( 'campaign', array( 77 ) ) );

		// Again: nothing changes.
		$mover->run();
		( new Migration0004FieldValuesToPostMeta() )->up();
		$this->assertSame( 1, $mover->status()['moved'] );
		$this->assertSame( 'APAC', get_post_meta( (int) $linked->post_id, 'target_market', true ) );

		// Site Health says some values were kept.
		$health = ( new FieldsExtension() )->site_status_result();
		$this->assertSame( 'recommended', $health['status'] );
	}

	/**
	 * A move whose chain of batches broke (a failed batch, a lost action) is queued again on
	 * an admin request once no batch came for a while, never twice; a finished move is
	 * not autoloaded and costs nothing.
	 *
	 * @covers TC-SET-019f
	 */
	public function test_a_stalled_move_is_queued_again_once(): void {
		$field = $this->make_field( self::field() );
		$task  = $this->container()->get( TaskService::class )->create( array( 'title' => 'Linked' ) );
		$this->container()->get( FieldValueRepository::class )->put( (int) $field['id'], 'task', $task->id, 'APAC', 'APAC', 1 );
		as_unschedule_all_actions( FieldValueMover::HOOK );

		( new Migration0004FieldValuesToPostMeta() )->up();
		$this->assertArrayHasKey( FieldValueMover::OPTION, wp_load_alloptions(), 'Autoloaded while the move runs.' );
		$this->assertCount( 1, $this->pending_moves() );

		$mover = $this->container()->get( FieldValueMover::class );

		// Batches are coming: nothing to do.
		$mover->resume();
		$this->assertCount( 1, $this->pending_moves() );

		// The chain broke and nothing ran for a while.
		as_unschedule_all_actions( FieldValueMover::HOOK );
		$stored               = get_option( FieldValueMover::OPTION );
		$stored['touched_at'] = time() - FieldValueMover::STALE_SECONDS - 10;
		update_option( FieldValueMover::OPTION, $stored, true );

		$mover->resume();
		$mover->resume();
		$this->assertCount( 1, $this->pending_moves(), 'Queued again, once.' );

		$mover->run();
		$this->assertSame( 'done', $mover->status()['state'] );
		$this->assertSame( 'APAC', get_post_meta( (int) $task->post_id, 'target_market', true ) );
		$this->assertArrayNotHasKey( FieldValueMover::OPTION, wp_load_alloptions(), 'A finished move is not autoloaded.' );

		as_unschedule_all_actions( FieldValueMover::HOOK );
		$mover->resume();
		$this->assertCount( 0, $this->pending_moves() );
	}

	/**
	 * Pending actions of the move.
	 *
	 * @return array<int, mixed>
	 */
	private function pending_moves(): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => FieldValueMover::HOOK,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);
	}

	/**
	 * Plan filters, filter options and "required at a step" read the post's custom fields.
	 *
	 * @covers TC-SET-019g
	 */
	public function test_filters_and_required_read_post_meta(): void {
		$this->make_field( self::field( array( 'show_in_filters' => array( 'plan' ) ) ) );
		$this->make_field( self::field( array( 'key' => 'regions', 'label' => 'Regions', 'type' => 'multi_select', 'choices' => array( 'EMEA', 'APAC' ), 'show_in_filters' => array( 'plan' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->make_field( self::field( array( 'key' => 'sponsored', 'label' => 'Sponsored', 'type' => 'checkbox', 'choices' => array(), 'show_in_filters' => array( 'plan' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->make_field( self::field( array( 'key' => 'source_url', 'label' => 'Source', 'type' => 'url', 'choices' => array(), 'show_in_filters' => array( 'plan' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.

		$tasks = $this->container()->get( TaskService::class );
		$a     = $tasks->create( array( 'title' => 'A' ) );
		$b     = $tasks->create( array( 'title' => 'B' ) );
		$held  = $tasks->create(
			array(
				'title'       => 'Held',
				'create_post' => false,
			)
		);
		$this->call( 'PATCH', '/tasks/' . $a->id, array( 'fields' => array( 'target_market' => 'APAC', 'regions' => array( 'EMEA', 'APAC' ), 'sponsored' => true, 'source_url' => 'https://example.com/a' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->call( 'PATCH', '/tasks/' . $b->id, array( 'fields' => array( 'target_market' => 'EMEA', 'regions' => array( 'EMEA' ), 'sponsored' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->call( 'PATCH', '/tasks/' . $held->id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );
		// Written by an integration as WordPress does for "no".
		update_post_meta( (int) $b->post_id, 'sponsored', '' );

		$values = $this->container()->get( FieldValues::class );
		$repo   = $this->container()->get( FieldRepository::class );
		$values->forget();

		$this->assertEqualsCanonicalizing( array( $a->id, $held->id ), $values->matching_task_ids( $repo->find_by_key( 'target_market' ), array( 'APAC' ) ) );
		$this->assertEqualsCanonicalizing( array( $a->id ), $values->matching_task_ids( $repo->find_by_key( 'regions' ), array( 'APAC' ) ) );
		$this->assertEqualsCanonicalizing( array( $a->id, $b->id ), $values->matching_task_ids( $repo->find_by_key( 'regions' ), array( 'EMEA' ) ) );
		$this->assertEqualsCanonicalizing( array( $a->id ), $values->matching_task_ids( $repo->find_by_key( 'sponsored' ), array( '1' ) ) );
		$this->assertEqualsCanonicalizing( array( $b->id ), $values->matching_task_ids( $repo->find_by_key( 'sponsored' ), array( '0' ) ) );
		$this->assertSame( array( 'https://example.com/a' ), $values->distinct( $repo->find_by_key( 'source_url' ) ) );

		$missing = $values->missing( array( 'source_url' ), 'task', $b->id, 'post', $b->post_id );
		$this->assertSame( array( 'source_url' ), array_map( static fn( Field $field ): string => $field->key, $missing ) );
		$this->assertSame( array(), $values->missing( array( 'source_url' ), 'task', $a->id, 'post', $a->post_id ) );
	}

	/**
	 * Deleting a field removes its held rows but never the posts' custom fields.
	 *
	 * @covers TC-SET-019h
	 */
	public function test_deleting_a_field_keeps_post_custom_fields(): void {
		$field = $this->make_field( self::field() );
		$task  = $this->container()->get( TaskService::class )->create( array( 'title' => 'Keep it' ) );
		$this->call( 'PATCH', '/tasks/' . $task->id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );

		$deleted = $this->call( 'DELETE', '/fields/' . $field['id'] );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertSame( 'APAC', get_post_meta( (int) $task->post_id, 'target_market', true ) );
	}

	/**
	 * The field shape.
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
	 * Register the fields as on `init`, and rebuild the REST server so `wp/v2` sees them.
	 */
	private function register(): void {
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( PostMetaFields::class )->register();
		foreach ( $this->container()->get( FieldRepository::class )->all() as $field ) {
			$this->registered[] = $this->container()->get( FieldValues::class )->meta_key( $field );
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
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
	 * The plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
