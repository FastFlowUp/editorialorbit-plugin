<?php
/**
 * Server preview of one shortcode or block for the Write tab (M9-T02, EO-WF-047, EO-WF-048).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\Elements;

use EditorialOrbit\Core\Rest\RestError;
use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * Renders exactly one registered shortcode (`do_shortcode()`) or one block (`do_blocks()`, then
 * shortcodes, as `the_content` does) with the task's post as the global post, and returns the
 * HTML with the stylesheets the page would load (the theme's, the block library's, global
 * styles and any style the render enqueued). The Write tab shows it in an iframe with
 * `sandbox=""` and a strict Content-Security-Policy, so nothing in it runs in wp-admin (R898).
 * Shortcodes that run code (`ElementCatalog::DENIED`) are refused, also inside a block.
 *
 * @phpstan-type Preview array{html: string, styles: list<string>, css: string}
 */
class ElementPreview {

	/**
	 * Largest markup previewed, in bytes.
	 */
	public const MAX_BYTES = 65535;

	/**
	 * Largest global styles CSS sent with a preview, in bytes.
	 */
	private const MAX_CSS = 262144;

	/**
	 * Render a shortcode or a block.
	 *
	 * @param string   $markup  `[tag …]` or one block's markup.
	 * @param int|null $post_id The task's post (the global post while rendering).
	 * @phpstan-return Preview
	 * @throws RestError `400 rest_invalid_param` (empty, too long, not one shortcode or block),
	 *                   `400 eorb_not_previewable` (a shortcode that runs code, or not registered).
	 */
	public function render( string $markup, ?int $post_id ): array {
		$markup = trim( $markup );
		if ( '' === $markup || strlen( $markup ) > self::MAX_BYTES ) {
			throw new RestError( 'rest_invalid_param', __( 'There is nothing to preview.', 'editorialorbit' ), 400, array( 'params' => array( 'markup' => __( 'Give one shortcode or one block, up to 64 KB.', 'editorialorbit' ) ) ) );
		}

		$is_block = str_starts_with( $markup, '<!--' );
		if ( $is_block ) {
			self::check_block( $markup );
		} else {
			self::check_shortcode( $markup );
		}
		self::check_no_denied( $markup );

		return $this->rendered( $markup, $is_block, $post_id );
	}

	/**
	 * One block, nothing around it.
	 *
	 * @param string $markup Markup.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private static function check_block( string $markup ): void {
		$named = 0;
		foreach ( parse_blocks( $markup ) as $block ) {
			if ( null !== ( $block['blockName'] ?? null ) ) {
				++$named;
			} elseif ( '' !== trim( $block['innerHTML'] ) ) {
				$named = 2;
			}
		}
		if ( 1 !== $named ) {
			throw new RestError( 'rest_invalid_param', __( 'Only one block can be previewed at a time.', 'editorialorbit' ), 400, array( 'params' => array( 'markup' => __( 'Give one block.', 'editorialorbit' ) ) ) );
		}
	}

	/**
	 * One registered shortcode, nothing around it, and not one that runs code.
	 *
	 * @param string $markup Markup.
	 * @throws RestError `400 rest_invalid_param` or `400 eorb_not_previewable`.
	 */
	private static function check_shortcode( string $markup ): void {
		global $shortcode_tags;

		$tags = is_array( $shortcode_tags ) ? array_map( 'strval', array_keys( $shortcode_tags ) ) : array();
		if ( array() === $tags || 1 !== preg_match( '/' . get_shortcode_regex( $tags ) . '/', $markup, $match ) || $match[0] !== $markup || ( '[' === $match[1] && ']' === $match[6] ) ) {
			throw new RestError( 'eorb_not_previewable', __( 'This shortcode isn\'t registered on this site, so it can\'t be previewed. It is kept as it is.', 'editorialorbit' ), 400 );
		}
		if ( ElementCatalog::denied( $match[2] ) ) {
			throw new RestError( 'eorb_not_previewable', __( 'This shortcode runs code, so it isn\'t previewed here. It is kept as it is.', 'editorialorbit' ), 400 );
		}
	}

