<?php
/**
 * Prints SEO tags for received posts when the site has no SEO plugin (R37, EO-HUB-012).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Receive;

defined( 'ABSPATH' ) || exit;

/**
 * Only on a single view of a post with `_eorb_hub_origin` and only while neither Yoast nor Rank
 * Math is active: `pre_get_document_title` uses `_eorb_seo_title`; `wp_head` priority 1 prints
 * `description`, one `<link rel="canonical">` (core's `rel_canonical` is removed for that post),
 * `robots noindex`, Open Graph (`og:title`, `og:description`, `og:image` with width, height
 * and alt) and `twitter:card` / `twitter:image`. Every value is escaped (`esc_attr`, `esc_url`).
 */
final class SeoFallback {

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'pre_get_document_title', array( $this, 'title' ), 20 );
		add_action( 'wp', array( $this, 'maybe_remove_core_canonical' ) );
		add_action( 'wp_head', array( $this, 'head' ), 1 );
	}

	/**
	 * `pre_get_document_title`.
	 *
	 * @param mixed $title Title so far.
	 * @return mixed
	 */
	public function title( $title ) {
		$post_id = $this->post_id();
		if ( 0 === $post_id ) {
			return $title;
		}

		$seo = get_post_meta( $post_id, FieldMapper::META_TITLE, true );

		return is_string( $seo ) && '' !== $seo ? $seo : $title;
	}

	/**
	 * `wp`: drop core's canonical tag when we print our own.
	 */
	public function maybe_remove_core_canonical(): void {
		$post_id = $this->post_id();
		if ( 0 === $post_id ) {
			return;
		}
		$canonical = get_post_meta( $post_id, FieldMapper::META_CANONICAL, true );
		if ( is_string( $canonical ) && '' !== $canonical ) {
			remove_action( 'wp_head', 'rel_canonical' );
		}
	}

	/**
	 * `wp_head` priority 1.
	 */
	public function head(): void {
		$post_id = $this->post_id();
		if ( 0 === $post_id ) {
			return;
		}

		echo $this->tags( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped in tags().
	}

	/**
	 * The tags for one post.
	 *
	 * @param int $post_id Post.
	 */
	public function tags( int $post_id ): string {
		$lines = array();

		$description = get_post_meta( $post_id, FieldMapper::META_DESCRIPTION, true );
		if ( is_string( $description ) && '' !== $description ) {
			$lines[] = '<meta name="description" content="' . esc_attr( $description ) . '" />';
		}

		$canonical = get_post_meta( $post_id, FieldMapper::META_CANONICAL, true );
		if ( is_string( $canonical ) && '' !== $canonical ) {
			$lines[] = '<link rel="canonical" href="' . esc_url( $canonical ) . '" />';
		}

		if ( '1' === get_post_meta( $post_id, FieldMapper::META_NOINDEX, true ) ) {
			$lines[] = '<meta name="robots" content="noindex" />';
		}

		$og = json_decode( (string) get_post_meta( $post_id, FieldMapper::META_OG, true ), true );
		if ( is_array( $og ) ) {
			foreach ( array( 'title', 'description' ) as $key ) {
				if ( is_string( $og[ $key ] ?? null ) && '' !== $og[ $key ] ) {
					$lines[] = '<meta property="og:' . $key . '" content="' . esc_attr( $og[ $key ] ) . '" />';
				}
			}
			if ( is_string( $og['image'] ?? null ) && '' !== $og['image'] ) {
				$lines[] = '<meta property="og:image" content="' . esc_url( $og['image'] ) . '" />';
				foreach ( array(
					'image_width'  => 'og:image:width',
					'image_height' => 'og:image:height',
				) as $key => $property ) {
					if ( is_int( $og[ $key ] ?? null ) ) {
						$lines[] = '<meta property="' . $property . '" content="' . esc_attr( (string) $og[ $key ] ) . '" />';
					}
				}
				if ( is_string( $og['image_alt'] ?? null ) && '' !== $og['image_alt'] ) {
					$lines[] = '<meta property="og:image:alt" content="' . esc_attr( $og['image_alt'] ) . '" />';
				}
				$lines[] = '<meta name="twitter:card" content="summary_large_image" />';
				$lines[] = '<meta name="twitter:image" content="' . esc_url( $og['image'] ) . '" />';
			}
		}

		return array() === $lines ? '' : implode( "\n", $lines ) . "\n";
	}

	/**
	 * The received post being viewed, or 0.
	 */
	private function post_id(): int {
		if ( null !== FieldMapper::detect_seo_plugin() || ! is_singular() ) {
			return 0;
		}
		$post_id = (int) get_queried_object_id();

		return $post_id > 0 && '' !== get_post_meta( $post_id, PublicationReceiver::META_ORIGIN, true ) ? $post_id : 0;
	}
}
