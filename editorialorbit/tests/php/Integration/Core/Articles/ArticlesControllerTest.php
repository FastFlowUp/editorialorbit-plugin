<?php
/**
 * Routes and settings of related posts and the "Updated" date (rest-api.md §2b,
 * settings-schema.md §7a; EO-CORE-023, EO-CORE-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Articles;

use EditorialOrbit\Core\Articles\ArticlesServiceProvider;
use EditorialOrbit\Core\Articles\ArticlesSettings;
use EditorialOrbit\Core\Articles\RelatedPosts;
use EditorialOrbit\Core\Articles\UpdatedDate;
use EditorialOrbit\Core\Settings\SettingsServiceProvider;
use EditorialOrbit\Plugin;

/**
 * REST against real WordPress.
 */
final class ArticlesControllerTest extends ArticlesTestCase {

	/**
	 * Set up: Settings routes too.
	 */
	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->add_provider( new SettingsServiceProvider() );
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof SettingsServiceProvider || $provider instanceof ArticlesServiceProvider ) {
				$provider->boot();
			}
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Picks: read, save in order, refuse the post itself, drafts and more than 10; people who
	 * can't edit the post get 404, signed-out people 401.
	 *
	 * @covers TC-CORE-023h
	 */
	public function test_picks_routes(): void {
		$author_post = $this->post();
		$a           = $this->post_days_ago( 3 );
		$b           = $this->post_days_ago( 2 );
		$draft       = $this->post( array( 'post_status' => 'draft' ) );

		$this->assertSame( 401, $this->call( 'GET', "/posts/{$author_post}/related" )->get_status() );

		$this->as_role( 'author' );
		$this->assertSame( 404, $this->call( 'GET', "/posts/{$author_post}/related" )->get_status() );

		$this->as_role( 'editor' );
		$response = $this->call( 'PUT', "/posts/{$author_post}/related", array( 'picks' => array( $b, $a ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $b, $a ), array_column( $response->get_data()['picks'], 'id' ) );
		$this->assertSame( array( $b, $a ), get_post_meta( $author_post, RelatedPosts::PICKS_META, true ) );
		$this->assertSame( 10, $response->get_data()['max_picks'] );

		$get = $this->call( 'GET', "/posts/{$author_post}/related" )->get_data();
		$this->assertSame( array( 'id', 'title', 'url', 'date', 'post_type', 'public' ), array_keys( $get['picks'][0] ) );
		$this->assertNotEmpty( $get['shown'] );

		foreach ( array( array( $author_post ), array( $draft ) ) as $bad ) {
			$refused = $this->call( 'PUT', "/posts/{$author_post}/related", array( 'picks' => $bad ) );
			$this->assertSame( 400, $refused->get_status() );
			$this->assertSame( 'eorb_related_post_invalid', $refused->get_data()['code'] );
		}
		$this->assertSame( 400, $this->call( 'PUT', "/posts/{$author_post}/related", array( 'picks' => range( 1, 11 ) ) )->get_status() );
		$this->assertSame( array( $b, $a ), get_post_meta( $author_post, RelatedPosts::PICKS_META, true ) );

		// Clearing.
		$this->call( 'PUT', "/posts/{$author_post}/related", array( 'picks' => array() ) );
		$this->assertSame( '', get_post_meta( $author_post, RelatedPosts::PICKS_META, true ) );
	}

	/**
	 * Search finds published, public posts of the post's type, never the post itself.
	 *
	 * @covers TC-CORE-023h
	 */
	public function test_search_route(): void {
		$current = $this->post( array( 'post_title' => 'Harbour festival' ) );
		$match   = $this->post( array( 'post_title' => 'Harbour lights' ) );
		$this->post(
			array(
				'post_title'  => 'Harbour draft',
				'post_status' => 'draft',
			)
		);

		$this->assertSame( 401, $this->call( 'GET', '/related-posts/search', array( 'search' => 'Harbour' ) )->get_status() );
		$this->as_role( 'subscriber' );
		$this->assertSame( 403, $this->call( 'GET', '/related-posts/search', array( 'search' => 'Harbour' ) )->get_status() );

		$this->as_role( 'author' );
		$found = $this->call(
			'GET',
			'/related-posts/search',
			array(
				'search'  => 'Harbour',
				'post_id' => $current,
			)
		)->get_data();
		$this->assertSame( array( $match ), array_column( $found, 'id' ) );
	}

	/**
	 * Mark and clear the meaningful update; drafts refused; the REST field and the task shape.
	 *
	 * @covers TC-CORE-024e
	 * @covers TC-CORE-024f
	 */
	public function test_updated_date_routes_and_fields(): void {
		$post  = $this->post_days_ago( 5 );
		$draft = $this->post( array( 'post_status' => 'draft' ) );

		$this->assertSame( 401, $this->call( 'POST', "/posts/{$post}/updated-date" )->get_status() );
		$this->as_role( 'contributor' );
		$this->assertSame( 404, $this->call( 'POST', "/posts/{$post}/updated-date" )->get_status() );

		$this->as_role( 'editor' );
		$marked = $this->call( 'POST', "/posts/{$post}/updated-date" );
		$this->assertSame( 200, $marked->get_status() );
		$this->assertNotNull( $marked->get_data()['updated_at'] );
		$this->assertSame( $marked->get_data()['updated_at'], $marked->get_data()['shown_at'] );

		$refused = $this->call( 'POST', "/posts/{$draft}/updated-date" );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'eorb_not_published', $refused->get_data()['code'] );

		// wp/v2 field.
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $post ) );
		$this->assertSame( $marked->get_data()['updated_at'], $response->get_data()['eorb_updated_at'] );

		// The task shape carries it for the Plan List.
		$provider = null;
		foreach ( Plugin::instance()->providers() as $candidate ) {
			if ( $candidate instanceof ArticlesServiceProvider ) {
				$provider = $candidate;
			}
		}
		$this->assertInstanceOf( ArticlesServiceProvider::class, $provider );
		$data = $provider->task_response( array( 'post_id' => $post ) );
		$this->assertSame( $marked->get_data()['updated_at'], $data['post_updated_at'] );
		$this->assertNull( $provider->task_response( array( 'post_id' => null ) )['post_updated_at'] );
		$this->assertSame( $data, apply_filters( 'eorb_task_rest_response', array( 'post_id' => $post ), null, null ) );

		$cleared = $this->call( 'DELETE', "/posts/{$post}/updated-date" );
		$this->assertNull( $cleared->get_data()['updated_at'] );
		$this->assertSame( '', get_post_meta( $post, UpdatedDate::META, true ) );
	}

	/**
	 * The settings are stored (empty, autoloaded) on activation and after every migration
	 * run, so the front end never queries for a missing option; saved settings stay.
	 *
	 * @covers TC-CORE-023i
	 */
	public function test_settings_are_stored_autoloaded_for_the_front_end(): void {
		delete_option( ArticlesSettings::OPTION );
		do_action( 'eorb_db_migrated', 3, 4 );
		$this->assertSame( array(), get_option( ArticlesSettings::OPTION ) );
		$this->assertArrayHasKey( ArticlesSettings::OPTION, wp_load_alloptions() );

		update_option( ArticlesSettings::OPTION, array( 'related_auto' => true ) );
		( new ArticlesServiceProvider() )->activate();
		$this->assertSame( array( 'related_auto' => true ), get_option( ArticlesSettings::OPTION ) );
	}

	/**
	 * `GET|PUT /settings/articles`: defaults, validation, capability.
	 *
	 * @covers TC-CORE-023i
	 */
	public function test_settings_tab(): void {
		$this->as_role( 'editor' );
		$this->assertSame( 403, $this->call( 'GET', '/settings/articles' )->get_status() );

		$this->as_role( 'administrator' );
		$values = $this->call( 'GET', '/settings/articles' )->get_data()['values'];
		$this->assertFalse( $values['related_auto'] );
		$this->assertSame( array( 'post' ), $values['related_post_types'] );
		$this->assertSame( 3, $values['related_count'] );
		$this->assertSame( 'grid', $values['related_layout'] );
		$this->assertSame( 'Related posts', $values['related_heading'] );
		$this->assertFalse( $values['updated_auto'] );
		$this->assertSame( 24, $values['updated_threshold_hours'] );
		$this->assertTrue( $values['updated_schema'] );

		foreach ( array(
			array( 'related_count' => 13 ),
			array( 'related_layout' => 'carousel' ),
			array( 'related_post_types' => array( 'attachment' ) ),
			array( 'related_post_types' => array() ),
			array( 'updated_threshold_hours' => -1 ),
		) as $bad ) {
			$this->assertSame( 400, $this->call( 'PUT', '/settings/articles', array( 'values' => $bad ) )->get_status(), (string) wp_json_encode( $bad ) );
		}

		$saved = $this->call(
			'PUT',
			'/settings/articles',
			array(
				'values' => array(
					'related_auto'       => true,
					'related_post_types' => array( 'post', 'page' ),
					'related_layout'     => 'list',
					'related_heading'    => '',
				),
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->settings()->forget();
		$this->assertTrue( $this->settings()->related_auto_for( 'page' ) );
		$this->assertSame( '', $this->settings()->all()['related_heading'] );
	}
}
