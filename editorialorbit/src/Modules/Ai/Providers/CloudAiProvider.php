<?php
/**
 * Managed AI through EditorialOrbit Cloud, paid in credits (ADR-024, R400, cloud.md §10.6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Providers;

use Closure;
use EditorialOrbit\Modules\Ai\AiSettings;
use EditorialOrbit\Modules\Ai\PriceTable;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Modules\Cloud\CloudClient;
use EditorialOrbit\Modules\Cloud\CloudResult;
use EditorialOrbit\Modules\Cloud\CloudService;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Providers\Contracts\AiProvider;
use EditorialOrbit\Providers\Contracts\AiRequest;
use EditorialOrbit\Providers\Contracts\AiResult;
use EditorialOrbit\Providers\Contracts\AiUsage;
use EditorialOrbit\Providers\Contracts\ProviderException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- provider errors become REST errors sent as JSON.

/**
 * `POST /v1/ai/run` through the signed CloudClient (EO1, answers verified against the pinned
 * cloud key). No vendor key on the site; the cloud picks the model and meters credits:
 *
 * | Feature | `task` | Credits, model |
 * |---|---|---|
 * | `seo` | `seo_suggestions` | 1, OpenAI gpt-6.2-sol |
 * | `brief` | `brief` | 1, OpenAI gpt-6.2-sol |
 * | `brand_check`, `meta_description`, `featured_image`, `geo_tips`, `brand_voice_learn` | `standard` | 1, OpenAI gpt-6.2-sol |
 * | `test` | `quick_check` | 0.2, OpenAI gpt-6-luna |
 *
 * The model choice per feature is `standard` or `best` ("Best quality": `quality: "best"`,
 * 4 credits on OpenAI gpt-6.2-astra, 10 on a full draft or a long document; R836, R840). The contract carries text only, so alt text (which needs the
 * image) isn't offered through the cloud. The schema is part of the prompt and the answer is
 * checked here. Credits aren't dollars: the usage log keeps tokens 0 and cost 0 for cloud
 * calls and the cloud keeps the metering (R472).
 *
 * Errors: `402 eorb_ai_credits_exhausted` → `credits_exhausted`; `422 eorb_ai_refused` →
 * `refusal`; `502 eorb_ai_provider_failed` or no answer → `overloaded`; not connected, no
 * plan or the service switched off → `not_connected`, `no_plan`, `service_off`.
 */
final class CloudAiProvider implements AiProvider {

	public const ID = 'cloud';

	/**
	 * Where an Owner buys an extra pack of credits (EO-CLD-027).
	 */
	public const ADD_CREDITS_URL = 'https://editorialorbit.com/account/billing';

	/**
	 * Feature → cloud task.
	 */
	public const TASKS = array(
		'seo'               => 'seo_suggestions',
		'brief'             => 'brief',
		'brand_check'       => 'standard',
		'meta_description'  => 'standard',
		'featured_image'    => 'standard',
		'geo_tips'          => 'standard',
		'brand_voice_learn' => 'standard',
		'test'              => 'quick_check',
	);

	/**
	 * Usage of the last call.
	 *
	 * @var AiUsage
	 */
	private AiUsage $last_usage;

	/**
	 * Credits left after the last call (`{left, monthly_left, …}`), when the cloud said.
	 *
	 * @var array<string, mixed>
	 */
	private array $credits = array();

	/**
	 * Build it.
	 *
	 * @param Closure $client `fn(): ?CloudClient`.
	 * @phpstan-param Closure(): ?CloudClient $client
	 */
	public function __construct( private Closure $client ) {
		$this->last_usage = new AiUsage( 0, 0, 0.0 );
	}

	/**
	 * `cloud`.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Connected, with a serving plan and managed AI switched on.
	 */
	public function is_available(): bool {
		$client = ( $this->client )();
		if ( ! $client instanceof CloudClient ) {
			return false;
		}
		$settings = $client->settings();

		return $settings instanceof CloudSettings && $settings->is_connected() && $settings->serving() && $settings->service_enabled( 'managed_ai' );
	}

	/**
	 * Standard and Best quality.
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 */
	public function models(): array {
		return array(
			array(
				'id'              => 'standard',
				'name'            => __( 'Standard (OpenAI gpt-6.2-sol, 1 credit)', 'editorialorbit' ),
				'supports_images' => false,
			),
			array(
				'id'              => 'best',
				'name'            => __( 'Best quality (OpenAI gpt-6.2-astra, 4 credits; 10 for a full draft or long document)', 'editorialorbit' ),
				'supports_images' => false,
			),
		);
	}

	/**
	 * Credits per action shown before it runs ("Uses 1 credit", EO-CLD-025): 4 for "Best
	 * quality", 1 otherwise (a long document can cost 3 or 10; the cloud decides, R840).
	 *
	 * @param AiSettings $settings AI settings (the model chosen per feature).
	 * @return array<string, float> Feature => credits.
	 */
	public static function costs( AiSettings $settings ): array {
		$out = array();
		foreach ( array( 'seo', 'brief', 'brand_check', 'meta_description', 'geo_tips', 'featured_image' ) as $feature ) {
			$out[ $feature ] = 'best' === $settings->model( $feature, self::ID ) ? PriceTable::CLOUD_CREDITS['best'] : PriceTable::CLOUD_CREDITS['standard'];
		}

		return $out;
	}

	/**
	 * Usage of the last call.
	 */
	public function usage(): AiUsage {
		return $this->last_usage;
	}

