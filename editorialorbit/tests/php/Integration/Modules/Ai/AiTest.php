<?php
/**
 * The AI module against a mock provider: settings and keys, every feature route, the spend cap,
 * the usage log and "never auto-publish" (M3-T20…T28, T33, T39; EO-AI-001…010, EO-AI-013).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Ai;

use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Modules\Governance\BrandRules\BrandTermsRepository;

/**
 * Tests.
 *
 * @covers \EditorialOrbit\Modules\Ai\AiServiceProvider
 * @covers \EditorialOrbit\Modules\Ai\AiRunner
 * @covers \EditorialOrbit\Modules\Ai\SpendGuard
 * @covers \EditorialOrbit\Modules\Ai\UsageRepository
 * @covers \EditorialOrbit\Modules\Ai\AiTab
 * @covers \EditorialOrbit\Modules\Ai\Providers\AnthropicProvider
 * @covers \EditorialOrbit\Modules\Ai\Rest\AiController
 * @covers \EditorialOrbit\Modules\Ai\Rest\UsageController
 * @covers \EditorialOrbit\Modules\Ai\Rest\BrandVoiceController
 * @covers \EditorialOrbit\Modules\Ai\Rest\AltTextController
 * @covers \EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile
 * @covers \EditorialOrbit\Modules\Ai\BrandVoice\VoiceLearner
 */
