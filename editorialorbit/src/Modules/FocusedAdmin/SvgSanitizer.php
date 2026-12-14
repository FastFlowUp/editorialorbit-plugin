<?php
/**
 * Allow-list SVG sanitiser for the login logo and favicon (TC-ADM-006e).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use DOMDocument;
use DOMElement;
use DOMNode;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties (documentElement, localName, nodeValue, childNodes, nodeType).

/**
 * Keeps only drawing elements and presentation attributes. Removes scripts, event handlers,
 * `foreignObject`, links to anything but the file itself (`#id`), `url()` and `javascript:` in
 * styles, and refuses files with a DOCTYPE or entities (no XXE or billion laughs).
 */
final class SvgSanitizer {

	/**
	 * Elements kept (lower case).
	 *
	 * @var list<string>
	 */
	private const ELEMENTS = array(
		'svg',
		'g',
		'defs',
		'symbol',
		'use',
		'title',
		'desc',
		'path',
		'rect',
		'circle',
		'ellipse',
		'line',
		'polyline',
		'polygon',
		'text',
		'tspan',
		'lineargradient',
		'radialgradient',
		'stop',
		'clippath',
		'mask',
		'pattern',
		'filter',
		'fegaussianblur',
		'feoffset',
		'feblend',
		'fecolormatrix',
		'feflood',
		'fecomposite',
		'femerge',
		'femergenode',
	);

	/**
	 * Attributes kept (lower case, without namespace prefix).
	 *
	 * @var list<string>
	 */
	private const ATTRIBUTES = array(
		'id',
		'class',
		'viewbox',
		'width',
		'height',
		'x',
		'y',
		'x1',
		'x2',
		'y1',
		'y2',
		'cx',
		'cy',
		'r',
		'rx',
		'ry',
		'fx',
		'fy',
		'd',
		'points',
		'transform',
		'fill',
		'fill-opacity',
		'fill-rule',
		'clip-rule',
		'stroke',
		'stroke-width',
		'stroke-linecap',
		'stroke-linejoin',
		'stroke-miterlimit',
		'stroke-dasharray',
		'stroke-dashoffset',
		'stroke-opacity',
		'opacity',
		'offset',
		'stop-color',
		'stop-opacity',
		'gradientunits',
		'gradienttransform',
		'spreadmethod',
		'patternunits',
		'patterntransform',
		'clip-path',
		'clippathunits',
		'mask',
		'maskunits',
		'filter',
		'stddeviation',
		'dx',
		'dy',
		'in',
		'in2',
		'result',
		'mode',
		'values',
		'type',
		'operator',
		'flood-color',
		'flood-opacity',
		'preserveaspectratio',
		'xmlns',
		'version',
		'font-family',
		'font-size',
		'font-weight',
		'text-anchor',
		'dominant-baseline',
		'letter-spacing',
		'style',
		'href',
		'role',
		'aria-label',
		'aria-hidden',
		'focusable',
	);

	/**
	 * The cleaned SVG, or null when it can't be made safe.
	 *
	 * @param string $svg SVG source.
	 */
	public static function sanitize( string $svg ): ?string {
		if ( '' === trim( $svg ) || 1 === preg_match( '/<!DOCTYPE|<!ENTITY/i', $svg ) ) {
			return null;
		}

		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadXML( $svg, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$root = $document->documentElement;
		if ( ! $loaded || ! $root instanceof DOMElement || 'svg' !== strtolower( $root->localName ?? '' ) ) {
			return null;
		}

		self::clean( $root );

		$out = $document->saveXML( $root );

		return is_string( $out ) && '' !== $out ? $out : null;
	}

	/**
	 * Clean an element and its children.
	 *
	 * @param DOMElement $element Element.
	 */
	private static function clean( DOMElement $element ): void {
		$attributes = array();
		if ( null !== $element->attributes ) {
			foreach ( $element->attributes as $attribute ) {
				$attributes[] = $attribute;
			}
		}
		foreach ( $attributes as $attribute ) {
			$name  = strtolower( (string) $attribute->localName );
			$value = (string) $attribute->nodeValue;
			if ( ! in_array( $name, self::ATTRIBUTES, true ) || ! self::safe_value( $name, $value ) ) {
				$element->removeAttributeNode( $attribute );
			}
		}

		$children = array();
		foreach ( $element->childNodes as $child ) {
			$children[] = $child;
		}
		foreach ( $children as $child ) {
			self::clean_child( $element, $child );
		}
	}

	/**
	 * Keep, clean or remove one child node.
	 *
	 * @param DOMElement $owner  Parent.
	 * @param DOMNode    $child  Child.
	 */
	private static function clean_child( DOMElement $owner, DOMNode $child ): void {
		if ( $child instanceof DOMElement ) {
			if ( in_array( strtolower( (string) $child->localName ), self::ELEMENTS, true ) ) {
				self::clean( $child );
				return;
			}
			$owner->removeChild( $child );
			return;
		}

		if ( XML_TEXT_NODE !== $child->nodeType ) {
			$owner->removeChild( $child ); // Comments, CDATA, processing instructions.
		}
	}

	/**
	 * Whether an attribute's value is safe.
	 *
	 * @param string $name  Attribute name.
	 * @param string $value Value.
	 */
	private static function safe_value( string $name, string $value ): bool {
		$plain = strtolower( (string) preg_replace( '/[\s\x00-\x1F]+/', '', $value ) );
		if ( str_contains( $plain, 'javascript:' ) || str_contains( $plain, 'data:' ) || str_contains( $plain, 'expression(' ) ) {
			return false;
		}
		if ( 'href' === $name ) {
			return str_starts_with( $plain, '#' );
		}
		if ( str_contains( $plain, 'url(' ) ) {
			preg_match_all( '/url\(([^)]*)\)/', $plain, $found );
			foreach ( $found[1] as $target ) {
				if ( ! str_starts_with( ltrim( $target, '\'"' ), '#' ) ) {
					return false;
				}
			}
			return substr_count( $plain, 'url(' ) === count( $found[1] );
		}

		return true;
	}
}
// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