	/**
	 * No shortcode that runs code anywhere in the markup.
	 *
	 * @param string $markup Markup.
	 * @throws RestError `400 eorb_not_previewable`.
	 */
	private static function check_no_denied( string $markup ): void {
		global $shortcode_tags;

		$denied = array_values( array_filter( is_array( $shortcode_tags ) ? array_map( 'strval', array_keys( $shortcode_tags ) ) : array(), array( ElementCatalog::class, 'denied' ) ) );
		if ( array() !== $denied && 1 === preg_match( '/' . get_shortcode_regex( $denied ) . '/', $markup ) ) {
			throw new RestError( 'eorb_not_previewable', __( 'This contains a shortcode that runs code, so it isn\'t previewed here. It is kept as it is.', 'editorialorbit' ), 400 );
		}
	}

	/**
	 * Render with the post as the global post; output printed during the render is kept.
	 *
	 * @param string   $markup   Markup.
	 * @param bool     $is_block A block (else a shortcode).
	 * @param int|null $post_id  Post.
	 * @phpstan-return Preview
	 */
	private function rendered( string $markup, bool $is_block, ?int $post_id ): array {
		global $post, $shortcode_tags;

		// Shortcodes that run code are off while rendering, so markup a block or another
		// shortcode produces (attributes in JSON escapes, nested content) can't reach them.
		$denied = array();
		foreach ( is_array( $shortcode_tags ) ? $shortcode_tags : array() as $tag => $callback ) {
			if ( ElementCatalog::denied( (string) $tag ) ) {
				$denied[ $tag ] = $callback;
				unset( $shortcode_tags[ $tag ] );
			}
		}

		$previous = $post;
		$target   = null === $post_id ? null : get_post( $post_id );
		if ( $target instanceof WP_Post ) {
			$post = $target; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
			setup_postdata( $target );
		}
		$queued = wp_styles()->queue;

		ob_start();
		try {
			$html = $is_block ? do_shortcode( do_blocks( $markup ) ) : do_shortcode( $markup );
		} catch ( Throwable $error ) {
			$html = '';
		} finally {
			$printed = (string) ob_get_clean();
			foreach ( $denied as $tag => $callback ) {
				$shortcode_tags[ $tag ] = $callback; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back what was taken off above.
			}
			$post = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the saved global.
			if ( $previous instanceof WP_Post ) {
				setup_postdata( $previous );
			} else {
				wp_reset_postdata();
			}
		}

		$styles = array();
		$theme  = get_stylesheet_uri();
		if ( '' !== $theme ) {
			$styles[] = $theme;
		}
		foreach ( array_merge( array( 'wp-block-library' ), array_diff( wp_styles()->queue, $queued ) ) as $handle ) {
			$url = self::style_url( (string) $handle );
			if ( null !== $url && ! in_array( $url, $styles, true ) ) {
				$styles[] = $url;
			}
		}

		$css = function_exists( 'wp_get_global_stylesheet' ) ? (string) wp_get_global_stylesheet() : '';

		return array(
			'html'   => $printed . $html,
			'styles' => $styles,
			'css'    => strlen( $css ) > self::MAX_CSS ? '' : $css,
		);
	}

	/**
	 * The absolute URL of a registered stylesheet, or null.
	 *
	 * @param string $handle Style handle.
	 */
	private static function style_url( string $handle ): ?string {
		$styles = wp_styles();
		$src    = $styles->registered[ $handle ]->src ?? null;
		if ( ! is_string( $src ) || '' === $src ) {
			return null;
		}
		if ( 1 !== preg_match( '#^(https?:)?//#', $src ) ) {
			$src = $styles->base_url . $src;
		}

		return esc_url_raw( $src );
	}
}
