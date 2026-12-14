<?php
/**
 * One row of `eorb_publish_targets`: a task's copy on one site.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use EditorialOrbit\Support\Json;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * `status` (data-model.md): `draft`, `scheduled`, `live`, `failed`, `out_of_sync`, `removed`,
 * `blocked_environment`. `remote_id` is the post ID on the site; the protocol's remote ID (the
 * route key) is `pt_{id}` (R331). The card's label comes from display_status() (TC-HUB-010f).
 */
final class PublishTarget {

	public const DRAFT       = 'draft';
	public const SCHEDULED   = 'scheduled';
	public const LIVE        = 'live';
	public const FAILED      = 'failed';
	public const OUT_OF_SYNC = 'out_of_sync';
	public const REMOVED     = 'removed';
	public const BLOCKED     = 'blocked_environment';

	/**
	 * Keys `overrides` may hold (EO-HUB-011, R66).
	 */
	public const OVERRIDE_KEYS = array( 'title', 'slug', 'excerpt', 'author', 'categories', 'tags', 'featured_media', 'featured_alt', 'featured_caption', 'scheduled_at', 'canonical' );

	/**
	 * Keys `seo_overrides` may hold (EO-HUB-012).
	 */
	public const SEO_KEYS = array( 'title', 'description', 'focus_keyword', 'canonical', 'og' );

	/**
	 * Build a target.
	 *
	 * @param int                  $id                ID.
	 * @param int                  $task_id           Task.
	 * @param string               $target_type       `site` (or `feed`, M4).
	 * @param int|null             $site_id           Site.
	 * @param int|null             $feed_id           Feed.
	 * @param array<string, mixed> $overrides         Overrides.
	 * @param array<string, mixed> $seo_overrides     SEO overrides.
	 * @param string               $status            Status.
	 * @param int|null             $remote_id         Post ID on the site.
	 * @param string|null          $remote_url        Its address.
	 * @param string|null          $permalink         Its permalink.
	 * @param bool                 $sync_from_master  Updates go out (false after "Keep the site's version").
	 * @param string               $drift_state       `none`, `edited`, `unpublished`, `trashed`.
	 * @param array<string, mixed> $drift_detail      What changed, who, when.
	 * @param string|null          $drift_detected_at When.
	 * @param string|null          $published_at      Published on the site.
	 * @param string|null          $removed_at        Removed.
	 * @param string               $canonical         `self`, `master`, `custom` (R562).
	 * @param string|null          $scheduled_at      Scheduled on the site.
	 * @param string|null          $content_hash      Hash last sent.
	 * @param string|null          $last_pushed_at    Last push.
	 * @param string|null          $last_error        Last error.
	 * @param string|null          $locale            Locale (the site's when created, EO-CORE-016).
	 * @param int|null             $translation_group Translation group (the task's when created).
	 * @param string               $created_at        Created.
	 * @param string               $updated_at        Updated.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $task_id,
		public readonly string $target_type,
		public readonly ?int $site_id,
		public readonly ?int $feed_id,
		public readonly array $overrides,
		public readonly array $seo_overrides,
		public readonly string $status,
		public readonly ?int $remote_id,
		public readonly ?string $remote_url,
		public readonly ?string $permalink,
		public readonly bool $sync_from_master,
		public readonly string $drift_state,
		public readonly array $drift_detail,
		public readonly ?string $drift_detected_at,
		public readonly ?string $published_at,
		public readonly ?string $removed_at,
		public readonly string $canonical,
		public readonly ?string $scheduled_at,
		public readonly ?string $content_hash,
		public readonly ?string $last_pushed_at,
		public readonly ?string $last_error,
		public readonly ?string $locale,
		public readonly ?int $translation_group,
		public readonly string $created_at,
		public readonly string $updated_at
	) {
	}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$str  = static fn( string $key ): ?string => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;
		$int  = static fn( string $key ): ?int => isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : null;
		$json = static function ( string $key ) use ( $row ): array {
			$value = Json::decode_or( isset( $row[ $key ] ) && is_string( $row[ $key ] ) ? $row[ $key ] : null, array() );
			return is_array( $value ) ? $value : array();
		};

		return new self(
			(int) $int( 'id' ),
			(int) $int( 'task_id' ),
			(string) ( $str( 'target_type' ) ?? 'site' ),
			$int( 'site_id' ),
			$int( 'feed_id' ),
			$json( 'overrides' ),
			$json( 'seo_overrides' ),
			(string) ( $str( 'status' ) ?? self::DRAFT ),
			$int( 'remote_id' ),
			$str( 'remote_url' ),
			$str( 'permalink' ),
			1 === $int( 'sync_from_master' ),
			(string) ( $str( 'drift_state' ) ?? 'none' ),
			$json( 'drift_detail' ),
			$str( 'drift_detected_at' ),
			$str( 'published_at' ),
			$str( 'removed_at' ),
			(string) ( $str( 'canonical' ) ?? 'self' ),
			$str( 'scheduled_at' ),
			$str( 'content_hash' ),
			$str( 'last_pushed_at' ),
			$str( 'last_error' ),
			$str( 'locale' ),
			$int( 'translation_group' ),
			(string) ( $str( 'created_at' ) ?? '' ),
			(string) ( $str( 'updated_at' ) ?? '' )
		);
	}

	/**
	 * The protocol's remote ID, the route key on the site (`pt_{id}`).
	 */
	public function remote_key(): string {
		return 'pt_' . $this->id;
	}

