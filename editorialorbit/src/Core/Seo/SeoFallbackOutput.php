<?php
/**
 * SEO tags in `wp_head` when neither Yoast nor Rank Math is active (EO-WF-029, R37).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Only on a single view of a post edited in EditorialOrbit (post meta `_eorb_managed` or
 * `_eorb_hub_origin`) and only when SeoMetaWriter writes EditorialOrbit meta, or Rank Math is
 * active but not set up yet (it prints nothing in `<head>` until its setup wizard is finished or
 * skipped; then the values written to Rank Math's meta are printed here, R741). From that meta:
 * - `<title>`: `pre_get_document_title` (the theme's title tag prints it);
 * - `<meta name="description">`, `<link rel="canonical">` (core's `rel_canonical` is removed for
 *   that request so there is exactly one) and Open Graph `og:title`, `og:description`,
 *   `og:image` (+ width, height, alt), printed on `wp_head` priority 1.
 *
 * Reads post meta only; never the EditorialOrbit tables (security.md §7: the only front-end
 * output besides feeds and previews).
 */
class SeoFallbackOutput {

	/**
	 * Post meta marking a post edited in the EditorialOrbit editor (ContentSync::MANAGED_META).
	 */
	private const MANAGED_META = '_eorb_managed';

	/**
	 * Post meta of a post published to this site from a master (connector-protocol.md §6).
	 */
	private const HUB_META = '_eorb_hub_origin';

	/**
	 * Which SEO plugin is active.
	 *
	 * @var SeoMetaWriter
	 */
	private SeoMetaWriter $writer;

	/**
	 * Build the output.
	 *
	 * @param SeoMetaWriter $writer Detects the SEO plugin.
	 */
	public function __construct( SeoMetaWriter $writer ) {
		$this->writer = $writer;
	}

	/**
	 * `pre_get_document_title`: the SEO title of the post, when set.
	 *
	 * @param mixed $title Title so far ('' = WordPress builds it).
	 * @return mixed
	 */
	public function document_title( $title ) {
		$post_id = $this->post_id();
		if ( null === $post_id ) {
			return $title;
		}

		$seo_title = get_post_meta( $post_id, $this->key( 'title' ), true );

		return is_string( $seo_title ) && '' !== trim( $seo_title ) ? trim( $seo_title ) : $title;
	}

	/**
	 * `wp_head` priority 1: description, canonical and Open Graph tags.
	 */
	public function print_tags(): void {
		echo $this->tags(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tags() escapes every value.
	}

	/**
	 * The tags for the current request ('' when none apply). Removes core's canonical when it
	 * prints one.
	 */
	public function tags(): string {
		$post_id = $this->post_id();
		if ( null === $post_id ) {
			return '';
		}

		$lines       = array();
		$description = get_post_meta( $post_id, $this->key( 'description' ), true );
		if ( is_string( $description ) && '' !== trim( $description ) ) {
			$lines[] = '<meta name="description" content="' . esc_attr( trim( $description ) ) . '" />';
		}

		$canonical = get_post_meta( $post_id, $this->key( 'canonical' ), true );
		if ( is_string( $canonical ) && '' !== trim( $canonical ) ) {
			remove_action( 'wp_head', 'rel_canonical' );
			$lines[] = '<link rel="canonical" href="' . esc_url( trim( $canonical ) ) . '" />';
		}

		$og = $this->og( $post_id );
		foreach ( array( 'title', 'description' ) as $key ) {
			if ( is_string( $og[ $key ] ?? null ) && '' !== trim( $og[ $key ] ) ) {
				$lines[] = '<meta property="og:' . $key . '" content="' . esc_attr( trim( $og[ $key ] ) ) . '" />';
			}
		}
		$image_id = is_int( $og['image_id'] ?? null ) ? $og['image_id'] : 0;
		$image    = $image_id > 0 ? wp_get_attachment_image_src( $image_id, 'full' ) : false;
		if ( is_array( $image ) && is_string( $image[0] ) && '' !== $image[0] ) {
			$lines[] = '<meta property="og:image" content="' . esc_url( $image[0] ) . '" />';
			if ( (int) $image[1] > 0 && (int) $image[2] > 0 ) {
				$lines[] = '<meta property="og:image:width" content="' . (int) $image[1] . '" />';
				$lines[] = '<meta property="og:image:height" content="' . (int) $image[2] . '" />';
			}
			$alt = get_post_meta( $image_id, '_wp_attachment_image_alt', true );
			if ( is_string( $alt ) && '' !== trim( $alt ) ) {
				$lines[] = '<meta property="og:image:alt" content="' . esc_attr( trim( $alt ) ) . '" />';
			}
		}

		return array() === $lines ? '' : implode( "\n", $lines ) . "\n";
	}

	/**
	 * The post of the current single view when the fallback applies, else null.
	 */
	private function post_id(): ?int {
		if ( is_admin() || ! is_singular() || null === $this->source() ) {
			return null;
		}

		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 ) {
			return null;
		}
		if ( '1' !== get_post_meta( $post_id, self::MANAGED_META, true ) && '' === get_post_meta( $post_id, self::HUB_META, true ) ) {
			return null;
		}

		return $post_id;
	}

