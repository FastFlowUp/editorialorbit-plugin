<?php
/**
 * `<picture>` with AVIF and WebP sources around the original `<img>` (images.md §6, EO-IMG-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Delivery;

use EditorialOrbit\Modules\Images\ImagesSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Changes HTML output only; post content in the database is never rewritten (rule 7) and nothing
 * depends on the request's `Accept` header, so page caches and CDNs need no `Vary`. The `<img>`
 * is kept exactly as WordPress printed it (`srcset`, `sizes`, `width`, `height`, `alt`,
 * `loading`, `decoding`); each `<source>` mirrors its `srcset` widths and `sizes`.
 */
final class PictureFilter {

	public const STYLE_HANDLE = 'eorb-picture';

	/**
	 * Settings reader.
	 *
	 * @var ImagesSettings
	 */
	private ImagesSettings $settings;

	/**
	 * Nesting guard: true while one of our filters is building output.
	 *
	 * @var int
	 */
	private static int $suspended = 0;

	/**
	 * Build the filter.
	 *
	 * @param ImagesSettings $settings Settings reader.
	 */
	public function __construct( ImagesSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_content_img_tag', array( $this, 'content_img' ), 20, 3 );
		add_filter( 'wp_get_attachment_image', array( $this, 'attachment_image' ), 20, 2 );
		add_filter( 'post_thumbnail_html', array( $this, 'thumbnail' ), 20, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'style' ) );
	}

	/**
	 * Run a callback with plain `<img>` output (emails, exports).
	 *
	 * @param callable $callback Callback.
	 * @return mixed Its result.
	 */
	public static function plain( callable $callback ) {
		++self::$suspended;
		try {
			return $callback();
		} finally {
			--self::$suspended;
		}
	}

	/**
	 * `.eo-picture { display: contents }` keeps layouts unchanged.
	 */
	public function style(): void {
		if ( 'picture' !== $this->settings->get()['delivery'] ) {
			return;
		}
		wp_register_style( self::STYLE_HANDLE, false, array(), '1' ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter -- an inline rule only.
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_add_inline_style( self::STYLE_HANDLE, '.eo-picture{display:contents}' );
	}

	/**
	 * `wp_content_img_tag`.
	 *
	 * @param mixed $html          `<img>` tag.
	 * @param mixed $context       Context.
	 * @param mixed $attachment_id Attachment ID (0 when unknown).
	 * @return mixed
	 */
	public function content_img( $html, $context = '', $attachment_id = 0 ) {
		if ( ! is_string( $html ) ) {
			return $html;
		}
		$id = is_numeric( $attachment_id ) && (int) $attachment_id > 0 ? (int) $attachment_id : self::id_from_class( $html );

		return $this->filter( $html, $id, is_string( $context ) ? $context : 'content' );
	}

	/**
	 * `wp_get_attachment_image`.
	 *
	 * @param mixed $html          HTML.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function attachment_image( $html, $attachment_id = 0 ) {
		if ( ! is_string( $html ) || ! is_numeric( $attachment_id ) ) {
			return $html;
		}

		return $this->filter( $html, (int) $attachment_id, 'attachment' );
	}

	/**
	 * `post_thumbnail_html` (already wrapped when it came through wp_get_attachment_image()).
	 *
	 * @param mixed $html     HTML.
	 * @param mixed $post_id  Post ID.
	 * @param mixed $thumb_id Attachment ID.
	 * @return mixed
	 */
	public function thumbnail( $html, $post_id = 0, $thumb_id = 0 ) {
		if ( ! is_string( $html ) || ! is_numeric( $thumb_id ) ) {
			return $html;
		}

		return $this->filter( $html, (int) $thumb_id, 'thumbnail' );
	}

	/**
	 * Whether this request gets plain `<img>`: feeds, REST, AMP, admin, emails, our own suspension.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       Context.
	 */
	public static function skip( int $attachment_id, string $context ): bool {
		$skip = self::$suspended > 0
			|| ( function_exists( 'is_feed' ) && is_feed() )
			|| ( is_admin() && ! wp_doing_ajax() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( function_exists( 'amp_is_request' ) && amp_is_request() )
			|| doing_action( 'phpmailer_init' )
			|| doing_filter( 'wp_mail' );

		/**
		 * Filters whether an image is printed as a plain `<img>` (EO-IMG-007).
		 *
		 * @param bool   $skip          Whether to skip.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $context       `content`, `attachment`, `thumbnail` or a core context.
		 */
		return (bool) apply_filters( 'eorb_img_picture_skip', $skip, $attachment_id, $context );
	}

	/**
	 * Wrap or rewrite one `<img>`.
	 *
	 * @param string $html          HTML holding the `<img>`.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       Context.
	 */
	public function filter( string $html, int $attachment_id, string $context ): string {
		if ( $attachment_id <= 0 || str_contains( $html, '<picture' ) || 1 !== preg_match( '/<img\b[^>]*>/i', $html, $match ) ) {
			return $html;
		}
		$mime = (string) get_post_mime_type( $attachment_id );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || self::skip( $attachment_id, $context ) ) {
			return $html;
		}

		$img     = $match[0];
		$sources = self::versions_for_tag( $img, $attachment_id );
		if ( array() === $sources ) {
			return $html;
		}

		if ( 'replace' === $this->settings->get()['delivery'] ) {
			if ( ! isset( $sources['image/webp'] ) ) {
				return $html;
			}
			return str_replace( $img, self::replace_urls( $img, $sources['image/webp']['map'] ), $html );
		}

		$sizes = self::attribute( $img, 'sizes' );
		$out   = '<picture class="eo-picture">';
		foreach ( array( 'image/avif', 'image/webp', 'image/jpeg' ) as $type ) {
			if ( ! isset( $sources[ $type ] ) || $type === $mime ) {
				continue;
			}
			$out .= '<source type="' . esc_attr( $type ) . '" srcset="' . esc_attr( $sources[ $type ]['srcset'] ) . '"';
			if ( null !== $sizes ) {
				$out .= ' sizes="' . esc_attr( $sizes ) . '"';
			}
			$out .= '>';
		}
		$out .= $img . '</picture>';

		return str_replace( $img, $out, $html );
	}

	/**
	 * For each version MIME: the `<source>` srcset and a URL map, mirroring the `<img>`.
	 * AVIF only when every URL has an AVIF file; WebP (and JPEG copies) with the URLs that have one.
	 *
	 * @param string $img           `<img>` tag.
	 * @param int    $attachment_id Attachment ID.
	 * @return array<string, array{srcset: string, map: array<string, string>}>
	 */
	public static function versions_for_tag( string $img, int $attachment_id ): array {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$base_url = wp_get_attachment_url( $attachment_id );
		$file     = get_attached_file( $attachment_id );
		if ( ! is_array( $metadata ) || false === $base_url || ! is_string( $file ) ) {
			return array();
		}

		$by_file = self::sources_by_file( $metadata );

		$candidates = array();
		$srcset     = self::attribute( $img, 'srcset' );
		if ( null !== $srcset && '' !== trim( $srcset ) ) {
			foreach ( explode( ',', $srcset ) as $part ) {
				$bits = preg_split( '/\s+/', trim( $part ) );
				if ( is_array( $bits ) && '' !== $bits[0] ) {
					$candidates[] = array( html_entity_decode( $bits[0] ), $bits[1] ?? '' );
				}
			}
		} else {
			$src = self::attribute( $img, 'src' );
			if ( null === $src ) {
				return array();
			}
			$candidates[] = array( html_entity_decode( $src ), '' );
		}

		$url_dir = dirname( (string) wp_parse_url( $base_url, PHP_URL_PATH ) );
		$dir     = dirname( $file );
		$out     = array();

		foreach ( array( 'image/avif', 'image/webp', 'image/jpeg' ) as $type ) {
			$parts    = array();
			$map      = array();
			$complete = true;
			foreach ( $candidates as $candidate ) {
				list( $url, $descriptor ) = $candidate;
				$path                     = (string) wp_parse_url( $url, PHP_URL_PATH );
				if ( dirname( $path ) !== $url_dir ) {
					return array(); // Another folder or domain: not this attachment's file.
				}
				$name    = wp_basename( $path );
				$version = $by_file[ $name ][ $type ] ?? null;
				if ( null === $version || ! self::exists( $dir, $version, $attachment_id ) ) {
					$complete = false;
					continue;
				}
				$version_url = substr( $url, 0, (int) strrpos( $url, $name ) ) . rawurlencode( $version );
				$map[ $url ] = $version_url;
				$parts[]     = trim( $version_url . ' ' . $descriptor );
			}
			if ( array() === $parts || ( 'image/avif' === $type && ! $complete ) ) {
				continue;
			}
			$out[ $type ] = array(
				'srcset' => implode( ', ', $parts ),
				'map'    => $map,
			);
		}

		return $out;
	}

	/**
	 * File name => version MIME => version file name, from `sources`.
	 *
	 * @param array<string, mixed> $metadata Metadata.
	 * @return array<string, array<string, string>>
	 */
	private static function sources_by_file( array $metadata ): array {
		$out   = array();
		$lists = array();
		if ( isset( $metadata['file'] ) ) {
			$lists[ wp_basename( (string) $metadata['file'] ) ] = $metadata['sources'] ?? array();
		}
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) ) {
				$lists[ (string) $size['file'] ] = $size['sources'] ?? array();
			}
		}
		foreach ( $lists as $name => $sources ) {
			foreach ( (array) $sources as $mime => $source ) {
				if ( is_array( $source ) && isset( $source['file'] ) && $source['file'] !== $name ) {
					$out[ $name ][ (string) $mime ] = (string) $source['file'];
				}
			}
		}

		return $out;
	}

	/**
	 * Whether a version file is there (locally, or in storage through `eorb_img_version_exists`).
	 *
	 * @param string $dir           Folder.
	 * @param string $file          Version file name.
	 * @param int    $attachment_id Attachment ID.
	 */
	private static function exists( string $dir, string $file, int $attachment_id ): bool {
		/**
		 * Filters whether a version file exists; Storage & CDN answers for files moved to storage.
		 *
		 * @param bool   $exists        Whether the local file exists.
		 * @param string $file          Version file name.
		 * @param int    $attachment_id Attachment ID.
		 */
		return (bool) apply_filters( 'eorb_img_version_exists', is_file( trailingslashit( $dir ) . $file ), $file, $attachment_id );
	}

	/**
	 * `src` and `srcset` pointed at the versions (Replace the image address).
	 *
	 * @param string                $img `<img>` tag.
	 * @param array<string, string> $map Original URL => version URL.
	 */
	private static function replace_urls( string $img, array $map ): string {
		foreach ( array( 'src', 'srcset' ) as $attribute ) {
			$value = self::attribute( $img, $attribute );
			if ( null === $value ) {
				continue;
			}
			$new = strtr( html_entity_decode( $value ), $map );
			$img = (string) preg_replace( '/\s' . $attribute . '=(["\']).*?\1/i', ' ' . $attribute . '="' . esc_attr( $new ) . '"', $img, 1 );
		}

		return $img;
	}

	/**
	 * An attribute's value, or null.
	 *
	 * @param string $tag  Tag.
	 * @param string $name Attribute.
	 */
	public static function attribute( string $tag, string $name ): ?string {
		if ( 1 === preg_match( '/\s' . preg_quote( $name, '/' ) . '=(["\'])(.*?)\1/is', $tag, $match ) ) {
			return $match[2];
		}

		return null;
	}

	/**
	 * Attachment ID from a `wp-image-{id}` class, 0 when there is none.
	 *
	 * @param string $html HTML.
	 */
	private static function id_from_class( string $html ): int {
		return 1 === preg_match( '/wp-image-(\d+)/', $html, $match ) ? (int) $match[1] : 0;
	}
}
