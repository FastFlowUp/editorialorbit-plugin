<?php
/**
 * Claude through the Anthropic Messages API with the customer's own key (providers.md §3.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Providers;

use EditorialOrbit\Modules\Ai\PriceTable;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Providers\Contracts\AiRequest;
use EditorialOrbit\Providers\Contracts\AiResult;
use EditorialOrbit\Providers\Contracts\AiUsage;
use EditorialOrbit\Providers\Contracts\ProviderException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- provider errors become REST errors sent as JSON.

/**
 * `POST https://api.anthropic.com/v1/messages` with `anthropic-version: 2026-10-21`.
 *
 * - Structured output with `output_config.format` (`json_schema`); depth with
 *   `output_config.effort` per feature; no `temperature`/`top_p`/`top_k` (refused on this API
 *   version), no prefill, `thinking` left out (adaptive by default).
 * - On Claude Opus 5.5 and Sonnet 5.5 the request opts into server-side refusal fallbacks
 *   (`anthropic-beta: server-side-fallback-2026-07-01`, `fallbacks: "default"`, R471); the
 *   model that answered is the one logged and priced.
 * - `stop_reason`: `end_turn` → the first text block is the JSON; `max_tokens` → one retry with
 *   twice the limit (at most 8,192); `refusal` → `refusal`.
 * - 401 → `auth`; 429 → `rate_limited` (no automatic retry); 529/5xx → `overloaded`, one retry
 *   after 2 s; a timeout → `timeout`.
 */
final class AnthropicProvider extends HttpProvider {

	public const ID          = 'anthropic';
	public const API         = 'https://api.anthropic.com/v1'; // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- bring-your-own-key provider the admin chooses and keys in Settings › AI (off until then, disclosed in readme.txt External services); WordPress core AI (wp_ai_client_prompt()) is offered too on 7.0+, but the plugin supports 6.6+.
	public const API_VERSION = '2026-10-21';
	public const FALLBACK    = 'server-side-fallback-2026-07-01';

	/**
	 * Models that take `fallbacks: "default"`.
	 */
	private const FALLBACK_MODELS = array( 'claude-opus-5-5', 'claude-sonnet-5-5' );

	/**
	 * `anthropic`.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Claude models: the Models API (cached 24 hours, fetched only when Settings › AI asks),
	 * else the built-in list.
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 */
	public function models(): array {
		$cached = get_transient( 'eorb_ai_models_anthropic' );
		if ( is_array( $cached ) && array() !== $cached ) {
			return $cached;
		}

		return self::built_in();
	}

	/**
	 * Fetch the list from the Models API and cache it.
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 * @throws ProviderException When the API can't be reached or refuses the key.
	 */
	public function fetch_models(): array {
		$key   = $this->require_key();
		$reply = $this->http(
			'GET',
			self::API . '/models?limit=100',
			array(
				'x-api-key'         => $key,
				'anthropic-version' => self::API_VERSION,
			),
			null,
			15
		);
		if ( $reply['status'] >= 400 ) {
			throw self::http_error( $reply['status'], self::message( $reply['body'] ) );
		}

		$models = array();
		foreach ( (array) ( $reply['body']['data'] ?? array() ) as $row ) {
			$id = is_array( $row ) && is_string( $row['id'] ?? null ) ? sanitize_text_field( $row['id'] ) : '';
			if ( ! str_starts_with( $id, 'claude-' ) ) {
				continue;
			}
			$images   = $row['capabilities']['image_input']['supported'] ?? true; // Every current Claude model reads images.
			$models[] = array(
				'id'              => $id,
				'name'            => is_string( $row['display_name'] ?? null ) ? sanitize_text_field( $row['display_name'] ) : $id,
				'supports_images' => (bool) $images,
			);
		}
		if ( array() === $models ) {
			return self::built_in();
		}
		set_transient( 'eorb_ai_models_anthropic', $models, DAY_IN_SECONDS );

		return $models;
	}

	/**
	 * The built-in Claude list.
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 */
	public static function built_in(): array {
		$models = array();
		foreach ( PriceTable::ANTHROPIC_MODELS as $id => $row ) {
			$models[] = array(
				'id'              => $id,
				'name'            => $row[0],
				'supports_images' => $row[1],
			);
		}

		return $models;
	}

