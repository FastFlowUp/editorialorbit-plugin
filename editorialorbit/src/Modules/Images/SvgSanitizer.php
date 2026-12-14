<?php
/**
 * Safe SVG uploads (images.md §8, EO-IMG-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use DOMDocument;
use DOMElement;
use DOMXPath;
use EditorialOrbit\Vendor\enshrined\svgSanitize\Sanitizer;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties.

/**
 * Wraps `enshrined/svg-sanitize` (GPL-2.0-or-later, prefixed by Strauss as
 * `EditorialOrbit\Vendor\enshrined\…`, R64f). On top of the library's allow-list it refuses any
 * document with entity declarations (billion laughs, external entities), removes external CSS
 * `url()` and `@import`, and refuses a result with nothing left to draw.
 */
final class SvgSanitizer {

	/**
	 * Elements that draw something; a sanitised SVG needs at least one.
	 *
	 * @var list<string>
	 */
	private const DRAWABLE = array( 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'image', 'use', 'g' );

	/**
	 * Largest SVG we read (bytes).
	 */
	private const MAX_BYTES = 4 * 1024 * 1024;

	/**
	 * Whether the bundled sanitiser library is there.
	 */
	public static function available(): bool {
		return class_exists( Sanitizer::class );
	}

	/**
	 * Sanitised SVG markup, or null when it can't be made safe.
	 *
	 * @param string $dirty Uploaded markup.
	 */
	public function sanitize( string $dirty ): ?string {
		if ( ! self::available() || '' === trim( $dirty ) || strlen( $dirty ) > self::MAX_BYTES ) {
			return null;
		}

		// Entity declarations are never needed in an icon or logo; refusing them stops entity
		// expansion and external entities before any parser sees them.
		if ( 1 === preg_match( '/<!ENTITY/i', $dirty ) ) {
			return null;
		}

		try {
			$sanitizer = new Sanitizer();
			$sanitizer->removeRemoteReferences( true );
			$sanitizer->minify( true );
			$sanitizer->removeXMLTag( true );
			$clean = $sanitizer->sanitize( $dirty );
		} catch ( Throwable $error ) {
			return null;
		}

		if ( ! is_string( $clean ) || '' === trim( $clean ) ) {
			return null;
		}

		return $this->finish( $clean );
	}

	/**
	 * Sanitise a file in place. Returns false when it can't be made safe.
	 *
	 * @param string $path File path.
	 */
	public function sanitize_file( string $path ): bool {
		if ( ! is_readable( $path ) || (int) filesize( $path ) > self::MAX_BYTES ) {
			return false;
		}

		$clean = $this->sanitize( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		if ( null === $clean ) {
			return false;
		}

		return false !== file_put_contents( $path, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- rewriting the upload before WordPress moves it.
	}

	/**
	 * Remove external CSS references and check something is left to draw.
	 *
	 * @param string $svg Library output.
	 */
	private function finish( string $svg ): ?string {
		$previous = libxml_use_internal_errors( true );
		$doc      = new DOMDocument();
		$loaded   = $doc->loadXML( $svg, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded || null === $doc->documentElement || 'svg' !== strtolower( (string) $doc->documentElement->localName ) ) {
			return null;
		}

		$xpath = new DOMXPath( $doc );

		foreach ( iterator_to_array( $doc->getElementsByTagName( 'style' ) ) as $style ) {
			$css = self::clean_css( (string) $style->textContent );
			while ( $style->firstChild ) {
				$style->removeChild( $style->firstChild );
			}
			$style->appendChild( $doc->createTextNode( $css ) );
		}

		$styled = $xpath->query( '//@style' );
		if ( false !== $styled ) {
			foreach ( $styled as $attribute ) {
				$attribute->nodeValue = self::clean_css( (string) $attribute->nodeValue );
			}
		}

		$drawable = false;
		foreach ( self::DRAWABLE as $tag ) {
			foreach ( $doc->getElementsByTagName( $tag ) as $element ) {
				if ( $element instanceof DOMElement && ( 'g' !== $tag || $element->hasChildNodes() ) ) {
					$drawable = true;
					break 2;
				}
			}
		}
		if ( ! $drawable ) {
			return null;
		}

		$out = $doc->saveXML( $doc->documentElement );

		return false === $out ? null : $out;
	}

	/**
	 * CSS without `@import` and without `url()` that points anywhere but `#` or an image data URL.
	 *
	 * @param string $css CSS.
	 */
	public static function clean_css( string $css ): string {
		$css = (string) preg_replace( '/@import[^;]*;?/i', '', $css );

		return (string) preg_replace_callback(
			'/url\(\s*([\'"]?)(.*?)\1\s*\)/i',
			static function ( array $found ): string {
				$target = trim( $found[2] );
				if ( str_starts_with( $target, '#' ) || 1 === preg_match( '#^data:image/(png|jpe?g|gif|webp);#i', $target ) ) {
					return $found[0];
				}
				return 'none';
			},
			$css
		);
	}
}
