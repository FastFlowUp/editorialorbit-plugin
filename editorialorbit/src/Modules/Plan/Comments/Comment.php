<?php
/**
 * An editorial comment: one row of `eorb_comments` (data-model.md §3.10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Comments;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Dates are UTC database values (`Y-m-d H:i:s`) or null. The body is stored
 * sanitised (`Kses::comment()`) with mentions as `@[user:ID]` tokens (security.md §3).
 * Change a comment through CommentService, never by writing the row directly.
 */
final class Comment {

	/**
	 * Object types a comment can belong to (`task`, and `campaign` for EO-PLAN-028).
	 *
	 * @var list<string>
	 */
	public const OBJECT_TYPES = array( 'task', 'campaign' );

	/**
	 * Build the comment.
	 *
	 * @param int         $id           Comment ID.
	 * @param string      $object_type  `task` or `campaign`.
	 * @param int         $object_id    Task or campaign ID.
	 * @param int|null    $task_id      Task ID for task comments.
	 * @param int|null    $parent_id    Top-level comment this one replies to.
	 * @param int         $author_id    Author (0 for imported or erased authors).
	 * @param string|null $author_label Label shown when there is no author account.
	 * @param string      $body         Sanitised body with `@[user:ID]` tokens.
	 * @param string      $kind         `comment`, `request_changes`, `send_back`, `skip`, `override`, `reopen`.
	 * @param string      $tag          `''` or `brief`.
	 * @param int[]       $mentions     Mentioned user IDs.
	 * @param string|null $anchor       Anchor JSON (EO-WF-025).
	 * @param string|null $resolved_at  When an anchored comment was resolved.
	 * @param int|null    $resolved_by  Who resolved it.
	 * @param string|null $edited_at    Last edit.
	 * @param string|null $deleted_at   When it was deleted.
	 * @param int|null    $deleted_by   Who deleted it.
	 * @param string      $origin       Where it was written.
	 * @param string      $created_at   Created.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $object_type,
		public readonly int $object_id,
		public readonly ?int $task_id,
		public readonly ?int $parent_id,
		public readonly int $author_id,
		public readonly ?string $author_label,
		public readonly string $body,
		public readonly string $kind,
		public readonly string $tag,
		public readonly array $mentions,
		public readonly ?string $anchor,
		public readonly ?string $resolved_at,
		public readonly ?int $resolved_by,
		public readonly ?string $edited_at,
		public readonly ?string $deleted_at,
		public readonly ?int $deleted_by,
		public readonly string $origin,
		public readonly string $created_at
	) {}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_comments`.
	 */
	public static function from_row( array $row ): self {
		$int = static fn( string $key ): ?int => isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) && (int) $row[ $key ] > 0 ? (int) $row[ $key ] : null;
		$str = static fn( string $key ): ?string => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;

		$mentions = Json::decode_or( $str( 'mentions' ), array() );
		$mentions = is_array( $mentions ) ? array_values( array_unique( array_filter( array_map( 'intval', $mentions ), static fn( int $id ): bool => $id > 0 ) ) ) : array();

		return new self(
			(int) $int( 'id' ),
			(string) ( $str( 'object_type' ) ?? 'task' ),
			(int) $int( 'object_id' ),
			$int( 'task_id' ),
			$int( 'parent_id' ),
			(int) $int( 'author_id' ),
			$str( 'author_label' ),
			(string) ( $row['body'] ?? '' ),
			(string) ( $str( 'kind' ) ?? 'comment' ),
			(string) ( $str( 'tag' ) ?? '' ),
			$mentions,
			$str( 'anchor' ),
			$str( 'resolved_at' ),
			$int( 'resolved_by' ),
			$str( 'edited_at' ),
			$str( 'deleted_at' ),
			$int( 'deleted_by' ),
			(string) ( $str( 'origin' ) ?? 'ui' ),
			(string) ( $str( 'created_at' ) ?? '' )
		);
	}

	/**
	 * Whether the comment was deleted (removed from view, EO-WF-007).
	 */
	public function is_deleted(): bool {
		return null !== $this->deleted_at;
	}

	/**
	 * Whether it is a reply.
	 */
	public function is_reply(): bool {
		return null !== $this->parent_id;
	}

	/**
	 * The text anchor `{mark_id, quote, version}` of a comment anchored in the editor
	 * (EO-WF-025), or null.
	 *
	 * @return array{mark_id: string, quote: string, version: int}|null
	 */
	public function anchor_data(): ?array {
		$anchor = null === $this->anchor ? null : Json::decode_or( $this->anchor, null );
		if ( ! is_array( $anchor ) || ! isset( $anchor['mark_id'] ) || ! is_string( $anchor['mark_id'] ) || '' === $anchor['mark_id'] ) {
			return null;
		}

		return array(
			'mark_id' => $anchor['mark_id'],
			'quote'   => isset( $anchor['quote'] ) && is_string( $anchor['quote'] ) ? $anchor['quote'] : '',
			'version' => isset( $anchor['version'] ) && is_numeric( $anchor['version'] ) ? (int) $anchor['version'] : 0,
		);
	}

	/**
	 * Whether it is anchored to text in the editor (EO-WF-025).
	 */
	public function is_anchored(): bool {
		return null !== $this->anchor_data();
	}

	/**
	 * Whether an anchored comment was resolved.
	 */
	public function is_resolved(): bool {
		return null !== $this->resolved_at;
	}
}
