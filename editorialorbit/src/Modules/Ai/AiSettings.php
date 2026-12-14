<?php
/**
 * Typed reads of `eorb_settings_ai`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use EditorialOrbit\Core\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the AI module reads from its settings goes through here, so the constant →
 * saved → default order and the secret handling stay in SettingsRepository.
 */
class AiSettings {

	/**
	 * Build it.
	 *
	 * @param SettingsRepository $settings Settings.
	 */
	public function __construct( private SettingsRepository $settings ) {
	}

	/**
	 * The repository.
	 */
	public function repository(): SettingsRepository {
		return $this->settings;
	}

	/**
	 * The chosen provider.
	 */
	public function provider(): string {
		$value = $this->settings->get( AiTab::KEY, 'provider' );

		return is_string( $value ) && in_array( $value, AiTab::PROVIDERS, true ) ? $value : 'anthropic';
	}

	/**
	 * A key in plain text (constant → decrypted → ''); throws SecretUnavailable when it can't be
	 * read.
	 *
	 * @param string $field `anthropic_key` or `openai_key`.
	 */
	public function key( string $field ): string {
		return $this->settings->secret( AiTab::KEY, $field );
	}

	/**
	 * The model for a feature on a provider ('' when none is chosen).
	 *
	 * @param string $feature  Feature.
	 * @param string $provider Provider.
	 */
	public function model( string $feature, string $provider ): string {
		$feature = in_array( $feature, AiTab::FEATURES, true ) ? $feature : 'seo';
		$models  = $this->settings->get( AiTab::KEY, 'models' );
		$model   = is_array( $models ) ? ( $models[ $feature ][ $provider ] ?? '' ) : '';
		if ( ! is_string( $model ) || '' === $model ) {
			return match ( $provider ) {
				'anthropic' => PriceTable::ANTHROPIC_DEFAULT,
				'cloud'     => 'standard',
				'wp_core'   => 'default',
				default     => '',
			};
		}

		return $model;
	}

	/**
	 * Effort for a feature (`low`, `medium`, `high`).
	 *
	 * @param string $feature Feature.
	 */
	public function effort( string $feature ): string {
		$effort = $this->settings->get( AiTab::KEY, 'effort' );
		$level  = is_array( $effort ) ? ( $effort[ $feature ] ?? null ) : null;
		if ( is_string( $level ) && in_array( $level, array( 'low', 'medium', 'high' ), true ) ) {
			return $level;
		}

		return AiTab::default_effort()[ $feature ] ?? 'medium';
	}

	/**
	 * `none`, `tokens` or `cost`.
	 */
	public function cap_type(): string {
		$type = $this->settings->get( AiTab::KEY, 'cap_type' );

		return is_string( $type ) && in_array( $type, array( 'none', 'tokens', 'cost' ), true ) ? $type : 'none';
	}

	/**
	 * The cap (tokens or US dollars).
	 */
	public function cap_value(): float {
		$value = $this->settings->get( AiTab::KEY, 'cap_value' );

		return is_numeric( $value ) ? max( 0.0, (float) $value ) : 0.0;
	}

	/**
	 * Calls a minute per user.
	 */
	public function rate_limit_user(): int {
		return max( 1, (int) $this->settings->get( AiTab::KEY, 'rate_limit_user_per_min' ) );
	}

	/**
	 * Calls a minute for the site.
	 */
	public function rate_limit_site(): int {
		return max( 1, (int) $this->settings->get( AiTab::KEY, 'rate_limit_site_per_min' ) );
	}

	/**
	 * The brand voice profile.
	 *
	 * @return array{tone: list<string>, tone_notes: string, audience: string, guidelines: string, learned_from: list<int>}
	 */
	public function brand_voice(): array {
		return AiTab::normalize_voice( $this->settings->get( AiTab::KEY, 'brand_voice' ) );
	}

	/**
	 * Whether the brand-voice check runs on submit.
	 */
	public function check_on_submit(): bool {
		return true === $this->settings->get( AiTab::KEY, 'check_on_submit' );
	}

	/**
	 * Whether featured-image suggestions may send thumbnails.
	 */
	public function send_image_thumbnails(): bool {
		return true === $this->settings->get( AiTab::KEY, 'send_image_thumbnails' );
	}
}
