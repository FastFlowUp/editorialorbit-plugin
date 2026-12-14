<?php
/**
 * One custom feed (`eorb_feeds`, data-model.md §3.40; R46).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable row. `selection` is `{targeted: bool, rule: {campaign[], include_sub_campaigns,
 * label[], category[], site[]}|null}`; `extensions` is `{labels[], fields[]}`.
 *
 * @phpstan-type Rule array{campaign: list<int>, include_sub_campaigns: bool, label: list<string>, category: list<int>, site: list<int>}
 * @phpstan-type Selection array{targeted: bool, rule: Rule|null}
 * @phpstan-type Extensions array{labels: list<string>, fields: list<string>}
 */
final class Feed {

	public const FORMATS = array( 'rss', 'atom', 'json' );

	/**
	 * Build a feed.
	 *
	 * @param int         $id               ID.
	 * @param string      $name             Name.
	 * @param string      $slug             Slug.
	 * @param array       $formats         Formats.
	 * @phpstan-param list<string> $formats
	 * @param array       $selection        Selection.
	 * @param int         $item_count       Items (1–100).
	 * @param string      $content_mode     `full` or `excerpt`.
	 * @param bool        $include_image    Featured image on.
	 * @param array       $extensions       Extensions.
	 * @param string      $visibility       `public` or `private`.
	 * @param string|null $token_hash       sha256 of the token.
	 * @param string|null $token_last4      Last 4 characters.
	 * @param string|null $token_rotated_at Last regeneration (UTC).
	 * @param int         $settings_version Settings version.
	 * @param int         $created_by       Creator.
	 * @param string      $created_at       Created (UTC).
	 * @param string      $updated_at       Updated (UTC).
	 * @param string|null $deleted_at       Soft delete (UTC).
	 * @phpstan-param Selection $selection
	 * @phpstan-param Extensions $extensions
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $slug,
		public readonly array $formats,
		public readonly array $selection,
		public readonly int $item_count,
		public readonly string $content_mode,
		public readonly bool $include_image,
		public readonly array $extensions,
		public readonly string $visibility,
		public readonly ?string $token_hash,
		public readonly ?string $token_last4,
		public readonly ?string $token_rotated_at,
		public readonly int $settings_version,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $deleted_at
	) {
	}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$formats = array_values( array_intersect( self::FORMATS, explode( ',', (string) ( $row['formats'] ?? '' ) ) ) );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['slug'] ?? '' ),
			$formats,
			self::selection( Json::decode_or( isset( $row['selection'] ) ? (string) $row['selection'] : null, array() ) ),
			(int) ( $row['item_count'] ?? 20 ),
			'full' === ( $row['content_mode'] ?? '' ) ? 'full' : 'excerpt',
			! empty( $row['include_image'] ),
			self::extensions( Json::decode_or( isset( $row['extensions'] ) ? (string) $row['extensions'] : null, array() ) ),
			'private' === ( $row['visibility'] ?? '' ) ? 'private' : 'public',
			isset( $row['token_hash'] ) ? (string) $row['token_hash'] : null,
			isset( $row['token_last4'] ) ? (string) $row['token_last4'] : null,
			isset( $row['token_rotated_at'] ) ? (string) $row['token_rotated_at'] : null,
			(int) ( $row['settings_version'] ?? 1 ),
			(int) ( $row['created_by'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			isset( $row['deleted_at'] ) ? (string) $row['deleted_at'] : null
		);
	}

	/**
	 * A clean selection.
	 *
	 * @param mixed $raw Decoded JSON.
	 * @return Selection
	 */
	public static function selection( $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$rule = isset( $raw['rule'] ) && is_array( $raw['rule'] ) ? $raw['rule'] : null;
		$ints = static fn( $list ): array => is_array( $list ) ? array_values( array_unique( array_filter( array_map( 'intval', array_filter( $list, 'is_numeric' ) ), static fn( int $id ): bool => $id > 0 ) ) ) : array(); // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.listFound -- descriptive parameter name.

		if ( null !== $rule ) {
			$labels = isset( $rule['label'] ) && is_array( $rule['label'] ) ? array_values( array_unique( array_filter( array_map( 'strval', array_filter( $rule['label'], 'is_string' ) ), static fn( string $pair ): bool => 1 === preg_match( '/^[a-z0-9_]{1,23}:[a-z0-9_%-]{1,200}$/', $pair ) ) ) ) : array();
			$rule   = array(
				'campaign'              => $ints( $rule['campaign'] ?? array() ),
				'include_sub_campaigns' => array_key_exists( 'include_sub_campaigns', $rule ) ? (bool) $rule['include_sub_campaigns'] : true,
				'label'                 => $labels,
				'category'              => $ints( $rule['category'] ?? array() ),
				'site'                  => $ints( $rule['site'] ?? array() ),
			);
			if ( array() === $rule['campaign'] && array() === $rule['label'] && array() === $rule['category'] && array() === $rule['site'] ) {
				$rule = null;
			}
		}

		return array(
			'targeted' => array_key_exists( 'targeted', $raw ) ? (bool) $raw['targeted'] : true,
			'rule'     => $rule,
		);
	}

	/**
	 * Clean extensions.
	 *
	 * @param mixed $raw Decoded JSON.
	 * @return Extensions
	 */
	public static function extensions( $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$list = static fn( $value, string $pattern ): array => is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'strval', array_filter( $value, 'is_string' ) ), static fn( string $key ): bool => 1 === preg_match( $pattern, $key ) ) ) ) : array();

		return array(
			'labels' => $list( $raw['labels'] ?? array(), '/^[a-z0-9_]{1,23}$/' ),
			'fields' => $list( $raw['fields'] ?? array(), '/^[a-z0-9_]{1,64}$/' ),
		);
	}

	/**
	 * Whether a format is on.
	 *
	 * @param string $format `rss`, `atom` or `json`.
	 */
	public function has_format( string $format ): bool {
		return in_array( $format, $this->formats, true );
	}

	/**
	 * Whether the feed needs a token.
	 */
	public function is_private(): bool {
		return 'private' === $this->visibility;
	}

	/**
	 * Whether the feed is soft-deleted.
	 */
	public function is_deleted(): bool {
		return null !== $this->deleted_at;
	}

	/**
	 * Whether a token opens this feed (constant-time compare of the sha256).
	 *
	 * @param string $token Token from the request.
	 */
	public function token_matches( string $token ): bool {
		return '' !== $token && null !== $this->token_hash && hash_equals( $this->token_hash, hash( 'sha256', $token ) );
	}

	/**
	 * The feed URL of one format (with the token when given).
	 *
	 * @param string      $format Format.
	 * @param string|null $token  Token to include.
	 */
	public function url( string $format, ?string $token = null ): string {
		global $wp_rewrite;

		$url = $wp_rewrite instanceof \WP_Rewrite && $wp_rewrite->using_permalinks()
			? home_url( '/feed/eo/' . $this->slug . '.' . $format )
			: add_query_arg(
				array(
					'eorb_feed'        => $this->slug,
					'eorb_feed_format' => $format,
				),
				home_url( '/' )
			);

		return null === $token ? $url : add_query_arg( 'token', $token, $url );
	}

	/**
	 * URLs of every format that is on.
	 *
	 * @param string|null $token Token to include.
	 * @return array<string, string>
	 */
	public function urls( ?string $token = null ): array {
		$out = array();
		foreach ( $this->formats as $format ) {
			$out[ $format ] = $this->url( $format, $token );
		}

		return $out;
	}
}
