<?php
/**
 * AI search readiness (M4-T36, EO-AI-012): the checks, the stored result, the route and the
 * checklist rule.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Geo\GeoScorer;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Runs with the AI module off: the checks need no AI and make no request.
 */
final class GeoScoreTest extends WP_UnitTestCase {

	/**
	 * The approver.
	 *
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * The administrator who writes.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();
		$this->container()->get( ChecklistRegistry::class )->forget();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		remove_all_filters( 'eorb_geo_checks' );
		remove_all_filters( 'eorb_geo_target_schema' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The rule checks on fixture docs.
	 *
	 * @covers TC-AI-012b
	 */
	public function test_checks_on_fixture_docs(): void {
		$id = $this->task_with( array() );

		// (a) a 50-word answer first, (c) two question H2s in a 700-word post, (d) a list.
		$doc = self::doc(
			array(
				self::para( self::words( 50 ) ),
				self::heading( 'What does Lumen cost?' ),
				self::para( self::words( 300 ) ),
				self::heading( 'How do teams roll it out?' ),
				self::para( self::words( 300 ) ),
				array(
					'type'    => 'bulletList',
					'content' => array(
						array(
							'type'    => 'listItem',
							'content' => array( self::para( 'One step.' ) ),
						),
					),
				),
			)
		);
		$this->save( $id, $doc );
		$checks = self::by_id( $this->score( $id )['checks'] );
		$this->assertSame( 'pass', $checks['short_answer']['rating'] );
		$this->assertSame( 'pass', $checks['question_headings']['rating'] );
		$this->assertCount( 2, $checks['question_headings']['ranges'] );
		$this->assertSame( 'pass', $checks['easy_to_scan']['rating'] );
		$this->assertSame( 'fail', $checks['author_shown']['rating'], 'The author has no biography.' );
		$this->assertSame( 'pass', $checks['fresh']['rating'], 'Drafts always pass.' );
		$this->assertSame( 'fail', $checks['search_meta']['rating'] );

		// (b) a 10-word intro; (e) a long section without a subheading and an unlinked statistic.
		$this->save(
			$id,
			self::doc(
				array(
					self::para( self::words( 10 ) ),
					self::para( 'According to a 2026 survey, 40% of teams wait a week. ' . self::words( 900 ) ),
				)
			)
		);
		$checks = self::by_id( $this->score( $id )['checks'] );
		$this->assertSame( 'fail', $checks['short_answer']['rating'] );
		$this->assertSame( 'fail', $checks['easy_to_scan']['rating'] );
		$this->assertSame( 'fail', $checks['sources_cited']['rating'] );
		$this->assertNotEmpty( $checks['easy_to_scan']['ranges'] );
		$this->assertNotEmpty( $checks['sources_cited']['ranges'] );
		$this->assertSame( 'fail', $checks['question_headings']['rating'] );
	}

	/**
	 * Structured data: pass when every place has schema, improve when some do.
	 *
	 * @covers TC-AI-012c
	 */
	public function test_structured_data_follows_the_targets(): void {
		$id = $this->task_with( array() );
		$this->save( $id, self::doc( array( self::para( self::words( 40 ) ) ) ) );

		add_filter( 'eorb_geo_target_schema', static fn(): array => array( true ) );
		$this->assertSame( 'pass', self::by_id( $this->score( $id, true )['checks'] )['structured_data']['rating'] );
		remove_all_filters( 'eorb_geo_target_schema' );
		add_filter( 'eorb_geo_target_schema', static fn(): array => array( true, false ) );
		$this->assertSame( 'improve', self::by_id( $this->score( $id, true )['checks'] )['structured_data']['rating'] );
	}

	/**
	 * The same content is scored once; an edit scores again.
	 *
	 * @covers TC-AI-012d
	 */
	public function test_result_is_kept_by_content_hash(): void {
		$id   = $this->task_with( array() );
		$repo = new CheckResultsRepository();
		$this->save( $id, self::doc( array( self::para( self::words( 40 ) ) ) ) );
		$rows = count( $repo->all_for_task( $id ) );
		$this->assertGreaterThanOrEqual( 1, $rows, 'The save scored the content.' );

		$first  = $this->score( $id );
		$second = $this->score( $id );
		$this->assertSame( $first['content_hash'], $second['content_hash'] );
		$this->assertCount( $rows, $repo->all_for_task( $id ) );
		$this->assertSame( 'save', $repo->latest( $id, 'geo' )['trigger'] );

		$this->save( $id, self::doc( array( self::para( self::words( 60 ) ) ) ) );
		$this->assertCount( $rows + 1, $repo->all_for_task( $id ) );
		$this->assertNotSame( $first['content_hash'], $this->score( $id )['content_hash'] );
	}

