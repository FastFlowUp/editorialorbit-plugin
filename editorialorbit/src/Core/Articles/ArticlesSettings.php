<?php
/**
 * `eorb_settings_articles` (settings-schema.md §7a), read with its defaults.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

defined( 'ABSPATH' ) || exit;

/**
 * The stored values over the defaults, typed, for the front end (no settings registry needed
 * there). Bad stored values read as their defaults.
 *
 * @phpstan-type Articles array{related_auto: bool, related_post_types: list<string>, related_count: int, related_layout: string, related_show_image: bool, related_show_date: bool, related_show_excerpt: bool, related_heading: string, related_same_campaign: bool, updated_auto: bool, updated_post_types: list<string>, updated_threshold_hours: int, updated_schema: bool}
 */
class ArticlesSettings {

	public const OPTION = 'eorb_settings_articles';

	/**
	 * Values read this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * Every value.
	 *
	 * @return Articles
	 */
	public function all(): array {
		if ( null !== $this->cache ) {
			/**
			 * Typed on the way in.
			 *
			 * @var Articles $cached
			 */
			$cached = $this->cache;
			return $cached;
		}

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$bool  = static fn( string $key, bool $fallback ): bool => array_key_exists( $key, $stored ) && is_bool( $stored[ $key ] ) ? $stored[ $key ] : $fallback;
		$int   = static function ( string $key, int $fallback, int $min, int $max ) use ( $stored ): int {
			$value = $stored[ $key ] ?? null;
			return is_int( $value ) && $value >= $min && $value <= $max ? $value : $fallback;
		};
		$types = static function ( string $key ) use ( $stored ): array {
			$value = $stored[ $key ] ?? null;
			$list  = is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
			return array() === $list ? array( 'post' ) : $list;
		};

		$layout  = $stored['related_layout'] ?? 'grid';
		$heading = $stored['related_heading'] ?? null;

		$all = array(
			'related_auto'            => $bool( 'related_auto', false ),
			'related_post_types'      => $types( 'related_post_types' ),
			'related_count'           => $int( 'related_count', 3, 1, 12 ),
			'related_layout'          => in_array( $layout, ArticlesTab::LAYOUTS, true ) ? (string) $layout : 'grid',
			'related_show_image'      => $bool( 'related_show_image', true ),
			'related_show_date'       => $bool( 'related_show_date', true ),
			'related_show_excerpt'    => $bool( 'related_show_excerpt', false ),
			'related_heading'         => is_string( $heading ) ? $heading : __( 'Related posts', 'editorialorbit' ),
			'related_same_campaign'   => $bool( 'related_same_campaign', false ),
			'updated_auto'            => $bool( 'updated_auto', false ),
			'updated_post_types'      => $types( 'updated_post_types' ),
			'updated_threshold_hours' => $int( 'updated_threshold_hours', 24, 0, 8760 ),
			'updated_schema'          => $bool( 'updated_schema', true ),
		);

		$this->cache = $all;

		return $all;
	}

	/**
	 * Forget the values read this request (after a save).
	 */
	public function forget(): void {
		$this->cache = null;
	}

	/**
	 * Whether related posts are added after the text of this post type.
	 *
	 * @param string $post_type Post type.
	 */
	public function related_auto_for( string $post_type ): bool {
		$all = $this->all();
		return $all['related_auto'] && in_array( $post_type, $all['related_post_types'], true );
	}

	/**
	 * Whether "Updated {date}" is added before the text of this post type.
	 *
	 * @param string $post_type Post type.
	 */
	public function updated_auto_for( string $post_type ): bool {
		$all = $this->all();
		return $all['updated_auto'] && in_array( $post_type, $all['updated_post_types'], true );
	}
}
