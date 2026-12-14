<?php
/**
 * Related posts and the "Updated" date on the site (EO-CORE-023, EO-CORE-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use WP_Block;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The blocks `editorialorbit/related-posts` and `editorialorbit/updated-date` (server-rendered,
 * block.json in `blocks/`), the shortcode `[eorb_related_posts]`, and the automatic places
 * chosen in Settings › General: "Updated {date}" before the text and related posts after it,
 * on single views of the chosen post types (off by default). Nothing is added twice: the
 * automatic list is skipped when the text already has the block or the shortcode.
 */
class ArticlesFrontEnd {

	public const SHORTCODE     = 'eorb_related_posts';
	public const RELATED_BLOCK = 'editorialorbit/related-posts';
	public const UPDATED_BLOCK = 'editorialorbit/updated-date';
	public const EDITOR_HANDLE = 'editorialorbit-article-blocks';

	/**
	 * True while related posts render (their excerpts run `the_content` again).
	 *
	 * @var bool
	 */
	private bool $rendering = false;

	/**
	 * Build the output.
	 *
	 * @param ArticlesSettings     $settings Settings.
	 * @param RelatedPostsRenderer $renderer Related posts markup.
	 * @param UpdatedDate          $updated  Updated date.
	 * @param string               $root     Plugin folder, with a trailing slash.
	 * @param string               $url      Plugin URL, with a trailing slash.
	 */
	public function __construct(
		private ArticlesSettings $settings,
		private RelatedPostsRenderer $renderer,
		private UpdatedDate $updated,
		private string $root,
		private string $url
	) {}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_assets' ), 9 );
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_filter( 'the_content', array( $this, 'content' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * `init` 9: the stylesheet and the blocks' editor script.
	 */
	public function register_assets(): void {
		$css = 'build/related-posts-front.css';
		if ( is_readable( $this->root . $css ) ) {
			wp_register_style( RelatedPostsRenderer::STYLE_HANDLE, $this->url . $css, array(), (string) filemtime( $this->root . $css ) );
			wp_style_add_data( RelatedPostsRenderer::STYLE_HANDLE, 'rtl', 'replace' );
		}

		$asset_file = $this->root . 'build/article-blocks.asset.php';
		if ( is_readable( $asset_file ) ) {
			$asset = require $asset_file;
			$asset = is_array( $asset ) ? $asset : array();
			wp_register_script(
				self::EDITOR_HANDLE,
				$this->url . 'build/article-blocks.js',
				isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array(),
				isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION,
				true
			);
			wp_set_script_translations( self::EDITOR_HANDLE, 'editorialorbit', $this->root . 'languages' );
			wp_add_inline_script(
				self::EDITOR_HANDLE,
				'window.editorialOrbitArticles = ' . wp_json_encode(
					array(
						'heading' => $this->settings->all()['related_heading'],
						'count'   => $this->settings->all()['related_count'],
						'layout'  => $this->settings->all()['related_layout'],
					)
				) . ';',
				'before'
			);
		}
	}

	/**
	 * `init`: both blocks.
	 */
	public function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		// `init` can run this again (a connected site re-booting the plugin, tests): register once.
		$registry = \WP_Block_Type_Registry::get_instance();
		if ( ! $registry->is_registered( self::RELATED_BLOCK ) ) {
			register_block_type( $this->root . 'blocks/related-posts', array( 'render_callback' => array( $this, 'render_related_block' ) ) );
		}
		if ( ! $registry->is_registered( self::UPDATED_BLOCK ) ) {
			register_block_type( $this->root . 'blocks/updated-date', array( 'render_callback' => array( $this, 'render_updated_block' ) ) );
		}
	}

	/**
	 * Render `editorialorbit/related-posts`.
	 *
	 * @param mixed         $attributes Block attributes.
	 * @param string        $content    Inner content (none).
	 * @param WP_Block|null $block      Block (its `postId` context inside a Query Loop).
	 */
	public function render_related_block( $attributes, $content = '', $block = null ): string {
		unset( $content );
		$post = self::block_post( $block );
		if ( null === $post ) {
			return '';
		}
		$attributes = is_array( $attributes ) ? $attributes : array();

		$args = array();
		foreach ( array(
			'count'       => 'count',
			'layout'      => 'layout',
			'showImage'   => 'show_image',
			'showDate'    => 'show_date',
			'showExcerpt' => 'show_excerpt',
			'heading'     => 'heading',
		) as $attribute => $arg ) {
			if ( array_key_exists( $attribute, $attributes ) ) {
				$args[ $arg ] = $attributes[ $attribute ];
			}
		}

		return $this->related_html( $post, $args, get_block_wrapper_attributes() );
	}

	/**
	 * Render `editorialorbit/updated-date`.
	 *
	 * @param mixed         $attributes Block attributes.
	 * @param string        $content    Inner content (none).
	 * @param WP_Block|null $block      Block.
	 */
	public function render_updated_block( $attributes, $content = '', $block = null ): string {
		unset( $content );
		$post = self::block_post( $block );
		if ( null === $post ) {
			return '';
		}
		$format = is_array( $attributes ) && isset( $attributes['format'] ) && is_string( $attributes['format'] ) ? $attributes['format'] : '';

		return $this->updated->html( $post, $format, get_block_wrapper_attributes() );
	}

	/**
	 * `[eorb_related_posts count="3" layout="grid|list" image="yes" date="yes" excerpt="no" heading="…"]`.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public function shortcode( $atts ): string {
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$atts = is_array( $atts ) ? $atts : array();

		$args = array();
		foreach ( array(
			'count'   => 'count',
			'layout'  => 'layout',
			'image'   => 'show_image',
			'date'    => 'show_date',
			'excerpt' => 'show_excerpt',
			'heading' => 'heading',
		) as $att => $arg ) {
			if ( isset( $atts[ $att ] ) ) {
				$args[ $arg ] = $atts[ $att ];
			}
		}

		return $this->related_html( $post, $args );
	}

	/**
	 * `the_content` 20: "Updated {date}" before the text and related posts after it, when on.
	 *
	 * @param mixed $content Post content.
	 * @return mixed
	 */
	public function content( $content ) {
		if ( ! is_string( $content ) || $this->rendering || ! $this->is_main_single() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return $content;
		}

		$raw = (string) $post->post_content;

		if ( $this->settings->updated_auto_for( $post->post_type ) && ! has_block( self::UPDATED_BLOCK, $raw ) ) {
			$content = $this->updated->html( $post ) . $content;
		}

		if ( $this->settings->related_auto_for( $post->post_type ) && ! has_block( self::RELATED_BLOCK, $raw ) && ! has_shortcode( $raw, self::SHORTCODE ) ) {
			$content .= $this->related_html( $post, array() );
		}

		return $content;
	}

	/**
	 * `wp_enqueue_scripts`: load the stylesheet in `<head>` when this page will show the list.
	 */
	public function enqueue(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		$raw = (string) $post->post_content;
		if ( $this->settings->related_auto_for( $post->post_type ) || has_block( self::RELATED_BLOCK, $raw ) || has_shortcode( $raw, self::SHORTCODE ) ) {
			wp_enqueue_style( RelatedPostsRenderer::STYLE_HANDLE );
		}
	}

	/**
	 * Related posts markup, guarded against running inside itself.
	 *
	 * @param WP_Post              $post  The post.
	 * @param array<string, mixed> $args  Arguments.
	 * @param string               $attrs Wrapper attributes, or ''.
	 */
	private function related_html( WP_Post $post, array $args, string $attrs = '' ): string {
		if ( $this->rendering ) {
			return '';
		}
		$this->rendering = true;
		try {
			return $this->renderer->render( $post, $args, $attrs );
		} finally {
			$this->rendering = false;
		}
	}

	/**
	 * Whether this is the main single post being read (not a feed, an excerpt or a widget).
	 */
	private function is_main_single(): bool {
		if ( is_admin() || is_feed() || wp_is_serving_rest_request() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return false;
		}

		return get_the_ID() === get_queried_object_id();
	}

	/**
	 * The block's post: its `postId` context (Query Loop) or the current post.
	 *
	 * @param WP_Block|null $block Block.
	 */
	private static function block_post( $block ): ?WP_Post {
		$id   = $block instanceof WP_Block && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : (int) get_the_ID();
		$post = $id > 0 ? get_post( $id ) : null;

		return $post instanceof WP_Post ? $post : null;
	}
}
