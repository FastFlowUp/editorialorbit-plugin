<?php
/**
 * One post as feed data, shared by the site JSON Feed and the custom feeds.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Reads only what is public on the post: title, link, GUID, content through `the_content` (so
 * the CDN rewrite applies), excerpt, featured image, dates, author, categories and tags.
 *
 * @phpstan-import-type Image from FeedImage
 * @phpstan-type Item array{post: WP_Post, id: string, url: string, title: string, content_html: string, summary: string, image: Image|null, banner_image: string|null, date_published: string, date_modified: string, published_gmt: string, modified_gmt: string, author: array{name: string, url: string, avatar: string}, categories: list<string>, tags: list<string>}
 */
class FeedItems {

	/**
	 * Build the reader.
	 *
	 * @param FeedImage $images Images.
	 */
	public function __construct( private FeedImage $images ) {
	}

	/**
	 * One post.
	 *
	 * @param WP_Post $post          Post.
	 * @param bool    $with_content  Whether to render the full content.
	 * @param bool    $with_image    Whether to read the featured image.
	 * @return Item
	 */
	public function item( WP_Post $post, bool $with_content = true, bool $with_image = true ): array {
		$previous        = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loop globals the content filters read; restored below.
		setup_postdata( $post );

		$content = '';
		if ( $with_content ) {
			$content = (string) apply_filters( 'the_content', get_the_content( null, false, $post ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			$content = str_replace( ']]>', ']]&gt;', $content );
		}
		$summary = wp_strip_all_tags( (string) get_the_excerpt( $post ) );
		$title   = html_entity_decode( (string) get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
		if ( $previous instanceof WP_Post ) {
			setup_postdata( $previous );
		}

		$author_id = (int) $post->post_author;
		$author    = array(
			'name'   => (string) get_the_author_meta( 'display_name', $author_id ),
			'url'    => $author_id > 0 ? (string) get_author_posts_url( $author_id ) : '',
			'avatar' => $author_id > 0 ? (string) get_avatar_url( $author_id, array( 'size' => 96 ) ) : '',
		);

		$categories = array();
		$tags       = array();
		if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$terms      = get_the_terms( $post, 'category' );
			$categories = is_array( $terms ) ? array_values( array_map( static fn( $term ): string => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ), $terms ) ) : array();
		}
		if ( is_object_in_taxonomy( $post->post_type, 'post_tag' ) ) {
			$terms = get_the_terms( $post, 'post_tag' );
			$tags  = is_array( $terms ) ? array_values( array_map( static fn( $term ): string => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ), $terms ) ) : array();
		}

		$image  = $with_image ? $this->images->for_post( $post->ID ) : null;
		$banner = null !== $image ? $this->images->banner_url( $post->ID ) : null;

		return array(
			'post'           => $post,
			'id'             => (string) get_the_guid( $post ),
			'url'            => (string) get_permalink( $post ),
			'title'          => $title,
			'content_html'   => $content,
			'summary'        => $summary,
			'image'          => $image,
			'banner_image'   => $banner,
			'date_published' => self::rfc3339( $post->post_date_gmt ),
			'date_modified'  => self::rfc3339( $post->post_modified_gmt ),
			'published_gmt'  => (string) $post->post_date_gmt,
			'modified_gmt'   => (string) $post->post_modified_gmt,
			'author'         => $author,
			'categories'     => $categories,
			'tags'           => $tags,
		);
	}

	/**
	 * A GMT database date as RFC 3339.
	 *
	 * @param string $gmt `Y-m-d H:i:s` in UTC.
	 */
	public static function rfc3339( string $gmt ): string {
		$time = strtotime( $gmt . ' UTC' );

		return false === $time ? '' : gmdate( 'Y-m-d\TH:i:sP', $time );
	}

	/**
	 * A GMT database date as an HTTP date (`Last-Modified`).
	 *
	 * @param string $gmt `Y-m-d H:i:s` in UTC.
	 */
	public static function http_date( string $gmt ): string {
		$time = strtotime( $gmt . ' UTC' );

		return false === $time ? gmdate( 'D, d M Y H:i:s', 0 ) . ' GMT' : gmdate( 'D, d M Y H:i:s', $time ) . ' GMT';
	}
}
