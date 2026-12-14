<?php
/**
 * Model prices and the models each provider offers (providers.md §3.5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * A static map that ships with each plugin release: no remote fetch, so no extra outside call
 * (AI open question 2). Sites can correct prices with `eorb_ai_model_prices`. A model without a
 * price costs 0 and shows "Price unknown".
 *
 * The managed models run through EditorialOrbit Cloud on OpenAI and are paid in credits (R400,
 * R836, R840): one credit is a standard action on gpt-6.2-sol, three a full draft, four "Best
 * quality" on gpt-6.2-astra (ten on a full draft or a long document), 0.2 a quick check on
 * gpt-6-luna.
 */
final class PriceTable {

	/**
	 * `provider:model` => [input per million tokens, output per million tokens] in US dollars.
	 */
	private const PRICES = array(
		'anthropic:claude-opus-5-5'   => array( 4.0, 20.0 ),
		'anthropic:claude-sonnet-5-5' => array( 2.0, 10.0 ),
		'anthropic:claude-haiku-5-5'  => array( 0.10, 0.50 ),
	);

	/**
	 * Anthropic models offered before the Models API answers (and when it can't be reached).
	 */
	public const ANTHROPIC_MODELS = array(
		'claude-opus-5-5'   => array( 'Claude Opus 5.5', true ),
		'claude-sonnet-5-5' => array( 'Claude Sonnet 5.5', true ),
		'claude-haiku-5-5'  => array( 'Claude Haiku 5.5', true ),
	);

	/**
	 * The default Claude model for every feature (settings-schema.md §9).
	 */
	public const ANTHROPIC_DEFAULT = 'claude-opus-5-5';

	/**
	 * OpenAI model ID prefixes that support structured outputs (strict JSON schema) and
	 * whether they read images. Other models from `GET /v1/models` aren't offered.
	 */
	public const OPENAI_ALLOW = array(
		'gpt-5'   => true,
		'gpt-4.1' => true,
		'gpt-4o'  => true,
		'o4-mini' => true,
		'o3'      => true,
	);

	/**
	 * Managed AI tasks and their credits (cloud.md §10.6).
	 */
	public const CLOUD_CREDITS = array(
		'standard'    => 1.0,
		'long'        => 3.0,
		'best'        => 4.0,
		'best_long'   => 10.0,
		'quick_check' => 0.2,
	);

	/**
	 * `[input_per_mtok, output_per_mtok]`, or null when unknown.
	 *
	 * @param string $provider Provider ID.
	 * @param string $model    Model ID.
	 * @return array{0: float, 1: float}|null
	 */
	public function price( string $provider, string $model ): ?array {
		/**
		 * Filters the model prices (US dollars per million tokens).
		 *
		 * @param array<string, array{0: float, 1: float}> $prices `provider:model` => [input, output].
		 */
		$prices = apply_filters( 'eorb_ai_model_prices', self::PRICES );
		/**
		 * A filter may return anything.
		 *
		 * @var mixed $row
		 */
		$row = is_array( $prices ) ? ( $prices[ $provider . ':' . $model ] ?? null ) : null; // @phpstan-ignore-line -- a filter may return anything.
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row = array_values( $row );
		if ( ! isset( $row[0], $row[1] ) || ! is_numeric( $row[0] ) || ! is_numeric( $row[1] ) ) {
			return null;
		}

		return array( (float) $row[0], (float) $row[1] );
	}

	/**
	 * Estimated cost of one call, rounded to 6 decimals; 0 when the price is unknown.
	 *
	 * @param string $provider      Provider ID.
	 * @param string $model         Model ID.
	 * @param int    $input_tokens  Input tokens.
	 * @param int    $output_tokens Output tokens.
	 */
	public function cost( string $provider, string $model, int $input_tokens, int $output_tokens ): float {
		$price = $this->price( $provider, $model );
		if ( null === $price ) {
			return 0.0;
		}

		return round( ( $input_tokens * $price[0] + $output_tokens * $price[1] ) / 1000000, 6 );
	}

	/**
	 * Whether an OpenAI model may be offered, and whether it reads images (null = not offered).
	 *
	 * @param string $model Model ID.
	 */
	public static function openai_model( string $model ): ?bool {
		foreach ( self::OPENAI_ALLOW as $prefix => $images ) {
			if ( $model === $prefix || str_starts_with( $model, $prefix . '-' ) ) {
				// Audio, realtime, search and transcription variants don't do structured text output.
				if ( 1 === preg_match( '/(audio|realtime|search|transcribe|tts)/', $model ) ) {
					return null;
				}
				return $images;
			}
		}

		return null;
	}
}