	/**
	 * `eorb_geo_checks` removes and re-weights checks; weights are re-normalised to 100.
	 *
	 * @covers TC-AI-012e
	 */
	public function test_filter_changes_the_checks(): void {
		$id = $this->task_with( array() );
		$this->save( $id, self::doc( array( self::para( self::words( 40 ) ) ) ) );
		add_filter(
			'eorb_geo_checks',
			static function ( array $checks ): array {
				$out = array();
				foreach ( $checks as $check ) {
					if ( 'author_shown' === $check['id'] ) {
						continue;
					}
					if ( 'sources_cited' === $check['id'] ) {
						$check['weight'] *= 2;
					}
					$out[] = $check;
				}
				return $out;
			}
		);
		$result = $this->score( $id, true );
		$ids    = array_column( $result['checks'], 'id' );
		$this->assertNotContains( 'author_shown', $ids );
		$checks = self::by_id( $result['checks'] );
		$this->assertSame( 30, $checks['sources_cited']['weight'] );
		$total = array_sum( array_column( $result['checks'], 'weight' ) );
		$got   = 0.0;
		foreach ( $result['checks'] as $check ) {
			$got += $check['weight'] * ( 'pass' === $check['rating'] ? 1 : ( 'improve' === $check['rating'] ? 0.5 : 0 ) );
		}
		$this->assertSame( (int) round( $got / $total * 100 ), $result['score'] );
		$this->assertSame( GeoScorer::band( $result['score'] ), $result['band'] );
	}

