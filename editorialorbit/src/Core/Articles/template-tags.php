<?php
/**
 * Template tags for themes (EO-CORE-023, EO-CORE-024; hooks.md §1.9).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

use EditorialOrbit\Core\Articles\ArticlesSettings;
use EditorialOrbit\Core\Articles\RelatedPosts;
use EditorialOrbit\Core\Articles\RelatedPostsRenderer;
use EditorialOrbit\Core\Articles\UpdatedDate;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'eorb_get_updated_date' ) ) {
	/**
	 * The "Updated" date readers see, formatted, or '' when the post shows only its publish
	 * date (no meaningful update, or one within the threshold).
	 *
	 * @param string           $format PHP date format ('' = the site's date format).
	 * @param int|WP_Post|null $post   Post (default: the current post).
	 */
	function eorb_get_updated_date( string $format = '', $post = null ): string {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$shown = Plugin::instance()->container()->get( UpdatedDate::class )->shown( $post );

		return null === $shown ? '' : (string) wp_date( '' !== $format ? $format : (string) get_option( 'date_format' ), (int) strtotime( $shown . ' UTC' ) );
	}
}

if ( ! function_exists( 'eorb_the_updated_date' ) ) {
	/**
	 * Print `<p class="eorb-updated-date"><time datetime="…">Updated {date}</time></p>`, or
	 * nothing when the post shows only its publish date.
	 *
	 * @param string           $format PHP date format ('' = the site's date format).
	 * @param int|WP_Post|null $post   Post (default: the current post).
	 */
	function eorb_the_updated_date( string $format = '', $post = null ): void {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		echo Plugin::instance()->container()->get( UpdatedDate::class )->html( $post, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts (UpdatedDate::html).
	}
}

if ( ! function_exists( 'eorb_get_related_posts' ) ) {
	/**
	 * Related post IDs for a post, best first (the editor's picks, then the ranking).
	 *
	 * @param int|WP_Post|null $post  Post (default: the current post).
	 * @param int              $count How many (1–12; 0 = the Settings value).
	 * @return int[]
	 */
	function eorb_get_related_posts( $post = null, int $count = 0 ): array {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return array();
		}
		$container = Plugin::instance()->container();
		$count     = $count > 0 ? $count : $container->get( ArticlesSettings::class )->all()['related_count'];

		return $container->get( RelatedPosts::class )->for_post( $post, $count );
	}
}

if ( ! function_exists( 'eorb_the_related_posts' ) ) {
	/**
	 * Print the related posts list, as the block and the shortcode do.
	 *
	 * @param array<string, mixed> $args `count`, `layout` (`grid`|`list`), `show_image`, `show_date`, `show_excerpt`, `heading`; missing ones follow Settings.
	 * @param int|WP_Post|null     $post Post (default: the current post).
	 */
	function eorb_the_related_posts( array $args = array(), $post = null ): void {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		echo Plugin::instance()->container()->get( RelatedPostsRenderer::class )->render( $post, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts (RelatedPostsRenderer::render).
	}
}
