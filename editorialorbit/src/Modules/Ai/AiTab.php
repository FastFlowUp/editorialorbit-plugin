<?php
/**
 * Settings › AI: `eorb_settings_ai` (settings-schema.md §9, EO-SET-010, EO-AI-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use EditorialOrbit\Modules\Ai\Providers\WpCoreAiProvider;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- inline errors go out as JSON.

/**
 * Saved through `GET|PUT /settings/ai` with `eorb_manage_integrations`. Keys are `secret`
 * fields (encrypted, write-only, last 4 characters shown); `EORB_ANTHROPIC_KEY`,
 * `EORB_OPENAI_KEY`, `EORB_AI_CAP_TYPE` and `EORB_AI_CAP_VALUE` win and lock their field.
 * The brand voice is saved through `PUT /ai/brand-voice` (it also writes the preferred terms),
 * and is read here so the tab shows one form.
 */
final class AiTab implements TabSchema {

	public const KEY = 'ai';

	/**
	 * Features with a model choice.
	 */
	public const FEATURES = array( 'seo', 'brief', 'brand_check', 'alt_text', 'meta_description' );

	/**
	 * Providers people can choose.
	 */
	public const PROVIDERS = array( 'anthropic', 'openai', 'wp_core', 'cloud' );

	/**
	 * The tone words people can pick (EO-AI-010).
	 */
	public const TONES = array( 'clear', 'confident', 'warm', 'friendly', 'formal', 'playful', 'expert', 'direct', 'calm', 'bold', 'inclusive', 'optimistic' );

	/**
	 * Whether `cloud` may be chosen (the Cloud module is in the plugin).
	 *
	 * @var bool
	 */
	private bool $cloud;

	/**
	 * Build the schema.
	 *
	 * @param bool $cloud Cloud provider offered.
	 */
	public function __construct( bool $cloud = true ) {
		$this->cloud = $cloud;
	}

	/**
	 * `ai`.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `eorb_manage_integrations`.
	 */
	public function capability(): string {
		return 'eorb_manage_integrations';
	}

