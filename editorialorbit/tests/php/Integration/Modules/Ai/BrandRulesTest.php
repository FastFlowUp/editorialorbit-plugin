<?php
/**
 * Brand rules: blocked terms, CSV import and export, submit and approve warnings, the
 * checklist rule, all without AI (M3-T34, M3-T35; EO-SET-015).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Ai;

use EditorialOrbit\Modules\Governance\BrandRules\BrandTermsRepository;
use EditorialOrbit\Modules\Governance\BrandRules\CsvImport;
use EditorialOrbit\Modules\Governance\BrandRules\TermMatcher;

/**
 * Tests.
 *
 * @covers \EditorialOrbit\Modules\Governance\BrandRules\Rest\BlockedTermsController
 * @covers \EditorialOrbit\Modules\Governance\BrandRules\BrandRulesService
 * @covers \EditorialOrbit\Modules\Governance\BrandRules\BrandTermsRepository
 * @covers \EditorialOrbit\Modules\Governance\BrandRules\CsvImport
 * @covers \EditorialOrbit\Modules\Governance\BrandRules\TermMatcher
 * @covers \EditorialOrbit\Modules\Governance\BrandRules\NoBlockedTermsRule
 */
final class BrandRulesTest extends AiTestCase {

	/**
	 * Add a term with a reason and replacement; it's listed; a duplicate is refused.
	 *
	 * @covers TC-SET-015
	 */
	public function test_add_list_and_delete_a_term(): void {
		$this->assertSame( array(), $this->call( 'GET', '/brand-rules/blocked-terms' )->get_data() );

		$created = $this->call(
			'POST',
			'/brand-rules/blocked-terms',
			array(
				'term'        => 'cheap',
				'reason'      => 'Off-brand',
				'replacement' => 'affordable',
			)
		);
		$this->assert_status( 201, $created );
		$this->assertSame( 'cheap', $created->get_data()['term'] );

		$this->assert_status( 409, $this->call( 'POST', '/brand-rules/blocked-terms', array( 'term' => 'Cheap' ) ) );

		$listed = $this->call( 'GET', '/brand-rules/blocked-terms' );
		$this->assertCount( 1, $listed->get_data() );
		$this->assertSame( 'affordable', $listed->get_data()[0]['replacement'] );
		$this->assertSame( '1', (string) $listed->get_headers()['X-WP-Total'] );

		$this->assert_status( 200, $this->call( 'DELETE', '/brand-rules/blocked-terms/' . $created->get_data()['id'] ) );
		$this->assertSame( array(), $this->call( 'GET', '/brand-rules/blocked-terms' )->get_data() );
	}

	/**
	 * A 5,000-row CSV with duplicates and empty terms: added, updated, skipped; export keeps the
	 * columns.
	 *
	 * @covers TC-SET-015b
	 */
	public function test_import_counts_and_export(): void {
		$lines = array( 'term,reason,replacement' );
		for ( $i = 1; $i <= 4995; $i++ ) {
			$lines[] = 'word' . $i . ',Reason ' . $i . ',better' . $i;
		}
		$lines[] = 'word1,Again,better1';
		$lines[] = 'WORD2,Again,better2';
		$lines[] = 'word3 ,Again,better3';
		$lines[] = ',No term,';
		$lines[] = '"",Empty,';

		$result = $this->call(
			'POST',
			'/brand-rules/blocked-terms/import',
			array(
				'csv'  => implode( "\n", $lines ),
				'mode' => 'merge',
			)
		);
		$this->assert_status( 200, $result );
		$this->assertSame( 4995, $result->get_data()['added'] );
		$this->assertSame( 3, $result->get_data()['updated'] );
		$this->assertCount( 2, $result->get_data()['skipped'] );
		$this->assertSame( 5000, $result->get_data()['skipped'][0]['row'] );

		$csv = ( new CsvImport( new BrandTermsRepository() ) )->export();
		$this->assertStringStartsWith( "term,reason,replacement\n", $csv );
		$this->assertStringContainsString( "word1,Again,better1\n", $csv );

		$export = $this->call( 'POST', '/brand-rules/blocked-terms/export' );
		$this->assert_status( 202, $export );
		$this->assertGreaterThan( 0, $export->get_data()['export_id'] );
	}