final class AiTest extends AiTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'eorb_ai_usage' ) );
		wp_cache_flush();
		$this->constants = array();
	}

	/**
	 * A saved key is masked (last 4), stored encrypted, and never in a REST answer.
	 *
	 * @covers TC-AI-001j
	 * @covers TC-AI-001k
	 */
	public function test_key_is_write_only_and_encrypted(): void {
		$this->ai_on();
		$settings = $this->call( 'GET', '/settings/ai' );
		$this->assert_status( 200, $settings );
		$this->assertTrue( $settings->get_data()['secrets']['anthropic_key']['set'] );
		$this->assertSame( '7b2Q', $settings->get_data()['secrets']['anthropic_key']['last4'] );
		$this->assertStringNotContainsString( 'sk-ant-test', (string) wp_json_encode( $settings->get_data() ) );

		$stored = get_option( 'eorb_settings_ai' );
		$this->assertIsArray( $stored );
		$this->assertStringStartsWith( 'eo1:', $stored['anthropic_key'] );
		$this->assertStringNotContainsString( 'sk-ant-test', (string) wp_json_encode( $stored ) );
	}

	/**
	 * `EORB_ANTHROPIC_KEY` wins and locks the field.
	 *
	 * @covers TC-AI-001c
	 * @covers TC-AI-001d
	 */
	public function test_constant_key_locks_the_field(): void {
		$this->constants['EORB_ANTHROPIC_KEY'] = 'sk-ant-from-config-000000000000AbCd';
		$this->constants['EORB_OPENAI_KEY']    = 'sk-from-config-00000000000000WxYz';
		$this->ai_on( array( 'anthropic_key' => null ) );
		$settings = $this->call( 'GET', '/settings/ai' )->get_data();
		$this->assertSame( 'EORB_ANTHROPIC_KEY', $settings['locked']['anthropic_key'] );
		$this->assertSame( 'EORB_OPENAI_KEY', $settings['locked']['openai_key'] );
		$this->assertTrue( $settings['secrets']['anthropic_key']['locked'] );

		$this->mock( 200, self::claude( array( 'ok' => true ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/ai/test', array( 'provider' => 'anthropic' ) ) );
		$this->assertSame( 'sk-ant-from-config-000000000000AbCd', $this->sent[0]['args']['headers']['x-api-key'] );
	}

	/**
	 * A key encrypted under another key fails safe: "Re-enter your keys", no call.
	 *
	 * @covers TC-AI-001l
	 */
	public function test_unreadable_key_fails_safe(): void {
		$this->ai_on();
		$stored                  = get_option( 'eorb_settings_ai' );
		$stored['anthropic_key'] = 'eo1:deadbeef:' . base64_encode( str_repeat( 'x', 40 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a broken value.
		update_option( 'eorb_settings_ai', $stored );
		$this->container()->get( \EditorialOrbit\Providers\ProviderRegistry::class )->flush();

		$task     = $this->new_task( 'Lumen 3.0' );
		$response = $this->call(
			'POST',
			'/ai/seo',
			array(
				'task_id' => $task->id,
				'content' => '<p>' . self::words( 150 ) . '</p>',
			)
		);
		$this->assert_status( 400, $response );
		$this->assertStringContainsString( 'Re-enter your keys', $response->get_data()['message'] );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Settings, models and test need `eorb_manage_integrations`.
	 *
	 * @covers TC-AI-001m
	 * @covers TC-AI-008e
	 */
	public function test_people_without_integrations_are_refused(): void {
		$this->ai_on();
		wp_set_current_user( $this->approver );
		$this->assert_status( 403, $this->call( 'GET', '/settings/ai' ) );
		$this->assert_status( 403, $this->call( 'POST', '/ai/test' ) );
		$this->assert_status( 403, $this->call( 'GET', '/ai/models', array( 'provider' => 'anthropic' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assert_status( 403, $this->call( 'GET', '/ai/usage' ) );
		$this->assert_status( 403, $this->call( 'POST', '/ai/usage/export' ) );
	}

	/**
	 * WordPress core AI can't be chosen below WordPress 7.0; a negative cap is refused.
	 *
	 * @covers TC-AI-001f
	 * @covers TC-AI-001o
	 */
	public function test_core_ai_and_negative_cap_are_refused(): void {
		$this->ai_on();
		if ( version_compare( (string) get_bloginfo( 'version' ), '7.0-alpha', '<' ) ) {
			$this->assert_status( 400, $this->call( 'PUT', '/settings/ai', array( 'values' => array( 'provider' => 'wp_core' ) ) ) );
		}
		$negative = $this->call( 'PUT', '/settings/ai', array( 'values' => array( 'cap_value' => -5 ) ) );
		$this->assert_status( 400, $negative );
		$this->assertSame( 'Enter 0 or more.', $negative->get_data()['data']['params']['cap_value'] );
	}

	/**
	 * Test: connected with the model, else the provider's message.
	 *
	 * @covers TC-AI-001h
	 * @covers TC-AI-001i
	 */
	public function test_connection_test(): void {
		$this->ai_on();
		$this->mock( 200, self::claude( array( 'ok' => true ) ) );
		$ok = $this->call( 'POST', '/ai/test', array( 'provider' => 'anthropic' ) );
		$this->assert_status( 200, $ok );
		$this->assertTrue( $ok->get_data()['connected'] );
		$this->assertSame( 'claude-opus-5-5', $ok->get_data()['model'] );
		$this->assertSame( '2026-10-21', $this->sent[0]['args']['headers']['anthropic-version'] );
		$this->assertSame( 'json_schema', $this->sent[0]['body']['output_config']['format']['type'] );
		$this->assertArrayNotHasKey( 'temperature', $this->sent[0]['body'] );

		$this->mock(
			401,
			array(
				'type'  => 'error',
				'error' => array(
					'type'    => 'authentication_error',
					'message' => 'invalid x-api-key',
				),
			)
		);
		$bad = $this->call( 'POST', '/ai/test', array( 'provider' => 'anthropic' ) );
		$this->assert_status( 502, $bad );
		$this->assertSame( 'invalid x-api-key', $bad->get_data()['message'] );
	}

	/**
	 * SEO suggestions: titles, gaps, headings, links; logged with tokens and cost; nothing saved.
	 *
	 * @covers TC-AI-002
	 * @covers TC-AI-002o
	 * @covers TC-AI-008
	 * @covers TC-AI-009
	 */
	public function test_seo_suggestions(): void {
		$this->ai_on();
		$task   = $this->new_task( 'Introducing Lumen 3.0' );
		$linked = $this->published_post( array( 'post_title' => 'Lumen 2.0 release notes' ) );
		$before = get_post( (int) $task->post_id );
		$this->mock(
			200,
			self::claude(
				array(
					'titles'         => array( 'Lumen 3.0: faster editorial planning' ),
					'keyword_gaps'   => array( 'editorial calendar' ),
					'headings'       => array(
						array(
							'current'   => 'Intro',
							'suggested' => 'What is new in Lumen 3.0',
						),
					),
					'internal_links' => array(
						array(
							'post_id' => $linked,
							'anchor'  => 'release notes',
						),
						array(
							'post_id' => 999999,
							'anchor'  => 'made up',
						),
					),
					'status'         => 'publish',
				)
			)
		);
		$response = $this->call(
			'POST',
			'/ai/seo',
			array(
				'task_id' => $task->id,
				'title'   => 'Introducing Lumen 3.0',
				'content' => '<h2>Intro</h2><p>' . self::words( 250 ) . '</p>',
			)
		);
		$this->assert_status( 200, $response );
		$data = $response->get_data();
		$this->assertSame( array( 'Lumen 3.0: faster editorial planning' ), $data['suggestions']['titles'] );
		$this->assertCount( 1, $data['suggestions']['internal_links'] );
		$this->assertSame( $linked, $data['suggestions']['internal_links'][0]['post_id'] );
		$this->assertArrayNotHasKey( 'status', $data['suggestions'] );
		$this->assertSame( 0.014, $data['usage']['cost_usd'] );

		$after = get_post( (int) $task->post_id );
		$this->assertSame( $before->post_content, $after->post_content );
		$this->assertSame( $before->post_status, $after->post_status );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_ai_usage' ), ARRAY_A );
		$this->assertSame( 'seo', $row['feature'] );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( '1000', $row['input_tokens'] );
		$this->assertSame( (string) $task->id, $row['task_id'] );
		$this->assertSame(
			array( 'id', 'created_at', 'usage_month', 'user_id', 'feature', 'provider', 'model', 'input_tokens', 'output_tokens', 'cost_usd', 'status', 'error_code', 'duration_ms', 'post_id', 'task_id' ),
			array_keys( $row ),
			'No column for the prompt or the answer.'
		);
	}

	/**
	 * Under 100 words: refused before any call.
	 *
	 * @covers TC-AI-002b
	 * @covers TC-AI-006b
	 */
	public function test_short_text_is_refused_without_a_call(): void {
		$this->ai_on();
		$response = $this->call( 'POST', '/ai/seo', array( 'content' => '<p>' . self::words( 50 ) . '</p>' ) );
		$this->assert_status( 400, $response );
		$this->assertSame( 'eorb_too_short', $response->get_data()['code'] );
		$this->assert_status( 400, $this->call( 'POST', '/ai/meta-description', array( 'content' => '<p>' . self::words( 80 ) . '</p>' ) ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Yoast's focus keyword goes into the prompt.
	 *
	 * @covers TC-AI-002c
	 * @covers TC-AI-002e
	 */
	public function test_seo_uses_the_seo_plugin_keyword(): void {
		$this->ai_on();
		$post = self::factory()->post->create();
		update_post_meta( $post, '_yoast_wpseo_focuskw', 'real-time bi' );
		$this->mock( 200, self::claude( self::empty_seo() ) );
		$this->assert_status(
			200,
			$this->call(
				'POST',
				'/ai/seo',
				array(
					'post_id' => $post,
					'content' => '<p>' . self::words( 150 ) . '</p>',
				)
			)
		);
		$this->assertStringContainsString( 'Focus keyword: real-time bi', $this->sent[0]['body']['messages'][0]['content'][0]['text'] );
	}

	/**
	 * Invalid JSON is retried once (two rows), then fails; a timeout is logged with cost 0.
	 *
	 * @covers TC-AI-002h
	 * @covers TC-AI-002i
	 * @covers TC-AI-002j
	 */
	public function test_invalid_json_retry_and_timeout(): void {
		$this->ai_on();
		$body = array( 'content' => '<p>' . self::words( 150 ) . '</p>' );

		$this->mock( 200, self::claude( array(), 'end_turn', 'not json' ) );
		$this->mock( 200, self::claude( self::empty_seo() ) );
		$this->assert_status( 200, $this->call( 'POST', '/ai/seo', $body ) );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( 2, $this->count_rows( 'ai_usage', 'feature', 'seo' ) );

		$this->sent = array();
		$this->mock( 200, self::claude( array(), 'end_turn', '{"titles": 3}' ) );
		$this->mock( 200, self::claude( array(), 'end_turn', 'still not json' ) );
		$failed = $this->call( 'POST', '/ai/seo', $body );
		$this->assert_status( 502, $failed );
		$this->assertSame( 'eorb_ai_failed', $failed->get_data()['code'] );
		$this->assertCount( 2, $this->sent );

		$this->mock( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60000 milliseconds' ) );
		$timeout = $this->call( 'POST', '/ai/seo', $body );
		$this->assert_status( 502, $timeout );
		$this->assertSame( 'timeout', $timeout->get_data()['data']['provider_code'] );
		$this->assertSame( 60, $this->sent[ count( $this->sent ) - 1 ]['args']['timeout'] );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$last = $wpdb->get_row( $wpdb->prepare( 'SELECT status, cost_usd, error_code FROM %i ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_ai_usage' ), ARRAY_A );
		$this->assertSame( array( 'failed', '0.000000', 'timeout' ), array( $last['status'], $last['cost_usd'], $last['error_code'] ) );
	}

	/**
	 * Without `eorb_use_ai`: `403`.
	 *
	 * @covers TC-AI-002k
	 * @covers TC-AI-009k
	 */
	public function test_feature_needs_use_ai(): void {
		$this->ai_on();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assert_status( 403, $this->call( 'POST', '/ai/seo', array( 'content' => 'x' ) ) );
		wp_set_current_user( 0 );
		$this->assert_status( 401, $this->call( 'POST', '/ai/seo', array( 'content' => 'x' ) ) );
	}

	/**
	 * The 11th call in a minute: `429` with `Retry-After`, logged `refused_rate`, no call.
	 *
	 * @covers TC-AI-002l
	 */
	public function test_rate_limit(): void {
		$this->ai_on();
		$body = array( 'content' => '<p>' . self::words( 150 ) . '</p>' );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->mock( 200, self::claude( self::empty_seo() ) );
			$this->assert_status( 200, $this->call( 'POST', '/ai/seo', $body ) );
		}
		$refused = $this->call( 'POST', '/ai/seo', $body );
		$this->assert_status( 429, $refused );
		$this->assertArrayHasKey( 'Retry-After', $refused->get_headers() );
		$this->assertCount( 10, $this->sent );
		$this->assertSame( 1, $this->count_rows( 'ai_usage', 'status', 'refused_rate' ) );
	}

	/**
	 * Monthly cap: 80% notifies once; at 100% refused before the call.
	 *
	 * @covers TC-AI-007
	 * @covers TC-AI-007b
	 * @covers TC-AI-007c
	 */
	public function test_spend_cap(): void {
		$this->ai_on(
			array(
				'cap_type'  => 'cost',
				'cap_value' => 0.05,
			)
		);
		$fired = 0;
		add_action(
			'eorb_ai_cap_threshold',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$body = array( 'content' => '<p>' . self::words( 150 ) . '</p>' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->mock( 200, self::claude( self::empty_seo() ) );
			$this->assert_status( 200, $this->call( 'POST', '/ai/seo', $body ) );
			delete_transient( 'eorb_ai_lock_' . $this->admin . '_seo' );
		}
		$this->assertSame( 1, $fired, 'One warning a month.' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = %s AND user_id = %d', $wpdb->prefix . 'eorb_notifications', 'ai_cap_80', $this->admin ) ) );

		$this->mock( 200, self::claude( self::empty_seo() ) );
		$this->assert_status( 200, $this->call( 'POST', '/ai/seo', $body ) );
		$sent    = count( $this->sent );
		$refused = $this->call( 'POST', '/ai/seo', $body );
		$this->assert_status( 402, $refused );
		$this->assertSame( 'eorb_ai_cap_reached', $refused->get_data()['code'] );
		$this->assertSame( 'This month\'s AI limit has been reached.', $refused->get_data()['message'] );
		$this->assertCount( $sent, $this->sent );
		$this->assertSame( 1, $this->count_rows( 'ai_usage', 'status', 'refused_cap' ) );
	}

	/**
	 * Cost of 1,000 input and 500 output tokens from the price table.
	 *
	 * @covers TC-AI-007g
	 */
	public function test_price_table(): void {
		$prices = new \EditorialOrbit\Modules\Ai\PriceTable();
		$this->assertSame( 0.014, $prices->cost( 'anthropic', 'claude-opus-5-5', 1000, 500 ) );
		$this->assertSame( 0.007, $prices->cost( 'anthropic', 'claude-sonnet-5-5', 1000, 500 ) );
		$this->assertSame( 0.0, $prices->cost( 'openai', 'unknown-model', 1000, 500 ) );
	}

	/**
	 * The brand check: blocked and preferred terms locally first, then AI issues; only the
	 * selection is sent; `mode: local` makes no call.
	 *
	 * @covers TC-AI-004b
	 * @covers TC-AI-004g
	 * @covers TC-AI-004i
	 * @covers TC-AI-010c
	 */
	public function test_brand_check(): void {
		$this->ai_on();
		$terms = new BrandTermsRepository();
		$terms->upsert( BrandTermsRepository::BLOCKED, 'cheap', 'Off-brand', 'affordable', $this->admin );
		$terms->upsert( BrandTermsRepository::PREFERRED, 'sign up', 'sign-up', '', $this->admin );

		$local = $this->call(
			'POST',
			'/ai/brand-check',
			array(
				'content' => '<p>A cheap tool. Please sign up today.</p>',
				'mode'    => 'local',
			)
		);
		$this->assert_status( 200, $local );
		$this->assertSame( array( 'blocked_term', 'preferred_term' ), array_column( $local->get_data()['issues'], 'source' ) );
		$this->assertSame( 'Use sign-up', $local->get_data()['issues'][1]['rule'] );
		$this->assertSame( array(), $this->sent );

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
		$full = $this->call(
			'POST',
			'/ai/brand-check',
			array(
				'content'   => '<p>A cheap tool. Awesome sauce. Secret paragraph.</p>',
				'selection' => 'A cheap tool. Awesome sauce.',
			)
		);
		$this->assert_status( 200, $full );
		$this->assertSame( array( 'blocked_term', 'ai' ), array_column( $full->get_data()['issues'], 'source' ) );
		$this->assertStringNotContainsString( 'Secret paragraph', (string) wp_json_encode( $this->sent[0]['body'] ) );
	}

	/**
	 * The brief draft asks only for the empty sections; missing title refused.
	 *
	 * @covers TC-AI-003b
	 * @covers TC-AI-003f
	 */
	public function test_brief_draft_fills_only_empty_sections(): void {
		if ( ! $this->container()->has( \EditorialOrbit\Modules\Briefs\BriefTemplates::class ) ) {
			$this->markTestSkipped( 'Briefs module off.' );
		}
		$this->ai_on();
		$task = $this->new_task( 'Introducing Lumen 3.0' );
		$this->mock(
			200,
			self::claude(
				array(
					'sections' => array(
						'objective' => 'Explain the launch.',
						'audience'  => 'Should never be used.',
					),
				)
			)
		);
		$response = $this->call(
			'POST',
			'/ai/brief',
			array(
				'task_id'         => $task->id,
				'sections_filled' => array( 'audience' ),
			)
		);
		$this->assert_status( 200, $response );
		$this->assertArrayNotHasKey( 'audience', $response->get_data()['sections'] );
		$this->assertSame( 'Explain the launch.', $response->get_data()['sections']['objective'] );
		$schema = $this->sent[0]['body']['output_config']['format']['schema']['properties']['sections'];
		$this->assertArrayNotHasKey( 'audience', (array) $schema['properties'] );
	}

	/**
	 * Meta description options are at most 155 characters with their length.
	 *
	 * @covers TC-AI-006
	 */
	public function test_meta_description_options(): void {
		$this->ai_on();
		$this->mock( 200, self::claude( array( 'options' => array( str_repeat( 'Plan better content. ', 12 ), 'Short and clear.' ) ) ) );
		$response = $this->call( 'POST', '/ai/meta-description', array( 'content' => '<p>' . self::words( 150 ) . '</p>' ) );
		$this->assert_status( 200, $response );
		foreach ( $response->get_data()['options'] as $option ) {
			$this->assertLessThanOrEqual( 155, mb_strlen( $option['text'] ) );
			$this->assertSame( mb_strlen( $option['text'] ), $option['length'] );
		}
	}

	/**
	 * Alt text: trimmed to 125; bulk refuses 51 images.
	 *
	 * @covers TC-AI-005c
	 * @covers TC-AI-005f
	 * @covers TC-AI-009d
	 */
	public function test_alt_text_limits(): void {
		$data = Schemas::conform(
			Schemas::get( 'eorb_alt_text' ),
			array(
				'alt_text' => str_repeat( 'A red bicycle leaning on a wall ', 6 ),
				'status'   => 'publish',
				'assignee' => 3,
			)
		);
		$this->assertLessThanOrEqual( 125, mb_strlen( $data['alt_text'] ) );
		$this->assertSame( array( 'alt_text' ), array_keys( $data ) );

		$this->ai_on();
		$this->assert_status( 400, $this->call( 'POST', '/ai/alt-text/bulk', array( 'attachment_ids' => range( 1, 51 ) ) ) );
	}

	/**
	 * Decisions: `204` and an `ai.decision` entry; an accepted brief section and meta
	 * description are logged by name.
	 *
	 * @covers TC-AI-009e
	 * @covers TC-AI-003c
	 * @covers TC-AI-006g
	 */
	public function test_decisions_are_logged(): void {
		$this->ai_on();
		$task     = $this->new_task( 'Lumen' );
		$response = $this->call(
			'POST',
			'/ai/decisions',
			array(
				'feature'  => 'seo',
				'decision' => 'rejected',
				'task_id'  => $task->id,
			)
		);
		$this->assert_status( 204, $response );
		$this->assertSame( 1, $this->count_rows( 'activity', 'action', 'ai.decision' ) );

		foreach ( array(
			'brief'            => 'brief.ai_accepted',
			'meta_description' => 'ai.meta_accepted',
		) as $feature => $action ) {
			$this->assert_status(
				204,
				$this->call(
					'POST',
					'/ai/decisions',
					array(
						'feature'  => $feature,
						'decision' => 'accepted',
						'task_id'  => $task->id,
						'chars'    => 40,
					)
				)
			);
			$this->assertSame( 1, $this->count_rows( 'activity', 'action', $action ), $action );
		}
	}

	/**
	 * The brand voice: saved with tone, guidelines and preferred terms; a 6th tone and 5,001
	 * characters are refused; logged; read by the prompts.
	 *
	 * @covers TC-AI-010
	 * @covers TC-AI-010b
	 * @covers TC-AI-004c
	 */
	public function test_brand_voice_profile(): void {
		$this->ai_on();
		$saved = $this->call(
			'PUT',
			'/ai/brand-voice',
			array(
				'tone'            => array( 'clear', 'warm' ),
				'tone_notes'      => 'Never pushy',
				'audience'        => 'Editors at large companies',
				'guidelines'      => 'Short sentences.',
				'preferred_terms' => array(
					array(
						'term'        => 'sign up',
						'replacement' => 'sign-up',
					),
				),
			)
		);
		$this->assert_status( 200, $saved );
		$this->assertSame( array( 'clear', 'warm' ), $saved->get_data()['tone'] );
		$this->assertSame( 'sign-up', $saved->get_data()['preferred_terms'][0]['replacement'] );
		$this->assertSame( 1, $this->count_rows( 'activity', 'action', 'brand_voice.updated' ) );

		$this->assert_status( 400, $this->call( 'PUT', '/ai/brand-voice', array( 'tone' => array( 'clear', 'warm', 'formal', 'calm', 'bold', 'direct' ) ) ) );
		$long = $this->call( 'PUT', '/ai/brand-voice', array( 'guidelines' => str_repeat( 'x', 5001 ) ) );
		$this->assert_status( 400, $long );
		$this->assertArrayHasKey( 'guidelines', $long->get_data()['data']['params'] );

		$this->mock( 200, self::claude( array( 'options' => array( 'One.' ) ) ) );
		$this->call( 'POST', '/ai/meta-description', array( 'content' => '<p>' . self::words( 150 ) . '</p>' ) );
		$this->assertStringContainsString( 'Editors at large companies', $this->sent[0]['body']['system'] );
		$this->assertStringContainsString( 'sign up → sign-up', $this->sent[0]['body']['system'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assert_status( 403, $this->call( 'PUT', '/ai/brand-voice', array( 'tone' => array( 'clear' ) ) ) );
	}

	/**
	 * A brand voice saved as a string before reads as guidelines.
	 *
	 * @covers TC-AI-010d
	 */
	public function test_old_string_brand_voice_is_migrated(): void {
		$voice = \EditorialOrbit\Modules\Ai\AiTab::normalize_voice( 'Write like a friend.' );
		$this->assertSame( 'Write like a friend.', $voice['guidelines'] );
		$this->assertSame( array(), $voice['tone'] );
	}

	/**
	 * Learn from posts: 3–5 posts, 300+ words each, ≤ 6,000 words sent, logged as
	 * `brand_voice_learn`.
	 *
	 * @covers TC-AI-013c
	 * @covers TC-AI-013d
	 */
	public function test_learn_from_posts(): void {
		$this->ai_on();
		$long  = array();
		$words = array( 3000, 2500, 1500, 1000, 1000 );
		foreach ( $words as $count ) {
			$long[] = $this->published_post( array( 'post_content' => '<p>' . self::words( $count ) . '</p>' ) );
		}
		$short = $this->published_post( array( 'post_content' => '<p>' . self::words( 200 ) . '</p>' ) );

		$this->assert_status( 400, $this->call( 'POST', '/ai/brand-voice/learn', array( 'post_ids' => array_slice( $long, 0, 2 ) ) ) );
		$this->assert_status( 400, $this->call( 'POST', '/ai/brand-voice/learn', array( 'post_ids' => array_merge( $long, array( $short ) ) ) ) );
		$too_short = $this->call( 'POST', '/ai/brand-voice/learn', array( 'post_ids' => array( $long[0], $long[1], $short ) ) );
		$this->assert_status( 400, $too_short );
		$this->assertSame( 'Pick a longer post (300 words or more).', $too_short->get_data()['message'] );

		$this->mock(
			200,
			self::claude(
				array(
					'tone'            => array( 'clear', 'sassy' ),
					'audience'        => 'Editors',
					'do'              => array( 'Short sentences' ),
					'dont'            => array( 'Hype' ),
					'preferred_terms' => array(),
				)
			)
		);
		$learned = $this->call( 'POST', '/ai/brand-voice/learn', array( 'post_ids' => $long ) );
		$this->assert_status( 200, $learned );
		$this->assertSame( array( 'clear' ), $learned->get_data()['suggestions']['tone'] );
		$sent_words = str_word_count( $this->sent[0]['body']['messages'][0]['content'][0]['text'] );
		$this->assertLessThanOrEqual( 6000 + 60, $sent_words );
		$this->assertSame( 1, $this->count_rows( 'ai_usage', 'feature', 'brand_voice_learn' ) );
	}

	/**
	 * An empty SEO answer.
	 *
	 * @return array<string, mixed>
	 */
	private static function empty_seo(): array {
		return array(
			'titles'         => array(),
			'keyword_gaps'   => array(),
			'headings'       => array(),
			'internal_links' => array(),
		);
	}

	/**
	 * Bulk alt text: images with alt text or a pending suggestion are skipped; the rest get a
	 * pending suggestion; accepting one (edited) writes it and logs the decision.
	 *
	 * @covers TC-AI-005e
	 * @covers TC-AI-005g
	 */
	public function test_bulk_alt_text_and_review(): void {
		$this->ai_on();
		$file  = DIR_TESTDATA . '/images/canola.jpg';
		$fresh = (int) self::factory()->attachment->create_upload_object( $file );
		$has   = (int) self::factory()->attachment->create_upload_object( $file );
		$wait  = (int) self::factory()->attachment->create_upload_object( $file );
		update_post_meta( $has, '_wp_attachment_image_alt', 'A field of yellow flowers' );
		update_post_meta(
			$wait,
			\EditorialOrbit\Modules\Ai\Features\AltText::PENDING_META,
			array(
				'status'     => 'pending',
				'suggestion' => 'Already waiting',
			)
		);

		$this->mock( 200, self::claude( array( 'alt_text' => 'Yellow canola flowers under a blue sky' ) ) );
		( $this->container()->get( \EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob::class ) )->run(
			array(
				'ids'     => array( $fresh, $has, $wait ),
				'user_id' => $this->admin,
			)
		);
		$this->assertCount( 1, $this->sent, 'Only the image without alt text or a pending suggestion.' );
		$this->assertSame( 'image', $this->sent[0]['body']['messages'][0]['content'][0]['type'] );

		$pending = $this->call( 'GET', '/ai/alt-text/pending' )->get_data();
		$this->assertContains( $fresh, array_column( $pending, 'attachment_id' ) );

		$accepted = $this->call(
			'POST',
			'/ai/alt-text/pending/' . $fresh,
			array(
				'decision' => 'accept',
				'alt_text' => 'Canola flowers in bloom',
			)
		);
		$this->assert_status( 200, $accepted );
		$this->assertSame( 'Canola flowers in bloom', get_post_meta( $fresh, '_wp_attachment_image_alt', true ) );
		$this->assertSame( '', get_post_meta( $fresh, \EditorialOrbit\Modules\Ai\Features\AltText::PENDING_META, true ) );
		$this->assertSame( 1, $this->count_rows( 'activity', 'action', 'ai.decision' ) );

		$this->assert_status( 200, $this->call( 'POST', '/ai/alt-text/pending/' . $wait, array( 'decision' => 'reject' ) ) );
		$this->assertSame( '', get_post_meta( $wait, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * The review screen gets the person's bulk request ("Writing descriptions: n of 30") from
	 * `X-EO-Job-Done` and `X-EO-Job-Total`; every batch counts its images, even one the cap stopped.
	 *
	 * @covers TC-AI-005d
	 */
	public function test_bulk_alt_text_job_progress(): void {
		$this->ai_on();
		$file = DIR_TESTDATA . '/images/canola.jpg';
		$ids  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$ids[] = (int) self::factory()->attachment->create_upload_object( $file );
		}
		$jobs = $this->container()->get( \EditorialOrbit\Core\Jobs\JobScheduler::class );
		$jobs->unschedule_matching( \EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob::HOOK, array(), 'ai' );

		$this->assert_status( 202, $this->call( 'POST', '/ai/alt-text/bulk', array( 'attachment_ids' => $ids ) ) );
		$pending = $jobs->pending( \EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob::HOOK, array(), 'ai' );
		$this->assertCount( 2, $pending, 'One job per 5 images.' );

		$list = $this->call( 'GET', '/ai/alt-text/pending' );
		$this->assertSame( '0', $list->get_headers()['X-EO-Job-Done'] );
		$this->assertSame( '7', $list->get_headers()['X-EO-Job-Total'] );

		$this->mock( 200, self::claude( array( 'alt_text' => 'Yellow canola flowers under a blue sky' ) ) );
		$batches = array_values( $pending );
		$this->container()->get( \EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob::class )->run( $batches[0]['payload'] );
		$list = $this->call( 'GET', '/ai/alt-text/pending' );
		$this->assertSame( '5', $list->get_headers()['X-EO-Job-Done'] );

		$this->container()->get( \EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob::class )->run( $batches[1]['payload'] );
		$this->assertSame( '7', $this->call( 'GET', '/ai/alt-text/pending' )->get_headers()['X-EO-Job-Done'] );
		$jobs->unschedule_matching( \EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob::HOOK, array(), 'ai' );
	}
}