	/**
	 * Module `ai`.
	 */
	public function module(): ?string {
		return 'ai';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'provider'                => array(
				'type'     => 'custom',
				'default'  => 'anthropic',
				'validate' => array( $this, 'validate_provider' ),
			),
			'anthropic_key'           => array(
				'type'     => 'secret',
				'constant' => 'EORB_ANTHROPIC_KEY',
				'min'      => 20,
				'max'      => 200,
			),
			'openai_key'              => array(
				'type'     => 'secret',
				'constant' => 'EORB_OPENAI_KEY',
				'min'      => 20,
				'max'      => 200,
			),
			'models'                  => array(
				'type'     => 'custom',
				'default'  => self::default_models(),
				'validate' => array( self::class, 'validate_models' ),
			),
			'effort'                  => array(
				'type'     => 'custom',
				'default'  => self::default_effort(),
				'validate' => array( self::class, 'validate_effort' ),
			),
			'cap_type'                => array(
				'type'     => 'custom',
				'default'  => 'none',
				'constant' => 'EORB_AI_CAP_TYPE',
				'validate' => array( self::class, 'validate_cap_type' ),
			),
			'cap_value'               => array(
				'type'     => 'custom',
				'default'  => 0,
				'constant' => 'EORB_AI_CAP_VALUE',
				'validate' => array( self::class, 'validate_cap_value' ),
			),
			'brand_voice'             => array(
				'type'      => 'custom',
				'default'   => self::empty_voice(),
				'validate'  => array( self::class, 'validate_voice' ),
				'normalize' => array( self::class, 'normalize_voice' ),
			),
			'check_on_submit'         => array(
				'type'    => 'bool',
				'default' => true,
			),
			'send_image_thumbnails'   => array(
				'type'    => 'bool',
				'default' => false,
			),
			'rate_limit_user_per_min' => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 1,
				'max'     => 120,
			),
			'rate_limit_site_per_min' => array(
				'type'    => 'int',
				'default' => 60,
				'min'     => 1,
				'max'     => 600,
			),
		);
	}

	/**
	 * `provider`: `wp_core` only on WordPress 7.0+ with core AI (R22).
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public function validate_provider( $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::PROVIDERS, true ) ) {
			throw new InvalidArgumentException( __( 'Choose a provider from the list.', 'editorialorbit' ) );
		}
		if ( 'wp_core' === $value && ! WpCoreAiProvider::supported( (string) get_bloginfo( 'version' ) ) ) {
			throw new InvalidArgumentException( __( 'Requires WordPress 7.0+.', 'editorialorbit' ) );
		}
		if ( 'cloud' === $value && ! $this->cloud ) {
			throw new InvalidArgumentException( __( 'EditorialOrbit Cloud isn\'t available on this site.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * Default models: Claude Opus 5.5 for every feature; OpenAI unset; Cloud standard.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function default_models(): array {
		$models = array();
		foreach ( self::FEATURES as $feature ) {
			$models[ $feature ] = array(
				'anthropic' => PriceTable::ANTHROPIC_DEFAULT,
				'cloud'     => 'standard',
			);
		}

		return $models;
	}

	/**
	 * `models`: feature → provider → model ID.
	 *
	 * @param mixed $value   Value.
	 * @param mixed $current Current value.
	 * @return array<string, array<string, string>>
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_models( $value, $current = null ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose a model for each feature.', 'editorialorbit' ) );
		}
		$out = is_array( $current ) ? $current : self::default_models();
		foreach ( $value as $feature => $by_provider ) {
			if ( ! in_array( $feature, self::FEATURES, true ) || ! is_array( $by_provider ) ) {
				throw new InvalidArgumentException( __( 'Choose a model for each feature.', 'editorialorbit' ) );
			}
			foreach ( $by_provider as $provider => $model ) {
				if ( ! in_array( $provider, self::PROVIDERS, true ) || ! is_string( $model ) || 1 !== preg_match( '/^[A-Za-z0-9._:\/-]{0,100}$/', $model ) ) {
					throw new InvalidArgumentException( __( 'Choose a model from the list.', 'editorialorbit' ) );
				}
				if ( '' === $model ) {
					unset( $out[ $feature ][ $provider ] );
					continue;
				}
				$out[ $feature ][ $provider ] = $model;
			}
		}

		return $out;
	}

	/**
	 * Default effort: low for alt text and meta descriptions, medium for the rest.
	 *
	 * @return array<string, string>
	 */
	public static function default_effort(): array {
		$effort = array();
		foreach ( self::FEATURES as $feature ) {
			$effort[ $feature ] = in_array( $feature, array( 'alt_text', 'meta_description' ), true ) ? 'low' : 'medium';
		}

		return $effort;
	}

	/**
	 * `effort`: feature → low|medium|high.
	 *
	 * @param mixed $value   Value.
	 * @param mixed $current Current value.
	 * @return array<string, string>
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_effort( $value, $current = null ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose low, medium or high.', 'editorialorbit' ) );
		}
		$out = is_array( $current ) ? $current : self::default_effort();
		foreach ( $value as $feature => $level ) {
			if ( ! in_array( $feature, self::FEATURES, true ) || ! in_array( $level, array( 'low', 'medium', 'high' ), true ) ) {
				throw new InvalidArgumentException( __( 'Choose low, medium or high.', 'editorialorbit' ) );
			}
			$out[ $feature ] = $level;
		}

		return $out;
	}

	/**
	 * `cap_type`.
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_cap_type( $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, array( 'none', 'tokens', 'cost' ), true ) ) {
			throw new InvalidArgumentException( __( 'Choose no limit, tokens or cost.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * `cap_value`: 0 or more (tokens a whole number, cost two decimals).
	 *
	 * @param mixed $value Value.
	 * @return int|float
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_cap_value( $value ) {
		if ( is_string( $value ) && is_numeric( trim( $value ) ) ) {
			$value = 0 + trim( $value );
		}
		if ( ( ! is_int( $value ) && ! is_float( $value ) ) || $value < 0 || ! is_finite( (float) $value ) ) {
			throw new InvalidArgumentException( __( 'Enter 0 or more.', 'editorialorbit' ) );
		}

		return is_float( $value ) ? round( $value, 2 ) : $value;
	}

	/**
	 * An empty brand voice.
	 *
	 * @return array{tone: list<string>, tone_notes: string, audience: string, guidelines: string, learned_from: list<int>}
	 */
	public static function empty_voice(): array {
		return array(
			'tone'         => array(),
			'tone_notes'   => '',
			'audience'     => '',
			'guidelines'   => '',
			'learned_from' => array(),
		);
	}

	/**
	 * A stored brand voice in today's shape; a string saved before (pass 2) becomes the
	 * guidelines (TC-AI-010d).
	 *
	 * @param mixed $stored Stored value.
	 * @return array{tone: list<string>, tone_notes: string, audience: string, guidelines: string, learned_from: list<int>}
	 */
	public static function normalize_voice( $stored ): array {
		$voice = self::empty_voice();
		if ( is_string( $stored ) ) {
			$voice['guidelines'] = mb_substr( sanitize_textarea_field( $stored ), 0, 5000 );
			return $voice;
		}
		if ( ! is_array( $stored ) ) {
			return $voice;
		}
		try {
			return self::validate_voice( $stored );
		} catch ( InvalidArgumentException $error ) {
			return $voice;
		}
	}

	/**
	 * `brand_voice`: up to 5 tone words from the list, guidelines up to 5,000 characters.
	 *
	 * @param mixed $value Value.
	 * @return array{tone: list<string>, tone_notes: string, audience: string, guidelines: string, learned_from: list<int>}
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_voice( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Send the brand voice as an object.', 'editorialorbit' ) );
		}
		$tone = $value['tone'] ?? array();
		if ( ! is_array( $tone ) || count( $tone ) > 5 ) {
			throw new InvalidArgumentException( __( 'Pick up to 5 tone words.', 'editorialorbit' ) );
		}
		foreach ( $tone as $word ) {
			if ( ! is_string( $word ) || ! in_array( $word, self::TONES, true ) ) {
				throw new InvalidArgumentException( __( 'Pick tone words from the list.', 'editorialorbit' ) );
			}
		}
		$text    = static function ( string $key, int $max ) use ( $value ): string {
			$raw = $value[ $key ] ?? '';
			if ( ! is_string( $raw ) ) {
				throw new InvalidArgumentException( __( 'Enter text.', 'editorialorbit' ) );
			}
			$clean = sanitize_textarea_field( $raw );
			if ( mb_strlen( $clean ) > $max ) {
				/* translators: %s: the most characters. */
				throw new InvalidArgumentException( sprintf( __( 'Use %s characters or fewer.', 'editorialorbit' ), number_format_i18n( $max ) ) );
			}
			return $clean;
		};
		$learned = $value['learned_from'] ?? array();
		if ( ! is_array( $learned ) || count( $learned ) > 5 ) {
			throw new InvalidArgumentException( __( 'Learn from 3 to 5 posts.', 'editorialorbit' ) );
		}

		return array(
			'tone'         => array_values( array_unique( $tone ) ),
			'tone_notes'   => $text( 'tone_notes', 200 ),
			'audience'     => $text( 'audience', 300 ),
			'guidelines'   => $text( 'guidelines', 5000 ),
			'learned_from' => array_values( array_unique( array_filter( array_map( 'absint', $learned ) ) ) ),
		);
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