	/**
	 * Too many rows, or a Latin-1 file: refused, nothing stored.
	 *
	 * @covers TC-SET-015c
	 */
	public function test_import_refuses_too_many_rows_and_latin1(): void {
		$lines = array( 'term' );
		for ( $i = 0; $i < 5001; $i++ ) {
			$lines[] = 'w' . $i;
		}
		$this->assert_status( 400, $this->call( 'POST', '/brand-rules/blocked-terms/import', array( 'csv' => implode( "\n", $lines ) ) ) );

		try {
			( new CsvImport( new BrandTermsRepository() ) )->import( "term,reason\ncaf\xE9,Accent\n", 'merge', $this->admin );
			$this->fail( 'A Latin-1 file is refused.' );
		} catch ( \EditorialOrbit\Core\Rest\RestError $error ) {
			$this->assertSame( 'eorb_csv_invalid', $error->error_code() );
		}
		$this->assertSame( array(), ( new BrandTermsRepository() )->all( BrandTermsRepository::BLOCKED ) );
	}

	/**
	 * Submit and approve with AI off: both succeed with `warnings.blocked_terms[]`, and no
	 * outgoing request is made.
	 *
	 * @covers TC-SET-015d
	 * @covers TC-AI-004h
	 */
	public function test_submit_and_approve_warn_without_ai(): void {
		$this->call(
			'POST',
			'/brand-rules/blocked-terms',
			array(
				'term'        => 'cheap',
				'reason'      => 'Off-brand',
				'replacement' => 'affordable',
			)
		);
		$task = $this->new_task( 'Cheap plans for Lumen' );
		$this->save_text( $task->id, array( 'Our plans are not cheap at all.' ) );

		$submit = $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' );
		$this->assert_status( 200, $submit );
		$lines = $submit->get_data()['warnings']['blocked_terms'];
		$this->assertCount( 1, $lines );
		$this->assertSame( 'cheap', $lines[0]['term'] );
		$this->assertSame( 2, $lines[0]['count'] );
		$this->assertSame( array( 'title', 'body' ), $lines[0]['fields'] );
		$this->assertSame( 'Off-brand', $lines[0]['reason'] );

		wp_set_current_user( $this->approver );
		$approve = $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' );
		$this->assert_status( 200, $approve );
		$this->assertCount( 1, $approve->get_data()['warnings']['blocked_terms'] );
		$this->assertSame( array(), $this->sent, 'No outgoing request.' );
		$this->assertGreaterThanOrEqual( 2, $this->count_rows( 'check_results', 'check_key', 'blocked_terms' ) );
		$this->assert_status( 404, $this->call( 'POST', '/ai/brand-check', array( 'task_id' => $task->id ) ) );
	}

