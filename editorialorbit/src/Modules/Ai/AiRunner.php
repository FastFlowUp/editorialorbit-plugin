<?php
/**
 * Runs one AI feature call: guard, provider, one retry for invalid JSON, usage log.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\Providers\CloudAiProvider;
use EditorialOrbit\Providers\Contracts\AiProvider;
use EditorialOrbit\Providers\Contracts\AiRequest;
use EditorialOrbit\Providers\Contracts\AiResult;
use EditorialOrbit\Providers\Contracts\AiUsage;
use EditorialOrbit\Providers\Contracts\ProviderException;
use EditorialOrbit\Providers\ProviderRegistry;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST errors).

/**
 * Every feature goes through `run()`:
 *
 * 1. the chosen provider must be available, else `400 eorb_ai_not_configured` (and
 *    "Re-enter your keys" when a saved key can't be decrypted, TC-AI-001l): no call is made;
 * 2. SpendGuard (rate limits, monthly cap, per-user lock);
 * 3. the provider call (60 s), retried once when the answer isn't valid JSON (AI rule 2);
 * 4. one `eorb_ai_usage` row per call, success or failure, tokens and cost but never the
 *    prompt or the answer (EO-AI-008); a failure that wasn't billed costs 0;
 * 5. the 80% warning.
 *
 * Errors become `502 eorb_ai_failed` with the provider's (cleaned) message, except
 * `400 eorb_model_no_images`, `402 eorb_ai_credits_exhausted` (cloud) and the guard's errors.
 */
class AiRunner {

	/**
	 * Build it.
	 *
	 * @param ProviderRegistry $providers Providers.
	 * @param AiSettings       $settings  Settings.
	 * @param SpendGuard       $guard     Guard.
	 * @param UsageRepository  $usage     Usage log.
	 */
	public function __construct(
		private ProviderRegistry $providers,
		private AiSettings $settings,
		private SpendGuard $guard,
		private UsageRepository $usage
	) {
	}

	/**
	 * The settings.
	 */
	public function settings(): AiSettings {
		return $this->settings;
	}

	/**
	 * The guard.
	 */
	public function guard(): SpendGuard {
		return $this->guard;
	}

	/**
	 * The chosen provider when it can be used, else null.
	 *
	 * @param string|null $id Provider ID; the chosen one when null.
	 */
	public function provider( ?string $id = null ): ?AiProvider {
		$provider = $this->providers->ai( $id ?? $this->settings->provider() );

		return null !== $provider && $provider->is_available() ? $provider : null;
	}

	/**
	 * Whether the chosen model for a feature reads images.
	 *
	 * @param string $feature Feature.
	 */
	public function supports_images( string $feature ): bool {
		$provider = $this->provider();
		if ( null === $provider ) {
			return false;
		}
		$model = $this->settings->model( $feature, $provider->id() );
		foreach ( $provider->models() as $row ) {
			if ( $row['id'] === $model ) {
				return $row['supports_images'];
			}
		}

		// A model picked before its list was fetched: Claude models read images.
		return 'anthropic' === $provider->id();
	}

	/**
	 * Run one feature call.
	 *
	 * @param string               $feature     Feature key (`seo`, `brief`, …).
	 * @param string               $system      System prompt.
	 * @param string               $user        User content.
	 * @param array<string, mixed> $schema      Output schema.
	 * @param string               $schema_name Schema name.
	 * @param array<string, mixed> $context     `{user_id, post_id?, task_id?, image?, images?, max_tokens?, model_feature?}`.
	 * @return AiResult
	 * @throws RestError See the class comment.
	 */
	public function run( string $feature, string $system, string $user, array $schema, string $schema_name, array $context ): AiResult {
		$user_id  = (int) ( $context['user_id'] ?? get_current_user_id() );
		$post_id  = isset( $context['post_id'] ) ? (int) $context['post_id'] : null;
		$task_id  = isset( $context['task_id'] ) ? (int) $context['task_id'] : null;
		$chosen   = is_string( $context['provider'] ?? null ) ? $context['provider'] : $this->settings->provider();
		$provider = $this->providers->ai( $chosen );

		if ( null === $provider || ! $provider->is_available() ) {
			throw $this->not_configured( $chosen );
		}

		$model = is_string( $context['model'] ?? null ) && '' !== $context['model'] ? $context['model'] : $this->settings->model( (string) ( $context['model_feature'] ?? $feature ), $provider->id() );
		if ( '' === $model ) {
			throw new RestError( 'eorb_ai_not_configured', __( 'Choose a model for this feature in Settings › AI first.', 'editorialorbit' ), 400 );
		}

		$this->guard->check( $feature, $user_id, $provider->id(), $post_id, $task_id );

		$request = new AiRequest(
			$feature,
			$model,
			$system,
			$user,
			$schema,
			$schema_name,
			isset( $context['image'] ) && is_array( $context['image'] ) ? $context['image'] : null,
			(int) ( $context['max_tokens'] ?? 2048 ),
			60,
			isset( $context['images'] ) && is_array( $context['images'] ) ? array_values( array_filter( $context['images'], 'is_array' ) ) : array()
		);
		/**
		 * Filters an AI request before it is sent (system and user content, schema).
		 *
		 * @param AiRequest $request Request.
		 * @param string    $feature Feature.
		 */
		$filtered = apply_filters( 'eorb_ai_request', $request, $feature );
		$request  = $filtered instanceof AiRequest ? $filtered : $request; // @phpstan-ignore ternary.elseUnreachable

		try {
			for ( $attempt = 0; ; $attempt++ ) {
				try {
					$result = $provider->complete( $request );
				} catch ( ProviderException $error ) {
					$this->log( $provider, $model, $feature, $user_id, $post_id, $task_id, 'failed', $error->provider_code, $provider->usage(), 0 );
					if ( 'invalid_json' === $error->provider_code && 0 === $attempt ) {
						continue;
					}
					throw $this->failure( $error );
				}

				$this->log( $provider, $result->model, $feature, $user_id, $post_id, $task_id, 'ok', null, $result->usage, $result->duration_ms );
				$this->guard->after_call();

				/**
				 * Fires after a successful AI call (metadata and the decoded answer; nothing is stored).
				 *
				 * @param string   $feature Feature.
				 * @param AiResult $result  Result.
				 * @param int      $user_id Who asked.
				 */
				do_action( 'eorb_ai_call_completed', $feature, $result, $user_id );

				return $result;
			}
		} finally {
			$this->guard->release( $feature, $user_id );
		}
	}

