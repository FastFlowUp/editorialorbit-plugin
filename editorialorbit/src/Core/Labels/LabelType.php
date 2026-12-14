<?php
/**
 * One label type: a row of `eorb_label_types` (data-model.md §3.13, EO-SET-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Labels;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable. `taxonomy` is `eorb_lbl_<slug>` for new types, or the mapped taxonomy when
 * `is_mapped` (e.g. `category`). `object_types` holds post types (including `attachment`)
 * plus `task` and `campaign`.
 */
final class LabelType {

	/**
	 * Prefix of the taxonomies EditorialOrbit registers (R70).
	 */
	public const TAXONOMY_PREFIX = 'eorb_lbl_';

	/**
	 * Object types that aren't WordPress post types: tasks without a post and campaigns.
	 */
	public const OWN_OBJECT_TYPES = array( 'task', 'campaign' );

	/**
	 * Build a label type.
	 *
	 * @param int         $id                 ID.
	 * @param string      $slug               Slug, `^[a-z0-9_]{1,23}$`.
	 * @param string      $name               Name.
	 * @param string      $taxonomy           Taxonomy name.
	 * @param bool        $is_mapped          Uses an existing taxonomy.
	 * @param bool        $single_value       One value only.
	 * @param bool        $required           Needed before submitting for review.
	 * @param bool        $required_at_upload Needed when a file is uploaded (EO-LIB-003).
	 * @param string      $helper_text        Helper text.
	 * @param string[]    $object_types       Post types plus `task`, `campaign`.
	 * @param bool        $is_public          Taxonomy is public (feeds, front end).
	 * @param bool        $include_in_feeds   Shown in the JSON feed (EO-FEED-003).
	 * @param bool        $is_protected       Imported as protected (CMP).
	 * @param int         $position           Sort order.
	 * @param string|null $deleted_at         Soft-delete time (UTC), null when live.
	 * @param bool        $show_by_default    Always shown on the task Details tab (R257).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $slug,
		public readonly string $name,
		public readonly string $taxonomy,
		public readonly bool $is_mapped,
		public readonly bool $single_value,
		public readonly bool $required,
		public readonly bool $required_at_upload,
		public readonly string $helper_text,
		public readonly array $object_types,
		public readonly bool $is_public,
		public readonly bool $include_in_feeds,
		public readonly bool $is_protected = false,
		public readonly int $position = 0,
		public readonly ?string $deleted_at = null,
		public readonly bool $show_by_default = false
	) {
	}

	/**
	 * The taxonomy name for a new label type's slug.
	 *
	 * @param string $slug Label type slug.
	 */
	public static function taxonomy_for( string $slug ): string {
		return self::TAXONOMY_PREFIX . $slug;
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_label_types`.
	 */
	public static function from_row( array $row ): self {
		$types = Json::decode_or( isset( $row['object_types'] ) ? (string) $row['object_types'] : null, array() );
		$types = is_array( $types ) ? array_values( array_map( 'strval', array_filter( $types, 'is_scalar' ) ) ) : array();

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['slug'] ?? '' ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['taxonomy'] ?? '' ),
			(bool) (int) ( $row['is_mapped'] ?? 0 ),
			(bool) (int) ( $row['single_value'] ?? 0 ),
			(bool) (int) ( $row['required'] ?? 0 ),
			(bool) (int) ( $row['required_at_upload'] ?? 0 ),
			(string) ( $row['helper_text'] ?? '' ),
			$types,
			(bool) (int) ( $row['is_public'] ?? 0 ),
			(bool) (int) ( $row['include_in_feeds'] ?? 0 ),
			(bool) (int) ( $row['is_protected'] ?? 0 ),
			(int) ( $row['position'] ?? 0 ),
			isset( $row['deleted_at'] ) ? (string) $row['deleted_at'] : null,
			(bool) (int) ( $row['show_by_default'] ?? 0 )
		);
	}

	/**
	 * Whether the type is soft-deleted.
	 */
	public function is_deleted(): bool {
		return null !== $this->deleted_at;
	}

	/**
	 * The WordPress post types among the object types (no `task` or `campaign`).
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		return array_values( array_diff( $this->object_types, self::OWN_OBJECT_TYPES ) );
	}

	/**
	 * Whether the type applies to an object type (`post`, `attachment`, `task`, …).
	 *
	 * @param string $object_type Object type.
	 */
	public function applies_to( string $object_type ): bool {
		return in_array( $object_type, $this->object_types, true );
	}
}