	/**
	 * "No blocked terms" set to blocking (before approval) stops the approval until the word goes.
	 *
	 * @covers TC-SET-015e
	 */
	public function test_blocking_rule_stops_submit(): void {
		( new BrandTermsRepository() )->upsert( BrandTermsRepository::BLOCKED, 'cheap', '', '', $this->admin );
		$task = $this->new_task(
			'Plans',
			array(
				array(
					'rule' => 'no_blocked_terms',
					'mode' => 'blocking',
					'when' => 'before_approval',
					'args' => array(),
				),
			)
		);
		$this->save_text( $task->id, array( 'A cheap plan.' ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' ) );
		wp_set_current_user( $this->approver );
		$refused = $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' );
		$this->assertGreaterThanOrEqual( 400, $refused->get_status() );
		$this->assertStringContainsString( 'cheap', (string) wp_json_encode( $refused->get_data() ) );

		$this->save_text( $task->id, array( 'A fair plan.' ) );
		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' ) );
	}

	/**
	 * Whole words, case-insensitive: "Cheap" matches, "cheapest" doesn't.
	 *
	 * @covers TC-SET-015f
	 */
	public function test_whole_word_matching(): void {
		$matches = TermMatcher::find(
			array( 'body' => 'The cheapest way. Cheap is not us. Low  cost too.' ),
			array(
				array(
					'term'        => 'cheap',
					'reason'      => '',
					'replacement' => '',
				),
				array(
					'term'        => 'low cost',
					'reason'      => '',
					'replacement' => '',
				),
			)
		);
		$this->assertSame( array( 'Cheap', 'Low  cost' ), array_column( $matches, 'quote' ) );
		$this->assertSame( 18, $matches[0]['offset'] );
	}

	/**
	 * Only `eorb_manage_settings` changes the list.
	 *
	 * @covers TC-SET-015h
	 */
	public function test_editor_cannot_change_the_list(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assert_status( 403, $this->call( 'POST', '/brand-rules/blocked-terms', array( 'term' => 'cheap' ) ) );
		$this->assert_status( 200, $this->call( 'GET', '/brand-rules/blocked-terms' ) );
	}

	/**
	 * `POST /brand-rules/check` reads the unsaved editor state.
	 *
	 * @covers TC-SET-015f
	 */
	public function test_check_reads_unsaved_content(): void {
		( new BrandTermsRepository() )->upsert( BrandTermsRepository::BLOCKED, 'game-changing', 'Hype', 'useful', $this->admin );
		$task   = $this->new_task( 'Launch' );
		$result = $this->call(
			'POST',
			'/brand-rules/check',
			array(
				'task_id' => $task->id,
				'content' => array(
					'doc' => array(
						'type'    => 'doc',
						'content' => array( self::paragraph( 'A game-changing launch.' ) ),
					),
				),
			)
		);
		$this->assert_status( 200, $result );
		$this->assertSame( 'game-changing', $result->get_data()['matches'][0]['quote'] );
		$this->assertSame( 'body', $result->get_data()['matches'][0]['field'] );
	}

	/**
	 * The check reads at most 400,000 bytes of unsaved content: one regex pass per blocked term
	 * over a bigger body is refused, not run (R976, security review M3-T30).
	 */
	public function test_check_refuses_oversized_content(): void {
		( new BrandTermsRepository() )->upsert( BrandTermsRepository::BLOCKED, 'game-changing', 'Hype', 'useful', $this->admin );
		$task   = $this->new_task( 'Launch' );
		$result = $this->call(
			'POST',
			'/brand-rules/check',
			array(
				'task_id' => $task->id,
				'content' => array(
					'doc' => array(
						'type'    => 'doc',
						'content' => array( self::paragraph( str_repeat( 'A game-changing launch. ', 17000 ) ) ),
					),
				),
			)
		);
		$this->assert_status( 413, $result );
		$this->assertSame( 'eorb_content_too_large', $result->get_data()['code'] );
	}

	/**
	 * The governance routes are registered with the workflow (AI off), each with a permission
	 * check (RouteInventoryTest checks that none is public).
	 */
	public function test_governance_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/brand-rules/blocked-terms' => array( 'GET', 'POST' ),
			'/editorialorbit/v1/brand-rules/blocked-terms/(?P<id>\\d+)' => array( 'DELETE' ),
			'/editorialorbit/v1/brand-rules/blocked-terms/import' => array( 'POST' ),
			'/editorialorbit/v1/brand-rules/blocked-terms/export' => array( 'POST' ),
			'/editorialorbit/v1/brand-rules/check'         => array( 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\\d+)/checks' => array( 'GET' ),
			'/editorialorbit/v1/tasks/(?P<id>\\d+)/checks/brand-voice' => array( 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\\d+)/ai-use' => array( 'GET' ),
		);
		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
				$this->assertIsCallable( $handler['permission_callback'] );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}
}
