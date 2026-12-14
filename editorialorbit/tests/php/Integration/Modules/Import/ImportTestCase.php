<?php
/**
 * Shared set-up for the bundle loader's integration tests (M2-T09…T16).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Import\IdMap;
use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Import\ImportRunRepository;
use EditorialOrbit\Modules\Import\ImportService;
use EditorialOrbit\Modules\Import\ImportServiceProvider;
use EditorialOrbit\Modules\Import\ImportStorage;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\CampaignsServiceProvider;
use EditorialOrbit\Modules\Plan\Comments\CommentRepository;
use EditorialOrbit\Modules\Plan\Comments\CommentsServiceProvider;
use EditorialOrbit\Modules\Plan\Links\TaskLinkRepository;
use EditorialOrbit\Modules\Plan\TaskExtrasServiceProvider;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\EditorServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;

/**
 * Boots every provider the loader reads from the container, gives each test a fresh import
 * folder, and offers helpers to import a fixture bundle (`tests/fixtures/import/`, copied from
 * `importer/tests/fixtures/bundles/`, R418).
 */
abstract class ImportTestCase extends WorkflowsTestCase {

	/**
	 * Admin the imports run as.
	 *
	 * @var int
	 */
	protected int $admin = 0;

	/**
	 * Per-test import folder.
	 *
	 * @var string
	 */
	protected string $base = '';

