<?php
/**
 * `dateModified` in structured data from the meaningful update (EO-CORE-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use EditorialOrbit\Core\Seo\SeoFallbackOutput;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * With Yoast SEO, its `wpseo_schema_article` and `wpseo_schema_webpage` pieces get our date;
 * with Rank Math (`rank_math/json_ld`) and All in One SEO (`aioseo_schema_output`), every
 * entity that already has a `dateModified` gets it. No SEO plugin that prints structured data
 * (`SCHEMA_PLUGINS`, R941): one small `Article` JSON-LD in `wp_head`, only for posts that show
 * an "Updated" date (filter `eorb_updated_date_fallback_schema` turns it off); with one of
 * them, never, so a page has one article entity and one `dateModified`. Posts without a shown
 * update are left exactly as the SEO plugin made them. Rank Math counts only once it prints its
 * `<head>` tags (set up, R741). Off with Settings › General › Updated date › "Tell search
 * engines" (`updated_schema`).
 */
class UpdatedDateSchema {

	/**
	 * SEO plugins that print their own structured data, by the constant each one defines
	 * (R941): our fallback JSON-LD stays off while one is active.
	 *
	 * @var array<string, string>
	 */
	public const SCHEMA_PLUGINS = array(
		'WPSEO_VERSION'             => 'Yoast SEO',
		'RANK_MATH_VERSION'         => 'Rank Math',
		'AIOSEO_VERSION'            => 'All in One SEO',
		'SEOPRESS_VERSION'          => 'SEOPress',
		'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
		'SLIM_SEO_VER'              => 'Slim SEO',
		'SMARTCRAWL_PLUGIN_DIR'     => 'SmartCrawl',
		'SQ_VERSION'                => 'Squirrly SEO',
	);

	/**
	 * Build the integration.
	 *
	 * @param ArticlesSettings $settings Settings.
	 * @param UpdatedDate      $updated  Updated date.
	 */
	public function __construct( private ArticlesSettings $settings, private UpdatedDate $updated ) {}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'wpseo_schema_article', array( $this, 'yoast_piece' ) );
		add_filter( 'wpseo_schema_webpage', array( $this, 'yoast_piece' ) );
		add_filter( 'rank_math/json_ld', array( $this, 'rank_math' ), 99 );
		add_filter( 'aioseo_schema_output', array( $this, 'graph' ), 99 );
		add_action( 'wp_head', array( $this, 'fallback' ), 20 );
	}

	/**
	 * The ISO date for the post being read, or null.
	 */
	public function date_for_current(): ?string {
		if ( ! $this->settings->all()['updated_schema'] || ! is_singular() ) {
			return null;
		}
		$post = get_queried_object();

		return $post instanceof WP_Post ? UpdatedDate::iso( $this->updated->shown( $post ) ) : null;
	}

	/**
	 * Yoast SEO piece filter.
	 *
	 * @param mixed $data Schema piece.
	 * @return mixed
	 */
	public function yoast_piece( $data ) {
		$date = $this->date_for_current();
		if ( null !== $date && is_array( $data ) ) {
			$data['dateModified'] = $date;
		}

		return $data;
	}

	/**
	 * Rank Math JSON-LD filter.
	 *
	 * @param mixed $data Entities by key.
	 * @return mixed
	 */
	public function rank_math( $data ) {
		return $this->graph( $data );
	}

	/**
	 * Rank Math's entities by key, or All in One SEO's `@graph` list: every entity that already
	 * has a `dateModified` gets ours.
	 *
	 * @param mixed $data Entities.
	 * @return mixed
	 */
	public function graph( $data ) {
		$date = $this->date_for_current();
		if ( null === $date || ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $entity ) {
			if ( is_array( $entity ) && array_key_exists( 'dateModified', $entity ) ) {
				$data[ $key ]['dateModified'] = $date;
			}
		}

		return $data;
	}

	/**
	 * `wp_head` 20: our own small JSON-LD when no SEO plugin prints structured data.
	 */
	public function fallback(): void {
		if ( null !== $this->schema_plugin() ) {
			return;
		}
		$date = $this->date_for_current();
		$post = get_queried_object();

		/**
		 * Filters whether EditorialOrbit prints its own Article JSON-LD with `dateModified`
		 * when neither Yoast SEO nor Rank Math is active.
		 *
		 * @param bool $print Default true.
		 */
		if ( null === $date || ! $post instanceof WP_Post || ! apply_filters( 'eorb_updated_date_fallback_schema', true ) ) {
			return;
		}

		$url  = (string) get_permalink( $post );
		$data = array(
			'@context'         => 'https://schema.org',
			'@type'            => 'Article',
			'mainEntityOfPage' => $url,
			'headline'         => wp_strip_all_tags( get_the_title( $post ) ),
			'datePublished'    => (string) get_post_time( 'c', true, $post ),
			'dateModified'     => $date,
		);

		echo '<script type="application/ld+json" class="eorb-schema">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n";
	}

	/**
	 * The active SEO plugin that prints structured data, or null.
	 */
	protected function schema_plugin(): ?string {
		foreach ( self::SCHEMA_PLUGINS as $constant => $name ) {
			if ( 'RANK_MATH_VERSION' !== $constant && defined( $constant ) ) {
				return $name;
			}
		}

		// Rank Math prints nothing in `<head>` until it's set up (R741): then the page is ours.
		return $this->rank_math_active() && SeoFallbackOutput::rank_math_prints() ? 'Rank Math' : null;
	}

	/**
	 * Whether Rank Math is active.
	 */
	protected function rank_math_active(): bool {
		return defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false );
	}
}
