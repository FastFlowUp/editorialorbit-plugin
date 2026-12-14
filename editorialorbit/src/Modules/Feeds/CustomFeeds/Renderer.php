<?php
/**
 * Shared base of the custom feed renderers (feeds.md §7.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Modules\Feeds\Extension;
use EditorialOrbit\Modules\Feeds\FeedItems;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the selected posts into item data (with the feed's chosen label and field extensions)
 * and leaves the document format to the subclass. Briefs, comments, workflow state and
 * analytics are never read.
 *
 * @phpstan-import-type Item from FeedItems
 * @phpstan-type FeedItem array{data: Item, labels: array<string, list<string>>, fields: array<string, mixed>}
 */
abstract class Renderer {

	public const EO_NS    = 'https://editorialorbit.com/ns/feed/1.0';
	public const MEDIA_NS = 'http://search.yahoo.com/mrss/';

	/**
	 * Build the renderer.
	 *
	 * @param FeedItems $items     Item reader.
	 * @param Extension $extension Label and field values.
	 */
	public function __construct( protected FeedItems $items, protected Extension $extension ) {
	}

	/**
	 * The format key (`rss`, `atom`, `json`).
	 */
	abstract public function format(): string;

	/**
	 * The Content-Type header.
	 */
	abstract public function content_type(): string;

	/**
	 * The document.
	 *
	 * @param Feed  $feed  Feed.
	 * @param array $posts Posts, newest first.
	 * @phpstan-param list<WP_Post> $posts
	 */
	abstract public function render( Feed $feed, array $posts ): string;

	/**
	 * Item data for every post, through `eorb_custom_feed_item`.
	 *
	 * @param Feed  $feed  Feed.
	 * @param array $posts Posts.
	 * @phpstan-param list<WP_Post> $posts
	 * @return list<FeedItem>
	 */
	protected function feed_items( Feed $feed, array $posts ): array {
		$out = array();
		foreach ( $posts as $post ) {
			$values = $this->extension->values( $post, $feed->extensions['labels'], $feed->extensions['fields'] );
			$item   = array(
				'data'   => $this->items->item( $post, 'full' === $feed->content_mode, $feed->include_image ),
				'labels' => $values['labels'],
				'fields' => $values['fields'],
			);

			/**
			 * Filters one custom feed item before it is written (EO-FEED-006).
			 *
			 * @param array   $item   `{data, labels, fields}`.
			 * @param WP_Post $post   Post.
			 * @param Feed    $feed   Feed.
			 * @param string  $format `rss`, `atom` or `json`.
			 */
			$filtered = apply_filters( 'eorb_custom_feed_item', $item, $post, $feed, $this->format() );
			$out[]    = is_array( $filtered ) && isset( $filtered['data'] ) ? $filtered : $item;
		}

		return $out; // @phpstan-ignore return.type (a filter may reshape an item; only `data` is checked)
	}

	/**
	 * Text escaped for XML element content and attributes.
	 *
	 * @param string $text Text.
	 */
	protected static function x( string $text ): string {
		return htmlspecialchars( self::clean( $text ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Text as a CDATA section (its own `]]>` split).
	 *
	 * @param string $text Text.
	 */
	protected static function cdata( string $text ): string {
		return '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', self::clean( $text ) ) . ']]>';
	}

	/**
	 * Remove characters XML 1.0 forbids.
	 *
	 * @param string $text Text.
	 */
	private static function clean( string $text ): string {
		return (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text );
	}

	/**
	 * The `eo:` extension elements of one item.
	 *
	 * @param array<string, list<string>> $labels Labels.
	 * @param array<string, mixed>        $fields Fields.
	 */
	protected static function eo_elements( array $labels, array $fields ): string {
		$xml = '';
		foreach ( $labels as $type => $slugs ) {
			$xml .= '<eo:labels type="' . self::x( (string) $type ) . '">';
			foreach ( $slugs as $slug ) {
				$xml .= '<eo:label>' . self::x( (string) $slug ) . '</eo:label>';
			}
			$xml .= "</eo:labels>\n";
		}
		foreach ( $fields as $key => $value ) {
			$values = is_array( $value ) ? $value : array( $value );
			foreach ( $values as $one ) {
				$text = is_bool( $one ) ? ( $one ? 'true' : 'false' ) : (string) $one;
				$xml .= '<eo:field key="' . self::x( (string) $key ) . '">' . self::x( $text ) . "</eo:field>\n";
			}
		}

		return $xml;
	}

	/**
	 * The `media:content` element of an image.
	 *
	 * @param array{url: string, width: int, height: int, mime: string, length: int, alt: string} $image Image.
	 */
	protected static function media_content( array $image ): string {
		$size = '';
		if ( $image['width'] > 0 && $image['height'] > 0 ) {
			$size = ' width="' . (int) $image['width'] . '" height="' . (int) $image['height'] . '"';
		}
		$xml = '<media:content url="' . self::x( $image['url'] ) . '" type="' . self::x( $image['mime'] ) . '" medium="image"' . $size . '>';
		if ( '' !== $image['alt'] ) {
			$xml .= '<media:description type="plain">' . self::x( $image['alt'] ) . '</media:description>';
		}

		return $xml . "</media:content>\n";
	}

	/**
	 * The site name, decoded.
	 */
	protected static function site_name(): string {
		return html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
	}
}