	/**
	 * One structured-output request.
	 *
	 * @param AiRequest $request Request.
	 * @throws ProviderException See the class comment.
	 */
	public function complete( AiRequest $request ): AiResult {
		$key              = $this->require_key();
		$this->last_usage = new AiUsage( 0, 0, 0.0 );
		$started          = microtime( true );
		$max_tokens       = $request->max_output_tokens;
		$overload_retried = false;
		$input            = 0;
		$output           = 0;

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$reply = $this->http( 'POST', self::API . '/messages', $this->headers( $key, $request->model ), $this->body( $request, $max_tokens ), $request->timeout );

			if ( $reply['status'] >= 400 ) {
				$error = self::http_error( $reply['status'], self::message( $reply['body'] ) );
				if ( 'overloaded' === $error->provider_code && ! $overload_retried ) {
					$overload_retried = true;
					( $this->sleep )( 2 );
					continue;
				}
				throw $error;
			}

			$body             = (array) $reply['body'];
			$usage            = (array) ( $body['usage'] ?? array() );
			$input           += (int) ( $usage['input_tokens'] ?? 0 ) + (int) ( $usage['cache_read_input_tokens'] ?? 0 ) + (int) ( $usage['cache_creation_input_tokens'] ?? 0 );
			$output          += (int) ( $usage['output_tokens'] ?? 0 );
			$model            = is_string( $body['model'] ?? null ) ? $body['model'] : $request->model;
			$this->last_usage = new AiUsage( $input, $output, ( new PriceTable() )->cost( self::ID, $model, $input, $output ) );
			$stop             = (string) ( $body['stop_reason'] ?? '' );

			if ( 'refusal' === $stop ) {
				throw new ProviderException( __( 'The provider declined this request.', 'editorialorbit' ), 'refusal' );
			}
			if ( 'max_tokens' === $stop && $max_tokens < 8192 ) {
				$max_tokens = min( 8192, $max_tokens * 2 );
				continue;
			}

			$text = '';
			foreach ( (array) ( $body['content'] ?? array() ) as $block ) {
				if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) && is_string( $block['text'] ?? null ) ) {
					$text = $block['text'];
					break;
				}
			}

			return new AiResult( Schemas::decode( $request->schema, $text ), $this->last_usage, $model, (int) round( ( microtime( true ) - $started ) * 1000 ) );
		}

		throw new ProviderException( __( 'The AI answer was cut off. Try a shorter text.', 'editorialorbit' ), 'invalid_json', null, true );
	}

	/**
	 * Request headers.
	 *
	 * @param string $key   API key.
	 * @param string $model Model.
	 * @return array<string, string>
	 */
	private function headers( string $key, string $model ): array {
		$headers = array(
			'x-api-key'         => $key,
			'anthropic-version' => self::API_VERSION,
		);
		if ( in_array( $model, self::FALLBACK_MODELS, true ) ) {
			$headers['anthropic-beta'] = self::FALLBACK;
		}

		return $headers;
	}

	/**
	 * The Messages API body.
	 *
	 * @param AiRequest $request    Request.
	 * @param int       $max_tokens Output limit.
	 * @return array<string, mixed>
	 */
	public function body( AiRequest $request, int $max_tokens ): array {
		$content = array();
		if ( null !== $request->image ) {
			$content[] = array(
				'type'   => 'image',
				'source' => isset( $request->image['url'] )
					? array(
						'type' => 'url',
						'url'  => (string) $request->image['url'],
					)
					: array(
						'type'       => 'base64',
						'media_type' => (string) ( $request->image['media_type'] ?? 'image/jpeg' ),
						'data'       => (string) ( $request->image['base64'] ?? '' ),
					),
			);
		}
		foreach ( $request->images as $extra ) {
			if ( isset( $extra['label'] ) && '' !== (string) $extra['label'] ) {
				$content[] = array(
					'type' => 'text',
					'text' => (string) $extra['label'],
				);
			}
			$content[] = array(
				'type'   => 'image',
				'source' => array(
					'type'       => 'base64',
					'media_type' => (string) ( $extra['media_type'] ?? 'image/jpeg' ),
					'data'       => (string) ( $extra['base64'] ?? '' ),
				),
			);
		}
		$content[] = array(
			'type' => 'text',
			'text' => $request->user,
		);

		$effort = ( $this->effort )( $request->feature );
		$body   = array(
			'model'         => $request->model,
			'max_tokens'    => $max_tokens,
			'system'        => $request->system,
			'messages'      => array(
				array(
					'role'    => 'user',
					'content' => $content,
				),
			),
			'output_config' => array(
				'effort' => in_array( $effort, array( 'low', 'medium', 'high' ), true ) ? $effort : 'medium',
				'format' => array(
					'type'   => 'json_schema',
					'schema' => Schemas::wire( $request->schema ),
				),
			),
		);
		if ( in_array( $request->model, self::FALLBACK_MODELS, true ) ) {
			$body['fallbacks'] = 'default';
		}

		return $body;
	}

	/**
	 * The error message in an Anthropic error body.
	 *
	 * @param array<string, mixed>|null $body Body.
	 */
	private static function message( ?array $body ): string {
		$message = $body['error']['message'] ?? '';

		return is_string( $message ) ? $message : '';
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