	public function set_up(): void {
		parent::set_up();

		$container = $this->container();
		$providers = array(
			array( FieldService::class, new FieldsExtension() ),
			array( CampaignRepository::class, new CampaignsServiceProvider() ),
			array( TaskLinkRepository::class, new TaskExtrasServiceProvider() ),
			array( CommentRepository::class, new CommentsServiceProvider() ),
			array( ContentRepository::class, new EditorServiceProvider() ),
			array( BriefRepository::class, new BriefsServiceProvider() ),
		);
		foreach ( $providers as $row ) {
			if ( ! $container->has( $row[0] ) ) {
				Plugin::instance()->add_provider( $row[1] );
			}
		}

		// Label taxonomies registered by an earlier test outlive its rolled-back rows.
		foreach ( get_taxonomies() as $taxonomy ) {
			if ( str_starts_with( (string) $taxonomy, 'eorb_lbl_' ) ) {
				unregister_taxonomy( (string) $taxonomy );
			}
		}

		$provider = new ImportServiceProvider();
		$provider->register( $container );
		$this->base = get_temp_dir() . 'eorb-import-tests-' . wp_generate_password( 8, false );
		$container->singleton( ImportStorage::class, fn(): ImportStorage => new ImportStorage( $this->base ) );
		$provider->register_folders();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global: routes again with the services above.
		rest_get_server();

		$this->admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'ana@lumen.test',
			)
		);
		wp_set_current_user( $this->admin );
		$this->container()->get( IdMap::class )->forget();
	}

	public function tear_down(): void {
		if ( '' !== $this->base && is_dir( $this->base ) ) {
			( new ImportStorage( $this->base ) )->delete( $this->base );
		}
		parent::tear_down();
	}

	protected function container(): Container {
		return Plugin::instance()->container();
	}

	protected function imports(): ImportService {
		return $this->container()->get( ImportService::class );
	}

	protected function runs(): ImportRunRepository {
		return $this->container()->get( ImportRunRepository::class );
	}

	/**
	 * A fixture bundle path.
	 *
	 * @param string $name File name.
	 */
	protected static function fixture( string $name ): string {
		return dirname( __DIR__, 4 ) . '/fixtures/import/' . $name;
	}

	/**
	 * Import a bundle synchronously, as WP-CLI does.
	 *
	 * @param string               $zip     Bundle path.
	 * @param array<string, mixed> $options Options.
	 */
	protected function import( string $zip, array $options = array() ): ImportRun {
		$this->container()->get( IdMap::class )->forget();
		$made = $this->imports()->create_cli( $zip, $this->admin, $options );
		$run  = $this->imports()->runner()->prepare( $made['run'] );
		if ( ! $run->is_finished() ) {
			$run = $this->imports()->runner()->advance( $run );
		}
		$this->container()->get( IdMap::class )->forget();

		return $run;
	}

	/**
	 * The decoded `report.json` of a run.
	 *
	 * @param ImportRun $run Run.
	 * @return array<string, mixed>
	 */
	protected function report( ImportRun $run ): array {
		$this->assertNotNull( $run->report_path, 'The run has a report.' );
		$data = json_decode( (string) file_get_contents( (string) $run->report_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test read.
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * Row counts of the tables an import writes, plus posts, terms and attachments.
	 *
	 * @return array<string, int>
	 */
	protected function counts(): array {
		global $wpdb;

		$out = array();
		foreach ( array( 'tasks', 'campaigns', 'workflows', 'steps', 'workflow_runs', 'step_runs', 'briefs', 'comments', 'contents', 'content_versions', 'label_types', 'fields', 'teams', 'team_members', 'import_map', 'task_links', 'watchers', 'field_values', 'object_terms', 'attachments' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
			$out[ $table ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_' . $table ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$out['activity_import'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source = %s', $wpdb->prefix . 'eorb_activity', 'import' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$out['posts'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$out['terms'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms}" );

		return $out;
	}

	/**
	 * The local ID of a source record.
	 *
	 * @param string $entity    Map entity.
	 * @param string $source_id Source ID.
	 */
	protected function local( string $entity, string $source_id ): ?int {
		$map = $this->container()->get( IdMap::class );
		$map->forget();

		return $map->local_id( 'optimizely_cmp', $entity, $source_id );
	}

	/**
	 * Build a bundle zip from a folder (for broken variants made in a test).
	 *
	 * @param string $dir  Folder with manifest.json etc.
	 * @param string $zip  Target zip.
	 */
	protected static function zip_dir( string $dir, string $zip ): void {
		$archive = new \ZipArchive();
		$archive->open( $zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( $file instanceof \SplFileInfo && $file->isFile() ) {
				$archive->addFile( $file->getPathname(), ltrim( substr( $file->getPathname(), strlen( $dir ) ), '/' ) );
			}
		}
		$archive->close();
	}

	/**
	 * Unzip a fixture into a temp folder.
	 *
	 * @param string $name Fixture.
	 */
	protected function unzip_fixture( string $name ): string {
		$dir     = $this->base . '-src-' . wp_generate_password( 6, false );
		$archive = new \ZipArchive();
		$archive->open( self::fixture( $name ) );
		$archive->extractTo( $dir );
		$archive->close();

		return $dir;
	}

	/**
	 * Rewrite one JSON file of an unpacked bundle and fix its manifest entry.
	 *
	 * @param string   $dir    Folder.
	 * @param string   $file   File, e.g. tasks.json.
	 * @param callable $change `fn(array $data): array`.
	 */
	protected static function rewrite( string $dir, string $file, callable $change ): void {
		$data = json_decode( (string) file_get_contents( $dir . '/' . $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$json = (string) wp_json_encode( $change( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		// Empty objects come back from json_decode( …, true ) as lists: put them back.
		$json = (string) preg_replace( '/"(labels|fields|sections|settings|required_fields)":\[\]/', '"$1":{}', $json );
		file_put_contents( $dir . '/' . $file, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		$manifest = json_decode( (string) file_get_contents( $dir . '/manifest.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		foreach ( $manifest['files'] as $index => $entry ) {
			if ( $entry['path'] === $file ) {
				$manifest['files'][ $index ]['sha256'] = hash( 'sha256', $json );
				$manifest['files'][ $index ]['bytes']  = strlen( $json );
			}
		}
		file_put_contents( $dir . '/manifest.json', (string) wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
	}
}
