<?php
/**
 * JSON Feed 1.1 output of a custom feed (feeds.md §7.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Modules\Feeds\Extension;
use EditorialOrbit\Modules\Feeds\JsonFeed;

defined( 'ABSPATH' ) || exit;

/**
 * Same item fields as the site feed; `content_html` only in full mode; `_editorialorbit` with
 * the feed's chosen labels and fields and the image's alt text.
 */
final class JsonRenderer extends Renderer {

	/**
	 * `json`.
	 */
	public function format(): string {
		return 'json';
	}

	/**
	 * `application/feed+json`.
	 */
	public function content_type(): string {
		return JsonFeed::CONTENT_TYPE;
	}

	/**
	 * The document.
	 *
	 * @param Feed  $feed  Feed.
	 * @param array $posts Posts.
	 * @phpstan-param list<\WP_Post> $posts
	 */
	public function render( Feed $feed, array $posts ): string {
		$lang = (string) get_bloginfo( 'language' );
		$doc  = array(
			'version'       => JsonFeed::VERSION,
			'title'         => $feed->name,
			'home_page_url' => home_url( '/' ),
			'feed_url'      => $feed->url( 'json' ),
			'authors'       => array(
				array(
					'name' => self::site_name(),
					'url'  => home_url( '/' ),
				),
			),
		);
		if ( '' !== $lang ) {
			$doc['language'] = $lang;
		}

		$items = array();
		foreach ( $this->feed_items( $feed, $posts ) as $entry ) {
			$data = $entry['data'];
			$item = array(
				'id'    => $data['id'],
				'url'   => $data['url'],
				'title' => $data['title'],
			);
			if ( 'full' === $feed->content_mode ) {
				$item['content_html'] = $data['content_html'];
			} else {
				// JSON Feed 1.1 needs content_html or content_text: excerpt mode sends the excerpt as text.
				$item['content_text'] = $data['summary'];
			}
			$item['summary'] = $data['summary'];
			if ( null !== $data['image'] ) {
				$item['image'] = $data['image']['url'];
				if ( null !== $data['banner_image'] ) {
					$item['banner_image'] = $data['banner_image'];
				}
			}
			$item['date_published'] = $data['date_published'];
			$item['date_modified']  = $data['date_modified'];
			if ( '' !== $data['author']['name'] ) {
				$item['authors'] = array( array_filter( $data['author'], static fn( string $value ): bool => '' !== $value ) );
			}
			$tags = array_values( array_unique( array_merge( $data['categories'], $data['tags'] ) ) );
			if ( array() !== $tags ) {
				$item['tags'] = $tags;
			}

			$ext = array( 'about' => Extension::ABOUT );
			if ( array() !== $feed->extensions['labels'] ) {
				$ext['labels'] = (object) $entry['labels'];
			}
			if ( array() !== $feed->extensions['fields'] ) {
				$ext['fields'] = (object) $entry['fields'];
			}
			if ( null !== $data['image'] ) {
				$ext['image_alt'] = $data['image']['alt'];
			}
			if ( count( $ext ) > 1 ) {
				$item['_editorialorbit'] = $ext;
			}
			$items[] = $item;
		}
		$doc['items'] = $items;

		return (string) wp_json_encode( $doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
