<?php
/**
 * The brand-voice check on submit, check results, AI provenance and AI use (M3-T40, M3-T45,
 * M3-T46; EO-AI-014, EO-AI-015).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Ai;

use EditorialOrbit\Modules\Governance\Checks\BrandCheckOnSubmit;
use EditorialOrbit\Modules\Governance\Provenance\AiShare;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- running the job hook by its constant.

/**
 * Tests.
 *
 * @covers \EditorialOrbit\Modules\Governance\Checks\BrandCheckOnSubmit
 * @covers \EditorialOrbit\Modules\Governance\Checks\BrandCheckRule
 * @covers \EditorialOrbit\Modules\Governance\Checks\Rest\ChecksController
 * @covers \EditorialOrbit\Modules\Governance\Provenance\ProvenanceRecorder
 * @covers \EditorialOrbit\Modules\Governance\Provenance\AiShare
 * @covers \EditorialOrbit\Modules\Governance\Provenance\Rest\AiUseController
 */
final class GovernanceAiTest extends AiTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'ai_usage', 'check_results', 'ai_provenance' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'eorb_' . $table ) );
		}
		wp_cache_flush();
	}

	/**
	 * Turn AI on with a brand voice.
	 *
	 * @param array<string, mixed> $values More settings.
	 */
	private function voice_on( array $values = array() ): void {
		$this->ai_on( $values );
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/ai/brand-voice',
				array(
					'tone'       => array( 'clear' ),
					'guidelines' => 'Plain words.',
				)
			)
		);
	}

	/**
	 * Submit, then run the queued job.
	 *
	 * @param int $task_id Task.
	 */
	private function submit_and_run( int $task_id ): void {
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task_id . '/run/submit' ) );
		do_action(
			BrandCheckOnSubmit::HOOK,
			array(
				'task_id' => $task_id,
				'trigger' => 'submit',
				'user_id' => $this->admin,
			)
		);
	}

	/**
	 * The latest brand-voice check of a task.
	 *
	 * @param int $task_id Task.
	 * @return array<string, mixed>|null
	 */
	private function brand_row( int $task_id ): ?array {
		foreach ( $this->call( 'GET', '/tasks/' . $task_id . '/checks' )->get_data()['checks'] as $row ) {
			if ( 'brand_voice' === $row['check'] ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Submit queues the check (submit doesn't wait); the job stores the issues and notifies the
	 * writer once.
	 *
	 * @covers TC-AI-014
	 */
	public function test_submit_queues_the_check_and_stores_issues(): void {
		$this->voice_on();
		$task = $this->new_task( 'Lumen 3.0' );
		$this->save_text( $task->id, array( 'Awesome sauce, folks. ' . self::words( 60 ) ) );

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' ) );
		$this->assertSame( array(), $this->sent, 'Submit makes no AI call.' );
		$this->assertSame( 'queued', $this->brand_row( $task->id )['status'] );

		$this->mock(
			200,
			self::claude(
				array(
					'issues' => array(
						array(
							'quote'      => 'Awesome sauce',
							'rule'       => 'Clear, not slangy',
							'suggestion' => 'Useful',
							'severity'   => 'medium',
						),
					),
				)
			)
		);
		do_action(
			BrandCheckOnSubmit::HOOK,
			array(
				'task_id' => $task->id,
				'trigger' => 'submit',
				'user_id' => $this->admin,
			)
		);
		$row = $this->brand_row( $task->id );
		$this->assertSame( 'issues', $row['status'] );
		$this->assertSame( 1, $row['issues'] );
		$this->assertSame( 'submit', $row['trigger'] );
		$this->assertTrue( $row['current'] );
		$this->assertSame( 1, $this->count_rows( 'notifications', 'event_type', 'brand_check_issues' ) );
	}

	/**
	 * Same content twice: no second provider call; failure stores "didn't run" and Run again
	 * queues it.
	 *
	 * @covers TC-AI-014d
	 * @covers TC-AI-014e
	 */
	public function test_same_hash_and_failure(): void {
		$this->voice_on();
		$task = $this->new_task( 'Lumen 3.0' );
		$this->save_text( $task->id, array( self::words( 80 ) ) );
		$this->mock( 200, self::claude( array( 'issues' => array() ) ) );
		$this->submit_and_run( $task->id );
		$this->assertSame( 'ok', $this->brand_row( $task->id )['status'] );
		$calls = count( $this->sent );

		do_action(
			BrandCheckOnSubmit::HOOK,
			array(
				'task_id' => $task->id,
				'trigger' => 'submit',
				'user_id' => $this->admin,
			)
		);
		$this->assertCount( $calls, $this->sent, 'Same content: no new call.' );

		$this->save_text( $task->id, array( 'Changed. ' . self::words( 80 ) ) );
		$this->mock( 500, array( 'error' => array( 'message' => 'Server error' ) ) );
		$this->mock( 500, array( 'error' => array( 'message' => 'Server error' ) ) );
		do_action(
			BrandCheckOnSubmit::HOOK,
			array(
				'task_id' => $task->id,
				'trigger' => 'manual',
				'user_id' => $this->admin,
			)
		);
		$this->assertSame( 'failed', $this->brand_row( $task->id )['status'] );

		$again = $this->call( 'POST', '/tasks/' . $task->id . '/checks/brand-voice' );
		$this->assert_status( 202, $again );
		$this->assertSame( 'queued', $this->brand_row( $task->id )['status'] );
	}

	/**
	 * Check on submit off: nothing queued.
	 *
	 * @covers TC-AI-014f
	 */
	public function test_off_queues_nothing(): void {
		$this->voice_on( array( 'check_on_submit' => false ) );
		$task = $this->new_task( 'Lumen 3.0' );
		$this->save_text( $task->id, array( self::words( 80 ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' ) );
		$this->assertNull( $this->brand_row( $task->id ) );
	}

	/**
	 * "Brand check run with no blocking issues": fails without a check, fails with a high issue,
	 * passes after a clean check.
	 *
	 * @covers TC-AI-004e
	 * @covers TC-AI-004f
	 * @covers TC-AI-014c
	 */
	public function test_brand_check_rule(): void {
		$this->voice_on();
		$task = $this->new_task(
			'Lumen 3.0',
			array(
				array(
					'rule' => 'brand_check',
					'mode' => 'blocking',
					'when' => 'before_approval',
					'args' => array(),
				),
			)
		);
		$this->save_text( $task->id, array( self::words( 80 ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' ) );
		wp_set_current_user( $this->approver );
		$this->assertGreaterThanOrEqual( 400, $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' )->get_status(), 'No check yet.' );

		wp_set_current_user( $this->admin );
		$this->mock(
			200,
			self::claude(
				array(
					'issues' => array(
						array(
							'quote'      => 'Lumen',
							'rule'       => 'Legal name',
							'suggestion' => 'Lumen Inc.',
							'severity'   => 'high',
						),
					),
				)
			)
		);
		$this->assert_status( 200, $this->call( 'POST', '/ai/brand-check', array( 'task_id' => $task->id ) ) );
		wp_set_current_user( $this->approver );
		$this->assertGreaterThanOrEqual( 400, $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' )->get_status(), 'A high issue blocks.' );

		wp_set_current_user( $this->admin );
		$this->mock( 200, self::claude( array( 'issues' => array() ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/ai/brand-check', array( 'task_id' => $task->id ) ) );
		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' ) );
	}

	/**
	 * Accepting suggestions records provenance (no prompt), marks the task AI-assisted, and
	 * Details › AI use sums it up; the list filters by it.
	 *
	 * @covers TC-AI-015
	 * @covers TC-AI-015c
	 * @covers TC-AI-015d
	 * @covers TC-AI-015e
	 */
	public function test_provenance_and_ai_use(): void {
		$this->ai_on();
		$task  = $this->new_task( 'Lumen 3.0' );
		$plain = $this->new_task( 'No AI here' );
		$this->assertSame( 'No AI help on this task.', $this->call( 'GET', '/tasks/' . $plain->id . '/ai-use' )->get_data()['summary'] );

		foreach ( array( array( 'meta_description', 'seo_description', 140 ), array( 'alt_text', 'alt_text', 60 ), array( 'seo', 'seo_title', 50 ) ) as $row ) {
			$this->assert_status(
				204,
				$this->call(
					'POST',
					'/ai/decisions',
					array(
						'feature'  => $row[0],
						'decision' => 'accepted',
						'task_id'  => $task->id,
						'part'     => $row[1],
						'chars'    => $row[2],
					)
				)
			);
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . 'eorb_ai_provenance' ) );
		$this->assertNotContains( 'prompt', $columns );
		$this->assertSame( 3, $this->count_rows( 'ai_provenance', 'task_id', $task->id ) );

		$use = $this->call( 'GET', '/tasks/' . $task->id . '/ai-use' )->get_data();
		$this->assertTrue( $use['assisted'] );
		$this->assertCount( 3, $use['records'] );
		$this->assertSame( 'AI helped with the search title, the search description and 1 image description.', $use['summary'] );

		$ids = array_column(
			$this->call(
				'GET',
				'/tasks',
				array(
					'ai_assisted' => 'yes',
					'per_page'    => 100,
				)
			)->get_data(),
			'id'
		);
		$this->assertContains( $task->id, $ids );
		$this->assertNotContains( $plain->id, $ids );
		$this->assertContains(
			$plain->id,
			array_column(
				$this->call(
					'GET',
					'/tasks',
					array(
						'ai_assisted' => 'no',
						'per_page'    => 100,
					)
				)->get_data(),
				'id'
			)
		);
	}

	/**
	 * The share of marked text drops when people edit it; it's saved on the task.
	 *
	 * @covers TC-AI-015b
	 */
	public function test_ai_share(): void {
		$doc = array(
			'type'    => 'doc',
			'content' => array(
				array(
					'type'    => 'paragraph',
					'content' => array(
						array(
							'type'  => 'text',
							'text'  => str_repeat( 'a', 100 ),
							'marks' => array(
								array(
									'type'  => 'eoAi',
									'attrs' => array( 'pid' => 'p1' ),
								),
							),
						),
						array(
							'type' => 'text',
							'text' => str_repeat( 'b', 900 ),
						),
					),
				),
			),
		);
		$this->assertSame( 10, AiShare::percent( $doc ) );

		$task = $this->new_task( 'Share' );
		$this->ai_on();
		$content = $this->call( 'GET', '/tasks/' . $task->id . '/content' )->get_data();
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/tasks/' . $task->id . '/content',
				array(
					'doc'              => $doc,
					'expected_version' => $content['version'],
				)
			)
		);
		$this->assertSame( 10, $this->task( $task->id )->ai_share );
		$post = get_post( (int) $task->post_id );
		$this->assertStringNotContainsString( 'eoAi', (string) $post->post_content );
	}
}
