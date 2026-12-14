<?php
/**
 * Label types routes, taxonomies and object terms against WordPress (M1-T20).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Labels;

use EditorialOrbit\Core\Labels\LabelsServiceProvider;
use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * EO-SET-006 (back end).
 */
final class LabelTypesControllerTest extends RestTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		ActivityControllerTest::boot_providers( array( LabelsServiceProvider::class ) );
		Plugin::instance()->container()->get( LabelTypeRepository::class )->flush();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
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
	 * A valid POST body.
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 * @return array<string, mixed>
	 */
	private static function body( array $overrides = array() ): array {
		return $overrides + array(
			'name'         => 'Content pillar',
			'slug'         => 'content_pillar',
			'helper_text'  => 'The theme this piece supports.',
			'single_value' => false,
			'object_types' => array( 'post', 'task' ),
		);
	}

	/**
	 * Adding a type registers a non-public, REST-visible taxonomy and lists it.
	 *
	 * @covers TC-SET-006b
	 */
	public function test_create_registers_a_non_public_taxonomy(): void {
		$response = $this->call( 'POST', '/label-types', self::body() );

		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'eorb_lbl_content_pillar', $data['taxonomy'] );
		$this->assertFalse( $data['is_mapped'] );
		$this->assertFalse( $data['is_public'] );
		$this->assertSame( array( 'post', 'task' ), $data['object_types'] );
		$this->assertSame( 'eorb_lbl_content_pillar', $data['rest_base'] );
		$this->assertSame(
			array( 'id', 'slug', 'name', 'taxonomy', 'is_mapped', 'single_value', 'required', 'required_at_upload', 'helper_text', 'object_types', 'is_public', 'include_in_feeds', 'show_by_default', 'rest_base' ),
			array_keys( $data )
		);

		$taxonomy = get_taxonomy( 'eorb_lbl_content_pillar' );
		$this->assertNotFalse( $taxonomy );
		$this->assertFalse( $taxonomy->public );
		$this->assertFalse( $taxonomy->show_ui );
		$this->assertTrue( $taxonomy->show_in_rest );
		$this->assertSame( array( 'post' ), $taxonomy->object_type );

		$list = $this->call( 'GET', '/label-types' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( 'content_pillar' ), array_column( $list->get_data(), 'slug' ) );
	}

	/**
	 * Saved types are registered again on the next request's `init`.
	 *
	 * @covers TC-SET-006b
	 */
	public function test_taxonomies_are_registered_on_init(): void {
		$this->call( 'POST', '/label-types', self::body() );
		unregister_taxonomy( 'eorb_lbl_content_pillar' );
		Plugin::instance()->container()->get( LabelTypeRepository::class )->flush();

		Plugin::instance()->container()->get( LabelTypeRegistry::class )->register_taxonomies();

		$this->assertTrue( taxonomy_exists( 'eorb_lbl_content_pillar' ) );
	}

	/**
	 * `object_type` keeps only the types for that post type, task or campaign.
	 *
	 * @covers TC-SET-006b
	 */
	public function test_list_filters_by_object_type(): void {
		$this->call( 'POST', '/label-types', self::body() );
		$this->call(
			'POST',
			'/label-types',
			self::body(
				array(
					'name'         => 'Audience',
					'slug'         => 'audience',
					'object_types' => array( 'campaign' ),
				)
			)
		);

		$this->assertSame( array( 'content_pillar' ), array_column( $this->call( 'GET', '/label-types', array( 'object_type' => 'task' ) )->get_data(), 'slug' ) );
		$this->assertSame( array( 'audience' ), array_column( $this->call( 'GET', '/label-types', array( 'object_type' => 'campaign' ) )->get_data(), 'slug' ) );
		$this->assertSame( array(), $this->call( 'GET', '/label-types', array( 'object_type' => 'page' ) )->get_data() );
	}

	/**
	 * Mapping Categories uses `category` as-is and registers nothing new.
	 *
	 * @covers TC-SET-006c
	 */
	public function test_map_existing_taxonomy(): void {
		$response = $this->call(
			'POST',
			'/label-types',
			self::body(
				array(
					'name'         => 'Topic',
					'slug'         => 'topic',
					'map_taxonomy' => 'category',
				)
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'category', $response->get_data()['taxonomy'] );
		$this->assertTrue( $response->get_data()['is_mapped'] );
		$this->assertSame( 'categories', $response->get_data()['rest_base'] );
		$this->assertFalse( taxonomy_exists( 'eorb_lbl_topic' ) );

		$again = $this->call( 'POST', '/label-types', self::body( array( 'slug' => 'topic_two', 'map_taxonomy' => 'category' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test data.
		$this->assertSame( 400, $again->get_status() );
		$this->assertArrayHasKey( 'map_taxonomy', $again->get_data()['data']['params'] );
	}

	/**
	 * "Use WordPress categories" (R954) sends one request: a several-choice field that uses
	 * `category` as it is, on posts and tasks without a post, shown on tasks by default.
	 *
	 * @covers TC-SET-006h
	 */
	public function test_use_wordpress_categories_in_one_click(): void {
		$body     = array(
			'name'               => 'Categories',
			'slug'               => 'categories',
			'helper_text'        => '',
			'single_value'       => false,
			'required'           => false,
			'required_at_upload' => false,
			'show_by_default'    => true,
			'include_in_feeds'   => false,
			'object_types'       => array( 'post', 'task' ),
			'map_taxonomy'       => 'category',
		);
		$response = $this->call( 'POST', '/label-types', $body );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'category', $response->get_data()['taxonomy'] );
		$this->assertTrue( $response->get_data()['is_mapped'] );
		$this->assertSame( array( 'post', 'task' ), $response->get_data()['object_types'] );
		$this->assertTrue( $response->get_data()['show_by_default'] );
		$this->assertSame( array( 'categories' ), array_column( $this->call( 'GET', '/label-types', array( 'object_type' => 'task' ) )->get_data(), 'slug' ) );
		$this->assertSame( 400, $this->call( 'POST', '/label-types', array_merge( $body, array( 'slug' => 'categories_2' ) ) )->get_status(), 'Offered once: Categories is in use.' );
	}

	/**
	 * Duplicate slug, a bad slug and an unknown taxonomy are each refused with 400.
	 *
	 * @covers TC-SET-006d
	 */
	public function test_invalid_input_is_refused(): void {
		$this->assertSame( 201, $this->call( 'POST', '/label-types', self::body() )->get_status() );

		$cases = array(
			'slug'         => self::body(),
			'slug '        => self::body( array( 'slug' => 'Pillar!' ) ),
			'map_taxonomy' => self::body(
				array(
					'slug'         => 'mapped',
					'map_taxonomy' => 'no_such_taxonomy',
				)
			),
			'name'         => self::body(
				array(
					'slug' => 'unnamed',
					'name' => '',
				)
			),
			'object_types' => self::body(
				array(
					'slug'         => 'odd_types',
					'object_types' => array( 'no_such_type' ),
				)
			),
		);

		foreach ( $cases as $field => $body ) {
			$response = $this->call( 'POST', '/label-types', $body );
			$this->assertSame( 400, $response->get_status(), $field );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], $field );
			$this->assertArrayHasKey( trim( $field ), $response->get_data()['data']['params'], $field );
		}
	}

	/**
	 * Slugs up to 23 characters fit WordPress's 32-character taxonomy limit (R70); 24 don't.
	 *
	 * @covers TC-SET-006d
	 */
	public function test_slug_length_limit(): void {
		$ok = $this->call( 'POST', '/label-types', self::body( array( 'slug' => str_repeat( 'a', 23 ) ) ) );
		$this->assertSame( 201, $ok->get_status() );
		$this->assertTrue( taxonomy_exists( 'eorb_lbl_' . str_repeat( 'a', 23 ) ) );

		$long = $this->call( 'POST', '/label-types', self::body( array( 'slug' => str_repeat( 'b', 24 ) ) ) );
		$this->assertSame( 400, $long->get_status() );
	}

	/**
	 * Deleting keeps the terms and their relationships and unregisters the taxonomy.
	 *
	 * @covers TC-SET-006f
	 */
	public function test_delete_unregisters_and_keeps_terms(): void {
		$id = (int) $this->call(
			'POST',
			'/label-types',
			self::body(
				array(
					'name' => 'Audience',
					'slug' => 'audience',
				)
			)
		)->get_data()['id'];

		$terms = array();
		foreach ( array( 'Developers', 'Marketers', 'Founders', 'Students' ) as $name ) {
			$terms[] = (int) wp_insert_term( $name, 'eorb_lbl_audience' )['term_id'];
		}
		$posts = self::factory()->post->create_many( 10 );
		foreach ( $posts as $index => $post_id ) {
			wp_set_object_terms( $post_id, array( $terms[ $index % 4 ] ), 'eorb_lbl_audience' );
		}

		$response = $this->call( 'DELETE', '/label-types/' . $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'deleted'    => true,
				'terms_kept' => 4,
			),
			$response->get_data()
		);
		$this->assertFalse( taxonomy_exists( 'eorb_lbl_audience' ) );
		$this->assertSame( array(), $this->call( 'GET', '/label-types' )->get_data() );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking rows survive.
		$kept = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, 'eorb_lbl_audience' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking rows survive.
		$links = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, 'eorb_lbl_audience' ) );
		$this->assertSame( 4, $kept );
		$this->assertSame( 10, $links );

		$this->assertSame( 404, $this->call( 'DELETE', '/label-types/' . $id )->get_status() );
	}

	/**
	 * Deleting a mapped type never unregisters the mapped taxonomy.
	 *
	 * @covers TC-SET-006f
	 */
	public function test_delete_mapped_type_keeps_the_taxonomy(): void {
		$id = (int) $this->call( 'POST', '/label-types', self::body( array( 'slug' => 'topic', 'map_taxonomy' => 'category' ) ) )->get_data()['id']; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test data.

		$response = $this->call( 'DELETE', '/label-types/' . $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( taxonomy_exists( 'category' ) );
	}

	/**
	 * PATCH changes the fields it may and refuses a new slug or taxonomy.
	 *
	 * @covers TC-SET-006b
	 */
	public function test_patch(): void {
		$id = (int) $this->call( 'POST', '/label-types', self::body() )->get_data()['id'];

		$response = $this->call(
			'PATCH',
			'/label-types/' . $id,
			array(
				'name'             => 'Pillar',
				'is_public'        => true,
				'include_in_feeds' => true,
				'slug'             => 'content_pillar',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Pillar', $response->get_data()['name'] );
		$this->assertTrue( $response->get_data()['is_public'] );
		$this->assertTrue( $response->get_data()['include_in_feeds'] );
		$this->assertTrue( get_taxonomy( 'eorb_lbl_content_pillar' )->public );

		$this->assertSame( 400, $this->call( 'PATCH', '/label-types/' . $id, array( 'slug' => 'renamed' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'PATCH', '/label-types/' . $id, array( 'map_taxonomy' => 'category' ) )->get_status() );
		$this->assertSame( 404, $this->call( 'PATCH', '/label-types/999999', array( 'name' => 'Nope' ) )->get_status() );
	}

	/**
	 * "Show by default" (R257): off for new types, saved in its column, changed with PATCH and
	 * repeated in `GET /tasks/filters` so the task Details tab always shows the type.
	 */
	public function test_show_by_default_is_saved_and_listed(): void {
		$created = $this->call( 'POST', '/label-types', self::body() )->get_data();
		$this->assertFalse( $created['show_by_default'] );

		$on = $this->call( 'POST', '/label-types', self::body( array( 'slug' => 'audience', 'name' => 'Audience', 'show_by_default' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test data.
		$this->assertSame( 201, $on->get_status() );
		$this->assertTrue( $on->get_data()['show_by_default'] );

		$patched = $this->call( 'PATCH', '/label-types/' . (int) $created['id'], array( 'show_by_default' => true ) );
		$this->assertSame( 200, $patched->get_status() );
		$this->assertTrue( $patched->get_data()['show_by_default'] );

		Plugin::instance()->container()->get( LabelTypeRepository::class )->flush();
		$this->assertTrue( Plugin::instance()->container()->get( LabelTypeRepository::class )->find( (int) $created['id'] )?->show_by_default );

		$this->call( 'PATCH', '/label-types/' . (int) $on->get_data()['id'], array( 'show_by_default' => false ) );

		$listed = array_column( $this->call( 'GET', '/label-types' )->get_data(), 'show_by_default', 'slug' );
		$this->assertTrue( $listed['content_pillar'] );
		$this->assertFalse( $listed['audience'] );

		$filters = $this->call( 'GET', '/tasks/filters' );
		$this->assertSame( 200, $filters->get_status() );
		$types = array_column( $filters->get_data()['label_types'], 'show_by_default', 'slug' );
		$this->assertTrue( $types['content_pillar'] );
		$this->assertFalse( $types['audience'] );
	}

	/**
	 * An Author can't add label types.
	 *
	 * @covers TC-SET-006g
	 */
	public function test_author_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$response = $this->call( 'POST', '/label-types', self::body() );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		$this->assertSame( 200, $this->call( 'GET', '/label-types' )->get_status() );
	}

	/**
	 * An Editor (no `eorb_manage_settings`) can't change "Include in feeds".
	 *
	 * @covers TC-FEED-003g
	 */
	public function test_editor_cannot_patch(): void {
		$id = (int) $this->call( 'POST', '/label-types', self::body() )->get_data()['id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->call( 'PATCH', '/label-types/' . $id, array( 'include_in_feeds' => true ) )->get_status() );
	}

	/**
	 * Signed out: 401 on every route, before any validation.
	 */
	public function test_signed_out_gets_401(): void {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->call( 'GET', '/label-types' )->get_status() );
		$this->assertSame( 401, $this->call( 'POST', '/label-types', array() )->get_status() );
		$this->assertSame( 401, $this->call( 'PATCH', '/label-types/1', array() )->get_status() );
		$this->assertSame( 401, $this->call( 'DELETE', '/label-types/1' )->get_status() );
	}

	/**
	 * Task and campaign labels live in `eorb_object_terms`, per taxonomy.
	 */
	public function test_object_terms_repository(): void {
		$this->call( 'POST', '/label-types', self::body() );
		$this->call( 'POST', '/label-types', self::body( array( 'slug' => 'audience', 'name' => 'Audience' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test data.

		$pillar   = wp_insert_term( 'Guides', 'eorb_lbl_content_pillar' );
		$pillar2  = wp_insert_term( 'News', 'eorb_lbl_content_pillar' );
		$audience = wp_insert_term( 'Developers', 'eorb_lbl_audience' );

		$repo = Plugin::instance()->container()->get( ObjectTermsRepository::class );
		$repo->set( 'task', 7, 'eorb_lbl_content_pillar', array( (int) $pillar['term_taxonomy_id'] ) );
		$repo->set( 'task', 7, 'eorb_lbl_audience', array( (int) $audience['term_taxonomy_id'] ) );
		$repo->set( 'task', 7, 'eorb_lbl_content_pillar', array( (int) $pillar2['term_taxonomy_id'] ) );
		$repo->set( 'campaign', 7, 'eorb_lbl_audience', array( (int) $audience['term_taxonomy_id'] ) );

		$expected = array( (int) $pillar2['term_taxonomy_id'], (int) $audience['term_taxonomy_id'] );
		sort( $expected );
		$this->assertSame( $expected, $repo->term_taxonomy_ids( 'task', 7 ) );
		$this->assertSame( array( 7 => $expected ), $repo->term_taxonomy_ids_for( 'task', array( 7, 8 ) ) );
		$this->assertSame( array( 7 ), $repo->object_ids( 'campaign', (int) $audience['term_taxonomy_id'] ) );
		$this->assertSame( 2, $repo->count_for_term( (int) $audience['term_taxonomy_id'] ) );

		$this->assertSame( $expected, $repo->take( 'task', 7 ) );
		$this->assertSame( array(), $repo->term_taxonomy_ids( 'task', 7 ) );
		$this->assertSame( 1, $repo->delete_for_object( 'campaign', 7 ) );
	}
}
