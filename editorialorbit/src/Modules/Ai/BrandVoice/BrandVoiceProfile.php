<?php
/**
 * The brand voice profile: tone, audience, guidelines and preferred terms (EO-AI-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\BrandVoice;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Ai\AiTab;
use EditorialOrbit\Modules\Governance\BrandRules\BrandTermsRepository;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Stored in `eorb_settings_ai.brand_voice` (`{tone[], tone_notes, audience, guidelines,
 * learned_from[]}`) plus `eorb_brand_terms` rows of kind `preferred` (term → use instead).
 *
 * `prompt()` is the block added to the system prompt of SEO suggestions, brief drafts, the
 * brand check and meta descriptions; it is filterable through `eorb_brand_voice_prompt`.
 */
class BrandVoiceProfile {

	/**
	 * Most preferred terms in the prompt.
	 */
	public const PROMPT_TERMS = 200;

	/**
	 * Build it.
	 *
	 * @param SettingsRepository   $settings Settings.
	 * @param BrandTermsRepository $terms    Terms.
	 * @param ActivityLogger|null  $activity Activity log.
	 */
	public function __construct( private SettingsRepository $settings, private BrandTermsRepository $terms, private ?ActivityLogger $activity = null ) {
	}

	/**
	 * The profile with its preferred terms.
	 *
	 * @return array{tone: list<string>, tone_notes: string, audience: string, guidelines: string, learned_from: list<array{id: int, title: string, url: string}>, preferred_terms: list<array{id: int, term: string, replacement: string}>}
	 */
	public function get(): array {
		$voice   = AiTab::normalize_voice( $this->settings->get( AiTab::KEY, 'brand_voice' ) );
		$learned = array();
		foreach ( $voice['learned_from'] as $post_id ) {
			$post = get_post( $post_id );
			if ( null !== $post ) {
				$learned[] = array(
					'id'    => $post_id,
					'title' => get_the_title( $post ),
					'url'   => (string) get_permalink( $post ),
				);
			}
		}

		return array(
			'tone'            => $voice['tone'],
			'tone_notes'      => $voice['tone_notes'],
			'audience'        => $voice['audience'],
			'guidelines'      => $voice['guidelines'],
			'learned_from'    => $learned,
			'preferred_terms' => array_map(
				static fn( array $row ): array => array(
					'id'          => $row['id'],
					'term'        => $row['term'],
					'replacement' => $row['replacement'],
				),
				$this->terms->all( BrandTermsRepository::PREFERRED )
			),
		);
	}

	/**
	 * Whether there is a profile to check against (EO-AI-014 needs one).
	 */
	public function exists(): bool {
		$voice = AiTab::normalize_voice( $this->settings->get( AiTab::KEY, 'brand_voice' ) );

		return array() !== $voice['tone'] || '' !== trim( $voice['guidelines'] ) || '' !== trim( $voice['audience'] ) || '' !== trim( $voice['tone_notes'] )
			|| array() !== $this->terms->all( BrandTermsRepository::PREFERRED );
	}

