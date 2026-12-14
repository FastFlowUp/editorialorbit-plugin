<?php
/**
 * `<picture>` for images sent in `link` media mode (connector-protocol.md §6, EO-IMG-007).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Receive;

defined( 'ABSPATH' ) || exit;

/**
 * In `link` mode the main site's image addresses are used as they are, so the site prints the
 * same `<picture>` the main site does: the featured image from its linked attachment's
 * `sources` (`[{mime, url}]`), and images in the content from the post's
 * `_eorb_hub_media_sources` (`{src: [{mime, url}]}`, from the payload's `content_sources`).
 * Feeds, admin screens and REST answers keep the plain `<img>`, as on the main site.
 */
final class LinkedPicture {

	public const META = '_eorb_hub_media_sources';

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'the_content', array( $this, 'content' ), 20 );
		add_filter( 'post_thumbnail_html', array( $this, 'thumbnail' ), 30, 3 );
	}

	/**
	 * Store (or clear) the content's version URLs from a payload.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $payload Payload.
	 */
	public static function store( int $post_id, array $payload ): void {
		$map = array();
		if ( 'link' === ( $payload['media_mode'] ?? '' ) && is_array( $payload['content_sources'] ?? null ) ) {
			foreach ( $payload['content_sources'] as $image ) {
				if ( ! is_array( $image ) || ! is_string( $image['url'] ?? null ) || '' === $image['url'] ) {
					continue;
				}
				$sources = self::clean( $image['sources'] ?? null );
				if ( array() !== $sources ) {
					$map[ $image['url'] ] = $sources;
				}
			}
		}
		if ( array() === $map ) {
			delete_post_meta( $post_id, self::META );
			return;
		}
		update_post_meta( $post_id, self::META, wp_slash( (string) wp_json_encode( $map, JSON_UNESCAPED_SLASHES ) ) );
	}

	/**
	 * `the_content`.
	 *
	 * @param mixed $html Content.
	 * @return mixed
	 */
	public function content( $html ) {
		$post_id = (int) get_the_ID();
		if ( ! is_string( $html ) || $post_id <= 0 || ! str_contains( $html, '<img' ) || self::skip() ) {
			return $html;
		}
		$map = json_decode( (string) get_post_meta( $post_id, self::META, true ), true );
		if ( ! is_array( $map ) || array() === $map ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( array $found ) use ( $map, $html ): string {
				$src = self::attribute( $found[0], 'src' );
				if ( null === $src || ! isset( $map[ html_entity_decode( $src ) ] ) || self::wrapped( $html, $found[0] ) ) {
					return $found[0];
				}
				return self::wrap( $found[0], self::clean( $map[ html_entity_decode( $src ) ] ) );
			},
			$html
		);
	}

	/**
	 * `post_thumbnail_html` for a linked attachment.
	 *
	 * @param mixed $html     HTML.
	 * @param mixed $post_id  Post.
	 * @param mixed $thumb_id Attachment.
	 * @return mixed
	 */
	public function thumbnail( $html, $post_id = 0, $thumb_id = 0 ) {
		unset( $post_id );
		if ( ! is_string( $html ) || ! is_numeric( $thumb_id ) || str_contains( $html, '<picture' ) || self::skip() ) {
			return $html;
		}
		$linked = get_post_meta( (int) $thumb_id, MediaSideloader::META_LINKED_URL, true );
		if ( ! is_string( $linked ) || '' === $linked ) {
			return $html;
		}
		$meta    = wp_get_attachment_metadata( (int) $thumb_id );
		$sources = self::clean( is_array( $meta ) ? ( $meta['sources'] ?? null ) : null ); // @phpstan-ignore nullCoalesce.offset (linked attachments store `sources`)
		if ( array() === $sources || 1 !== preg_match( '/<img\b[^>]*>/i', $html, $match ) ) {
			return $html;
		}

		return str_replace( $match[0], self::wrap( $match[0], $sources ), $html );
	}

	/**
	 * `<picture class="eo-picture">` with one `<source>` per version, then the `<img>`.
	 *
	 * @param string                                 $img     `<img>` tag.
	 * @param list<array{mime: string, url: string}> $sources Versions.
	 */
	private static function wrap( string $img, array $sources ): string {
		if ( array() === $sources ) {
			return $img;
		}
		$sizes = self::attribute( $img, 'sizes' );
		$out   = '<picture class="eo-picture">';
		foreach ( $sources as $source ) {
			$out .= '<source type="' . esc_attr( $source['mime'] ) . '" srcset="' . esc_url( $source['url'] ) . '"';
			if ( null !== $sizes ) {
				$out .= ' sizes="' . esc_attr( $sizes ) . '"';
			}
			$out .= '>';
		}

		return $out . $img . '</picture>';
	}

	/**
	 * Valid `[{mime, url}]` entries (image MIME types, http(s) addresses).
	 *
	 * @param mixed $sources Sources.
	 * @return list<array{mime: string, url: string}>
	 */
	private static function clean( $sources ): array {
		$out = array();
		foreach ( is_array( $sources ) ? $sources : array() as $source ) {
			if ( ! is_array( $source ) || ! is_string( $source['mime'] ?? null ) || ! is_string( $source['url'] ?? null ) ) {
				continue;
			}
			if ( ! in_array( $source['mime'], array( 'image/avif', 'image/webp', 'image/jpeg', 'image/png' ), true ) || 1 !== preg_match( '#^https?://#i', $source['url'] ) ) {
				continue;
			}
			$out[] = array(
				'mime' => $source['mime'],
				'url'  => $source['url'],
			);
		}

		return array_slice( $out, 0, 10 );
	}

	/**
	 * Whether the `<img>` already sits in a `<picture>`.
	 *
	 * @param string $html Content.
	 * @param string $img  Tag.
	 */
	private static function wrapped( string $html, string $img ): bool {
		$at = strpos( $html, $img );
		if ( false === $at ) {
			return false;
		}
		$before = substr( $html, 0, $at );
		$open   = strrpos( $before, '<picture' );

		return false !== $open && false === strpos( $before, '</picture>', $open );
	}

	/**
	 * Plain `<img>` in feeds, admin screens and REST answers.
	 */
	private static function skip(): bool {
		return ( function_exists( 'is_feed' ) && is_feed() )
			|| ( is_admin() && ! wp_doing_ajax() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/**
	 * An attribute's value, or null.
	 *
	 * @param string $tag  Tag.
	 * @param string $name Attribute.
	 */
	private static function attribute( string $tag, string $name ): ?string {
		return 1 === preg_match( '/\s' . preg_quote( $name, '/' ) . '=(["\'])(.*?)\1/is', $tag, $match ) ? $match[2] : null;
	}
}
