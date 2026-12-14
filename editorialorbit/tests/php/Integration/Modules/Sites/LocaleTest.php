<?php
/**
 * Locale on sites, Where to publish, exports and reads (M2-T49, EO-CORE-016, R54d).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Modules\Analytics\Reports\BuilderRepository;
use EditorialOrbit\Modules\Analytics\Reports\ReportBuilder;
use EditorialOrbit\Modules\Plan\Tasks\Cli\TasksCommand;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SiteService;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;

/**
 * Schema columns, the locale stored on pairing and connection checks, target defaults, and the
 * locale fields in the task CSV, the REST read and the WP-CLI read.
 */
final class LocaleTest extends SitesTestCase {

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_all_filters( 'locale' );
		parent::tear_down();
	}

	/**
	 * The Sites tables carry nullable locale columns.
	 *
	 * @covers TC-CORE-016
	 */
	public function test_locale_columns_exist_and_are_nullable(): void {
		global $wpdb;
		$columns = array(
			'eorb_sites'           => array( 'locale' ),
			'eorb_publish_targets' => array( 'locale', 'translation_group' ),
		);
		foreach ( $columns as $table => $names ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . $table ), ARRAY_A );
			$by   = array_column( $rows, null, 'Field' );
			foreach ( $names as $name ) {
				$this->assertArrayHasKey( $name, $by, "{$table}.{$name}" );
				$this->assertSame( 'YES', $by[ $name ]['Null'], "{$table}.{$name} is nullable" );
			}
		}
	}

	/**
	 * Pairing stores the site's locale, a connection check refreshes it, and the main site's
	 * row uses this site's locale.
	 *
	 * @covers TC-CORE-016b
	 */
	public function test_locale_stored_on_pairing_and_connection_check(): void {
		add_filter( 'locale', static fn(): string => 'de_DE' );
		$local = $this->container()->get( SiteRepository::class )->ensure_local();
		$this->assertSame( 'de_DE', $local->locale );

		[ $mock, $site_id ] = $this->paired_site();
		$sites              = $this->container()->get( SiteRepository::class );
		$site               = $sites->find( $site_id );
		$this->assertNotNull( $site );
		$this->assertSame( 'en_GB', $site->locale );

		$mock->health = array( 'locale' => 'fr_FR' );
		$this->container()->get( SiteService::class )->check_health( $site );
		$this->assertSame( 'fr_FR', $sites->find( $site_id )?->locale );
		$this->assertSame( 'de_DE', $sites->local()?->locale );

		$this->sign_in( 'administrator' );
		$list  = $this->call( 'GET', '/sites' )->get_data();
		$items = is_array( $list['items'] ?? null ) ? $list['items'] : $list;
		$byid  = array_column( $items, null, 'id' );
		$this->assertSame( 'fr_FR', $byid[ $site_id ]['locale'] );
	}

	/**
	 * A new target takes the site's locale and the task's translation group.
	 *
	 * @covers TC-CORE-016c
	 */
	public function test_target_defaults_to_site_locale_and_task_group(): void {
		[ , $site_id ] = $this->paired_site( 'https://emea.lumen.test' );
		$this->sign_in( 'administrator' );
		$group = $this->task_with_post( 'draft', 'Original' );
		$task  = $this->task_with_post( 'draft', 'Translation' );
		$this->container()->get( TaskRepository::class )->update( $task, array( 'translation_group' => $group ) );
		$this->container()->get( TaskRepository::class )->forget();

		$saved = $this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $site_id ) ) ) );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );

		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $site_id );
		$this->assertNotNull( $target );
		$this->assertSame( 'en_GB', $target->locale );
		$this->assertSame( $group, $target->translation_group );

		$listed = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data();
		$items  = is_array( $listed['items'] ?? null ) ? $listed['items'] : $listed;
		$this->assertSame( 'en_GB', $items[0]['locale'] );
		$this->assertSame( $group, $items[0]['translation_group'] );
	}

	/**
	 * The task CSV, `GET /tasks/{id}` and `wp editorialorbit tasks get` carry both fields.
	 *
	 * @covers TC-CORE-016d
	 */
	public function test_locale_fields_in_csv_rest_and_cli(): void {
		$admin = $this->sign_in( 'administrator' );
		$group = $this->task_with_post( 'draft', 'Original article' );
		$task  = $this->task_with_post( 'draft', 'Artículo traducido' );
		$repo  = $this->container()->get( TaskRepository::class );
		$repo->update(
			$task,
			array(
				'locale'            => 'es_ES',
				'translation_group' => $group,
			)
		);
		$repo->forget();

		$builder = new ReportBuilder( new BuilderRepository() );
		$today   = wp_date( 'Y-m-d' );
		$params  = array(
			'entity'  => 'tasks',
			'columns' => array( 'title', 'locale', 'translation_group' ),
			'filters' => array(
				'from' => $today,
				'to'   => $today,
			),
		);
		$this->assertSame( array( 'title', 'locale', 'translation_group' ), $builder->check( 'tasks', array( 'title', 'locale', 'translation_group' ), $admin ) );
		$this->assertSame( array( 'Title', 'Locale', 'Translation group' ), $builder->columns_for( $params ) );
		$rows = $builder->rows( $params, null, 100, $admin )['rows'];
		$this->assertContains( array( 'Artículo traducido', 'es_ES', $group ), $rows );

		$read = $this->call( 'GET', "/tasks/{$task}" )->get_data();
		$this->assertSame( 'es_ES', $read['locale'] );
		$this->assertSame( $group, $read['translation_group'] );

		$cli = TasksCommand::row( $repo->get( $task ) ?? $this->fail( 'task' ) );
		$this->assertSame( 'es_ES', $cli['locale'] );
		$this->assertSame( $group, $cli['translation_group'] );
		$this->assertContains( 'locale', TasksCommand::GET_FIELDS );
		$this->assertContains( 'translation_group', TasksCommand::GET_FIELDS );
		$this->assertSame( array( 'id', 'locale', 'translation_group' ), TasksCommand::fields( array( 'fields' => 'id,locale,translation_group,nope' ) ) );
	}
}