	/**
	 * The target ID from a remote key, or 0.
	 *
	 * @param string $remote_key `pt_{id}`.
	 */
	public static function id_from_remote_key( string $remote_key ): int {
		return 1 === preg_match( '/^pt_(\d+)$/', $remote_key, $match ) ? (int) $match[1] : 0;
	}

	/**
	 * Whether a post exists on the site for this target.
	 */
	public function has_remote_post(): bool {
		return null !== $this->remote_id && $this->remote_id > 0;
	}

	/**
	 * The card's state (TC-HUB-010f): `draft`, `scheduled_after_approval`, `scheduled`, `live`,
	 * `failed`, `out_of_sync` ("Changed on the site"), `removed`, `blocked_environment`, and
	 * `unscheduled` ("Unscheduled · needs approval again", TC-HUB-013c) for a target that was
	 * scheduled on the site and taken back when the approval reset.
	 *
	 * @param bool $approved Whether the task's approval check has passed.
	 * @param bool $has_time Whether the copy has a publish time (the task's or its own).
	 */
	public function display_status( bool $approved, bool $has_time = false ): string {
		switch ( $this->status ) {
			case self::LIVE:
			case self::FAILED:
			case self::OUT_OF_SYNC:
			case self::REMOVED:
			case self::BLOCKED:
				return $this->status;
			case self::SCHEDULED:
				return $approved ? 'scheduled' : 'scheduled_after_approval';
			default:
				if ( true === ( $this->overrides['_unscheduled'] ?? false ) && ! $approved ) {
					return 'unscheduled';
				}
				return ! $approved && $has_time ? 'scheduled_after_approval' : 'draft';
		}
	}

	/**
	 * The relay delivery this target waits for (R612): `{id, action, status, attempts,
	 * last_error, since}`, or null when it isn't waiting for the publishing relay.
	 *
	 * @return array<string, mixed>|null
	 */
	public function relay(): ?array {
		$relay = $this->overrides['_relay'] ?? null;

		return is_array( $relay ) && is_string( $relay['id'] ?? null ) ? $relay : null;
	}

	/**
	 * Overrides a person set (internal markers such as `_unscheduled` left out).
	 *
	 * @return array<string, mixed>
	 */
	public function public_overrides(): array {
		return array_intersect_key( $this->overrides, array_flip( self::OVERRIDE_KEYS ) );
	}

	/**
	 * The REST shape's `drift` (null when the copy matches).
	 *
	 * @return array{state: string, detail: array<string, mixed>, detected_at: string|null}|null
	 */
	public function drift(): ?array {
		if ( 'none' === $this->drift_state ) {
			return null;
		}

		return array(
			'state'       => $this->drift_state,
			'detail'      => $this->drift_detail,
			'detected_at' => Dates::to_iso( $this->drift_detected_at ),
		);
	}
}
