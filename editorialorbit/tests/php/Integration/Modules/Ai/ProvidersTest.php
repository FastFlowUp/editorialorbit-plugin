<?php
/**
 * The OpenAI, EditorialOrbit Cloud and WordPress core AI providers against mocks (M3-T21).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Ai;

use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Ai\AiSettings;
use EditorialOrbit\Modules\Ai\Providers\AnthropicProvider;
use EditorialOrbit\Modules\Ai\Providers\CloudAiProvider;
use EditorialOrbit\Modules\Ai\Providers\OpenAiProvider;
use EditorialOrbit\Modules\Ai\Providers\WpCoreAiProvider;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Modules\Cloud\CloudClient;
use EditorialOrbit\Modules\Cloud\CloudResult;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Providers\Contracts\AiRequest;
use EditorialOrbit\Providers\Contracts\ProviderException;

/**
 * Tests.
 *
 * @covers \EditorialOrbit\Modules\Ai\Providers\OpenAiProvider
 * @covers \EditorialOrbit\Modules\Ai\Providers\CloudAiProvider
 * @covers \EditorialOrbit\Modules\Ai\Providers\WpCoreAiProvider
 * @covers \EditorialOrbit\Modules\Ai\Providers\AnthropicProvider
 */
final class ProvidersTest extends AiTestCase {

	/**
	 * The ping request.
	 *
	 * @param string $model Model.
	 */
	private static function ping( string $model ): AiRequest {
		return new AiRequest( 'test', $model, 'System.', 'User.', Schemas::get( 'eorb_ping' ), 'eorb_ping' );
	}

	/**
	 * OpenAI: the Responses API with a strict schema and `store: false`; text and refusals read.
	 *
	 * @covers TC-AI-001b
	 */
	public function test_openai_responses_api(): void {
		$provider = new OpenAiProvider( static fn(): string => 'sk-test-0000000000000000', static fn(): string => 'medium', static function (): void {} );
		$this->mock(
			200,
			array(
				'status' => 'completed',
				'model'  => 'gpt-5-mini',
				'output' => array(
					array(
						'type'    => 'message',
						'content' => array(
							array(
								'type' => 'output_text',
								'text' => '{"ok":true}',
							),
						),
					),
				),
				'usage'  => array(
					'input_tokens'  => 20,
					'output_tokens' => 5,
				),
			)
		);
		$result = $provider->complete( self::ping( 'gpt-5-mini' ) );
		$this->assertTrue( $result->data['ok'] );
		$this->assertSame( 'https://api.openai.com/v1/responses', $this->sent[0]['url'] );
		$this->assertFalse( $this->sent[0]['body']['store'] );
		$this->assertTrue( $this->sent[0]['body']['text']['format']['strict'] );
		$this->assertSame( 'Bearer sk-test-0000000000000000', $this->sent[0]['args']['headers']['Authorization'] );

		$this->mock(
			200,
			array(
				'status' => 'completed',
				'output' => array(
					array(
						'type'    => 'message',
						'content' => array(
							array(
								'type'    => 'refusal',
								'refusal' => 'No.',
							),
						),
					),
				),
			)
		);
		try {
			$provider->complete( self::ping( 'gpt-5-mini' ) );
			$this->fail( 'A refusal throws.' );
		} catch ( ProviderException $error ) {
			$this->assertSame( 'refusal', $error->provider_code );
		}

		$this->mock(
			200,
			array(
				'data' => array(
					array( 'id' => 'gpt-5-mini' ),
					array( 'id' => 'gpt-4o-realtime-preview' ),
					array( 'id' => 'dall-e-3' ),
				),
			)
		);
		$this->assertSame( array( 'gpt-5-mini' ), array_column( $provider->fetch_models(), 'id' ) );
	}

