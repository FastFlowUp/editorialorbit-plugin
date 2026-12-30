<?php
/**
 * The campaign brief: `GET|PUT /campaigns/{id}/brief` (M1-T107, EO-BRF-008).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefRepository;
use EditorialOrbit\Modules\Plan\CampaignBrief\DocxConverter;
use EditorialOrbit\Modules\Plan\Templates\TemplatesController;
use EditorialOrbit\Modules\Plan\Templates\TemplatesServiceProvider;
use EditorialOrbit\Vendor\PhpOffice\PhpWord\IOFactory;
use EditorialOrbit\Vendor\PhpOffice\PhpWord\PhpWord;

/**
 * From a template, written, uploaded PDF and DOCX; refusals; one brief per campaign; History
 * with the previous version; the task's link to it; templates carry it.
 *
 * @covers \EditorialOrbit\Modules\Plan\Rest\CampaignBriefController
 * @covers \EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefService
 * @covers \EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefRepository
 * @covers \EditorialOrbit\Modules\Plan\CampaignBrief\DocxConverter
 * @covers \EditorialOrbit\Modules\Plan\CampaignBriefExtension
 */
final class CampaignBriefTest extends CampaignsTestCase {

	/**
	 * Files made for this test.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();

		if ( ! $this->container()->has( BriefTemplates::class ) ) {
			$this->markTestSkipped( 'The Briefs module is off in this environment.' );
		}
		$this->container()->get( CampaignBriefRepository::class )->forget();
		delete_option( BriefTemplates::OPTION );
	}

	public function tear_down(): void {
		remove_all_filters( 'upload_size_limit' );
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * No brief: 404 with the templates a brief can start from (campaign ones, then Standard);
	 * a template brief takes the template's sections and needs the objective.
	 *
	 * @covers TC-BRF-008
	 */
	public function test_add_from_a_campaign_template(): void {
		$this->sign_in( 'administrator' );
		update_option(
			BriefTemplates::OPTION,
			array(
				array(
					'key'        => 'launch',
					'name'       => 'Launch brief',
					'target'     => 'campaign',
					'post_types' => array(),
					'sections'   => array(),
				),
				array(
					'key'        => 'blog',
					'name'       => 'Blog brief',
					'target'     => 'task',
					'post_types' => array( 'post' ),
					'sections'   => array(),
				),
			)
		);
		$campaign = $this->make_campaign();

		$empty = $this->call( 'GET', "/campaigns/$campaign/brief" );
		$this->assertSame( 404, $empty->get_status() );
		$data = $empty->get_data();
		$this->assertSame( 'eorb_no_brief', $data['code'] );
		$this->assertSame( array( 'launch', 'standard' ), array_column( $data['data']['templates'], 'key' ) );
		$this->assertTrue( $data['data']['can_edit'] );

		$task_template = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'         => 'structured',
				'template_key' => 'blog',
				'sections'     => array( 'objective' => 'Win upgrades' ),
			)
		);
		$this->assertSame( 400, $task_template->get_status() );
		$this->assertArrayHasKey( 'template_key', $task_template->get_data()['data']['params'] );

		$no_objective = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'         => 'structured',
				'template_key' => 'launch',
				'sections'     => array( 'audience' => 'Admins' ),
			)
		);
		$this->assertSame( 400, $no_objective->get_status() );
		$this->assertArrayHasKey( 'sections.objective', $no_objective->get_data()['data']['params'] );

		$created = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'         => 'structured',
				'template_key' => 'launch',
				'sections'     => array(
					'objective'         => 'Make 3.0 the default upgrade',
					'audience'          => 'Admins on 2.x',
					'target_word_count' => '1200',
				),
				'links'        => array(
					array(
						'url'   => 'https://example.com/plan',
						'label' => 'Launch plan',
					),
				),
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$brief = $created->get_data();
		$this->assertSame( 'structured', $brief['kind'] );
		$this->assertSame( 'template', $brief['source'] );
		$this->assertSame( 'launch', $brief['template']['key'] );
		$this->assertSame( 'Launch brief', $brief['template']['name'] );
		$this->assertSame( 1200, ( (array) $brief['sections'] )['target_word_count'] );
		$this->assertSame( 'Launch plan', $brief['links'][0]['label'] );
		$this->assertNull( $brief['document'] );
		$this->assertSame( 1, $brief['version'] );

		$read = $this->call( 'GET', "/campaigns/$campaign/brief" );
		$this->assertSame( 200, $read->get_status() );
		$this->assertSame( $brief['id'], $read->get_data()['id'] );
		$this->assertSame( $brief['id'], $this->call( 'GET', "/campaigns/$campaign", array( 'include' => array( 'brief' ) ) )->get_data()['brief']['id'] );
	}

	/**
	 * A 12-page PDF: kept as the document, no HTML; a DOCX: converted to read-only HTML with
	 * the original kept.
	 *
	 * @covers TC-BRF-008b
	 * @covers TC-BRF-008c
	 */
	public function test_upload_pdf_and_docx(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();

		$pdf      = $this->upload( 'brief.pdf', self::pdf_bytes( 12 ) );
		$response = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'                   => 'document',
				'document_attachment_id' => $pdf,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$brief = $response->get_data();
		$this->assertSame( 'document', $brief['kind'] );
		$this->assertSame( 'upload', $brief['source'] );
		$this->assertSame( $pdf, $brief['document']['attachment_id'] );
		$this->assertSame( 'application/pdf', $brief['document']['mime'] );
		$this->assertSame( wp_get_attachment_url( $pdf ), $brief['document']['url'] );
		$this->assertSame( '', $brief['document_html'] );

		$docx     = $this->upload( 'brief.docx', self::docx_bytes() );
		$replaced = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'                   => 'document',
				'document_attachment_id' => $docx,
			)
		);
		$this->assertSame( 200, $replaced->get_status(), (string) wp_json_encode( $replaced->get_data() ) );
		$brief = $replaced->get_data();
		$this->assertSame( 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $brief['document']['mime'] );
		$this->assertStringContainsString( 'Make Lumen 3.0 the default upgrade', $brief['document_html'] );
		$this->assertStringNotContainsString( '<script', $brief['document_html'] );
		$this->assertStringNotContainsString( '<style', $brief['document_html'] );
		$this->assertSame( 2, $brief['version'] );

		// The replaced PDF stays in the Media Library (TC-BRF-008f).
		$this->assertInstanceOf( \WP_Post::class, get_post( $pdf ) );
	}

	/**
	 * PHPWord reads Word documents with PHP's ZipArchive only (WordPress already ships PclZip, so
	 * the bundled copy is removed at build time), and a server without the extension says so.
	 *
	 * @covers TC-BRF-008c
	 */
	public function test_docx_needs_the_zip_extension_and_says_so(): void {
		$bundled = EORB_PATH . 'vendor-prefixed/phpoffice/phpword/src/PhpWord/';
		$this->assertDirectoryDoesNotExist( $bundled . 'Shared/PCLZip' );
		$this->assertStringNotContainsStringIgnoringCase( 'pclzip', (string) file_get_contents( EORB_PATH . 'vendor-prefixed/autoload-classmap.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertTrue( is_subclass_of( \EditorialOrbit\Vendor\PhpOffice\PhpWord\Shared\ZipArchive::class, \ZipArchive::class ) );

		$this->assertNull( ( new DocxConverter() )->unavailable_message() );
		$without = new class() extends DocxConverter {
			/**
			 * No zip extension.
			 *
			 * @param string $name Extension.
			 */
			protected function has_extension( string $name ): bool {
				return 'zip' !== $name;
			}
		};
		$this->assertFalse( $without->available() );
		$this->assertStringContainsString( '“zip”', (string) $without->unavailable_message() );
		$this->assertSame( '', $without->to_html( __FILE__ ) );
	}

	/**
	 * Site upload size 2 MB: a 3 MB PDF and a `.txt` are refused and nothing changes.
	 *
	 * @covers TC-BRF-008d
	 */
	public function test_too_big_or_wrong_type_is_refused(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();

		$big  = $this->upload( 'big.pdf', self::pdf_bytes( 1 ) . str_repeat( ' ', 3 * 1024 * 1024 ) );
		$text = $this->upload( 'notes.txt', 'Launch notes' );
		add_filter( 'upload_size_limit', static fn(): int => 2 * 1024 * 1024 );

		$too_big = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'                   => 'document',
				'document_attachment_id' => $big,
			)
		);
		$this->assertSame( 413, $too_big->get_status() );
		$this->assertSame( 'eorb_file_too_large', $too_big->get_data()['code'] );
		$this->assertStringContainsString( 'Upload a PDF or DOCX under 2 MB', $too_big->get_data()['message'] );

		$wrong = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'                   => 'document',
				'document_attachment_id' => $text,
			)
		);
		$this->assertSame( 415, $wrong->get_status() );
		$this->assertSame( 'eorb_file_type', $wrong->get_data()['code'] );

		$this->assertSame( 404, $this->call( 'GET', "/campaigns/$campaign/brief" )->get_status() );
		$this->assertSame( array(), $this->actions( $campaign, 'campaign.brief_updated' ) );
	}

	/**
	 * Replacing a document and editing a written brief: each change is in the campaign's
	 * History with the previous version; saving the same text again adds nothing.
	 *
	 * @covers TC-BRF-008f
	 */
	public function test_changes_are_in_history_with_the_previous_version(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();

		$pdf = $this->upload( 'brief.pdf', self::pdf_bytes( 2 ) );
		$this->assertSame(
			201,
			$this->call(
				'PUT',
				"/campaigns/$campaign/brief",
				array(
					'kind'                   => 'document',
					'document_attachment_id' => $pdf,
				)
			)->get_status()
		);

		$written = '<h2>Goal</h2><p>Make 3.0 the <strong>default</strong> upgrade.</p><ul><li>1,200 trials</li></ul><script>alert(1)</script>';
		$first   = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'          => 'document',
				'document_html' => $written,
			)
		)->get_data();
		$this->assertSame( 'written', $first['source'] );
		$this->assertNull( $first['document'] );
		$this->assertStringContainsString( '<h2>Goal</h2>', $first['document_html'] );
		$this->assertStringNotContainsString( 'script', $first['document_html'] );

		$second = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'          => 'document',
				'document_html' => '<p>Make 3.0 the default upgrade by 15 Nov.</p>',
			)
		)->get_data();
		$this->assertSame( 3, $second['version'] );

		// The same again changes nothing.
		$same = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'          => 'document',
				'document_html' => '<p>Make 3.0 the default upgrade by 15 Nov.</p>',
			)
		);
		$this->assertSame( 200, $same->get_status() );
		$this->assertSame( 3, $same->get_data()['version'] );

		$history = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'campaign',
				'object_id'   => $campaign,
			)
		);
		$this->assertSame( 200, $history->get_status() );
		$entries = array_values( array_filter( $history->get_data(), static fn( array $entry ): bool => 'campaign.brief_updated' === $entry['action'] ) );
		$this->assertCount( 3, $entries );
		// Newest first: the edit kept the first written text, the first written kept the PDF.
		$this->assertSame( 'Edited the campaign brief', $entries[0]['label'] );
		$this->assertStringContainsString( '<h2>Goal</h2>', $entries[0]['before']['document_html'] );
		$this->assertSame( 'written', $entries[1]['meta']['source'] );
		$this->assertSame( $pdf, $entries[1]['before']['document_attachment_id'] );
		$this->assertTrue( $entries[2]['meta']['created'] );
		$this->assertNull( $entries[2]['before'] );
		$this->assertInstanceOf( \WP_Post::class, get_post( $pdf ) );
	}

	/**
	 * An author without `eorb_manage_campaigns` reads but can't write (403); a campaign the
	 * user can't see is 404 for both.
	 *
	 * @covers TC-BRF-008g
	 */
	public function test_who_may_read_and_write(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();
		$hidden   = $this->make_campaign(
			array(
				'title'   => 'Board only',
				'members' => array(
					'users' => array( get_current_user_id() ),
					'roles' => array(),
				),
			)
		);
		$this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'          => 'document',
				'document_html' => '<p>Win upgrades.</p>',
			)
		);

		$this->sign_in( 'author' );
		$this->assertFalse( current_user_can( 'eorb_manage_campaigns' ) );
		$read = $this->call( 'GET', "/campaigns/$campaign/brief" );
		$this->assertSame( 200, $read->get_status() );
		$this->assertFalse( $read->get_data()['can_edit'] );

		$write = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'          => 'document',
				'document_html' => '<p>Changed.</p>',
			)
		);
		$this->assertSame( 403, $write->get_status() );
		$this->assertSame( 404, $this->call( 'GET', "/campaigns/$hidden/brief" )->get_status() );
		$this->assertSame( 404, $this->call( 'PUT', "/campaigns/$hidden/brief", array( 'kind' => 'bogus' ) )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'PUT', "/campaigns/$campaign/brief", array( 'kind' => 'bogus' ) )->get_status() );
	}

	/**
	 * A second brief replaces the one row (unique `campaign_id`).
	 *
	 * @covers TC-BRF-008h
	 */
	public function test_second_brief_replaces_the_one_row(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();

		$first  = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'          => 'document',
				'document_html' => '<p>One.</p>',
			)
		)->get_data();
		$second = $this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'     => 'structured',
				'sections' => array( 'objective' => 'Two.' ),
			)
		)->get_data();

		$this->assertSame( $first['id'], $second['id'] );
		$this->assertSame( 'standard', $second['template']['key'] );
		$this->assertSame( array( $campaign ), $this->container()->get( CampaignBriefRepository::class )->campaigns_with_brief( array( $campaign ) ) );

		global $wpdb;
		$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE campaign_id = %d', $wpdb->prefix . 'eorb_briefs', $campaign ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, $rows );
	}

	/**
	 * A task in a sub-campaign links to the parent's brief, the nearest one there is.
	 *
	 * @covers TC-BRF-008e
	 */
	public function test_task_links_to_the_nearest_campaign_brief(): void {
		$this->sign_in( 'administrator' );
		$parent = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$child  = $this->make_campaign(
			array(
				'title'     => 'Launch week',
				'parent_id' => $parent,
			)
		);
		$task   = $this->make_task( array( 'campaign_id' => $child ) );
		$this->container()->get( TaskRepository::class )->forget();

		$this->assertNull( $this->call( 'GET', "/tasks/$task" )->get_data()['campaign_brief'] ?? null );

		$this->call(
			'PUT',
			"/campaigns/$parent/brief",
			array(
				'kind'          => 'document',
				'document_html' => '<p>Win upgrades.</p>',
			)
		);

		$link = $this->call( 'GET', "/tasks/$task" )->get_data()['campaign_brief'];
		$this->assertSame( $parent, $link['campaign_id'] );
		$this->assertSame( 'Q4 Launch', $link['title'] );
		$this->assertStringContainsString( 'tab=brief', $link['url'] );

		// Lists don't carry it.
		$list = $this->call( 'GET', '/tasks', array( 'campaign' => array( $child ) ) )->get_data();
		$this->assertArrayNotHasKey( 'campaign_brief', $list[0] ?? array() );
	}

	/**
	 * "Save as template" keeps the brief and a campaign made from the template gets it.
	 */
	public function test_campaign_templates_carry_the_brief(): void {
		if ( ! $this->container()->has( TemplatesController::class ) ) {
			\EditorialOrbit\Plugin::instance()->add_provider( new TemplatesServiceProvider() );
		} else {
			( new TemplatesServiceProvider() )->register( $this->container() );
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$this->call(
			'PUT',
			"/campaigns/$campaign/brief",
			array(
				'kind'     => 'structured',
				'sections' => array(
					'objective' => 'Win upgrades',
					'audience'  => 'Admins',
				),
			)
		);

		$saved = $this->call(
			'POST',
			'/templates',
			array(
				'from_campaign_id' => $campaign,
				'name'             => 'Launch with brief',
			)
		);
		$this->assertSame( 201, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$template = $saved->get_data();
		$this->assertTrue( $template['summary']['brief'] );
		$this->assertSame( 'Win upgrades', $template['payload']['campaign']['brief']['sections']['objective'] );

		$made = $this->call(
			'POST',
			'/campaigns',
			array(
				'template_id' => $template['id'],
				'title'       => 'Q1 Launch',
			)
		);
		$this->assertSame( 201, $made->get_status(), (string) wp_json_encode( $made->get_data() ) );
		$this->container()->get( CampaignBriefRepository::class )->forget();

		$brief = $this->call( 'GET', '/campaigns/' . $made->get_data()['id'] . '/brief' );
		$this->assertSame( 200, $brief->get_status() );
		$this->assertSame( 'Win upgrades', ( (array) $brief->get_data()['sections'] )['objective'] );

		$without = $this->call(
			'POST',
			'/templates',
			array(
				'from_campaign_id' => $campaign,
				'name'             => 'Launch without brief',
				'include'          => array( 'brief' => false ),
			)
		)->get_data();
		$this->assertNull( $without['payload']['campaign']['brief'] );
	}

	/**
	 * Activity actions of a campaign.
	 *
	 * @param int    $campaign Campaign.
	 * @param string $action   Action.
	 * @return list<string>
	 */
	private function actions( int $campaign, string $action ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE campaign_id = %d AND action = %s', $wpdb->prefix . 'eorb_activity', $campaign, $action ) );

		return array_values( array_map( 'strval', $found ) );
	}

	/**
	 * Add a file to the Media Library.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Contents.
	 */
	private function upload( string $name, string $bytes ): int {
		$path = trailingslashit( get_temp_dir() ) . wp_unique_filename( get_temp_dir(), $name );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $path;

		$id = self::factory()->attachment->create_upload_object( $path );
		$this->assertIsInt( $id );
		$file = get_attached_file( $id );
		if ( is_string( $file ) ) {
			$this->files[] = $file;
		}

		return $id;
	}

	/**
	 * A small PDF with some pages.
	 *
	 * @param int $pages Pages.
	 */
	private static function pdf_bytes( int $pages ): string {
		$kids = implode( ' ', array_map( static fn( int $i ): string => ( $i + 3 ) . ' 0 R', range( 0, $pages - 1 ) ) );
		$pdf  = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [ $kids ] /Count $pages >> endobj\n";
		for ( $i = 0; $i < $pages; $i++ ) {
			$pdf .= ( $i + 3 ) . " 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >> endobj\n";
		}

		return $pdf . "trailer << /Root 1 0 R >>\n%%EOF\n";
	}

	/**
	 * A DOCX with a heading and a paragraph, made with the prefixed PHPWord.
	 */
	private static function docx_bytes(): string {
		$word    = new PhpWord();
		$section = $word->addSection();
		$section->addText( 'Launch week brief', array( 'bold' => true ) );
		$section->addText( 'Make Lumen 3.0 the default upgrade for existing customers.' );

		$path = tempnam( get_temp_dir(), 'eorb-docx' );
		IOFactory::createWriter( $word, 'Word2007' )->save( (string) $path );
		$bytes = (string) file_get_contents( (string) $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( (string) $path );

		return $bytes;
	}
}
