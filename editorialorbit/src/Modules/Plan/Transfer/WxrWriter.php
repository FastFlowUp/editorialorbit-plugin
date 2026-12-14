<?php
/**
 * WordPress eXtended RSS (WXR 1.2) for a posts export (EO-PLAN-042).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Transfer;

use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the same shape as Tools › Export, so the WordPress Importer reads it: the channel,
 * then one `<item>` per post with its terms and post meta, and an attachment `<item>` for
 * its featured image (`wp:attachment_url`, `_thumbnail_id`). EditorialOrbit's extras (custom
 * fields, campaign, external key) travel as `wp:postmeta`, which other importers keep as
 * custom fields.
 */
final class WxrWriter {

	/**
	 * WXR version written.
	 */
	public const VERSION = '1.2';

	/**
	 * Everything before the first item.
	 */
	public static function open(): string {
		$out  = '<?xml version="1.0" encoding="' . esc_attr( (string) get_bloginfo( 'charset' ) ) . "\" ?>\n";
		$out .= "<!-- WordPress eXtended RSS file written by EditorialOrbit. Import it with Tools › Import › WordPress. -->\n";
		$out .= '<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/' . self::VERSION . '/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wfw="http://wellformedweb.org/CommentAPI/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/' . self::VERSION . "/\">\n";
		$out .= "<channel>\n";
		$out .= "\t<title>" . self::text( (string) get_bloginfo( 'name' ) ) . "</title>\n";
		$out .= "\t<link>" . esc_url( home_url() ) . "</link>\n";
		$out .= "\t<description>" . self::text( (string) get_bloginfo( 'description' ) ) . "</description>\n";
		$out .= "\t<pubDate>" . gmdate( 'D, d M Y H:i:s +0000' ) . "</pubDate>\n";
		$out .= "\t<language>" . self::text( (string) get_bloginfo( 'language' ) ) . "</language>\n";
		$out .= "\t<wp:wxr_version>" . self::VERSION . "</wp:wxr_version>\n";
		$out .= "\t<wp:base_site_url>" . esc_url( is_multisite() ? network_home_url() : home_url() ) . "</wp:base_site_url>\n";
		$out .= "\t<wp:base_blog_url>" . esc_url( home_url() ) . "</wp:base_blog_url>\n";

		return $out;
	}

	/**
	 * Everything after the last item.
	 */
	public static function close(): string {
		return "</channel>\n</rss>\n";
	}