	/**
	 * Anthropic: `max_tokens` is retried once with twice the limit; overload once after a wait;
	 * Opus 5.5 opts into refusal fallbacks.
	 */
	public function test_anthropic_retries_and_fallbacks(): void {
		$waits    = array();
		$provider = new AnthropicProvider(
			static fn(): string => 'sk-ant-test-000000000000',
			static fn(): string => 'low',
			static function ( int $seconds ) use ( &$waits ): void {
				$waits[] = $seconds;
			}
		);
		$this->mock( 529, array( 'error' => array( 'message' => 'Overloaded' ) ) );
		$this->mock( 200, self::claude( array(), 'max_tokens', '{"ok":' ) );
		$this->mock( 200, self::claude( array( 'ok' => true ) ) );
		$result = $provider->complete( self::ping( 'claude-opus-5-5' ) );
		$this->assertTrue( $result->data['ok'] );
		$this->assertSame( array( 2 ), $waits );
		$this->assertSame( 4096, $this->sent[2]['body']['max_tokens'] );
		$this->assertSame( 'default', $this->sent[0]['body']['fallbacks'] );
		$this->assertSame( AnthropicProvider::FALLBACK, $this->sent[0]['args']['headers']['anthropic-beta'] );
		$this->assertSame( 'low', $this->sent[0]['body']['output_config']['effort'] );
		$this->assertSame( 2000, $provider->usage()->input_tokens );

		$this->mock( 200, self::claude( array(), 'refusal', '' ) );
		try {
			$provider->complete( self::ping( 'claude-haiku-5-5' ) );
			$this->fail( 'A refusal throws.' );
		} catch ( ProviderException $error ) {
			$this->assertSame( 'refusal', $error->provider_code );
			$this->assertArrayNotHasKey( 'fallbacks', $this->sent[3]['body'] );
		}
	}

	/**
	 * Cloud: `POST /v1/ai/run` with the task and "Best quality"; credits exhausted and no plan
	 * map to their errors; no images.
	 */
	public function test_cloud_provider_contract(): void {
		$client   = new FakeCloudClient();
		$provider = new CloudAiProvider( static fn(): CloudClient => $client );
		$this->assertTrue( $provider->is_available() );

		$client->answers[] = new CloudResult(
			'ok',
			200,
			'',
			'',
			array(
				'text'         => '{"ok": true}',
				'model'        => 'claude-opus-5-5',
				'credits_used' => 3,
				'credits'      => array( 'left' => 447 ),
				'stop_reason'  => 'end_turn',
			)
		);
		$result            = $provider->complete( new AiRequest( 'seo', 'best', 'System.', 'User.', Schemas::get( 'eorb_ping' ), 'eorb_ping' ) );
		$this->assertTrue( $result->data['ok'] );
		$this->assertSame( 'claude-opus-5-5', $result->model );
		$this->assertSame( array( 'left' => 447 ), $provider->credits() );
		$this->assertSame( array( 'POST', '/v1/ai/run' ), array( $client->calls[0][0], $client->calls[0][1] ) );
		$body = $client->calls[0][2];
		$this->assertSame( 'seo_suggestions', $body['task'] );
		$this->assertSame( 'best', $body['quality'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $body['request_id'] );
		$this->assertStringContainsString( 'JSON Schema', $body['messages'][0]['content'] );

		$client->answers[] = new CloudResult( 'rejected', 402, 'eorb_ai_credits_exhausted', 'No credits', array() );
		try {
			$provider->complete( self::ping( 'standard' ) );
			$this->fail( 'No credits throws.' );
		} catch ( ProviderException $error ) {
			$this->assertSame( 'credits_exhausted', $error->provider_code );
		}
		$this->assertSame( 'quick_check', $client->calls[1][2]['task'] );
		$this->assertArrayNotHasKey( 'quality', $client->calls[1][2] );

		$client->answers[] = new CloudResult( 'no_plan', 402, 'eorb_cloud_no_plan', 'No plan', array() );
		try {
			$provider->complete( self::ping( 'standard' ) );
			$this->fail( 'No plan throws.' );
		} catch ( ProviderException $error ) {
			$this->assertSame( 'no_plan', $error->provider_code );
		}

		try {
			$provider->complete( new AiRequest( 'alt_text', 'standard', 'S', 'U', Schemas::get( 'eorb_alt_text' ), 'eorb_alt_text', array( 'url' => 'https://x.test/a.jpg' ) ) );
			$this->fail( 'Images throw.' );
		} catch ( ProviderException $error ) {
			$this->assertSame( 'unsupported_images', $error->provider_code );
		}
	}

	/**
	 * Managed AI in the panels: the balance the cloud gives is kept for the AI panels, the pause
	 * at zero says until when (with **Add credits** for administrators) and each action shows
	 * its cost before it runs.
	 *
	 * @covers TC-CLD-025
	 * @covers TC-CLD-026
	 */
	public function test_cloud_credits_reach_the_panels(): void {
		$client   = new FakeCloudClient();
		$provider = new CloudAiProvider( static fn(): CloudClient => $client );
		$settings = $client->settings();
		$this->assertInstanceOf( CloudSettings::class, $settings );
		$settings->update(
			array(
				'summary' => array(
					'credits' => array(
						'left'      => 1200,
						'pack_left' => 0,
					),
				),
			)
		);

		$client->answers[] = new CloudResult(
			'ok',
			200,
			'',
			'',
			array(
				'text'        => '{"ok": true}',
				'model'       => 'gpt-6.2-sol',
				'credits'     => array(
					'left'         => 1199,
					'monthly_left' => 1199,
					'pack_left'    => 0,
					'resets_at'    => '2027-01-01T00:00:00.000Z',
				),
				'stop_reason' => 'end_turn',
			)
		);
		$provider->complete( self::ping( 'standard' ) );
		$this->assertSame( 1199, $settings->summary()['credits']['left'] );
		$this->assertSame( '2027-01-01T00:00:00.000Z', $settings->summary()['credits']['resets_at'] );

		$client->answers[] = new CloudResult(
			'rejected',
			402,
			'eorb_ai_credits_exhausted',
			'No credits',
			array(
				'code'    => 'eorb_ai_credits_exhausted',
				'message' => 'No credits',
				'data'    => array(
					'status'    => 402,
					'resets_at' => '2027-01-01T00:00:00.000Z',
				),
			)
		);
		try {
			$provider->complete( self::ping( 'standard' ) );
			$this->fail( 'No credits throws.' );
		} catch ( ProviderException $error ) {
			$this->assertSame( 'credits_exhausted', $error->provider_code );
			$this->assertSame(
				sprintf( 'You’ve used this month’s AI credits. AI is paused until %s or until you add credits.', wp_date( (string) get_option( 'date_format' ), strtotime( '2027-01-01T00:00:00Z' ) ) ),
				$error->getMessage()
			);
		}
		$this->assertStringContainsString( 'until next month', CloudAiProvider::exhausted_message( new CloudResult( 'rejected', 402, 'eorb_ai_credits_exhausted', '', array() ) ) );

		$costs = CloudAiProvider::costs( new AiSettings( $this->container()->get( SettingsRepository::class ) ) );
		$this->assertSame( 1.0, $costs['seo'] );
		$this->assertSame( 1.0, $costs['geo_tips'] );
		$settings->update( array( 'summary' => null ) );
	}

	/**
	 * Core AI: hidden below WordPress 7.0 or without the entry point.
	 *
	 * @covers TC-AI-001f
	 * @covers TC-AI-001g
	 */
	public function test_core_ai_availability(): void {
		$this->assertFalse( ( new WpCoreAiProvider( static fn(): string => '6.9' ) )->is_available() );
		$this->assertSame( function_exists( WpCoreAiProvider::FUNCTION ), ( new WpCoreAiProvider( static fn(): string => '7.0' ) )->is_available() );
	}

	/**
	 * WordPress AI is offered from WordPress 7.0 with its AI client only; on 6.9 Settings › AI
	 * shows it disabled with "Requires WordPress 7.0+" (the screen half is a Jest case).
	 *
	 * @covers TC-SET-010b
	 */
	public function test_wordpress_ai_needs_seven_point_oh(): void {
		$this->assertFalse( WpCoreAiProvider::supported( '6.9.12' ) );
		$this->assertFalse( WpCoreAiProvider::supported( '6.9' ) );
		$this->assertSame( function_exists( WpCoreAiProvider::FUNCTION ), WpCoreAiProvider::supported( '7.0' ) );
	}
}

/**
 * A CloudClient that records calls and answers from a queue.
 */
final class FakeCloudClient extends CloudClient {

