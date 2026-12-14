<?php
/**
 * The editor's SEO fields into Yoast, Rank Math or EditorialOrbit post meta (EO-WF-029, R37).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Seo;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * The SEO plugin is detected when the meta is written, Yoast first (compatibility.md: "both
 * active: Yoast wins"): Yoast SEO defines `WPSEO_VERSION`, Rank Math `RANK_MATH_VERSION`.
 * With neither, the fields go to EditorialOrbit meta (`_eorb_seo_title`, `_eorb_seo_description`,
 * `_eorb_seo_focus_keyword`, `_eorb_canonical`, `_eorb_og`), which SeoFallbackOutput prints.
 *
 * Only keys with a value are written. A key EditorialOrbit wrote before (post meta
 * `_eorb_seo_written`) is deleted when its field is emptied; keys someone else set are never
 * touched (connector-protocol.md §6).
 *
 * Fields: `title`, `description`, `focus_keyword`, `canonical`, `og_title`, `og_description`,
 * `og_image` (URL), `og_image_id`; the EditorialOrbit map stores the three Open Graph values as
 * one JSON meta, `og`.
 */
class SeoMetaWriter {

	public const YOAST     = 'yoast';
	public const RANK_MATH = 'rank_math';
	public const EO        = 'eo';

	/**
	 * Post meta: the keys EditorialOrbit wrote (data-model.md §5).
	 */
	public const WRITTEN_META = '_eorb_seo_written';

	/**
	 * Post meta keys of the EditorialOrbit fallback.
	 */
	public const META_TITLE       = '_eorb_seo_title';
	public const META_DESCRIPTION = '_eorb_seo_description';
	public const META_KEYWORD     = '_eorb_seo_focus_keyword';
	public const META_CANONICAL   = '_eorb_canonical';
	public const META_OG          = '_eorb_og';

	/**
	 * Field → meta key, per plugin (R37, connector-protocol.md §6).
	 *
	 * @var array<string, array<string, string>>
	 */
	private const MAPS = array(
		self::YOAST     => array(
			'title'          => '_yoast_wpseo_title',
			'description'    => '_yoast_wpseo_metadesc',
			'focus_keyword'  => '_yoast_wpseo_focuskw',
			'canonical'      => '_yoast_wpseo_canonical',
			'og_title'       => '_yoast_wpseo_opengraph-title',
			'og_description' => '_yoast_wpseo_opengraph-description',
			'og_image'       => '_yoast_wpseo_opengraph-image',
			'og_image_id'    => '_yoast_wpseo_opengraph-image-id',
		),
		self::RANK_MATH => array(
			'title'          => 'rank_math_title',
			'description'    => 'rank_math_description',
			'focus_keyword'  => 'rank_math_focus_keyword',
			'canonical'      => 'rank_math_canonical_url',
			'og_title'       => 'rank_math_facebook_title',
			'og_description' => 'rank_math_facebook_description',
			'og_image'       => 'rank_math_facebook_image',
			'og_image_id'    => 'rank_math_facebook_image_id',
		),
		self::EO        => array(
			'title'         => self::META_TITLE,
			'description'   => self::META_DESCRIPTION,
			'focus_keyword' => self::META_KEYWORD,
			'canonical'     => self::META_CANONICAL,
			'og'            => self::META_OG,
		),
	);

	/**
	 * Detects the active SEO plugin (tests replace it).
	 *
	 * @var Closure(): string
	 */
	private Closure $detector;

	/**
	 * Build the writer.
	 *
	 * @param Closure|null $detector Returns `yoast`, `rank_math` or `eo`.
	 * @phpstan-param (Closure(): string)|null $detector
	 */
	public function __construct( ?Closure $detector = null ) {
		$this->detector = $detector ?? static fn(): string => self::detect();
	}

	/**
	 * Replace the detector (tests: "Yoast active").
	 *
	 * @param Closure|null $detector Returns `yoast`, `rank_math` or `eo`; null for the real check.
	 * @phpstan-param (Closure(): string)|null $detector
	 */
	public function set_detector( ?Closure $detector ): void {
		$this->detector = $detector ?? static fn(): string => self::detect();
	}

	/**
	 * Which SEO plugin is active: `yoast`, `rank_math` or `eo` (neither).
	 */
	public static function detect(): string {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return self::YOAST;
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return self::RANK_MATH;
		}

