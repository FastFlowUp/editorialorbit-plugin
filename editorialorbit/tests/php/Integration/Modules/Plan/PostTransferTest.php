<?php
/**
 * Import and export of posts (M9-T05).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\Jobs\ExportCsvJob;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Modules\Plan\Transfer\PostColumns;
use EditorialOrbit\Modules\Plan\Transfer\PostImportService;
use EditorialOrbit\Modules\Plan\Transfer\PostsExport;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;
use WP_Post;

/**
 * EO-PLAN-042.
 */
final class PostTransferTest extends WorkflowsTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		$container = Plugin::instance()->container();
		if ( ! $container->has( FieldService::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		$container->get( FieldRepository::class )->forget();
		if ( null === $container->get( ExportService::class )->type( PostsExport::TYPE ) ) {
			$container->get( ExportService::class )->register_type( PostsExport::TYPE, $container->get( PostsExport::class ) );
		}

		$this->admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'maya',
			)
		);
		wp_set_current_user( $this->admin );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Run an export to the end and read its file.
	 *
	 * @param array<string, mixed> $params Request.
	 */
	private function export( array $params ): string {
		$response = $this->call( 'POST', '/posts/export', $params );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$id     = (int) $response->get_data()['export_id'];
		$job    = Plugin::instance()->container()->get( ExportCsvJob::class );
		$status = '';
		for ( $i = 0; $i < 10 && 'done' !== $status; $i++ ) {
			$status = $job->run( array( 'export_id' => $id ) );
		}
		$exports = Plugin::instance()->container()->get( ExportService::class );
		$row     = $exports->find( $id );
		$this->assertNotNull( $row );
		$this->assertSame( 'done', $row['status'] );

		return (string) file_get_contents( (string) $exports->path( (string) $row['file_path'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the test file.
	}

	/**
	 * CSV text as rows.
	 *
	 * @param string $csv CSV.
	 * @return list<list<string>>
	 */
	private static function rows( string $csv ): array {
		$handle = fopen( 'php://memory', 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test.
		fwrite( $handle, (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- test.
		rewind( $handle );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- test.
			$rows[] = array_map( 'strval', $row );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test.

		return $rows;
	}

	/**
	 * Upload CSV text; returns the import.
	 *
	 * @param string $csv CSV.
	 * @return array<string, mixed>
	 */
	private function upload( string $csv ): array {
		$response = $this->call(
			'POST',
			'/posts/import',
			array(
				'csv'      => $csv,
				'filename' => 'posts.csv',
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (array) $response->get_data();
	}

	/**
	 * Dry run, then the import, run to the end.
	 *
	 * @param array<string, mixed> $import  Uploaded import.
	 * @param array<string, mixed> $options Options.
	 * @param string[]|null        $mapping Mapping (default: the suggestion).
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} Dry run, final state.
	 */
	private function import( array $import, array $options, ?array $mapping = null ): array {
		$dry = (array) $this->call(
			'POST',
			'/posts/import/' . $import['id'] . '/preview',
			array(
				'mapping' => $mapping ?? $import['mapping'],
				'options' => $options,
			)
		)->get_data();
		$this->assertSame( 'checked', $dry['status'] ?? null, (string) wp_json_encode( $dry ) );

		$start = $this->call( 'POST', '/posts/import/' . $import['id'] . '/start' );
		$this->assertSame( 202, $start->get_status() );

		$service = Plugin::instance()->container()->get( PostImportService::class );
		for ( $i = 0; $i < 20; $i++ ) {
			$service->run_job( array( 'import_id' => $import['id'] ) );
			$state = $service->get( (string) $import['id'] );
			if ( 'done' === $state['status'] || 'failed' === $state['status'] ) {
				break;
			}
		}

		return array( $dry, $service->get( (string) $import['id'] ) );
	}

	/**
	 * A post by title (drafts have no slug yet).
	 *
	 * @param string $title     Title.
	 * @param string $post_type Post type.
	 */
	private static function post_by_title( string $title, string $post_type = 'post' ): ?WP_Post {
		$posts = get_posts(
			array(
				'title'       => $title,
				'post_type'   => $post_type,
				'post_status' => 'any',
			)
		);

		return $posts[0] ?? null;
	}

	/**
	 * Posts publish without an approval step in the export tests.
	 */
	private static function ungate(): void {
		add_filter( 'eorb_gated_post_types', '__return_empty_array' );
	}

	public function tear_down(): void {
		remove_filter( 'eorb_gated_post_types', '__return_empty_array' );
		parent::tear_down();
	}

	/**
	 * A post by slug.
	 *
	 * @param string $slug      Slug.
	 * @param string $post_type Post type.
	 */
	private static function post_by_slug( string $slug, string $post_type = 'post' ): ?WP_Post {
		$posts = get_posts(
			array(
				'name'        => $slug,
				'post_type'   => $post_type,
				'post_status' => 'any',
			)
		);

		return $posts[0] ?? null;
	}

	/**
	 * CSV export with the column picker and filters.
	 *
	 * @covers TC-PLAN-042a
	 */
	public function test_csv_export_with_columns_and_filters(): void {
		self::ungate();
		$news = self::factory()->category->create( array( 'name' => 'News' ) );
		$in   = self::factory()->post->create(
			array(
				'post_title'    => '=Lumen 3.0 launch',
				'post_status'   => 'publish',
				'post_date'     => '2026-11-10 09:00:00',
				'post_category' => array( $news ),
				'post_name'     => 'lumen-launch',
			)
		);
		self::factory()->post->create(
			array(
				'post_title'  => 'Older',
				'post_status' => 'publish',
				'post_date'   => '2025-01-10 09:00:00',
			)
		);
		self::factory()->post->create(
			array(
				'post_title' => 'A page',
				'post_type'  => 'page',
			)
		);
		wp_set_post_tags( $in, array( 'launch', 'pricing' ) );

		$options = (array) $this->call(
			'GET',
			'/posts/transfer',
			array(
				'post_type' => 'post',
				'from'      => '2026-01-01',
				'to'        => '2026-11-30',
			)
		)->get_data();
		$this->assertSame( 1, $options['count'] );
		$this->assertContains( 'categories', array_column( $options['columns'], 'key' ) );

		$csv  = $this->export(
			array(
				'format'    => 'csv',
				'columns'   => array( 'id', 'title', 'slug', 'categories', 'tags', 'status', 'published_at', 'author', 'nope' ),
				'post_type' => array( 'post' ),
				'status'    => array( 'publish' ),
				'from'      => '2026-01-01',
				'to'        => '2026-12-31',
				'category'  => $news,
			)
		);
		$rows = self::rows( $csv );

		$this->assertSame( array( 'ID', 'Title', 'Slug', 'Categories', 'Tags', 'Status', 'Published', 'Author' ), $rows[0] );
		$this->assertCount( 2, $rows );
		$this->assertSame( (string) $in, $rows[1][0] );
		$this->assertSame( "'=Lumen 3.0 launch", $rows[1][1], 'Formulas are escaped.' );
		$this->assertSame( 'News', $rows[1][3] );
		$this->assertSame( 'launch | pricing', $rows[1][4] );
		$this->assertSame( 'publish', $rows[1][5] );
		$this->assertStringStartsWith( '2026-11-10T09:00:00', $rows[1][6] );

		$response = $this->call( 'POST', '/posts/export', array( 'format' => 'pdf' ) );
		$this->assertSame( 400, $response->get_status() );
		$response = $this->call(
			'POST',
			'/posts/export',
			array(
				'format' => 'csv',
				'from'   => '2040-01-01',
			)
		);
		$this->assertSame( 'eorb_nothing_to_export', $response->get_data()['code'] );
	}

	/**
	 * WXR export the WordPress Importer reads: items, terms, featured image, custom fields.
	 *
	 * @covers TC-PLAN-042b
	 */
	public function test_wxr_export(): void {
		self::ungate();
		// Keep `]]>` as typed: on multisite only super admins skip kses, which would escape it.
		kses_remove_filters();
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Pricing explained',
				'post_content' => '<p>Text with ]]> inside</p>',
				'post_status'  => 'publish',
			)
		);
		kses_init();
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post );
		set_post_thumbnail( $post, $image );
		wp_set_post_tags( $post, array( 'pricing' ) );

		$xml = $this->export( array( 'format' => 'wxr' ) );
		libxml_use_internal_errors( true );
		$doc = simplexml_load_string( $xml );

		$this->assertNotFalse( $doc, implode( "\n", array_map( static fn( $e ) => $e->message, libxml_get_errors() ) ) );
		$wp    = $doc->channel->children( 'wp', true );
		$items = $doc->channel->item;
		$this->assertSame( '1.2', (string) $wp->wxr_version );

		$found = null;
		$types = array();
		foreach ( $items as $item ) {
			$types[] = (string) $item->children( 'wp', true )->post_type;
			if ( (string) $item->children( 'wp', true )->post_id === (string) $post ) {
				$found = $item;
			}
		}
		$this->assertContains( 'attachment', $types );
		$this->assertNotNull( $found );
		$this->assertSame( '<p>Text with ]]> inside</p>', (string) $found->children( 'content', true )->encoded );
		$this->assertSame( 'publish', (string) $found->children( 'wp', true )->status );
		$this->assertContains( 'pricing', array_map( 'strval', iterator_to_array( $found->category, false ) ) );
		$meta = array();
		foreach ( $found->children( 'wp', true )->postmeta as $row ) {
			$meta[ (string) $row->meta_key ] = (string) $row->meta_value;
		}
		$this->assertSame( (string) $image, $meta['_thumbnail_id'] );

		$exports = Plugin::instance()->container()->get( ExportService::class );
		$this->assertStringEndsWith( '.xml', (string) $exports->find( (int) $this->last_export() )['file_path'] );
		$file = $this->call( 'GET', '/exports/' . $this->last_export() . '/file' );
		$this->assertStringStartsWith( 'application/xml', $file->get_headers()['Content-Type'] );
	}

	/**
	 * The newest export ID.
	 */
	private function last_export(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $wpdb->prefix . 'eorb_exports' ) );
	}

	/**
	 * Upload suggests a mapping; the dry run counts and changes nothing.
	 *
	 * @covers TC-PLAN-042c
	 */
	public function test_upload_mapping_and_dry_run(): void {
		self::factory()->post->create(
			array(
				'post_title' => 'Existing',
				'post_name'  => 'existing-post',
			)
		);
		$import = $this->upload( "Title;Slug;Body;Category\nExisting;existing-post;Hello;News\nNew one;new-one;Hi;News\n;;;\n;no-title;;\n" );

		$this->assertSame( array( 'Title', 'Slug', 'Body', 'Category' ), $import['columns'] );
		$this->assertSame( array( 'title', 'slug', 'content', 'categories' ), $import['mapping'] );
		$this->assertSame( 3, $import['rows'] );

		$dry = (array) $this->call(
			'POST',
			'/posts/import/' . $import['id'] . '/preview',
			array(
				'mapping' => $import['mapping'],
				'options' => array( 'match_by' => 'slug' ),
			)
		)->get_data();

		$this->assertSame( 'checked', $dry['status'] );
		$this->assertSame( 1, $dry['counts']['updated'] );
		$this->assertSame( 1, $dry['counts']['created'] );
		$this->assertSame( 1, $dry['counts']['failed'] );
		$this->assertSame( 'Add a title to create a post.', $dry['issues'][ count( $dry['issues'] ) - 1 ]['message'] );
		$this->assertNull( self::post_by_title( 'New one' ), 'A dry run writes nothing.' );
		$this->assertNotNull( $dry['report_url'] );

		$bad = $this->call(
			'POST',
			'/posts/import/' . $import['id'] . '/preview',
			array( 'mapping' => array( 'title', 'title', '', '' ) )
		);
		$this->assertSame( 400, $bad->get_status() );
		$bad = $this->call(
			'POST',
			'/posts/import/' . $import['id'] . '/preview',
			array(
				'mapping' => array( 'title', '', '', '' ),
				'options' => array( 'match_by' => 'slug' ),
			)
		);
		$this->assertSame( 400, $bad->get_status() );

		$this->assertSame( 409, $this->call( 'POST', '/posts/import/' . $this->upload( "Title\nA\n" )['id'] . '/start' )->get_status(), 'A file is checked before it is imported.' );
	}

	/**
	 * Matching updates by slug and external key, the rest are created as drafts; terms are
	 * created only when allowed; activity is logged; the report is downloadable.
	 *
	 * @covers TC-PLAN-042d
	 * @covers TC-PLAN-042g
	 */
	public function test_import_creates_and_updates(): void {
		$existing = self::factory()->post->create(
			array(
				'post_title'  => 'Old title',
				'post_name'   => 'pricing-guide',
				'post_status' => 'draft',
			)
		);
		$keyed    = self::factory()->post->create( array( 'post_title' => 'Keyed' ) );
		update_post_meta( $keyed, '_eorb_external_key', 'CMS-7' );
		self::factory()->category->create( array( 'name' => 'Guides' ) );

		$csv            = "Title,Slug,Content,Categories,Tags,Published,Author,External key\n"
			. "Pricing guide,pricing-guide,New body,Guides | Brand new,launch,2026-11-10 09:30,maya,\n"
			. "Fresh post,fresh-post,Body,Guides,,2026-11-12T10:00:00+00:00,nobody,CMS-9\n";
		$import         = $this->upload( $csv );
		[ $dry, $done ] = $this->import( $import, array( 'match_by' => 'slug' ) );

		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done ) );
		$this->assertSame( 1, $done['counts']['updated'] );
		$this->assertSame( 1, $done['counts']['created'] );
		$this->assertSame( 2, $done['counts']['warnings'] );

		$updated = get_post( $existing );
		$this->assertSame( 'Pricing guide', $updated->post_title );
		$this->assertSame( 'New body', $updated->post_content );
		$this->assertSame( 'draft', $updated->post_status );
		$this->assertSame( array( 'Guides' ), wp_get_post_categories( $existing, array( 'fields' => 'names' ) ) );
		$this->assertEmpty( term_exists( 'Brand new', 'category' ), 'Terms aren\'t created unless allowed.' );
		$this->assertSame( '2026-11-10 09:30:00', $updated->post_date );
		$this->assertSame( $this->admin, (int) $updated->post_author );

		$fresh = self::post_by_slug( 'fresh-post' );
		$this->assertNotNull( $fresh );
		$this->assertSame( 'draft', $fresh->post_status );
		$this->assertSame( 'CMS-9', get_post_meta( $fresh->ID, '_eorb_external_key', true ) );
		$this->assertSame( $this->admin, (int) $fresh->post_author, 'An unknown author falls back to the person importing.' );
		$this->assertNotNull( $this->repository()->find_by_post( $fresh->ID ), 'A gated post gets its task.' );

		$messages = array_column( $done['issues'], 'message' );
		$this->assertContains( '"Brand new" doesn\'t exist yet, and creating terms is off, so it was left out.', $messages );

		// Again with terms allowed, matching on the external key.
		$import     = $this->upload( "External key,Title,Categories\nCMS-7,Keyed again,Brand new\n" );
		[ , $done ] = $this->import(
			$import,
			array(
				'match_by'     => 'external_key',
				'create_terms' => true,
			)
		);
		$this->assertSame( 1, $done['counts']['updated'] );
		$this->assertSame( 'Keyed again', get_post( $keyed )->post_title );
		$this->assertNotEmpty( term_exists( 'Brand new', 'category' ) );

		// Activity log and report.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE action LIKE %s', $wpdb->prefix . 'eorb_activity', 'post%import%' ) );
		$this->assertContains( 'post.imported', $actions );
		$this->assertContains( 'post_import.started', $actions );
		$this->assertContains( 'post_import.finished', $actions );

		$report = $this->call( 'GET', '/posts/import/' . $import['id'] . '/report' );
		$this->assertSame( 200, $report->get_status() );
		$this->assertStringContainsString( 'posts-report.csv', $report->get_headers()['Content-Disposition'] );
		unset( $dry );
	}

	/**
	 * "Keep the file's status": a gated type never publishes without approval, an existing
	 * post's change goes through the workflow, an ungated type publishes with the right.
	 *
	 * @covers TC-PLAN-042e
	 */
	public function test_status_follows_the_approval_rules(): void {
		$approved = $this->make_task( array( 'title' => 'Approved one' ) );
		$this->approve( $approved );
		$approved_post = (int) $this->task( $approved )->post_id;
		$waiting       = $this->make_task( array( 'title' => 'Waiting one' ) );
		$waiting_post  = (int) $this->task( $waiting )->post_id;

		$csv        = "ID,Title,Status,Post type\n"
			. ",New gated,publish,post\n"
			. "{$approved_post},,publish,post\n"
			. "{$waiting_post},,publish,post\n"
			. ",A page,publish,page\n";
		$import     = $this->upload( $csv );
		[ , $done ] = $this->import(
			$import,
			array(
				'match_by'    => 'id',
				'status_mode' => 'keep',
			)
		);

		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done ) );
		$new = self::post_by_title( 'New gated' );
		$this->assertNotNull( $new );
		$this->assertSame( 'draft', $new->post_status );
		$this->assertSame( 'publish', get_post_status( $approved_post ) );
		$this->assertSame( 'draft', get_post_status( $waiting_post ) );
		$this->assertSame( 'publish', self::post_by_title( 'A page', 'page' )?->post_status );

		$messages = array_column( $done['issues'], 'message' );
		$this->assertContains( 'Needs approval: new posts of this type are imported as drafts until they are approved.', $messages );
		$this->assertContains( 'Needs approval before publishing. The status was left as it is.', $messages );
	}

	/**
	 * Custom fields through the fields service; an image from a private address is refused
	 * under the link rules and the post is still saved; a Library URL is reused.
	 *
	 * @covers TC-PLAN-042f
	 * @covers TC-PLAN-042h
	 */
	public function test_fields_and_images(): void {
		Plugin::instance()->container()->get( FieldService::class )->create(
			array(
				'key'     => 'markets',
				'label'   => 'Markets',
				'type'    => 'multi_select',
				'choices' => array( 'UK', 'DE', 'FR' ),
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		Plugin::instance()->container()->get( FieldRepository::class )->forget();
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$url   = (string) wp_get_attachment_url( $image );

		$csv    = "Title,Markets,Featured image URL\n"
			. "With fields,UK | DE,{$url}\n"
			. "Private image,FR,http://127.0.0.1/secret.jpg\n"
			. "Bad field,XX,\n";
		$import = $this->upload( $csv );
		$this->assertSame( array( 'title', 'field:markets', 'featured_image_url' ), $import['mapping'] );
		[ , $done ] = $this->import( $import, array() );

		$this->assertSame( 3, $done['counts']['created'], (string) wp_json_encode( $done ) );
		$with = self::post_by_title( 'With fields' );
		$this->assertNotNull( $with );
		$task   = $this->repository()->find_by_post( $with->ID );
		$values = Plugin::instance()->container()->get( FieldValues::class );
		$values->forget();
		$this->assertNotNull( $task );
		$this->assertSame( array( 'UK', 'DE' ), $values->values_for( 'task', $task->id, 'post', $with->ID )['markets'] );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $with->ID ) );

		$private = self::post_by_title( 'Private image' );
		$this->assertNotNull( $private );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $private->ID ) );
		$columns = array_column( $done['issues'], 'column' );
		$this->assertContains( 'featured_image_url', $columns );
		$this->assertContains( 'field:markets', $columns );
	}

	/**
	 * Export to CSV, import the same file matching on ID: every post is updated, none created,
	 * and the values come back unchanged.
	 *
	 * @covers TC-PLAN-042i
	 */
	public function test_csv_round_trip(): void {
		$tag = self::factory()->tag->create( array( 'name' => 'launch' ) );
		$ids = array();
		foreach ( array( 'First', 'Second' ) as $title ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_title'   => $title,
					'post_content' => "Line one\nLine \"two\", with a comma",
					'post_excerpt' => '-starts with a dash',
					'post_status'  => 'draft',
					'tags_input'   => array( $tag ),
				)
			);
		}
		$before = array_map( static fn( int $id ): array => (array) get_post( $id ), $ids );

		$csv        = $this->export(
			array(
				'format'  => 'csv',
				'columns' => array( 'id', 'title', 'content', 'excerpt', 'slug', 'tags', 'status' ),
			)
		);
		$import     = $this->upload( $csv );
		[ , $done ] = $this->import( $import, array( 'match_by' => 'id' ) );

		$this->assertSame( 0, $done['counts']['created'], (string) wp_json_encode( $done ) );
		$this->assertGreaterThanOrEqual( 2, $done['counts']['updated'] );
		foreach ( $ids as $i => $id ) {
			$after = get_post( $id );
			$this->assertSame( $before[ $i ]['post_title'], $after->post_title );
			$this->assertSame( $before[ $i ]['post_content'], $after->post_content );
			$this->assertSame( $before[ $i ]['post_excerpt'], $after->post_excerpt );
			$this->assertSame( $before[ $i ]['post_name'], $after->post_name );
			$this->assertSame( array( 'launch' ), wp_get_post_tags( $id, array( 'fields' => 'names' ) ) );
		}
	}

	/**
	 * Settings managers only; an import is only seen by the person who uploaded it.
	 *
	 * @covers TC-PLAN-042j
	 */
	public function test_permissions(): void {
		$import = $this->upload( "Title\nOne\n" );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/posts/transfer' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/posts/export', array( 'format' => 'csv' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 404, $this->call( 'GET', '/posts/import/' . $import['id'] )->get_status() );
		$this->assertSame( array(), $this->call( 'GET', '/posts/import' )->get_data() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/posts/import' )->get_status() );
	}

	/**
	 * A CMS export, as a publisher brings it (QA round, R926): a line break in a title cell, tags
	 * separated by commas, authors by their display name.
	 *
	 * @covers TC-PLAN-042l
	 */
	public function test_cms_export_titles_tags_and_author_names(): void {
		$writer = self::factory()->user->create(
			array(
				'role'         => 'author',
				'user_login'   => 'wchen',
				'display_name' => 'Wen Chen',
			)
		);
		foreach ( array( 'twin1', 'twin2' ) as $login ) {
			self::factory()->user->create(
				array(
					'role'         => 'author',
					'user_login'   => $login,
					'display_name' => 'Sam Lee',
				)
			);
		}

		$csv            = "Title,Slug,Content,Categories,Tags,Author\n"
			. "\"Quotes, commas and new\nlines\",cms-one,Body,,\"guides, spring\",wen chen\n"
			. "Second,cms-two,Body,,launch | spring,Sam Lee\n";
		$import         = $this->upload( $csv );
		[ $dry, $done ] = $this->import( $import, array( 'create_terms' => true ) );
		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done ) );

		$one = self::post_by_slug( 'cms-one' );
		$this->assertNotNull( $one );
		$this->assertSame( 'Quotes, commas and new lines', $one->post_title, 'A title is one line.' );
		$this->assertEqualsCanonicalizing( array( 'guides', 'spring' ), wp_get_post_tags( $one->ID, array( 'fields' => 'names' ) ), 'Commas separate tags, as in WordPress.' );
		$this->assertSame( $writer, (int) $one->post_author, 'Matched by display name.' );

		$two = self::post_by_slug( 'cms-two' );
		$this->assertNotNull( $two );
		$this->assertEqualsCanonicalizing( array( 'launch', 'spring' ), wp_get_post_tags( $two->ID, array( 'fields' => 'names' ) ) );
		$this->assertSame( $this->admin, (int) $two->post_author, 'Two people share the name: no guess.' );
		$this->assertContains( 'No one here with this user name, email or name can write posts of this type, so the author was left as it is (you, for a new post).', array_column( $dry['issues'], 'message' ) );
	}

	/**
	 * A post written in EditorialOrbit, its exported row imported back unchanged: no warning;
	 * a changed title is kept and said (QA round, R926).
	 *
	 * @covers TC-PLAN-042l
	 */
	public function test_an_unchanged_managed_row_imports_quietly(): void {
		$id = self::factory()->post->create(
			array(
				'post_title'   => 'Managed story',
				'post_content' => 'Body',
				'post_status'  => 'draft',
			)
		);
		update_post_meta( $id, '_eorb_managed', '1' );

		$import         = $this->upload( "ID,Title,Content\n{$id},Managed story,Body\n" );
		[ $dry, $done ] = $this->import( $import, array( 'match_by' => 'id' ) );
		$this->assertSame( 1, $done['counts']['updated'], (string) wp_json_encode( $done ) );
		$this->assertSame( array(), $done['issues'], 'Nothing to say about the same text.' );

		$import     = $this->upload( "ID,Title,Content\n{$id},Another title,Body\n" );
		[ , $done ] = $this->import( $import, array( 'match_by' => 'id' ) );
		$this->assertSame( 'Managed story', get_post( $id )->post_title );
		$this->assertContains( 'This post is written in EditorialOrbit, so its title, content and excerpt were kept. Change them on the task\'s Write tab.', array_column( $done['issues'], 'message' ) );
		unset( $dry );
	}

	/**
	 * A number kept on the post as "12.50" (an adopted legacy custom field) is exported as
	 * "12.50", not 12.5, in CSV and WordPress XML (QA round, R926).
	 *
	 * @covers TC-PLAN-042l
	 */
	public function test_a_number_field_is_exported_as_stored(): void {
		Plugin::instance()->container()->get( FieldService::class )->create(
			array(
				'key'     => 'legacy_price',
				'label'   => 'Legacy price',
				'type'    => 'number',
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		Plugin::instance()->container()->get( FieldRepository::class )->forget();
		Plugin::instance()->container()->get( FieldValues::class )->forget();

		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;
		update_post_meta( $post_id, 'legacy_price', '12.50' );

		$columns = Plugin::instance()->container()->get( PostColumns::class );
		$values  = $columns->values( get_post( $post_id ), array( 'field:legacy_price' ) );
		$this->assertSame( '12.50', $values['field:legacy_price'] );
	}
}
