<?php
/**
 * A campaign or task template (`eorb_templates`, EO-PLAN-029).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable row. `payload` is the cleaned structure TemplatePayload describes: never dates,
 * assignees' work or content, only offsets in days from the start date chosen when it is used.
 */
final class Template {

	public const TYPE_CAMPAIGN = 'campaign';
	public const TYPE_TASK     = 'task';

	/**
	 * Template types.
	 *
	 * @var list<string>
	 */
	public const TYPES = array( self::TYPE_CAMPAIGN, self::TYPE_TASK );

	/**
	 * Build the value.
	 *
	 * @param int                  $id          ID.
	 * @param string               $type        `campaign` or `task`.
	 * @param string               $name        Name, 1 to 191 characters.
	 * @param string               $description Description.
	 * @param array<string, mixed> $payload     Cleaned payload.
	 * @param int                  $created_by  Who saved it.
	 * @param string               $created_at  UTC.
	 * @param string               $updated_at  UTC.
	 * @param string|null          $deleted_at  UTC soft-delete time.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $type,
		public readonly string $name,
		public readonly string $description,
		public readonly array $payload,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $deleted_at = null
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_templates`.
	 */
	public static function from_row( array $row ): self {
		$payload = Json::decode_or( isset( $row['payload'] ) ? (string) $row['payload'] : null, array() );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['type'] ?? '' ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['description'] ?? '' ),
			is_array( $payload ) ? $payload : array(),
			(int) ( $row['created_by'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			isset( $row['deleted_at'] ) && '' !== (string) $row['deleted_at'] ? (string) $row['deleted_at'] : null
		);
	}

	/**
	 * Who may use it: `everyone` (who can create its type) or `me` (its creator only).
	 */
	public function visibility(): string {
		return TemplatePayload::VISIBILITY_ME === ( $this->payload['visibility'] ?? null ) ? TemplatePayload::VISIBILITY_ME : TemplatePayload::VISIBILITY_EVERYONE;
	}

	/**
	 * Whether a user may see and use it ("Who can use it", SCR-PLAN-15).
	 *
	 * @param int $user_id User.
	 */
	public function is_visible_to( int $user_id ): bool {
		if ( null !== $this->deleted_at ) {
			return false;
		}

		return TemplatePayload::VISIBILITY_EVERYONE === $this->visibility() || ( $user_id > 0 && $user_id === $this->created_by );
	}
}
