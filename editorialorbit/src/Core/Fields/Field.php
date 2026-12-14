<?php
/**
 * One custom field definition (`eorb_fields`, EO-SET-007).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable. `targets` holds where the field appears (`post_types`, `campaigns`), where it
 * is offered as a filter (`show_in_filters`: `plan`, `reports`, `library`, `campaigns`),
 * whether the task Details tab always shows it (`show_by_default`, R257) and where it came
 * from (`source`, EO-SET-019), so the table needs no extra column (data-model.md §3.15).
 *
 * On a task with a linked post the value is a native custom field (post meta) under
 * meta_key() (R890).
 */
final class Field {

	public const TEXT         = 'text';
	public const TEXTAREA     = 'textarea';
	public const NUMBER       = 'number';
	public const CHECKBOX     = 'checkbox';
	public const DATE         = 'date';
	public const DROPDOWN     = 'dropdown';
	public const MULTI_SELECT = 'multi_select';
	public const IMAGE        = 'image';
	public const URL          = 'url';

	/**
	 * Every type, in the order the editor offers them.
	 *
	 * @var list<string>
	 */
	public const TYPES = array(
		self::TEXT,
		self::TEXTAREA,
		self::NUMBER,
		self::CHECKBOX,
		self::DATE,
		self::DROPDOWN,
		self::MULTI_SELECT,
		self::IMAGE,
		self::URL,
	);

	/**
	 * Types that take a character limit.
	 *
	 * @var list<string>
	 */
	public const LIMITED_TYPES = array( self::TEXT, self::TEXTAREA, self::URL );

	/**
	 * Types that take choices.
	 *
	 * @var list<string>
	 */
	public const CHOICE_TYPES = array( self::DROPDOWN, self::MULTI_SELECT );

	/**
	 * Types that can be a Plan filter and List column. Long text and images can't.
	 *
	 * @var list<string>
	 */
	public const FILTERABLE_TYPES = array( self::TEXT, self::NUMBER, self::CHECKBOX, self::DATE, self::DROPDOWN, self::MULTI_SELECT, self::URL );

	/**
	 * Where a field can be offered as a filter (SCR-SET-11). Only `plan` is used in M1.
	 *
	 * @var list<string>
	 */
	public const FILTER_SCOPES = array( 'plan', 'reports', 'library', 'campaigns' );

	/**
	 * Where a field came from (EO-SET-019, R890): made in EditorialOrbit, adopted from a
	 * custom field already on the posts, or adopted from an ACF field.
	 */
	public const SOURCE_NEW  = 'new';
	public const SOURCE_META = 'meta';
	public const SOURCE_ACF  = 'acf';

	/**
	 * Every source.
	 *
	 * @var list<string>
	 */
	public const SOURCES = array( self::SOURCE_NEW, self::SOURCE_META, self::SOURCE_ACF );

	/**
	 * Build a field.
	 *
	 * @param int         $id               ID.
	 * @param string      $key              Key, `^[a-z][a-z0-9_]{0,63}$`.
	 * @param string      $label            Label.
	 * @param string      $type             One of TYPES.
	 * @param string      $helper_text      Helper text.
	 * @param int|null    $char_limit       Character limit.
	 * @param string[]    $choices          Choices (dropdown, multi-select).
	 * @param string[]    $post_types       Task post types it appears on.
	 * @param bool        $campaigns        Whether it appears on campaigns.
	 * @param string[]    $show_in_filters  Filter scopes.
	 * @param string      $group_label      One-level group.
	 * @param string|null $acf_field_key    ACF field it reads and writes instead.
	 * @param bool        $include_in_feeds Whether feeds carry it (EO-FEED-003).
	 * @param bool        $is_active        Whether it shows on tasks.
	 * @param int         $position         Order.
	 * @param string      $created_at       Created (UTC).
	 * @param string      $updated_at       Updated (UTC).
	 * @param bool        $show_by_default  Always shown on the task Details tab (R257).
	 * @param string      $source           One of SOURCES (EO-SET-019).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $key,
		public readonly string $label,
		public readonly string $type,
		public readonly string $helper_text,
		public readonly ?int $char_limit,
		public readonly array $choices,
		public readonly array $post_types,
		public readonly bool $campaigns,
		public readonly array $show_in_filters,
		public readonly string $group_label,
		public readonly ?string $acf_field_key,
		public readonly bool $include_in_feeds,
		public readonly bool $is_active,
		public readonly int $position,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly bool $show_by_default = false,
		public readonly string $source = self::SOURCE_NEW
	) {}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$targets = Json::decode_or( is_string( $row['targets'] ?? null ) ? $row['targets'] : null, array() );
		$targets = is_array( $targets ) ? $targets : array();
		$choices = Json::decode_or( is_string( $row['choices'] ?? null ) ? $row['choices'] : null, array() );
		$acf     = isset( $row['acf_field_key'] ) && is_string( $row['acf_field_key'] ) && '' !== $row['acf_field_key'] ? $row['acf_field_key'] : null;

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['field_key'] ?? '' ),
			(string) ( $row['label'] ?? '' ),
			(string) ( $row['type'] ?? self::TEXT ),
			(string) ( $row['helper_text'] ?? '' ),
			isset( $row['char_limit'] ) && null !== $row['char_limit'] ? (int) $row['char_limit'] : null,
			self::strings( $choices ),
			self::strings( $targets['post_types'] ?? array() ),
			! empty( $targets['campaigns'] ),
			self::strings( $targets['show_in_filters'] ?? array() ),
			(string) ( $row['group_label'] ?? '' ),
			$acf,
			! empty( $row['include_in_feeds'] ),
			! array_key_exists( 'is_active', $row ) || ! empty( $row['is_active'] ),
			(int) ( $row['position'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			! empty( $targets['show_by_default'] ),
			in_array( $targets['source'] ?? null, self::SOURCES, true ) ? (string) $targets['source'] : self::SOURCE_NEW
		);
	}

	/**
	 * Whether the field appears on tasks of a post type.
	 *
	 * @param string $post_type Post type.
	 */
	public function on_post_type( string $post_type ): bool {
		return in_array( $post_type, $this->post_types, true );
	}

	/**
	 * Whether the field appears on an object: a task of a post type, or a campaign.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param string $post_type   The task's post type.
	 */
	public function applies_to( string $object_type, string $post_type = '' ): bool {
		return 'campaign' === $object_type ? $this->campaigns : $this->on_post_type( $post_type );
	}

	/**
	 * Whether the field is linked to an ACF field (adopted, or the older "Use ACF field").
	 */
	public function is_acf(): bool {
		return null !== $this->acf_field_key;
	}

	/**
	 * Whether a date is kept the way ACF's date picker keeps it (`Ymd`) rather than `Y-m-d`.
	 */
	public function acf_date(): bool {
		return self::DATE === $this->type && $this->is_acf();
	}

	/**
	 * Whether the field is a Plan filter and List column.
	 */
	public function in_plan_filters(): bool {
		return $this->is_active && in_array( 'plan', $this->show_in_filters, true ) && in_array( $this->type, self::FILTERABLE_TYPES, true );
	}

	/**
	 * A list of non-empty strings.
	 *
	 * @param mixed $value Value.
	 * @return list<string>
	 */
	private static function strings( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $item ) {
			if ( is_scalar( $item ) && '' !== (string) $item ) {
				$out[] = (string) $item;
			}
		}

		return array_values( array_unique( $out ) );
	}
}
