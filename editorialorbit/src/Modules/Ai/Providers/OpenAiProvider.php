<?php
/**
 * OpenAI through the Responses API with the customer's own key (providers.md §3.3).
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
 * `POST https://api.openai.com/v1/responses` with `text.format` = strict `json_schema` and
 * `store: false`. `status` must be `completed`; a `refusal` content item → `refusal`;
 * `incomplete_details.reason = max_output_tokens` → one retry with twice the limit. Models come
 * from `GET /v1/models`, filtered to the structured-output allow-list in PriceTable; there is no
 * default model, so Settings › AI asks for one per feature the first time.
 */
final class OpenAiProvider extends HttpProvider {

	public const ID  = 'openai';
	public const API = 'https://api.openai.com/v1'; // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- bring-your-own-key provider the admin chooses and keys in Settings › AI (off until then, disclosed in readme.txt External services); WordPress core AI (wp_ai_client_prompt()) is offered too on 7.0+, but the plugin supports 6.6+.

	/**
	 * `openai`.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * The cached list (empty until Settings › AI fetched it).
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 */
	public function models(): array {
		$cached = get_transient( 'eorb_ai_models_openai' );

		return is_array( $cached ) ? $cached : array();
	}

	/**
	 * Fetch the list and cache it 24 hours.
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 * @throws ProviderException When the API can't be reached or refuses the key.
	 */
	public function fetch_models(): array {
		$key   = $this->require_key();
		$reply = $this->http( 'GET', self::API . '/models', array( 'Authorization' => 'Bearer ' . $key ), null, 15 );
		if ( $reply['status'] >= 400 ) {
			throw self::http_error( $reply['status'], self::message( $reply['body'] ) );
		}

		$models = array();
		foreach ( (array) ( $reply['body']['data'] ?? array() ) as $row ) {
			$id     = is_array( $row ) && is_string( $row['id'] ?? null ) ? sanitize_text_field( $row['id'] ) : '';
			$images = '' !== $id ? PriceTable::openai_model( $id ) : null;
			if ( null === $images ) {
				continue;
			}
			$models[] = array(
				'id'              => $id,
				'name'            => $id,
				'supports_images' => $images,
			);
		}
		usort( $models, static fn( array $a, array $b ): int => strcmp( $a['id'], $b['id'] ) );
		set_transient( 'eorb_ai_models_openai', $models, DAY_IN_SECONDS );

		return $models;
	}

	/**
	 * One structured-output request.
	 *
	 * @param AiRequest $request Request.
	 * @throws ProviderException `auth`, `rate_limited`, `overloaded`, `timeout`, `refusal`, `bad_request`, `invalid_json`.
	 */
	public function complete( AiRequest $request ): AiResult {
		$key              = $this->require_key();
		$this->last_usage = new AiUsage( 0, 0, 0.0 );
		$started          = microtime( true );
		$max_tokens       = $request->max_output_tokens;
		$input            = 0;
		$output           = 0;

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$reply = $this->http( 'POST', self::API . '/responses', array( 'Authorization' => 'Bearer ' . $key ), $this->body( $request, $max_tokens ), $request->timeout );
			if ( $reply['status'] >= 400 ) {
				$error = self::http_error( $reply['status'], self::message( $reply['body'] ) );
				throw $error;
			}

			$body             = (array) $reply['body'];
			$usage            = (array) ( $body['usage'] ?? array() );
			$input           += (int) ( $usage['input_tokens'] ?? 0 );
			$output          += (int) ( $usage['output_tokens'] ?? 0 );
			$model            = is_string( $body['model'] ?? null ) ? $body['model'] : $request->model;
			$this->last_usage = new AiUsage( $input, $output, ( new PriceTable() )->cost( self::ID, $request->model, $input, $output ) );

			$text = '';
			foreach ( (array) ( $body['output'] ?? array() ) as $item ) {
				if ( ! is_array( $item ) || 'message' !== ( $item['type'] ?? '' ) ) {
					continue;
				}
				foreach ( (array) ( $item['content'] ?? array() ) as $part ) {
					if ( ! is_array( $part ) ) {
						continue;
					}
					if ( 'refusal' === ( $part['type'] ?? '' ) ) {
						throw new ProviderException( __( 'The provider declined this request.', 'editorialorbit' ), 'refusal' );
					}
					if ( 'output_text' === ( $part['type'] ?? '' ) && is_string( $part['text'] ?? null ) ) {
						$text .= $part['text'];
					}
				}
			}

			$status = (string) ( $body['status'] ?? '' );
			if ( 'incomplete' === $status && 'max_output_tokens' === ( $body['incomplete_details']['reason'] ?? '' ) && 0 === $attempt ) {
				$max_tokens *= 2;
				continue;
			}
			if ( 'completed' !== $status ) {
				throw new ProviderException( __( 'The AI answer wasn\'t complete.', 'editorialorbit' ), 'invalid_json', null, true );
			}

			return new AiResult( Schemas::decode( $request->schema, $text ), $this->last_usage, $model, (int) round( ( microtime( true ) - $started ) * 1000 ) );
		}

		throw new ProviderException( __( 'The AI answer was cut off. Try a shorter text.', 'editorialorbit' ), 'invalid_json', null, true );
	}

	/**
	 * The Responses API body.
	 *
	 * @param AiRequest $request    Request.
	 * @param int       $max_tokens Output limit.
	 * @return array<string, mixed>
	 */
	public function body( AiRequest $request, int $max_tokens ): array {
		$content = array();
		if ( null !== $request->image ) {
			$content[] = array(
				'type'      => 'input_image',
				'image_url' => isset( $request->image['url'] )
					? (string) $request->image['url']
					: 'data:' . (string) ( $request->image['media_type'] ?? 'image/jpeg' ) . ';base64,' . (string) ( $request->image['base64'] ?? '' ),
			);
		}
		foreach ( $request->images as $extra ) {
			if ( isset( $extra['label'] ) && '' !== (string) $extra['label'] ) {
				$content[] = array(
					'type' => 'input_text',
					'text' => (string) $extra['label'],
				);
			}
			$content[] = array(
				'type'      => 'input_image',
				'image_url' => 'data:' . (string) ( $extra['media_type'] ?? 'image/jpeg' ) . ';base64,' . (string) ( $extra['base64'] ?? '' ),
			);
		}
		$content[] = array(
			'type' => 'input_text',
			'text' => $request->user,
		);

		return array(
			'model'             => $request->model,
			'instructions'      => $request->system,
			'input'             => array(
				array(
					'role'    => 'user',
					'content' => $content,
				),
			),
			'max_output_tokens' => $max_tokens,
			'text'              => array(
				'format' => array(
					'type'   => 'json_schema',
					'name'   => $request->schema_name,
					'schema' => Schemas::wire( $request->schema ),
					'strict' => true,
				),
			),
			'store'             => false,
		);
	}

	/**
	 * The error message in an OpenAI error body.
	 *
	 * @param array<string, mixed>|null $body Body.
	 */
	private static function message( ?array $body ): string {
		$message = $body['error']['message'] ?? '';

		return is_string( $message ) ? $message : '';
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
