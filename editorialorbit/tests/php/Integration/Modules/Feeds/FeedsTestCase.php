<?php
/**
 * Shared set-up for the Feeds module's integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Feeds;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Feeds\CustomFeeds\CustomFeedRepository;
use EditorialOrbit\Modules\Feeds\FeedsServiceProvider;
use EditorialOrbit\Modules\Feeds\FeedsSettings;
use EditorialOrbit\Modules\Feeds\JsonFeed;
use EditorialOrbit\Modules\Sites\Schema as SitesSchema;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Dates;
use ReflectionProperty;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The module is on by default; this makes sure its services and hooks are there, offers fixture
 * helpers (label types, fields, tasks, campaigns written straight to their tables) and a JSON
 * Feed builder that decodes the body.
 */
abstract class FeedsTestCase extends WP_UnitTestCase {

	/**
	 * Set up.
	 */
	public function set_up(): void {
		// Custom feeds share `eorb_publish_targets` with Sites. Make the real tables before the
		// test's transaction (DDL inside it becomes temporary tables, which SHOW TABLES can't see);
		// a Sites test class may have dropped them after it ran.
		$schema = new SitesSchema();
		if ( ! $schema->is_current() || array() !== $schema->missing() ) {
			$schema->install();
		}

		parent::set_up();

		$container = $this->container();
		$existing  = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof FeedsServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new FeedsServiceProvider() );
		} else {
			if ( ! $container->has( JsonFeed::class ) ) {
				$existing->register( $container );
			}
			$existing->boot();
		}

		( new RoleInstaller( new Capabilities() ) )->install();
		update_option( 'posts_per_rss', 10 );
		update_option( 'rss_use_excerpt', 0 );
		$this->forget_caches();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Taxonomies label_type() registered in this test.
	 *
	 * @var list<string>
	 */
	private array $label_taxonomies = array();

	/**
	 * Drop the Sites tables made in set_up after the class, as the Sites tests do, so suites
	 * that list `eorb_*` tables (the migrations) see only Core's.
	 */
	public static function tear_down_after_class(): void {
		( new SitesSchema() )->drop();
		parent::tear_down_after_class();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		// The label types' rows roll back with the test; their taxonomies would stay registered
		// and make a later test's label type with the same slug look taken.
		foreach ( $this->label_taxonomies as $taxonomy ) {
			unregister_taxonomy( $taxonomy );
		}
		$this->label_taxonomies = array();
		delete_option( FeedsSettings::OPTION );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}

	/**
	 * Drop the repositories' request caches after writing rows by hand.
	 */
	protected function forget_caches(): void {
		$c = $this->container();
		if ( $c->has( CustomFeedRepository::class ) ) {
			// The repository remembers per request whether the targets table exists.
			$targets = new ReflectionProperty( CustomFeedRepository::class, 'targets_table' );
			$targets->setAccessible( true );
			$targets->setValue( $c->get( CustomFeedRepository::class ), null );
		}
		if ( $c->has( LabelTypeRepository::class ) ) {
			$c->get( LabelTypeRepository::class )->flush();
		}
		if ( $c->has( FieldRepository::class ) ) {
			$c->get( FieldRepository::class )->forget();
		}
		if ( $c->has( FieldValues::class ) ) {
			$c->get( FieldValues::class )->forget();
		}
	}

	/**
	 * Build the JSON Feed and decode it.
	 *
	 * @param array<string, mixed>  $params  Query parameters.
	 * @param array<string, string> $request Request headers.
	 * @param array<string, string> $context Main-query vars.
	 * @return array{status: int, headers: array<string, string>, body: string, feed: array<string, mixed>}
	 */
	protected function json_feed( array $params = array(), array $request = array(), array $context = array() ): array {
		$response = $this->container()->get( JsonFeed::class )->build( $params, $request, $context );
		$feed     = '' === $response->body ? array() : json_decode( $response->body, true );

		return array(
			'status'  => $response->status,
			'headers' => $response->headers,
			'body'    => $response->body,
			'feed'    => is_array( $feed ) ? $feed : array(),
		);
	}

	/**
	 * Titles of a feed's items.
	 *
	 * @param array<string, mixed> $feed Decoded feed.
	 * @return list<string>
	 */
	protected static function titles( array $feed ): array {
		return array_values( array_map( static fn( array $item ): string => (string) $item['title'], $feed['items'] ?? array() ) );
	}

	/**
	 * A published post, minutes apart so the order is stable.
	 *
	 * @param string               $title Title.
	 * @param array<string, mixed> $args  More post fields.
	 */
	protected function publish( string $title, array $args = array() ): int {
		static $minute = 0;
		++$minute;

		$id     = self::factory()->post->create(
			$args + array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => '<p>Body of ' . $title . '</p>',
				'post_excerpt' => 'Summary of ' . $title,
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '2026-11-01 09:00:00' ) + $minute * 60 ),
			)
		);
		$wanted = (string) ( $args['post_status'] ?? 'publish' );
		if ( get_post_status( $id ) !== $wanted ) {
			// The approval check holds back publishing posts without a task; fixtures go around it.
			$this->force_status( $id, $wanted );
		}

		return $id;
	}

	/**
	 * Set a post's status in the database (no approval check).
	 *
	 * @param int    $post_id Post.
	 * @param string $status  Status.
	 */
	protected function force_status( int $post_id, string $status ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
		clean_post_cache( $post_id );
	}

	/**
	 * A label type row plus its taxonomy.
	 *
	 * @param string $slug      Slug.
	 * @param bool   $is_public Public.
	 * @param bool   $in_feeds  Include in feeds.
	 */
	protected function label_type( string $slug, bool $is_public = true, bool $in_feeds = false ): string {
		global $wpdb;
		$taxonomy = 'eorb_lbl_' . $slug;
		$now      = Dates::now_utc();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- fixture.
			$wpdb->prefix . 'eorb_label_types',
			array(
				'slug'             => $slug,
				'name'             => ucfirst( $slug ),
				'taxonomy'         => $taxonomy,
				'object_types'     => '["post","task"]',
				'is_public'        => $is_public ? 1 : 0,
				'include_in_feeds' => $in_feeds ? 1 : 0,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		register_taxonomy( $taxonomy, 'post', array( 'public' => $is_public ) );
		$this->label_taxonomies[] = $taxonomy;
		$this->forget_caches();

		return $taxonomy;
	}

	/**
	 * A custom field row.
	 *
	 * @param string $key      Key.
	 * @param string $type     Type.
	 * @param bool   $in_feeds Include in feeds.
	 */
	protected function field( string $key, string $type = 'text', bool $in_feeds = true ): int {
		global $wpdb;
		$now = Dates::now_utc();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- fixture.
			$wpdb->prefix . 'eorb_fields',
			array(
				'field_key'        => $key,
				'label'            => ucfirst( $key ),
				'type'             => $type,
				'targets'          => '{"post_types":["post"]}',
				'include_in_feeds' => $in_feeds ? 1 : 0,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		$this->forget_caches();

		return (int) $wpdb->insert_id;
	}

	/**
	 * A field value on a task.
	 *
	 * @param int    $field_id Field.
	 * @param int    $task_id  Task.
	 * @param string $value    Stored value.
	 */
	protected function field_value( int $field_id, int $task_id, string $value ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- fixture.
			$wpdb->prefix . 'eorb_field_values',
			array(
				'field_id'    => $field_id,
				'object_type' => 'task',
				'object_id'   => $task_id,
				'value'       => $value,
				'value_index' => substr( $value, 0, 191 ),
				'updated_at'  => Dates::now_utc(),
			)
		);
		$this->forget_caches();
	}

	/**
	 * A task row linked to a post.
	 *
	 * @param int      $post_id     Post.
	 * @param int|null $campaign_id Primary campaign.
	 */
	protected function task( int $post_id, ?int $campaign_id = null ): int {
		global $wpdb;
		$now = Dates::now_utc();
		// Plan links a task to every new post; reuse it.
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE post_id = %d', $wpdb->prefix . 'eorb_tasks', $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
		if ( $existing > 0 ) {
			$wpdb->update( $wpdb->prefix . 'eorb_tasks', array( 'campaign_id' => $campaign_id ), array( 'id' => $existing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
			return $existing;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- fixture.
			$wpdb->prefix . 'eorb_tasks',
			array(
				'post_id'     => $post_id,
				'post_type'   => 'post',
				'title'       => get_the_title( $post_id ),
				'status'      => 'published',
				'campaign_id' => $campaign_id,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Link a task to a campaign (not its primary one).
	 *
	 * @param int $task_id     Task.
	 * @param int $campaign_id Campaign.
	 */
	protected function link_campaign( int $task_id, int $campaign_id ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- fixture.
			$wpdb->prefix . 'eorb_task_campaigns',
			array(
				'task_id'     => $task_id,
				'campaign_id' => $campaign_id,
				'created_at'  => Dates::now_utc(),
			)
		);
	}

	/**
	 * A campaign row (path `/id/`, or under its parent).
	 *
	 * @param string   $title  Title.
	 * @param int|null $parent Parent campaign.
	 */
	protected function campaign( string $title, ?int $parent = null ): int { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- descriptive parameter name.
		global $wpdb;
		$now   = Dates::now_utc();
		$table = $wpdb->prefix . 'eorb_campaigns';
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- fixture.
			$table,
			array(
				'parent_id'  => $parent,
				'title'      => $title,
				'depth'      => null === $parent ? 0 : 1,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$id     = (int) $wpdb->insert_id;
		$prefix = null === $parent ? '/' : (string) $wpdb->get_var( $wpdb->prepare( 'SELECT path FROM %i WHERE id = %d', $table, $parent ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
		$wpdb->update( $table, array( 'path' => $prefix . $id . '/' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.

		return $id;
	}

	/**
	 * A REST call as the current user.
	 *
	 * @param string       $method Method.
	 * @param string       $path   Path under `editorialorbit/v1`.
	 * @param array<mixed> $params Params.
	 */
	protected function call( string $method, string $path, array $params = array() ): WP_REST_Response {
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
	 * Sign in a new user with a role.
	 *
	 * @param string $role Role.
	 */
	protected function sign_in( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );

		return $id;
	}
}
