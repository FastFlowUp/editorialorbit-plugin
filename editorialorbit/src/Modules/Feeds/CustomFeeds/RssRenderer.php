<?php
/**
 * RSS 2.0 output of a custom feed (feeds.md §7.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Modules\Feeds\FeedItems;

defined( 'ABSPATH' ) || exit;

/**
 * `description` (excerpt) plus `content:encoded` in full mode; `enclosure` and `media:content`
 * for the featured image; `eo:` elements for the chosen labels and fields.
 */
final class RssRenderer extends Renderer {

	/**
	 * `rss`.
	 */
	public function format(): string {
		return 'rss';
	}

	/**
	 * `application/rss+xml`.
	 */
	public function content_type(): string {
		return 'application/rss+xml; charset=UTF-8';
	}

	/**
	 * The document.
	 *
	 * @param Feed  $feed  Feed.
	 * @param array $posts Posts.
	 * @phpstan-param list<\WP_Post> $posts
	 */
	public function render( Feed $feed, array $posts ): string {
		$items  = $this->feed_items( $feed, $posts );
		$newest = array() === $items ? (string) get_lastpostmodified( 'gmt' ) : max( array_map( static fn( array $item ): string => $item['data']['modified_gmt'], $items ) );
		$self   = $feed->url( 'rss' );
		$lang   = (string) get_bloginfo( 'language' );
		$media  = $feed->include_image ? ' xmlns:media="' . self::MEDIA_NS . '"' : '';

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:atom="http://www.w3.org/2005/Atom"' . $media . ' xmlns:eo="' . self::EO_NS . '">' . "\n";
		$xml .= "<channel>\n";
		$xml .= '<title>' . self::x( $feed->name ) . "</title>\n";
		$xml .= '<link>' . self::x( home_url( '/' ) ) . "</link>\n";
		$xml .= '<description>' . self::x( self::site_name() . ' · ' . $feed->name ) . "</description>\n";
		$xml .= '<atom:link href="' . self::x( $self ) . '" rel="self" type="application/rss+xml" />' . "\n";
		if ( '' !== $lang ) {
			$xml .= '<language>' . self::x( $lang ) . "</language>\n";
		}
		$xml .= '<lastBuildDate>' . self::x( self::rfc822( $newest ) ) . "</lastBuildDate>\n";
		$xml .= "<generator>EditorialOrbit</generator>\n";

		foreach ( $items as $item ) {
			$data = $item['data'];
			$xml .= "<item>\n";
			$xml .= '<title>' . self::x( $data['title'] ) . "</title>\n";
			$xml .= '<link>' . self::x( $data['url'] ) . "</link>\n";
			$xml .= '<guid isPermaLink="false">' . self::x( $data['id'] ) . "</guid>\n";
			$xml .= '<pubDate>' . self::x( self::rfc822( $data['published_gmt'] ) ) . "</pubDate>\n";
			if ( '' !== $data['author']['name'] ) {
				$xml .= '<dc:creator>' . self::cdata( $data['author']['name'] ) . "</dc:creator>\n";
			}
			foreach ( array_unique( array_merge( $data['categories'], $data['tags'] ) ) as $term ) {
				$xml .= '<category>' . self::cdata( $term ) . "</category>\n";
			}
			$xml .= '<description>' . self::cdata( $data['summary'] ) . "</description>\n";
			if ( 'full' === $feed->content_mode ) {
				$xml .= '<content:encoded>' . self::cdata( $data['content_html'] ) . "</content:encoded>\n";
			}
			if ( null !== $data['image'] ) {
				$xml .= '<enclosure url="' . self::x( $data['image']['url'] ) . '" length="' . (int) $data['image']['length'] . '" type="' . self::x( $data['image']['mime'] ) . '" />' . "\n";
				$xml .= self::media_content( $data['image'] );
			}
			$xml .= self::eo_elements( $item['labels'], $item['fields'] );
			$xml .= "</item>\n";
		}

		return $xml . "</channel>\n</rss>\n";
	}

	/**
	 * RFC 822 date of a GMT database date.
	 *
	 * @param string $gmt Date.
	 */
	private static function rfc822( string $gmt ): string {
		$time = strtotime( $gmt . ' UTC' );

		return gmdate( 'D, d M Y H:i:s', false === $time ? 0 : $time ) . ' +0000';
	}
}
