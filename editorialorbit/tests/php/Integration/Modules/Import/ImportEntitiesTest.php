<?php
/**
 * What each importer writes (M2-T11, M2-T12, M2-T13; EO-IMP-004, 007, 009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Import\Importers\TasksImporter;
use EditorialOrbit\Modules\Import\Importers\WorkflowsImporter;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use WP_Post;

/**
 * Imports `valid.zip` once per test and checks the rows.
 */
final class ImportEntitiesTest extends ImportTestCase {

	/**
	 * The finished run.
	 *
	 * @var ImportRun
	 */
	private ImportRun $run;

	public function set_up(): void {
		parent::set_up();
		// Ben and Eva have WordPress accounts; the others don't.
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'ben@lumen.test',
			)
		);
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'eva@lumen.test',
			)
		);
		reset_phpmailer_instance();
		$this->run = $this->import( self::fixture( 'valid.zip' ) );
		$this->assertSame( ImportRun::DONE, $this->run->status, (string) $this->run->error );
	}

	/**
	 * Workflows become templates with teams.
	 *
	 * @covers TC-IMP-009
	 * @covers TC-IMP-002i
	 */
	public function test_workflows_become_templates_with_teams(): void {
		$workflows = $this->container()->get( WorkflowRepository::class );
		$workflow  = $workflows->find( (int) $this->local( 'workflows', 'wf-blog' ) );
		$this->assertNotNull( $workflow );
		$this->assertSame( 'Blog post', $workflow->name );
		$this->assertTrue( $workflow->is_default );

		$steps = $workflows->steps( (int) $workflow->current_version_id );
		$this->assertSame( array( 'Draft', 'Review › Edit', 'Review › Legal approval' ), array_map( static fn( $step ) => $step->name, $steps ) );
		$this->assertFalse( $steps[0]->is_approval );
		$this->assertTrue( $steps[2]->is_approval );
		$this->assertTrue( $steps[2]->require_skip_comment );
		$this->assertTrue( $steps[2]->assignee_locked );

		$teams = $this->container()->get( TeamRepository::class );
		$legal = (int) $this->local( 'teams', 'team-legal' );
		$emea  = (int) $this->local( 'teams', 'team-emea' );
		$this->assertSame( 'Legal', $teams->find( $legal )?->name );
		$this->assertSame(
			array(
				array(
					'type'  => 'team',
					'value' => $legal,
				),
			),
			$steps[2]->assignees
		);
		$this->assertCount( 1, $teams->member_ids( $legal ), 'Eva is matched by email.' );
		$this->assertCount( 1, $teams->member_ids( $emea ), 'Only Ben of the three EMEA editors has an account.' );
		$this->assertSame( WorkflowsImporter::step_key( 'ss-blog-draft' ), $steps[0]->step_key );

		$report = $this->report( $this->run );
		$this->assertNotEmpty( array_filter( $report['notices'], static fn( string $notice ): bool => str_contains( $notice, 'EMEA editors' ) ) );
	}

	/**
	 * Reimport adds no teams or members.
	 *
	 * @covers TC-IMP-002j
	 */
	public function test_reimport_adds_no_teams_or_members(): void {
		$before = $this->counts();
		$this->import( self::fixture( 'valid.zip' ) );
		$after = $this->counts();
		$this->assertSame( $before['teams'], $after['teams'] );
		$this->assertSame( $before['team_members'], $after['team_members'] );
	}

	/**
	 * In flight task starts at its current step.
	 *
	 * @covers TC-IMP-009b
	 * @covers TC-IMP-009e
	 */
	public function test_in_flight_task_starts_at_its_current_step(): void {
		$task_id = (int) $this->local( 'tasks', 't12' );
		$states  = $this->step_states( $task_id );
		$this->assertSame(
			array(
				WorkflowsImporter::step_key( 'ss-long-brief' )   => 'completed#1',
				WorkflowsImporter::step_key( 'ss-long-write' )   => 'skipped#1',
				WorkflowsImporter::step_key( 'ss-long-legal' )   => 'in_progress#1',
				WorkflowsImporter::step_key( 'ss-long-publish' ) => 'not_started#1',
			),
			$states
		);

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT action, actor_id, actor_label, source, source_event_id, created_at FROM %i WHERE task_id = %d AND source_event_id IS NOT NULL ORDER BY created_at, id', $wpdb->prefix . 'eorb_activity', $task_id ), ARRAY_A );
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'import', $row['source'] );
			$this->assertStringStartsWith( 'optimizely_cmp:', $row['source_event_id'] );
		}
		$this->assertContains( 'step.skipped', array_column( $rows, 'action' ) );
		$labels = array_filter( array_column( $rows, 'actor_label' ) );
		foreach ( $labels as $label ) {
			$this->assertStringStartsWith( 'Imported user: ', $label );
		}
		$this->assertFalse( get_user_by( 'email', 'grace@lumen.test' ), 'No WordPress user is created.' );
	}

	/**
	 * Published task is published with its date and imported gate.
	 *
	 * @covers TC-IMP-009d
	 */
	public function test_published_task_is_published_with_its_date_and_imported_gate(): void {
		$task = $this->task( (int) $this->local( 'tasks', 't01' ) );
		$this->assertSame( 'published', $task->status );
		$post = get_post( (int) $task->post_id );
		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( '2026-03-04 09:30:00', $post->post_date_gmt );

		$run = $this->run_of( $task->id ) ?? $this->container()->get( \EditorialOrbit\Modules\Workflows\Runs\RunRepository::class )->find( (int) $task->current_run_id );
		$this->assertNotNull( $run );
		$this->assertSame( Run::GATE_PASSED_IMPORTED, $run->gate_state );

		$passed = $this->gate_entries( 'gate.passed_imported' );
		$this->assertNotEmpty( $passed );
		$this->assertSame( 'import', $passed[0]['source'] );
		$this->assertSame( array(), $this->gate_entries( 'gate.refused' ) );
	}

	/**
	 * Gate still holds imported drafts.
	 *
	 * @covers TC-IMP-009f
	 */
	public function test_gate_still_holds_imported_drafts(): void {
		$task = $this->task( (int) $this->local( 'tasks', 't13' ) );
		$this->assertNotNull( $task->post_id );
		wp_update_post(
			array(
				'ID'          => (int) $task->post_id,
				'post_status' => 'publish',
			)
		);
		clean_post_cache( (int) $task->post_id );
		$this->assertNotSame( 'publish', get_post_status( (int) $task->post_id ) );
	}

	/**
	 * Import sends nothing and logs as import.
	 *
	 * @covers TC-IMP-004f
	 */
	public function test_import_sends_nothing_and_logs_as_import(): void {
		global $wpdb;
		$this->assertSame( array(), (array) tests_retrieve_phpmailer_instance()->mock_sent );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_notifications' ) ) );
		$task_id = (int) $this->local( 'tasks', 't04' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$sources = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT source FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_activity', $task_id ) );
		$this->assertSame( array( 'import' ), array_values( $sources ) );
	}

	/**
	 * Files are attached with their details and urls replaced.
	 *
	 * @covers TC-IMP-007
	 * @covers TC-IMP-007e
	 * @covers TC-IMP-011c
	 */
	public function test_files_are_attached_with_their_details_and_urls_replaced(): void {
		$id = (int) $this->local( 'assets', 'as01' );
		$this->assertSame( 'attachment', get_post_type( $id ) );
		$this->assertSame( 'Image 1', get_the_title( $id ) );
		$this->assertSame( 'Alt 1', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$folders = wp_get_object_terms( $id, 'eorb_folder' );
		$this->assertIsArray( $folders );
		$this->assertSame( 'Logos', $folders[0]->name );
		$this->assertSame( 'Brand', get_term( $folders[0]->parent, 'eorb_folder' )->name );

		$report = $this->report( $this->run );
		$this->assertSame( 15, $report['assets']['verified'] );
		$this->assertSame( 0, $report['assets']['checksum_failed'] );

		$task    = $this->task( (int) $this->local( 'tasks', 't05' ) );
		$content = (string) get_post_field( 'post_content', (int) $task->post_id );
		$this->assertStringNotContainsString( 'welcomesoftware.com', $content );
		$this->assertStringContainsString( (string) wp_get_attachment_url( (int) $this->local( 'assets', 'as02' ) ), $content );
		$this->assertStringContainsString( 'wp-image-' . $this->local( 'assets', 'as02' ), $content );
	}

	/**
	 * Same file reuses the attachment.
	 *
	 * @covers TC-IMP-007d
	 */
	public function test_same_file_reuses_the_attachment(): void {
		$first = (int) $this->local( 'assets', 'as01' );
		global $wpdb;
		// Forget the assets' map rows, as a different bundle carrying the same files would.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test write.
		$wpdb->delete( $wpdb->prefix . 'eorb_import_map', array( 'entity_type' => 'assets' ) );
		$attachments = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.

		$run = $this->import( self::fixture( 'valid.zip' ) );
		$this->assertSame( $attachments, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->assertSame( $first, $this->local( 'assets', 'as01' ) );
		$this->assertSame( 15, $this->report( $run )['assets']['reused'] );
	}

	/**
	 * Campaigns keep their hierarchy, colour, dates, labels and owner; the deleted one is deleted.
	 */
	public function test_campaigns_keep_hierarchy_and_details(): void {
		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$child  = $campaigns->get( (int) $this->local( 'campaigns', 'c03' ), true );
		$parent = $campaigns->get( (int) $this->local( 'campaigns', 'c02' ), true );
		$this->assertNotNull( $child );
		$this->assertNotNull( $parent );
		$this->assertSame( $parent->id, $child->parent_id );
		$this->assertSame( 2, $child->depth );
		$this->assertSame( '2026-01-01', $campaigns->get( (int) $this->local( 'campaigns', 'c01' ), true )?->start_date );
		$this->assertNotNull( $campaigns->get( (int) $this->local( 'campaigns', 'c07' ), true )?->deleted_at );

		$task = $this->task( (int) $this->local( 'tasks', 't01' ) );
		$this->assertSame( $this->local( 'campaigns', 'c01' ), $task->campaign_id );
		$this->assertContains( $this->local( 'campaigns', 'c02' ), $campaigns->linked_ids( array( $task->id ) )[ $task->id ] ?? array() );
	}

	/**
	 * The first content version is "Imported from CMP" (EO-IMP-011).
	 *
	 * @covers TC-IMP-011
	 */
	public function test_content_is_editor_content_with_an_imported_version(): void {
		global $wpdb;
		$task = $this->task( (int) $this->local( 'tasks', 't01' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$content = $wpdb->get_row( $wpdb->prepare( 'SELECT id, doc, seo FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_contents', $task->id ), ARRAY_A );
		$this->assertIsArray( $content );
		$doc = json_decode( (string) $content['doc'], true );
		$this->assertSame( 'heading', $doc['content'][0]['type'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$label = $wpdb->get_var( $wpdb->prepare( 'SELECT label FROM %i WHERE content_id = %d ORDER BY version LIMIT 1', $wpdb->prefix . 'eorb_content_versions', (int) $content['id'] ) );
		$this->assertSame( TasksImporter::IMPORTED_VERSION, $label );
		$this->assertStringContainsString( '<!-- wp:heading', (string) get_post_field( 'post_content', (int) $task->post_id ) );
		$this->assertSame( '1', get_post_meta( (int) $task->post_id, '_eorb_managed', true ) );

		$seo = json_decode( (string) $content['seo'], true );
		$this->assertSame( 'Task 1 | Lumen', $seo['title'] );
		$this->assertSame( 'task one', $seo['focus_keyword'] );
	}

	/**
	 * Briefs, comments, links and watchers come across (importer-bundle.md §2.3).
	 */
	public function test_briefs_comments_and_links(): void {
		global $wpdb;
		$task = $this->task( (int) $this->local( 'tasks', 't01' ) );
		$this->assertTrue( $task->has_brief );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$sections = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT sections FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_briefs', $task->id ) ), true );
		$this->assertSame( 'Explain task 1', $sections['objective'] );
		$this->assertSame( 'alpha, beta, gamma', $sections['secondary_keywords'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$comments = $wpdb->get_results( $wpdb->prepare( 'SELECT parent_id, author_id, author_label, origin FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_comments', $task->id ), ARRAY_A );
		$this->assertNotEmpty( $comments );
		$this->assertSame( 'import', $comments[0]['origin'] );
		$this->assertNotNull( $comments[1]['parent_id'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$links = $wpdb->get_results( $wpdb->prepare( 'SELECT linked_task_id, type FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_task_links', $task->id ), ARRAY_A );
		$this->assertSame( array( 'depends_on', 'related' ), array_column( $links, 'type' ) );
	}
}
