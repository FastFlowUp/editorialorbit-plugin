<?php
/**
 * Markup of the related posts list (EO-CORE-023): block, shortcode, automatic placement.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A `<section>` named by its heading (or `aria-label` "Related posts" without one), a plain
 * list of links; the image is decorative (`alt=""`) and the title is the one link per item, so
 * screen readers hear each post once. Colours, fonts and spacing come from the theme
 * (theme.json and the block's style supports); the small stylesheet only lays out the grid
 * and loads only on pages that show the list.
 *
 * @phpstan-type RenderArgs array{count: int, layout: string, show_image: bool, show_date: bool, show_excerpt: bool, heading: string}
 */
class RelatedPostsRenderer {

	public const STYLE_HANDLE = 'editorialorbit-related-posts';

	/**
	 * How many lists were rendered this request (unique heading IDs).
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Build the renderer.
	 *
	 * @param RelatedPosts     $related  Ranking.
	 * @param ArticlesSettings $settings Settings (defaults for missing arguments).
	 */
	public function __construct( private RelatedPosts $related, private ArticlesSettings $settings ) {}

	/**
	 * Arguments over the Settings defaults.
	 *
	 * @param array<string, mixed> $args `count`, `layout`, `show_image`, `show_date`, `show_excerpt`, `heading` (any may be missing).
	 * @return RenderArgs
	 */
	public function args( array $args ): array {
		$all  = $this->settings->all();
		$bool = static function ( $value, bool $fallback ): bool {
			if ( is_bool( $value ) ) {
				return $value;
			}
			if ( is_string( $value ) || is_int( $value ) ) {
				$parsed = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				return null === $parsed ? $fallback : $parsed;
			}
			return $fallback;
		};

		$count  = isset( $args['count'] ) && is_numeric( $args['count'] ) ? (int) $args['count'] : $all['related_count'];
		$layout = isset( $args['layout'] ) && in_array( $args['layout'], ArticlesTab::LAYOUTS, true ) ? (string) $args['layout'] : $all['related_layout'];

		return array(
			'count'        => max( 1, min( 12, $count ) ),
			'layout'       => $layout,
			'show_image'   => $bool( $args['show_image'] ?? null, $all['related_show_image'] ),
			'show_date'    => $bool( $args['show_date'] ?? null, $all['related_show_date'] ),
			'show_excerpt' => $bool( $args['show_excerpt'] ?? null, $all['related_show_excerpt'] ),
			'heading'      => isset( $args['heading'] ) && is_string( $args['heading'] ) ? sanitize_text_field( $args['heading'] ) : $all['related_heading'],
		);
	}

	/**
	 * The list for a post, or '' when nothing is related.
	 *
	 * @param WP_Post              $post  The post being read.
	 * @param array<string, mixed> $args  See args().
	 * @param string               $attrs Wrapper attributes, already escaped (blocks), or ''.
	 */
	public function render( WP_Post $post, array $args = array(), string $attrs = '' ): string {
		$args = $this->args( $args );
		$ids  = $this->related->for_post( $post, $args['count'] );
		if ( array() === $ids ) {
			return '';
		}

		_prime_post_caches( $ids, true, false );
		if ( $args['show_image'] ) {
			$thumbs = array();
			foreach ( $ids as $id ) {
				$thumb = (int) get_post_thumbnail_id( $id );
				if ( $thumb > 0 ) {
					$thumbs[] = $thumb;
				}
			}
			if ( array() !== $thumbs ) {
				_prime_post_caches( $thumbs, false, true );
			}
		}

		wp_enqueue_style( self::STYLE_HANDLE );

		++$this->count;
		$heading_id = 'eorb-related-posts-' . $post->ID . '-' . $this->count;
		$heading    = trim( $args['heading'] );
		$classes    = 'eorb-related-posts eorb-related-posts--' . $args['layout'];

		if ( '' === $attrs ) {
			$attrs = 'class="' . esc_attr( $classes ) . '"';
		} else {
			$attrs = preg_replace( '/class="([^"]*)"/', 'class="$1 ' . esc_attr( $classes ) . '"', $attrs, 1 ) ?? $attrs;
		}

		$label = '' === $heading
			? ' aria-label="' . esc_attr__( 'Related posts', 'editorialorbit' ) . '"'
			: ' aria-labelledby="' . esc_attr( $heading_id ) . '"';

		$html = '<section ' . $attrs . $label . '>';
		if ( '' !== $heading ) {
			$html .= '<h2 id="' . esc_attr( $heading_id ) . '" class="eorb-related-posts__heading wp-block-heading">' . esc_html( $heading ) . '</h2>';
		}
		$html .= '<ul class="eorb-related-posts__list" role="list">';

		/**
		 * Filters the image size of related posts.
		 *
		 * @param string $size Default `medium_large`.
		 */
		$size = (string) apply_filters( 'eorb_related_posts_image_size', 'medium_large' );

		foreach ( $ids as $id ) {
			$item = get_post( $id );
			if ( ! $item instanceof WP_Post ) {
				continue;
			}
			$title = get_the_title( $item );
			$html .= '<li class="eorb-related-posts__item">';
			if ( $args['show_image'] && has_post_thumbnail( $item ) ) {
				$html .= '<div class="eorb-related-posts__image">' . get_the_post_thumbnail(
					$item,
					$size,
					array(
						'alt'     => '',
						'loading' => 'lazy',
					)
				) . '</div>';
			}
			$html .= '<div class="eorb-related-posts__body">';
			$html .= sprintf(
				'<%1$s class="eorb-related-posts__title"><a href="%2$s">%3$s</a></%1$s>',
				'' === $heading ? 'p' : 'h3',
				esc_url( (string) get_permalink( $item ) ),
				'' === trim( wp_strip_all_tags( $title ) ) ? esc_html__( '(no title)', 'editorialorbit' ) : wp_kses_post( $title )
			);
			if ( $args['show_date'] ) {
				$html .= sprintf(
					'<time class="eorb-related-posts__date" datetime="%1$s">%2$s</time>',
					esc_attr( (string) get_the_date( 'c', $item ) ),
					esc_html( (string) get_the_date( '', $item ) )
				);
			}
			if ( $args['show_excerpt'] ) {
				$excerpt = wp_trim_words( wp_strip_all_tags( (string) get_the_excerpt( $item ) ), 24 );
				if ( '' !== $excerpt ) {
					$html .= '<p class="eorb-related-posts__excerpt">' . esc_html( $excerpt ) . '</p>';
				}
			}
			$html .= '</div></li>';
		}

		$html .= '</ul></section>';

		/**
		 * Filters the related posts markup (EO-CORE-023).
		 *
		 * @param string  $html Markup.
		 * @param WP_Post $post The post being read.
		 * @param int[]   $ids  Related post IDs shown.
		 * @param array   $args Arguments used.
		 */
		return (string) apply_filters( 'eorb_related_posts_html', $html, $post, $ids, $args );
	}
}