	/**
	 * Whose meta this output prints: `eo`, `rank_math` (installed, not set up) or null (an SEO
	 * plugin prints its own tags).
	 */
	private function source(): ?string {
		$plugin = $this->writer->plugin();
		if ( SeoMetaWriter::EO === $plugin ) {
			return SeoMetaWriter::EO;
		}

		return SeoMetaWriter::RANK_MATH === $plugin && ! self::rank_math_prints() ? SeoMetaWriter::RANK_MATH : null;
	}

	/**
	 * Whether Rank Math prints its own head tags: its setup wizard was finished or skipped, the
	 * site is connected to a Rank Math account, or its head output is hooked. Any of these, and
	 * this output stays off so the page never has two description tags.
	 */
	public static function rank_math_prints(): bool {
		$ready = (bool) get_option( 'rank_math_wizard_completed' )
			|| (bool) get_option( 'rank_math_registration_skip' )
			|| (bool) get_option( 'rank_math_connect_data' )
			|| false !== has_action( 'rank_math/head' );

		/**
		 * Filters whether Rank Math prints its own `<head>` tags on this site (R741).
		 *
		 * @param bool $ready Whether Rank Math is set up.
		 */
		return (bool) apply_filters( 'eorb_seo_rank_math_ready', $ready );
	}

	/**
	 * The meta key of a field for the current source.
	 *
	 * @param string $field `title`, `description` or `canonical`.
	 */
	private function key( string $field ): string {
		if ( SeoMetaWriter::RANK_MATH === $this->source() ) {
			$map = $this->writer->map( SeoMetaWriter::RANK_MATH );
			if ( isset( $map[ $field ] ) ) {
				return $map[ $field ];
			}
		}

		return match ( $field ) {
			'title'       => SeoMetaWriter::META_TITLE,
			'description' => SeoMetaWriter::META_DESCRIPTION,
			default       => SeoMetaWriter::META_CANONICAL,
		};
	}

	/**
	 * Open Graph values `{title?, description?, image_id?}` for the current source.
	 *
	 * @param int $post_id Post.
	 * @return array<string, mixed>
	 */
	private function og( int $post_id ): array {
		if ( SeoMetaWriter::RANK_MATH === $this->source() ) {
			$map = $this->writer->map( SeoMetaWriter::RANK_MATH );
			$out = array();
			foreach ( array(
				'title'       => 'og_title',
				'description' => 'og_description',
			) as $key => $field ) {
				$value = isset( $map[ $field ] ) ? get_post_meta( $post_id, $map[ $field ], true ) : '';
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$out[ $key ] = $value;
				}
			}
			$image_id = isset( $map['og_image_id'] ) ? (int) get_post_meta( $post_id, $map['og_image_id'], true ) : 0;
			if ( $image_id > 0 ) {
				$out['image_id'] = $image_id;
			}

			return $out;
		}

		$og = json_decode( (string) get_post_meta( $post_id, SeoMetaWriter::META_OG, true ), true );

		return is_array( $og ) ? $og : array();
	}
}