	/**
	 * One post, and its featured image as an attachment item.
	 *
	 * @param WP_Post               $post Post.
	 * @param array<string, string> $meta Extra post meta (key → value).
	 */
	public static function item( WP_Post $post, array $meta ): string {
		$author = get_userdata( (int) $post->post_author );
		$image  = (int) get_post_thumbnail_id( $post );
		$out    = '';

		if ( $image > 0 ) {
			$attachment = get_post( $image );
			if ( $attachment instanceof WP_Post ) {
				$out .= self::attachment( $attachment, $post->ID );
			}
			$meta['_thumbnail_id'] = (string) $image;
		}

		$out .= "\t<item>\n";
		$out .= "\t\t<title>" . self::text( $post->post_title ) . "</title>\n";
		$out .= "\t\t<link>" . esc_url( (string) get_permalink( $post ) ) . "</link>\n";
		$out .= "\t\t<pubDate>" . esc_html( (string) mysql2date( 'D, d M Y H:i:s +0000', $post->post_date_gmt, false ) ) . "</pubDate>\n";
		$out .= "\t\t<dc:creator>" . self::cdata( false === $author ? '' : (string) $author->user_login ) . "</dc:creator>\n";
		$out .= "\t\t<guid isPermaLink=\"false\">" . esc_url( (string) get_the_guid( $post ) ) . "</guid>\n";
		$out .= "\t\t<description></description>\n";
		$out .= "\t\t<content:encoded>" . self::cdata( $post->post_content ) . "</content:encoded>\n";
		$out .= "\t\t<excerpt:encoded>" . self::cdata( $post->post_excerpt ) . "</excerpt:encoded>\n";
		$out .= "\t\t<wp:post_id>" . (int) $post->ID . "</wp:post_id>\n";
		$out .= "\t\t<wp:post_date>" . self::cdata( $post->post_date ) . "</wp:post_date>\n";
		$out .= "\t\t<wp:post_date_gmt>" . self::cdata( $post->post_date_gmt ) . "</wp:post_date_gmt>\n";
		$out .= "\t\t<wp:post_modified>" . self::cdata( $post->post_modified ) . "</wp:post_modified>\n";
		$out .= "\t\t<wp:post_modified_gmt>" . self::cdata( $post->post_modified_gmt ) . "</wp:post_modified_gmt>\n";
		$out .= "\t\t<wp:comment_status>" . self::cdata( $post->comment_status ) . "</wp:comment_status>\n";
		$out .= "\t\t<wp:ping_status>" . self::cdata( $post->ping_status ) . "</wp:ping_status>\n";
		$out .= "\t\t<wp:post_name>" . self::cdata( $post->post_name ) . "</wp:post_name>\n";
		$out .= "\t\t<wp:status>" . self::cdata( $post->post_status ) . "</wp:status>\n";
		$out .= "\t\t<wp:post_parent>" . (int) $post->post_parent . "</wp:post_parent>\n";
		$out .= "\t\t<wp:menu_order>" . (int) $post->menu_order . "</wp:menu_order>\n";
		$out .= "\t\t<wp:post_type>" . self::cdata( $post->post_type ) . "</wp:post_type>\n";
		$out .= "\t\t<wp:post_password>" . self::cdata( $post->post_password ) . "</wp:post_password>\n";
		$out .= "\t\t<wp:is_sticky>" . ( is_sticky( $post->ID ) ? 1 : 0 ) . "</wp:is_sticky>\n";

		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = get_the_terms( $post->ID, $taxonomy );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term instanceof WP_Term ) {
					$out .= "\t\t<category domain=\"" . esc_attr( $taxonomy ) . '" nicename="' . esc_attr( $term->slug ) . '">' . self::cdata( $term->name ) . "</category>\n";
				}
			}
		}

		foreach ( $meta as $key => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			$out .= "\t\t<wp:postmeta>\n\t\t\t<wp:meta_key>" . self::cdata( (string) $key ) . "</wp:meta_key>\n\t\t\t<wp:meta_value>" . self::cdata( (string) $value ) . "</wp:meta_value>\n\t\t</wp:postmeta>\n";
		}

		$out .= "\t</item>\n";

		return $out;
	}

	/**
	 * An attachment item.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @param int     $parent_id  The post it belongs to.
	 */
	private static function attachment( WP_Post $attachment, int $parent_id ): string {
		$url  = (string) wp_get_attachment_url( $attachment->ID );
		$alt  = (string) get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true );
		$out  = "\t<item>\n";
		$out .= "\t\t<title>" . self::text( $attachment->post_title ) . "</title>\n";
		$out .= "\t\t<guid isPermaLink=\"false\">" . esc_url( $url ) . "</guid>\n";
		$out .= "\t\t<excerpt:encoded>" . self::cdata( $attachment->post_excerpt ) . "</excerpt:encoded>\n";
		$out .= "\t\t<content:encoded>" . self::cdata( $attachment->post_content ) . "</content:encoded>\n";
		$out .= "\t\t<wp:post_id>" . (int) $attachment->ID . "</wp:post_id>\n";
		$out .= "\t\t<wp:post_date>" . self::cdata( $attachment->post_date ) . "</wp:post_date>\n";
		$out .= "\t\t<wp:post_date_gmt>" . self::cdata( $attachment->post_date_gmt ) . "</wp:post_date_gmt>\n";
		$out .= "\t\t<wp:post_name>" . self::cdata( $attachment->post_name ) . "</wp:post_name>\n";
		$out .= "\t\t<wp:status>" . self::cdata( 'inherit' ) . "</wp:status>\n";
		$out .= "\t\t<wp:post_parent>" . $parent_id . "</wp:post_parent>\n";
		$out .= "\t\t<wp:post_type>" . self::cdata( 'attachment' ) . "</wp:post_type>\n";
		$out .= "\t\t<wp:attachment_url>" . self::cdata( $url ) . "</wp:attachment_url>\n";
		if ( '' !== $alt ) {
			$out .= "\t\t<wp:postmeta>\n\t\t\t<wp:meta_key>" . self::cdata( '_wp_attachment_image_alt' ) . "</wp:meta_key>\n\t\t\t<wp:meta_value>" . self::cdata( $alt ) . "</wp:meta_value>\n\t\t</wp:postmeta>\n";
		}
		$out .= "\t</item>\n";

		return $out;
	}

	/**
	 * Text in a CDATA section; `]]>` inside it is split so the section stays closed.
	 *
	 * @param string $text Text.
	 */
	public static function cdata( string $text ): string {
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = (string) wp_check_invalid_utf8( $text, true );
		}

		return '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', $text ) . ']]>';
	}

	/**
	 * Plain text for an element, XML-escaped.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		return htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}