	/**
	 * The error when the provider can't be used.
	 *
	 * @param string $chosen Provider ID.
	 */
	private function not_configured( string $chosen ): RestError {
		try {
			if ( in_array( $chosen, array( 'anthropic', 'openai' ), true ) ) {
				$this->settings->key( $chosen . '_key' );
			}
		} catch ( \Throwable $error ) {
			return new RestError( 'eorb_ai_not_configured', __( 'Re-enter your keys in Settings › AI: the saved key can\'t be read on this site any more.', 'editorialorbit' ), 400 );
		}

		return new RestError(
			'eorb_ai_not_configured',
			match ( $chosen ) {
				'wp_core' => __( 'WordPress core AI needs WordPress 7.0 or later.', 'editorialorbit' ),
				'cloud'   => __( 'Connect this site to EditorialOrbit Cloud with a plan that includes managed AI, or choose your own key in Settings › AI.', 'editorialorbit' ),
				default   => __( 'AI isn\'t set up yet. Add a key in Settings › AI.', 'editorialorbit' ),
			},
			400
		);
	}

	/**
	 * The RestError for a provider failure.
	 *
	 * @param ProviderException $error Error.
	 */
	private function failure( ProviderException $error ): RestError {
		return match ( $error->provider_code ) {
			'unsupported_images' => new RestError( 'eorb_model_no_images', __( 'Your selected model can\'t read images.', 'editorialorbit' ), 400 ),
			'credits_exhausted'  => new RestError(
				'eorb_ai_credits_exhausted',
				$error->getMessage(),
				402,
				// **Add credits** for the people who run the site (EO-CLD-026); the account checks the Owner role.
				current_user_can( 'manage_options' ) ? array( 'add_credits_url' => CloudAiProvider::ADD_CREDITS_URL ) : array()
			),
			'secret_unavailable' => new RestError( 'eorb_ai_not_configured', $error->getMessage(), 400 ),
			default              => new RestError(
				'eorb_ai_failed',
				'refusal' === $error->provider_code ? __( 'The provider declined this request.', 'editorialorbit' ) : $error->getMessage(),
				502,
				array( 'provider_code' => $error->provider_code )
			),
		};
	}

	/**
	 * One usage row.
	 *
	 * @param AiProvider  $provider Provider.
	 * @param string      $model    Model.
	 * @param string      $feature  Feature.
	 * @param int         $user_id  User.
	 * @param int|null    $post_id  Post.
	 * @param int|null    $task_id  Task.
	 * @param string      $status   Status.
	 * @param string|null $code     Error code.
	 * @param AiUsage     $usage    Usage.
	 * @param int         $duration Milliseconds.
	 */
	private function log( AiProvider $provider, string $model, string $feature, int $user_id, ?int $post_id, ?int $task_id, string $status, ?string $code, AiUsage $usage, int $duration ): int {
		return $this->usage->record(
			array(
				'user_id'       => $user_id,
				'feature'       => $feature,
				'provider'      => $provider->id(),
				'model'         => $model,
				'input_tokens'  => $usage->input_tokens,
				'output_tokens' => $usage->output_tokens,
				'cost_usd'      => $usage->cost_usd,
				'status'        => $status,
				'error_code'    => $code,
				'duration_ms'   => $duration,
				'post_id'       => $post_id,
				'task_id'       => $task_id,
			),
			$this->guard->month()
		);
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