	/**
	 * Calls: `[method, path, body]`.
	 *
	 * @var list<array{0: string, 1: string, 2: array<mixed>|null}>
	 */
	public array $calls = array();

	/**
	 * Answers.
	 *
	 * @var list<CloudResult>
	 */
	public array $answers = array();

	public function __construct() {
		parent::__construct( new FakeCloudSettings(), static fn(): string => 'production' );
	}

	/**
	 * Record and answer.
	 *
	 * @param string            $method  Method.
	 * @param string            $path    Path.
	 * @param array<mixed>|null $body    Body.
	 * @param array<mixed>      $query   Query.
	 * @param int               $timeout Timeout.
	 */
	public function request( string $method, string $path, ?array $body = null, array $query = array(), int $timeout = self::TIMEOUT ): CloudResult {
		$this->calls[] = array( $method, $path, $body );

		return array_shift( $this->answers ) ?? CloudResult::not_connected();
	}
}

/**
 * Connected settings with managed AI on.
 */
final class FakeCloudSettings extends CloudSettings {

	/**
	 * Connected.
	 */
	public function is_connected(): bool {
		return true;
	}

	/**
	 * A serving plan.
	 */
	public function serving(): bool {
		return true;
	}

	/**
	 * Every service on.
	 *
	 * @param string $service Service.
	 */
	public function service_enabled( string $service ): bool {
		return true;
	}
}