	/**
	 * Credits left after the last call.
	 *
	 * @return array<string, mixed>
	 */
	public function credits(): array {
		return $this->credits;
	}

	/**
	 * One request through the cloud.
	 *
	 * @param AiRequest $request Request.
	 * @throws ProviderException See the class comment; `invalid_json` when the answer doesn't match the schema.
	 */
	public function complete( AiRequest $request ): AiResult {
		$this->last_usage = new AiUsage( 0, 0, 0.0 );
		if ( $request->has_images() ) {
			throw new ProviderException( __( 'Your selected model can\'t read images.', 'editorialorbit' ), 'unsupported_images' );
		}
		$client = ( $this->client )();
		if ( ! $client instanceof CloudClient ) {
			throw new ProviderException( __( 'Connect this site to EditorialOrbit Cloud in Settings first.', 'editorialorbit' ), 'not_connected' );
		}

		$started = microtime( true );
		$body    = array(
			'request_id' => wp_generate_uuid4(),
			'task'       => self::TASKS[ $request->feature ] ?? 'standard',
			'system'     => $request->system,
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => $request->user . "\n\nReturn only JSON that matches this JSON Schema, with no other text:\n" . wp_json_encode( Schemas::wire( $request->schema ) ),
				),
			),
			'max_tokens' => $request->max_output_tokens,
		);
		if ( 'best' === $request->model ) {
			$body['quality'] = 'best';
		}

		$result = $client->request( 'POST', '/v1/ai/run', $body, array(), max( 30, $request->timeout ) );
		if ( ! $result->ok() ) {
			$error = self::failure( $result );
			throw $error;
		}

		$answer        = $result->body();
		$this->credits = is_array( $answer['credits'] ?? null ) ? $answer['credits'] : array();
		self::remember_credits( $client, $this->credits );
		$model = is_string( $answer['model'] ?? null ) ? $answer['model'] : $request->model;
		if ( 'refusal' === ( $answer['stop_reason'] ?? '' ) ) {
			throw new ProviderException( __( 'The provider declined this request.', 'editorialorbit' ), 'refusal' );
		}

		return new AiResult(
			Schemas::decode( $request->schema, is_string( $answer['text'] ?? null ) ? $answer['text'] : '' ),
			$this->last_usage,
			$model,
			(int) round( ( microtime( true ) - $started ) * 1000 )
		);
	}

	/**
	 * Keep the balance the cloud just gave in the cached summary, so the AI panels show what's
	 * left (EO-CLD-025) without another request.
	 *
	 * @param CloudClient          $client  Client.
	 * @param array<string, mixed> $credits `{left, monthly_left, pack_left, resets_at, …}`.
	 */
	private static function remember_credits( CloudClient $client, array $credits ): void {
		$settings = $client->settings();
		if ( array() === $credits || ! $settings instanceof CloudSettings || ! $settings->is_connected() ) {
			return;
		}
		$clean = CloudService::clean_summary( array( 'credits' => $credits ) );
		if ( ! is_array( $clean['credits'] ?? null ) ) {
			return;
		}
		$summary            = $settings->summary();
		$summary['credits'] = array_merge( is_array( $summary['credits'] ?? null ) ? $summary['credits'] : array(), $clean['credits'] );
		$settings->update( array( 'summary' => $summary ) );
	}

	/**
	 * "You've used this month's AI credits. AI is paused until {date} or until you add credits."
	 * (EO-CLD-026), with the date the cloud gave (`data.resets_at`).
	 *
	 * @param CloudResult $result The 402.
	 */
	public static function exhausted_message( CloudResult $result ): string {
		$data   = $result->body()['data'] ?? null;
		$resets = is_array( $data ) && is_string( $data['resets_at'] ?? null ) ? strtotime( $data['resets_at'] ) : false;
		if ( false === $resets ) {
			return __( 'You’ve used this month’s AI credits. AI is paused until next month or until you add credits.', 'editorialorbit' );
		}

		return sprintf(
			/* translators: %s: the date the monthly credits come back. */
			__( 'You’ve used this month’s AI credits. AI is paused until %s or until you add credits.', 'editorialorbit' ),
			wp_date( (string) get_option( 'date_format' ), $resets )
		);
	}

	/**
	 * The ProviderException for a cloud answer that isn't ok.
	 *
	 * @param CloudResult $result Result.
	 */
	private static function failure( CloudResult $result ): ProviderException {
		return match ( true ) {
			'eorb_ai_credits_exhausted' === $result->code => new ProviderException( self::exhausted_message( $result ), 'credits_exhausted', 402 ),
			'eorb_ai_refused' === $result->code           => new ProviderException( __( 'The provider declined this request.', 'editorialorbit' ), 'refusal', 422 ),
			'not_connected' === $result->kind             => new ProviderException( $result->message, 'not_connected' ),
			'no_plan' === $result->kind                   => new ProviderException( __( 'Managed AI needs an EditorialOrbit Cloud plan. Choose a plan, or use your own key.', 'editorialorbit' ), 'no_plan', 402 ),
			'service_off' === $result->kind               => new ProviderException( __( 'Managed AI is switched off for this site in EditorialOrbit Cloud.', 'editorialorbit' ), 'service_off', 403 ),
			'unreachable' === $result->kind               => new ProviderException( $result->message, 'overloaded', $result->status, true ),
			default                                       => new ProviderException( '' !== $result->message ? $result->message : __( 'EditorialOrbit Cloud refused the request.', 'editorialorbit' ), 'bad_request', $result->status ),
		};
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