		return self::EO;
	}

	/**
	 * The plugin the meta goes to on this site.
	 */
	public function plugin(): string {
		$plugin = ( $this->detector )();

		return in_array( $plugin, array( self::YOAST, self::RANK_MATH ), true ) ? $plugin : self::EO;
	}

	/**
	 * Field → meta key for a plugin, after `eorb_seo_meta_map`.
	 *
	 * @param string $plugin `yoast`, `rank_math` or `eo`.
	 * @return array<string, string>
	 */
	public function map( string $plugin ): array {
		$map = self::MAPS[ $plugin ] ?? self::MAPS[ self::EO ];

		/**
		 * Filters which post meta key each SEO field is written to (EO-WF-029, EO-HUB-012).
		 *
		 * @param array  $map    Field => meta key (`title`, `description`, `focus_keyword`, `canonical`,
		 *                       `og_title`, `og_description`, `og_image`, `og_image_id`; `og` for `eo`).
		 * @param string $plugin `yoast`, `rank_math` or `eo`.
		 */
		$filtered = apply_filters( 'eorb_seo_meta_map', $map, $plugin );
		if ( ! is_array( $filtered ) ) {
			return $map;
		}

		$out = array();
		foreach ( $filtered as $field => $key ) {
			if ( is_string( $field ) && is_string( $key ) && '' !== $key ) {
				$out[ $field ] = $key;
			}
		}

		return $out;
	}

	/**
	 * Write the SEO fields of the editor to the post.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $seo     `{title, description, focus_keyword, canonical, og: {title, description, image_id}}`.
	 * @return array{plugin: string, written: list<string>} The plugin and the meta keys now holding EditorialOrbit values.
	 */
	public function write( int $post_id, array $seo ): array {
		$plugin = $this->plugin();
		$values = self::EO === $plugin ? self::eo_values( $seo ) : self::plugin_values( $seo );
		$map    = $this->map( $plugin );

		$before  = get_post_meta( $post_id, self::WRITTEN_META, true );
		$before  = is_array( $before ) ? array_values( array_filter( $before, 'is_string' ) ) : array();
		$written = array();

		foreach ( $map as $field => $key ) {
			$value = $values[ $field ] ?? '';
			if ( '' === $value ) {
				continue;
			}
			update_post_meta( $post_id, $key, wp_slash( $value ) );
			$written[] = $key;
		}

		foreach ( array_diff( $before, $written ) as $key ) {
			delete_post_meta( $post_id, $key );
		}

		sort( $written );
		if ( array() === $written ) {
			delete_post_meta( $post_id, self::WRITTEN_META );
		} elseif ( $written !== $before ) {
			update_post_meta( $post_id, self::WRITTEN_META, $written );
		}

		return array(
			'plugin'  => $plugin,
			'written' => $written,
		);
	}

	/**
	 * Values for Yoast and Rank Math, by field.
	 *
	 * @param array<string, mixed> $seo SEO fields.
	 * @return array<string, string>
	 */
	private static function plugin_values( array $seo ): array {
		$og       = is_array( $seo['og'] ?? null ) ? $seo['og'] : array();
		$image_id = is_int( $og['image_id'] ?? null ) && $og['image_id'] > 0 ? $og['image_id'] : 0;
		$image    = $image_id > 0 ? (string) wp_get_attachment_image_url( $image_id, 'full' ) : '';

		return array(
			'title'          => self::text( $seo['title'] ?? null ),
			'description'    => self::text( $seo['description'] ?? null ),
			'focus_keyword'  => self::text( $seo['focus_keyword'] ?? null ),
			'canonical'      => self::text( $seo['canonical'] ?? null ),
			'og_title'       => self::text( $og['title'] ?? null ),
			'og_description' => self::text( $og['description'] ?? null ),
			'og_image'       => '' === $image ? '' : $image,
			'og_image_id'    => '' === $image ? '' : (string) $image_id,
		);
	}

	/**
	 * Values for the EditorialOrbit fallback, by field (`og` is one JSON value).
	 *
	 * @param array<string, mixed> $seo SEO fields.
	 * @return array<string, string>
	 */
	private static function eo_values( array $seo ): array {
		$og  = is_array( $seo['og'] ?? null ) ? $seo['og'] : array();
		$eo  = array();
		$out = array(
			'title'         => self::text( $seo['title'] ?? null ),
			'description'   => self::text( $seo['description'] ?? null ),
			'focus_keyword' => self::text( $seo['focus_keyword'] ?? null ),
			'canonical'     => self::text( $seo['canonical'] ?? null ),
			'og'            => '',
		);

		foreach ( array( 'title', 'description' ) as $key ) {
			if ( '' !== self::text( $og[ $key ] ?? null ) ) {
				$eo[ $key ] = self::text( $og[ $key ] );
			}
		}
		if ( is_int( $og['image_id'] ?? null ) && $og['image_id'] > 0 ) {
			$eo['image_id'] = $og['image_id'];
		}
		if ( array() !== $eo ) {
			$out['og'] = (string) wp_json_encode( $eo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return $out;
	}

	/**
	 * A trimmed string, or ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}
}
