<?php
/**
 * Atom 1.0 output of a custom feed (feeds.md §7.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Modules\Feeds\FeedItems;

defined( 'ABSPATH' ) || exit;

/**
 * Tag URIs for ids, `summary` plus `content type="html"` in full mode, `link rel="enclosure"` and
 * `media:content` for the featured image, `eo:` elements for the extensions.
 */
final class AtomRenderer extends Renderer {

	/**
	 * `atom`.
	 */
	public function format(): string {
		return 'atom';
	}

	/**
	 * `application/atom+xml`.
	 */
	public function content_type(): string {
		return 'application/atom+xml; charset=UTF-8';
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
		$host   = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$lang   = (string) get_bloginfo( 'language' );
		$media  = $feed->include_image ? ' xmlns:media="' . self::MEDIA_NS . '"' : '';

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<feed xmlns="http://www.w3.org/2005/Atom"' . $media . ' xmlns:eo="' . self::EO_NS . '"' . ( '' !== $lang ? ' xml:lang="' . self::x( $lang ) . '"' : '' ) . ">\n";
		$xml .= '<id>' . self::x( 'tag:' . $host . ',' . gmdate( 'Y', (int) strtotime( $feed->created_at . ' UTC' ) ) . ':feed/' . $feed->slug ) . "</id>\n";
		$xml .= '<title>' . self::x( $feed->name ) . "</title>\n";
		$xml .= '<updated>' . self::x( FeedItems::rfc3339( $newest ) ) . "</updated>\n";
		$xml .= '<link rel="self" type="application/atom+xml" href="' . self::x( $feed->url( 'atom' ) ) . '" />' . "\n";
		$xml .= '<link rel="alternate" type="text/html" href="' . self::x( home_url( '/' ) ) . '" />' . "\n";
		$xml .= '<author><name>' . self::x( self::site_name() ) . "</name></author>\n";
		$xml .= '<generator>EditorialOrbit</generator>' . "\n";

		foreach ( $items as $item ) {
			$data = $item['data'];
			$post = $data['post'];
			$xml .= "<entry>\n";
			$xml .= '<id>' . self::x( 'tag:' . $host . ',' . substr( $data['published_gmt'], 0, 10 ) . ':post-' . $post->ID ) . "</id>\n";
			$xml .= '<title type="text">' . self::x( $data['title'] ) . "</title>\n";
			$xml .= '<link rel="alternate" type="text/html" href="' . self::x( $data['url'] ) . '" />' . "\n";
			$xml .= '<published>' . self::x( $data['date_published'] ) . "</published>\n";
			$xml .= '<updated>' . self::x( $data['date_modified'] ) . "</updated>\n";
			if ( '' !== $data['author']['name'] ) {
				$xml .= '<author><name>' . self::x( $data['author']['name'] ) . '</name>' . ( '' !== $data['author']['url'] ? '<uri>' . self::x( $data['author']['url'] ) . '</uri>' : '' ) . "</author>\n";
			}
			foreach ( array_unique( array_merge( $data['categories'], $data['tags'] ) ) as $term ) {
				$xml .= '<category term="' . self::x( $term ) . '" />' . "\n";
			}
			$xml .= '<summary type="text">' . self::x( $data['summary'] ) . "</summary>\n";
			if ( 'full' === $feed->content_mode ) {
				$xml .= '<content type="html">' . self::x( $data['content_html'] ) . "</content>\n";
			}
			if ( null !== $data['image'] ) {
				$length = $data['image']['length'] > 0 ? ' length="' . (int) $data['image']['length'] . '"' : '';
				$xml   .= '<link rel="enclosure" type="' . self::x( $data['image']['mime'] ) . '"' . $length . ' href="' . self::x( $data['image']['url'] ) . '" />' . "\n";
				$xml   .= self::media_content( $data['image'] );
			}
			$xml .= self::eo_elements( $item['labels'], $item['fields'] );
			$xml .= "</entry>\n";
		}

		return $xml . "</feed>\n";
	}
}