	/**
	 * A blocking "AI search readiness at least 70" refuses Approve below it and lets it through
	 * once the score is high enough.
	 *
	 * @covers TC-AI-012i
	 */
	public function test_blocking_rule(): void {
		add_filter( 'eorb_geo_target_schema', static fn(): array => array( true ) );
		$id = $this->task_with(
			array(
				array(
					'rule' => 'geo_score',
					'mode' => 'blocking',
					'when' => 'before_approval',
					'args' => array( 'min' => 70 ),
				),
			)
		);
		$this->save( $id, self::doc( array( self::para( self::words( 10 ) ), self::para( 'According to a survey, 40% wait. ' . self::words( 900 ) ) ) ) );
		$this->assertLessThan( 70, $this->score( $id )['score'] );

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );
		wp_set_current_user( $this->approver );
		$refused = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 409, $refused );
		$this->assertSame( 'geo_score', $refused->get_data()['data']['rules'][0]['rule'] );
		$this->assertSame( 'AI search readiness at least 70', $refused->get_data()['data']['rules'][0]['label'] );

		wp_set_current_user( $this->admin );
		update_user_meta( $this->admin, 'description', 'Writes about pricing.' );
		wp_update_post(
			array(
				'ID'          => (int) $this->container()->get( TaskRepository::class )->get( $id )->post_id,
				'post_author' => $this->admin,
			)
		);
		$this->save(
			$id,
			self::doc(
				array(
					self::para( self::words( 50 ) ),
					self::heading( 'What does it cost?' ),
					self::para( self::words( 100 ) . ' See ' ),
					self::link_para( 'the pricing study', 'https://example.org/study' ),
				)
			),
			array(
				'title'       => 'Lumen pricing',
				'description' => 'What Lumen costs.',
			)
		);
		$this->assertGreaterThanOrEqual( 70, $this->score( $id )['score'] );
		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve' ) );
	}

	/**
	 * The rule is offered in the checklist builder with a score argument.
	 *
	 * @covers TC-AI-012i
	 */
	public function test_rule_is_registered(): void {
		$rules = $this->container()->get( ChecklistRegistry::class )->rules();
		$this->assertArrayHasKey( 'geo_score', $rules );
		$this->assertSame( 'score', $rules['geo_score']->args_type() );
		$this->assertSame( array( 'min' => 50 ), $rules['geo_score']->clean_args( array() ) );
	}

	/**
	 * `GET /tasks/{id}/geo-score` as the current user.
	 *
	 * @param int  $task_id Task.
	 * @param bool $fresh   Forget stored rows first (filters changed).
	 * @return array<string, mixed>
	 */
	private function score( int $task_id, bool $fresh = false ): array {
		if ( $fresh ) {
			( new CheckResultsRepository() )->delete_for_task( $task_id );
		}
		$response = $this->call( 'GET', '/tasks/' . $task_id . '/geo-score' );
		$this->assert_status( 200, $response );

		return $response->get_data();
	}

	/**
	 * Checks by ID.
	 *
	 * @param list<array<string, mixed>> $checks Checks.
	 * @return array<string, array<string, mixed>>
	 */
	private static function by_id( array $checks ): array {
		return array_column( $checks, null, 'id' );
	}

	/**
	 * N words.
	 *
	 * @param int $n Words.
	 */
	private static function words( int $n ): string {
		return trim( str_repeat( 'word ', $n ) );
	}

	/**
	 * A doc.
	 *
	 * @param list<array<string, mixed>> $blocks Blocks.
	 * @return array<string, mixed>
	 */
	private static function doc( array $blocks ): array {
		return array(
			'type'    => 'doc',
			'content' => $blocks,
		);
	}

	/**
	 * A paragraph.
	 *
	 * @param string $text Text.
	 * @return array<string, mixed>
	 */
	private static function para( string $text ): array {
		return array(
			'type'    => 'paragraph',
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
	}

	/**
	 * A paragraph that is one link.
	 *
	 * @param string $text Text.
	 * @param string $href Address.
	 * @return array<string, mixed>
	 */
	private static function link_para( string $text, string $href ): array {
		return array(
			'type'    => 'paragraph',
			'content' => array(
				array(
					'type'  => 'text',
					'text'  => $text,
					'marks' => array(
						array(
							'type'  => 'link',
							'attrs' => array( 'href' => $href ),
						),
					),
				),
			),
		);
	}

	/**
	 * An H2.
	 *
	 * @param string $text Text.
	 * @return array<string, mixed>
	 */
	private static function heading( string $text ): array {
		return array(
			'type'    => 'heading',
			'attrs'   => array( 'level' => 2 ),
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
	}

	/**
	 * Save the content.
	 *
	 * @param int                  $task_id Task.
	 * @param array<string, mixed> $doc     Doc.
	 * @param array<string, mixed> $seo     SEO fields.
	 */
	private function save( int $task_id, array $doc, array $seo = array() ): void {
		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' );
		$this->assert_status( 200, $content );
		$body = array(
			'doc'              => $doc,
			'expected_version' => $content->get_data()['version'],
		);
		if ( array() !== $seo ) {
			$body['seo'] = $seo;
		}
		$this->assert_status( 200, $this->call( 'PUT', '/tasks/' . $task_id . '/content', $body ) );
		$this->container()->get( ContentRepository::class )->find_by_task( $task_id );
	}

	/**
	 * A task on a new Draft → Approval set with this checklist.
	 *
	 * @param list<array<string, mixed>> $checklist Rules.
	 */
	private function task_with( array $checklist ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'     => 'Geo ' . wp_generate_password( 4, false ),
				'steps'    => array(
					array(
						'name'      => 'Draft',
						'assignees' => array( array( 'type' => 'author' ) ),
						'actions'   => array( 'writeEditContent' ),
					),
					array(
						'name'        => 'Approval',
						'is_approval' => true,
						'assignees'   => array(
							array(
								'type'  => 'role',
								'value' => 'eorb_approver',
							),
						),
						'actions'     => array( 'approve' ),
					),
				),
				'settings' => array( 'checklist' => $checklist ),
			)
		);
		$this->assert_status( 201, $response );
		$workflow = (int) $response->get_data()['id'];
		$pick     = static fn(): int => $workflow;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task     = $this->container()->get( TaskService::class )->create( array( 'title' => 'Geo score' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path below the namespace.
	 * @param array<string, mixed> $params JSON body.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Assert a status with the body on failure.
	 *
	 * @param int              $status   Status.
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_status( int $status, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
