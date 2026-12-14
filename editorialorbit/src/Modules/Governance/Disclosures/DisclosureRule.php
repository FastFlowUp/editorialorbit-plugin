<?php
/**
 * One row of `eorb_disclosure_rules` (EO-SET-018, data-model.md §3.45).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * `when` is `{match: "any", rules: [{field: label|category|campaign, key, op: "in", value: string[]}]}`;
 * the values of all rules together are at most 5 (EO-SET-018).
 *
 * @phpstan-type WhenRule array{field: string, key: string, op: string, value: list<string>}
 * @phpstan-type When array{match: string, rules: list<WhenRule>}
 */
final class DisclosureRule {

	public const MODE_CHECK  = 'check';
	public const MODE_INSERT = 'insert';
	public const MODES       = array( self::MODE_CHECK, self::MODE_INSERT );
	public const POSITIONS   = array( 'start', 'end' );
	public const FIELDS      = array( 'label', 'category', 'campaign' );

	/**
	 * Build the rule.
	 *
	 * @param int         $id         ID.
	 * @param string      $name       Name ("Sponsored note").
	 * @param string      $slug       Slug, used in the block class.
	 * @param array       $when       When it applies.
	 * @param string      $text       Disclosure text (links allowed).
	 * @param string      $mode       `check` or `insert`.
	 * @param string      $position   `start` or `end`.
	 * @param int         $sort       Order in the list.
	 * @param bool        $active     Not soft-deleted and switched on.
	 * @param int         $created_by Who added it.
	 * @param string      $created_at UTC.
	 * @param string      $updated_at UTC.
	 * @param string|null $deleted_at UTC, when deleted.
	 * @phpstan-param When $when
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $slug,
		public readonly array $when,
		public readonly string $text,
		public readonly string $mode,
		public readonly string $position,
		public readonly int $sort,
		public readonly bool $active,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $deleted_at
	) {}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$when = Json::decode_or( is_string( $row['when_rules'] ?? null ) ? $row['when_rules'] : null, array() );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['slug'] ?? '' ),
			self::clean_when( is_array( $when ) ? $when : array() ),
			(string) ( $row['text'] ?? '' ),
			in_array( $row['mode'] ?? '', self::MODES, true ) ? (string) $row['mode'] : self::MODE_CHECK,
			in_array( $row['position'] ?? '', self::POSITIONS, true ) ? (string) $row['position'] : 'end',
			(int) ( $row['sort'] ?? 0 ),
			(bool) (int) ( $row['active'] ?? 1 ),
			(int) ( $row['created_by'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			isset( $row['deleted_at'] ) && is_string( $row['deleted_at'] ) ? $row['deleted_at'] : null
		);
	}

	/**
	 * A stored `when` in its clean shape (unknown fields dropped).
	 *
	 * @param array<mixed> $when Decoded JSON.
	 * @phpstan-return When
	 */
	public static function clean_when( array $when ): array {
		$rules = array();
		foreach ( (array) ( $when['rules'] ?? array() ) as $rule ) {
			if ( ! is_array( $rule ) || ! in_array( $rule['field'] ?? '', self::FIELDS, true ) ) {
				continue;
			}
			$values = array();
			foreach ( (array) ( $rule['value'] ?? array() ) as $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$values[] = (string) $value;
				}
			}
			$rules[] = array(
				'field' => (string) $rule['field'],
				'key'   => is_string( $rule['key'] ?? null ) ? $rule['key'] : '',
				'op'    => 'in',
				'value' => $values,
			);
		}

		return array(
			'match' => 'any',
			'rules' => $rules,
		);
	}

	/**
	 * The plain text of the disclosure (links become their text).
	 */
	public function plain_text(): string {
		return trim( html_entity_decode( wp_strip_all_tags( $this->text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * The REST shape.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'name'       => $this->name,
			'slug'       => $this->slug,
			'when'       => $this->when,
			'text'       => $this->text,
			'mode'       => $this->mode,
			'position'   => $this->position,
			'sort'       => $this->sort,
			'active'     => $this->active,
			'created_at' => Dates::to_iso( $this->created_at ),
			'updated_at' => Dates::to_iso( $this->updated_at ),
		);
	}
}