	/**
	 * Save the profile (`PUT /ai/brand-voice`). `preferred_terms` replaces the preferred rows.
	 *
	 * @param array<string, mixed> $input   Sent fields.
	 * @param int                  $user_id Who.
	 * @return array<string, mixed> As get().
	 * @throws RestError `400 rest_invalid_param` with per-field messages.
	 */
	public function save( array $input, int $user_id ): array {
		$current = AiTab::normalize_voice( $this->settings->get( AiTab::KEY, 'brand_voice' ) );
		$errors  = array();
		$voice   = $current;

		try {
			$voice = AiTab::validate_voice( array_merge( $current, array_intersect_key( $input, $current ) ) );
		} catch ( InvalidArgumentException $error ) {
			$field            = isset( $input['guidelines'] ) && is_string( $input['guidelines'] ) && mb_strlen( $input['guidelines'] ) > 5000 ? 'guidelines' : ( isset( $input['tone'] ) ? 'tone' : 'brand_voice' );
			$errors[ $field ] = $error->getMessage();
		}

		$pairs = null;
		if ( array_key_exists( 'preferred_terms', $input ) ) {
			$pairs = array();
			if ( ! is_array( $input['preferred_terms'] ) || count( $input['preferred_terms'] ) > self::PROMPT_TERMS ) {
				$errors['preferred_terms'] = __( 'Add up to 200 preferred terms.', 'editorialorbit' );
			} else {
				foreach ( $input['preferred_terms'] as $pair ) {
					$term        = is_array( $pair ) && is_string( $pair['term'] ?? null ) ? sanitize_text_field( $pair['term'] ) : '';
					$replacement = is_array( $pair ) && is_string( $pair['replacement'] ?? null ) ? sanitize_text_field( $pair['replacement'] ) : '';
					if ( '' === $term || '' === $replacement || mb_strlen( $term ) > 191 || mb_strlen( $replacement ) > 191 ) {
						$errors['preferred_terms'] = __( 'Fill both sides of each pair (up to 191 characters).', 'editorialorbit' );
						break;
					}
					$pairs[ BrandTermsRepository::normalize( $term ) ] = array( $term, $replacement );
				}
			}
		}

		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Fix the highlighted fields.', 'editorialorbit' ), 400, array( 'params' => $errors ) );
		}

		$this->settings->save( AiTab::KEY, array( 'brand_voice' => $voice ), $user_id );
		if ( null !== $pairs ) {
			$this->terms->delete_kind( BrandTermsRepository::PREFERRED );
			foreach ( $pairs as $pair ) {
				$this->terms->upsert( BrandTermsRepository::PREFERRED, $pair[0], $pair[1], '', $user_id );
			}
		}

		$learned = $voice['learned_from'] !== $current['learned_from'] && array() !== $voice['learned_from'];
		$this->activity?->log(
			$learned ? 'brand_voice.learned' : 'brand_voice.updated',
			'settings',
			0,
			array(
				'actor_id' => $user_id,
				'meta'     => $learned ? array( 'post_ids' => $voice['learned_from'] ) : array( 'changed' => array_keys( array_intersect_key( $input, $current + array( 'preferred_terms' => true ) ) ) ),
			)
		);

		return $this->get();
	}

	/**
	 * The brand voice block for a system prompt ('' when there is no profile).
	 *
	 * @param string $feature Feature asking.
	 */
	public function prompt( string $feature ): string {
		$voice = AiTab::normalize_voice( $this->settings->get( AiTab::KEY, 'brand_voice' ) );
		$lines = array();
		if ( array() !== $voice['tone'] || '' !== $voice['tone_notes'] ) {
			$lines[] = 'Tone: ' . trim( implode( ', ', $voice['tone'] ) . ( '' !== $voice['tone_notes'] ? '. ' . $voice['tone_notes'] : '' ), ' .' ) . '.';
		}
		if ( '' !== $voice['audience'] ) {
			$lines[] = 'Audience: ' . $voice['audience'];
		}
		if ( '' !== $voice['guidelines'] ) {
			$lines[] = "How we write:\n" . $voice['guidelines'];
		}
		$pairs = array_slice( $this->terms->all( BrandTermsRepository::PREFERRED ), 0, self::PROMPT_TERMS );
		if ( array() !== $pairs ) {
			$lines[] = "Preferred terms (write the right side, not the left):\n" . implode(
				"\n",
				array_map( static fn( array $row ): string => '- ' . $row['term'] . ' → ' . $row['replacement'], $pairs )
			);
		}
		$block = array() === $lines ? '' : "Brand voice of this site:\n" . implode( "\n", $lines );

		/**
		 * Filters the brand voice block added to AI prompts (EO-AI-010).
		 *
		 * @param string $block   The block ('' without a profile).
		 * @param string $feature `seo`, `brief`, `brand_check`, `meta_description`.
		 * @param array  $voice   The stored profile.
		 */
		return (string) apply_filters( 'eorb_brand_voice_prompt', $block, $feature, $voice );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
