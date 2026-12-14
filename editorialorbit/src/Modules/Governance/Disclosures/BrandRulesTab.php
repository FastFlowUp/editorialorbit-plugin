<?php
/**
 * Settings › Brand rules: `eorb_settings_brand_rules` (settings-schema.md §12c).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors).

/**
 * The one stored setting is the public AI-use note (EO-AI-016): off by default, text 1–300
 * plain characters, at the start or end, shown when AI wrote at least N% of the text or when
 * any AI help was accepted. Disclosure rules are rows of `eorb_disclosure_rules`.
 *
 * @phpstan-import-type FieldSpec from TabSchema
 * @phpstan-type AiNoteSettings array{enabled: bool, text: string, position: string, when: string, min_share_pct: int}
 */
final class BrandRulesTab implements TabSchema {

	public const KEY = 'brand-rules';

	/**
	 * The REST tab key.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `eorb_manage_settings`.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * With the workflow (Brand rules hang off submit, approve and sync).
	 */
	public function module(): ?string {
		return 'workflows';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'ai_note' => array(
				'type'      => 'custom',
				'default'   => static fn(): array => self::ai_note_defaults(),
				'validate'  => array( self::class, 'validate_ai_note' ),
				'normalize' => array( self::class, 'normalize_ai_note' ),
			),
		);
	}

	/**
	 * The default AI-use note.
	 *
	 * @phpstan-return AiNoteSettings
	 */
	public static function ai_note_defaults(): array {
		return array(
			'enabled'       => false,
			'text'          => __( 'Parts of this article were drafted with AI and checked by our editors.', 'editorialorbit' ),
			'position'      => 'end',
			'when'          => 'share',
			'min_share_pct' => 10,
		);
	}

	/**
	 * Validate a submitted AI-use note (merged over the current one).
	 *
	 * @param mixed $value   Sent value.
	 * @param mixed $current Current value.
	 * @phpstan-return AiNoteSettings
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_ai_note( $value, $current ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Send the note\'s settings.', 'editorialorbit' ) );
		}
		$note = array_merge( self::normalize_ai_note( $current ), $value );

		if ( ! is_bool( $note['enabled'] ) ) {
			throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
		}
		$text = is_string( $note['text'] ) ? trim( sanitize_textarea_field( $note['text'] ) ) : '';
		if ( '' === $text || mb_strlen( $text ) > 300 ) {
			throw new InvalidArgumentException( __( 'Write the note in 1 to 300 characters.', 'editorialorbit' ) );
		}
		if ( ! in_array( $note['position'], array( 'start', 'end' ), true ) ) {
			throw new InvalidArgumentException( __( 'Choose the start or the end of the post.', 'editorialorbit' ) );
		}
		if ( ! in_array( $note['when'], array( 'share', 'any' ), true ) ) {
			throw new InvalidArgumentException( __( 'Choose when the note shows.', 'editorialorbit' ) );
		}
		$share = is_numeric( $note['min_share_pct'] ) ? (int) $note['min_share_pct'] : 0;
		if ( $share < 1 || $share > 100 ) {
			throw new InvalidArgumentException( __( 'Enter a share from 1 to 100%.', 'editorialorbit' ) );
		}

		return array(
			'enabled'       => $note['enabled'],
			'text'          => $text,
			'position'      => (string) $note['position'],
			'when'          => (string) $note['when'],
			'min_share_pct' => $share,
		);
	}

	/**
	 * A stored note in its clean shape (missing keys get defaults).
	 *
	 * @param mixed $stored Stored value.
	 * @phpstan-return AiNoteSettings
	 */
	public static function normalize_ai_note( $stored ): array {
		$defaults = self::ai_note_defaults();
		$stored   = is_array( $stored ) ? $stored : array();

		return array(
			'enabled'       => is_bool( $stored['enabled'] ?? null ) ? $stored['enabled'] : $defaults['enabled'],
			'text'          => is_string( $stored['text'] ?? null ) && '' !== trim( $stored['text'] ) ? $stored['text'] : $defaults['text'],
			'position'      => in_array( $stored['position'] ?? null, array( 'start', 'end' ), true ) ? (string) $stored['position'] : $defaults['position'],
			'when'          => in_array( $stored['when'] ?? null, array( 'share', 'any' ), true ) ? (string) $stored['when'] : $defaults['when'],
			'min_share_pct' => is_numeric( $stored['min_share_pct'] ?? null ) ? max( 1, min( 100, (int) $stored['min_share_pct'] ) ) : $defaults['min_share_pct'],
		);
	}
}
// phpcs:enable
