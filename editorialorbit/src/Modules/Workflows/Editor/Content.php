<?php
/**
 * A task's editor content: one row of `eorb_contents` (R35, data-model.md §3.29).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. `doc` is the ProseMirror JSON, the source of truth for the linked post's
 * `post_content` (EO-WF-028). `version` goes up by one on every save and is the
 * `expected_version` a save must name. Change content through ContentService only.
 */
final class Content {

	public const SYNC_OK      = 'ok';
	public const SYNC_PENDING = 'pending';
	public const SYNC_ERROR   = 'error';

	/**
	 * Build the content.
	 *
	 * @param int                       $id                     Content ID.
	 * @param int                       $task_id                Task.
	 * @param int|null                  $post_id                Linked post when last saved.
	 * @param array<string, mixed>      $doc                    ProseMirror doc.
	 * @param int                       $schema_version         DocSchema version.
	 * @param int                       $version                Save counter.
	 * @param string                    $content_hash           sha256 of the canonical doc, title and excerpt.
	 * @param array<string, mixed>      $seo                    SEO fields (and `excerpt`, see ContentService).
	 * @param array<string, mixed>|null $analysis          yoastseo result.
	 * @param int|null                  $featured_image_id      Featured image (R66).
	 * @param string                    $featured_image_alt     Its alt text.
	 * @param string|null               $featured_image_caption Its caption.
	 * @param string|null               $featured_image_source  Where it came from.
	 * @param int                       $word_count             Words.
	 * @param int                       $open_suggestions       Open suggestions.
	 * @param string                    $sync_state             `ok`, `pending` or `error`.
	 * @param string|null               $sync_error             Last sync error.
	 * @param string|null               $synced_at              Last sync.
	 * @param string|null               $synced_hash            Hash of what was last written to the post.
	 * @param string|null               $detached_at            Detached (EO-WF-031).
	 * @param int|null                  $detached_by            Who detached it.
	 * @param string|null               $detach_reason          Why.
	 * @param int|null                  $editing_user_id        Soft lock holder.
	 * @param string|null               $editing_at             Soft lock heartbeat.
	 * @param string|null               $locale                 Locale (R54d).
	 * @param int|null                  $translation_group      Translation group (R54d).
	 * @param bool                      $hold_sync              Saves don't write the post.
	 * @param int                       $updated_by             Last saved by.
	 * @param string                    $created_at             Created.
	 * @param string                    $updated_at             Last saved.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $task_id,
		public readonly ?int $post_id,
		public readonly array $doc,
		public readonly int $schema_version,
		public readonly int $version,
		public readonly string $content_hash,
		public readonly array $seo,
		public readonly ?array $analysis,
		public readonly ?int $featured_image_id,
		public readonly string $featured_image_alt,
		public readonly ?string $featured_image_caption,
		public readonly ?string $featured_image_source,
		public readonly int $word_count,
		public readonly int $open_suggestions,
		public readonly string $sync_state,
		public readonly ?string $sync_error,
		public readonly ?string $synced_at,
		public readonly ?string $synced_hash,
		public readonly ?string $detached_at,
		public readonly ?int $detached_by,
		public readonly ?string $detach_reason,
		public readonly ?int $editing_user_id,
		public readonly ?string $editing_at,
		public readonly ?string $locale,
		public readonly ?int $translation_group,
		public readonly bool $hold_sync,
		public readonly int $updated_by,
		public readonly string $created_at,
		public readonly string $updated_at
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_contents`.
	 */
	public static function from_row( array $row ): self {
		$int  = static fn( string $key ): ?int => isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : null;
		$str  = static fn( string $key ): ?string => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;
		$json = static function ( string $key ) use ( $row ): ?array {
			$value = Json::decode_or( isset( $row[ $key ] ) && is_string( $row[ $key ] ) ? $row[ $key ] : null, null );
			return is_array( $value ) ? $value : null;
		};

		$doc = $json( 'doc' );

		return new self(
			(int) $int( 'id' ),
			(int) $int( 'task_id' ),
			$int( 'post_id' ),
			null === $doc || array() === $doc ? DocSchema::empty_doc() : $doc,
			(int) ( $int( 'schema_version' ) ?? DocSchema::VERSION ),
			(int) ( $int( 'version' ) ?? 1 ),
			(string) ( $str( 'content_hash' ) ?? '' ),
			$json( 'seo' ) ?? array(),
			$json( 'analysis' ),
			$int( 'featured_image_id' ),
			(string) ( $str( 'featured_image_alt' ) ?? '' ),
			$str( 'featured_image_caption' ),
			$str( 'featured_image_source' ),
			(int) $int( 'word_count' ),
			(int) $int( 'open_suggestions' ),
			(string) ( $str( 'sync_state' ) ?? self::SYNC_PENDING ),
			$str( 'sync_error' ),
			$str( 'synced_at' ),
			$str( 'synced_hash' ),
			$str( 'detached_at' ),
			$int( 'detached_by' ),
			$str( 'detach_reason' ),
			$int( 'editing_user_id' ),
			$str( 'editing_at' ),
			$str( 'locale' ),
			$int( 'translation_group' ),
			1 === $int( 'hold_sync' ),
			(int) $int( 'updated_by' ),
			(string) ( $str( 'created_at' ) ?? '' ),
			(string) ( $str( 'updated_at' ) ?? '' )
		);
	}

	/**
	 * The excerpt (kept with the SEO fields; there is no column for it).
	 */
	public function excerpt(): string {
		return is_string( $this->seo['excerpt'] ?? null ) ? $this->seo['excerpt'] : '';
	}

	/**
	 * Whether the post was detached and is edited in WordPress (EO-WF-031).
	 */
	public function is_detached(): bool {
		return null !== $this->detached_at;
	}
}
