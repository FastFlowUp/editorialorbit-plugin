<?php
/**
 * Core blocks or classic HTML → editor content (EO-WF-028, EO-WF-031, EO-IMP-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties (childNodes, nodeName, textContent…).

/**
 * The reverse of ContentSync, used by "Edit in EditorialOrbit again" (re-attach, EO-WF-031) and
 * the importer (EO-IMP-011). Block markup is read with `parse_blocks()`; classic content (no
 * block delimiters) gets `wpautop()` first. Core blocks map back to the nodes ContentSync writes
 * (paragraph, heading, list, quote, code, separator, image, table, embed, html), so a post that
 * ContentSync wrote converts back to the same doc and syncs to the same bytes again.
 *
 * M9-T02 (EO-WF-047, EO-WF-048, R895–R897): `core/shortcode` blocks become `shortcode` nodes;
 * a registered shortcode in plain text becomes a `shortcodeInline` node (formatted text keeps
 * it as text); in classic content a shortcode alone on its lines becomes a `shortcode` node.
 * `core/gallery`, `core/pullquote` and `core/video` become `gallery`, `pullquote` and `video`
 * nodes, and every other block (theme, plugin, dynamic or static) a `wpBlock` node. All of them
 * keep the block's markup exactly as it was in the post (`raw`, located with the block parser's
 * own delimiter pattern), so ContentSync writes it back byte for byte while the node is unchanged.
 *
 * A `core/paragraph` or `core/heading` block with comment attributes (other than a heading's
 * `level`) or attributes on its element (other than a heading's plain `class="wp-block-heading"`)
 * gets `wpAttrs` on its node: the JSON `{"block", "attrs", "html"}` ContentSync writes the block
 * with when its text changes, so alignment, colours, font size, classes and an anchor survive the
 * edit (R947). A plain paragraph or heading gets none.
 *
 * Unknown elements in classic HTML are kept as an `htmlBlock` node with their HTML and a
 * warning `{node, message}`. Inline formatting the editor has no mark for keeps its text;
 * inline images, scripts and styles are left out with a warning.
 *
 * @phpstan-type Warning array{node: string, message: string}
 */
class HtmlToDoc {

	/**
	 * Marks in the order ContentSync nests them (stable doc output).
	 *
	 * @var list<string>
	 */
	private const MARK_ORDER = array( 'link', 'bold', 'italic', 'underline', 'strike', 'subscript', 'superscript', 'code' );

	/**
	 * HTML elements and the mark they carry.
	 *
	 * @var array<string, string>
	 */
	private const INLINE_MARKS = array(
		'strong' => 'bold',
		'b'      => 'bold',
		'em'     => 'italic',
		'i'      => 'italic',
		'u'      => 'underline',
		's'      => 'strike',
		'strike' => 'strike',
		'del'    => 'strike',
		'code'   => 'code',
		'kbd'    => 'code',
		'sub'    => 'subscript',
		'sup'    => 'superscript',
	);

	/**
	 * Inline elements whose text is kept without a mark.
	 *
	 * @var list<string>
	 */
	private const INLINE_PLAIN = array( 'span', 'mark', 'abbr', 'small', 'big', 'cite', 'q', 'time', 'font', 'label', 'dfn', 'var', 'samp', 'bdi', 'bdo', 'ins', 'data' );

	/**
	 * Inline elements left out entirely (with a warning).
	 *
	 * @var list<string>
	 */
	private const INLINE_DROPPED = array( 'img', 'script', 'style', 'iframe', 'object', 'embed', 'video', 'audio', 'svg', 'canvas', 'input', 'button', 'select', 'textarea' );

	/**
	 * Media inside text that a paragraph or heading node can't hold: a block or classic
	 * paragraph with one of them (an image in a `[caption]`, an image beside text) is kept
	 * whole, as a block or HTML node, so saving never drops it (M9 QA).
	 *
	 * @var list<string>
	 */
	private const INLINE_MEDIA = array( 'img', 'iframe', 'object', 'embed', 'video', 'audio', 'svg', 'canvas' );

	/**
	 * Warnings of the conversion in progress.
	 *
	 * @var list<Warning>
	 */
	private array $warnings = array();

	/**
	 * The pattern of the registered shortcodes (get_shortcode_regex()), or null when none are
	 * registered; built once per conversion.
	 *
	 * @var string|null
	 */
	private ?string $shortcodes = null;

	/**
	 * The block delimiter pattern of WP_Block_Parser::next_token().
	 */
	/**
	 * Most bytes of a paragraph's or heading's `wpAttrs` (ContentSync::WP_ATTRS_MAX); a block
	 * with more gets none and is written plain when its text changes.
	 */
	public const WP_ATTRS_MAX = 8192;

	private const DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * Convert post content (block markup or classic HTML) to an editor doc.
	 *
	 * @param string $html    The post content.
	 * @param string $context `reattach` or `import`.
	 * @return array{doc: array<string, mixed>, warnings: list<Warning>}
	 */
	public function convert( string $html, string $context = 'reattach' ): array {
		$this->warnings   = array();
		$this->shortcodes = self::shortcode_pattern();

		$nodes = '' === trim( $html ) ? array() : $this->blocks( self::parse( $html ) );
		$doc   = array() === $nodes ? DocSchema::empty_doc() : array(
			'type'    => 'doc',
			'content' => $nodes,
		);

		/**
		 * Filters the editor doc converted from post content (EO-WF-031 re-attach, EO-IMP-011 import).
		 *
		 * @param array  $doc     The ProseMirror doc.
		 * @param string $html    The post content it came from.
		 * @param string $context `reattach` or `import`.
		 */
		$filtered = apply_filters( 'eorb_html_to_doc', $doc, $html, $context );

		$warnings       = $this->warnings;
		$this->warnings = array();

		return array(
			'doc'      => is_array( $filtered ) && 'doc' === ( $filtered['type'] ?? null ) ? $filtered : $doc,
			'warnings' => $warnings,
		);
	}

	/**
	 * The node one block's markup converts to, without its `raw` attribute, or null when the
	 * markup isn't exactly one block. ContentSync uses it to tell whether a gallery, pullquote or
	 * video node still says what its `raw` markup says (then the markup is written unchanged).
	 *
	 * @param string $markup One block's markup.
	 * @return array<string, mixed>|null
	 */
	public function element_node( string $markup ): ?array {
		$blocks = array_values(
			array_filter(
				self::parse( $markup ),
				static fn( $block ): bool => is_array( $block ) && null !== ( $block['blockName'] ?? null )
			)
		);
		if ( 1 !== count( $blocks ) ) {
			return null;
		}

		$saved                                     = array( $this->warnings, $this->shortcodes );
		$this->warnings                            = array();
		$this->shortcodes                          = self::shortcode_pattern();
		$nodes                                     = $this->block( $blocks[0] );
		list( $this->warnings, $this->shortcodes ) = $saved;

		if ( 1 !== count( $nodes ) ) {
			return null;
		}
		$node = $nodes[0];
		unset( $node['attrs']['raw'] );

		return $node;
	}

	/**
	 * Post content as the nodes it converts to plus, for each top-level block that converts to
	 * exactly one node, that block's markup as it is in the post. ContentSync writes a node that
	 * still equals one of these blocks as the block's own markup, so attributes the editor doesn't
	 * model (alignment, classes, colours, links, embed aspect ratios) survive a save, and a post
	 * opened and saved unchanged isn't written at all (R926).
	 *
	 * @param string $html Post content.
	 * @return array{nodes: list<array<string, mixed>>, blocks: list<array{node: array<string, mixed>, raw: string}>}
	 */
	public function pieces( string $html ): array {
		$saved            = array( $this->warnings, $this->shortcodes );
		$this->warnings   = array();
		$this->shortcodes = self::shortcode_pattern();

		$nodes  = array();
		$blocks = array();
		foreach ( '' === trim( $html ) ? array() : self::parse( $html ) as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$converted = $this->block( $block );
			array_push( $nodes, ...$converted );
			if ( null !== ( $block['blockName'] ?? null ) && 1 === count( $converted ) && is_string( $block['eorb_raw'] ?? null ) ) {
				$blocks[] = array(
					'node' => $converted[0],
					'raw'  => $block['eorb_raw'],
				);
			}
		}

		list( $this->warnings, $this->shortcodes ) = $saved;

		return array(
			'nodes'  => $nodes,
			'blocks' => $blocks,
		);
	}

	/**
	 * The pattern of the registered shortcodes, or null when there are none.
	 */
	private static function shortcode_pattern(): ?string {
		global $shortcode_tags;

		$tags = is_array( $shortcode_tags ) ? array_keys( $shortcode_tags ) : array();

		return array() === $tags ? null : '/' . get_shortcode_regex( array_map( 'strval', $tags ) ) . '/';
	}

	/**
	 * Parse blocks and give each one (inner blocks too) its markup as it is in the post, under
	 * `eorb_raw`, found with the parser's own delimiter pattern.
	 *
	 * @param string $html Post content.
	 * @return array<int|string, mixed>
	 */
	private static function parse( string $html ): array {
		$blocks = parse_blocks( $html );
		self::attach_raw( $blocks, self::spans( $html ), $html );

		return $blocks;
	}

	/**
	 * Where each block starts and ends in the markup, as a tree like parse_blocks()'s
	 * (a stray closer is skipped, an unclosed block runs to the end, as in WP_Block_Parser).
	 *
	 * @param string $html Markup.
	 * @return list<array{start: int, end: int, children: list<mixed>}>
	 */
	private static function spans( string $html ): array {
		if ( false === preg_match_all( self::DELIMITER, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$roots = array();
		$stack = array();
		foreach ( $matches as $match ) {
			$start  = (int) $match[0][1];
			$end    = $start + strlen( (string) $match[0][0] );
			$closer = -1 !== $match['closer'][1] && '' !== $match['closer'][0];
			$void   = isset( $match['void'] ) && -1 !== $match['void'][1] && '' !== $match['void'][0];

			if ( $void || $closer ) {
				if ( $closer ) {
					if ( array() === $stack ) {
						continue;
					}
					$span        = array_pop( $stack );
					$span['end'] = $end;
				} else {
					$span = array(
						'start'    => $start,
						'end'      => $end,
						'children' => array(),
					);
				}
				if ( array() === $stack ) {
					$roots[] = $span;
				} else {
					$stack[ count( $stack ) - 1 ]['children'][] = $span;
				}
				continue;
			}

			$stack[] = array(
				'start'    => $start,
				'end'      => strlen( $html ),
				'children' => array(),
			);
		}
		while ( array() !== $stack ) {
			$span = array_pop( $stack );
			if ( array() === $stack ) {
				$roots[] = $span;
			} else {
				$stack[ count( $stack ) - 1 ]['children'][] = $span;
			}
		}

		return $roots;
	}

	/**
	 * Put each span's markup on its block, in order, at every level; a level whose blocks and
	 * spans don't line up is left without (the node then falls back to serialize_block()).
	 *
	 * @param array<int|string, mixed>   $blocks Blocks (changed in place).
	 * @param list<array<string, mixed>> $spans  Spans of the same level.
	 * @param string                     $html   Markup.
	 */
	private static function attach_raw( array &$blocks, array $spans, string $html ): void {
		$named = array();
		foreach ( $blocks as $key => $block ) {
			if ( is_array( $block ) && null !== ( $block['blockName'] ?? null ) ) {
				$named[] = $key;
			}
		}
		if ( count( $named ) !== count( $spans ) ) {
			return;
		}

		foreach ( $named as $index => $key ) {
			$span                       = $spans[ $index ];
			$blocks[ $key ]['eorb_raw'] = substr( $html, (int) $span['start'], (int) $span['end'] - (int) $span['start'] );
			if ( is_array( $blocks[ $key ]['innerBlocks'] ?? null ) && is_array( $span['children'] ?? null ) ) {
				self::attach_raw( $blocks[ $key ]['innerBlocks'], $span['children'], $html );
			}
		}
	}

	/**
	 * A block's markup as it is in the post, or as serialize_block() writes it.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private static function raw_of( array $block ): string {
		if ( is_string( $block['eorb_raw'] ?? null ) ) {
			return $block['eorb_raw'];
		}
		unset( $block['eorb_raw'] );

		return serialize_block( $block );
	}

	// Blocks.

	/**
	 * Convert parsed blocks.
	 *
	 * @param array<int|string, mixed> $blocks Blocks from parse_blocks().
	 * @return list<array<string, mixed>>
	 */
	private function blocks( array $blocks ): array {
		$nodes = array();
		foreach ( $blocks as $block ) {
			if ( is_array( $block ) ) {
				array_push( $nodes, ...$this->block( $block ) );
			}
		}

		return $nodes;
	}

	/**
	 * Convert one parsed block.
	 *
	 * @param array<string, mixed> $block Block.
	 * @return list<array<string, mixed>>
	 */
	private function block( array $block ): array {
		$name  = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : null;
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$html  = is_string( $block['innerHTML'] ?? null ) ? $block['innerHTML'] : '';
		$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();

		if ( null === $name ) {
			return '' === trim( $html ) ? array() : $this->classic( $html );
		}

		if ( str_starts_with( $name, 'core-embed/' ) ) {
			$attrs += array( 'providerNameSlug' => substr( $name, 11 ) );
			$name   = 'core/embed';
		}

		switch ( $name ) {
			case 'core/paragraph':
				if ( null !== self::first( self::body( $html ), self::INLINE_MEDIA ) ) {
					return $this->unknown( $block, $name );
				}
				$element = self::first( self::body( $html ), array( 'p' ) );
				$inline  = $this->inline_of( $element ?? self::body( $html ) );
				return array() === $inline ? array() : array( self::paragraph( $inline, self::wp_attrs( $name, $attrs, $element ) ) );

			case 'core/heading':
				if ( null !== self::first( self::body( $html ), self::INLINE_MEDIA ) ) {
					return $this->unknown( $block, $name );
				}
				$element = self::first( self::body( $html ), array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ) );
				$level   = is_int( $attrs['level'] ?? null ) ? $attrs['level'] : ( null === $element ? 2 : (int) substr( $element->nodeName, 1 ) );
				return array( self::heading( max( 1, min( 6, $level ) ), $this->inline_of( $element ?? self::body( $html ) ), self::wp_attrs( $name, $attrs, $element ) ) );

			case 'core/list':
				return array( $this->list_block( $attrs, $html, $inner ) );

			case 'core/quote':
				return array( $this->quote( $html, $inner ) );

			case 'core/code':
				$element = self::first( self::body( $html ), array( 'code', 'pre' ) );
				return array( self::code_block( null === $element ? '' : $element->textContent ) );

			case 'core/separator':
				return array( array( 'type' => 'horizontalRule' ) );

			case 'core/image':
				$node = $this->image( self::body( $html ), $attrs );
				return null === $node ? $this->unknown( $block, 'core/image' ) : array( $node );

			case 'core/table':
				$table = self::first( self::body( $html ), array( 'table' ) );
				return null === $table ? $this->unknown( $block, 'core/table' ) : array( $this->table( $table ) );

			case 'core/embed':
				$node = $this->embed( $attrs, self::body( $html ) );
				return null === $node ? $this->unknown( $block, 'core/embed' ) : array( $node );

			case 'core/html':
				$raw = (string) preg_replace( array( '/\A\n/', '/\n\z/' ), '', $html );
				return array( self::html_block( $raw ) );

			case 'core/shortcode':
				$text = (string) preg_replace( array( '/\A\n/', '/\n\z/' ), '', $html );
				return '' === trim( $text ) ? array() : array( self::shortcode_node( $text ) );

			case 'core/gallery':
				$node = $this->gallery( $block, $attrs, $html, $inner );
				return null === $node ? $this->unknown( $block, $name ) : array( $node );

			case 'core/pullquote':
				return array( $this->pullquote( $block, $html ) );

			case 'core/video':
				$node = $this->video( $block, $attrs, $html );
				return null === $node ? $this->unknown( $block, $name ) : array( $node );
		}

		return $this->unknown( $block, $name );
	}

	/**
	 * Classic content (no block delimiters): a registered shortcode alone on its lines becomes a
	 * `shortcode` node (as the block editor converts it); the rest goes through wpautop().
	 *
	 * @param string $html Classic HTML.
	 * @return list<array<string, mixed>>
	 */
	private function classic( string $html ): array {
		$nodes = array();
		$rest  = 0;
		if ( null !== $this->shortcodes && false !== preg_match_all( $this->shortcodes, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $match ) {
				$start = (int) $match[0][1];
				$text  = (string) $match[0][0];
				$end   = $start + strlen( $text );
				if ( '[' === $match[1][0] && ']' === $match[6][0] ) {
					continue; // An escaped shortcode, [[like this]], is text.
				}
				$before = substr( $html, 0, $start );
				$after  = substr( $html, $end );
				if ( 1 !== preg_match( '/(?:\A|\n)[ \t]*\z/', $before ) || 1 !== preg_match( '/\A[ \t]*(?:\r?\n|\z)/', $after ) ) {
					continue; // Inside a line: a shortcode in the text.
				}
				$chunk = substr( $html, $rest, $start - $rest );
				if ( '' !== trim( $chunk ) ) {
					array_push( $nodes, ...$this->html_nodes( self::body( wpautop( $chunk ) ) ) );
				}
				$nodes[] = self::shortcode_node( $text );
				$rest    = $end;
			}
		}
		$chunk = substr( $html, $rest );
		if ( '' !== trim( $chunk ) ) {
			array_push( $nodes, ...$this->html_nodes( self::body( wpautop( $chunk ) ) ) );
		}

		return $nodes;
	}

	/**
	 * A gallery node from a `core/gallery` block: inner image blocks (WordPress 5.9 and later) or
	 * the older list of images; null without images.
	 *
	 * @param array<string, mixed> $block Block.
	 * @param array<string, mixed> $attrs Block attributes.
	 * @param string               $html  Inner HTML (the figure, without inner blocks).
	 * @param array<int, mixed>    $inner Inner blocks.
	 * @return array<string, mixed>|null
	 */
	private function gallery( array $block, array $attrs, string $html, array $inner ): ?array {
		$images = array();
		if ( array() !== $inner ) {
			foreach ( $inner as $item ) {
				if ( ! is_array( $item ) || 'core/image' !== ( $item['blockName'] ?? null ) ) {
					return null; // Something other than images: kept as a block.
				}
				$image = self::gallery_image( self::body( is_string( $item['innerHTML'] ?? null ) ? $item['innerHTML'] : '' ), is_array( $item['attrs'] ?? null ) ? $item['attrs'] : array() );
				if ( null === $image ) {
					return null;
				}
				$images[] = $image;
			}
		} else {
			foreach ( self::all( self::body( $html ), 'img' ) as $img ) {
				$scope = $img->parentNode instanceof DOMElement && 'a' === $img->parentNode->nodeName ? $img->parentNode->parentNode : $img->parentNode;
				$image = self::gallery_image( $scope ?? $img, array(), $img );
				if ( null !== $image ) {
					$images[] = $image;
				}
			}
		}
		if ( array() === $images ) {
			return null;
		}

		$link = is_string( $attrs['linkTo'] ?? null ) ? $attrs['linkTo'] : 'none';
		$link = array(
			'file' => 'media',
			'post' => 'attachment',
		)[ $link ] ?? $link;

		$node = array( 'images' => $images );
		if ( is_int( $attrs['columns'] ?? null ) && $attrs['columns'] > 0 ) {
			$node['columns'] = $attrs['columns'];
		}
		$node['linkTo'] = in_array( $link, array( 'none', 'media', 'attachment' ), true ) ? $link : 'none';
		$caption        = self::direct_caption( self::body( $html ) );
		if ( null !== $caption ) {
			$node['caption'] = $caption;
		}
		foreach ( array( 'align', 'className' ) as $key ) {
			if ( is_string( $attrs[ $key ] ?? null ) && '' !== $attrs[ $key ] ) {
				$node[ $key ] = $attrs[ $key ];
			}
		}
		if ( false === ( $attrs['imageCrop'] ?? null ) ) {
			$node['imageCrop'] = false;
		}
		$node['raw'] = self::raw_of( $block );

		return array(
			'type'  => 'gallery',
			'attrs' => $node,
		);
	}

	/**
	 * One image of a gallery: `{id?, src, alt, caption?, href?}`, or null without a source.
	 *
	 * @param DOMNode              $scope Where the image is (its figure or list item).
	 * @param array<string, mixed> $attrs Image block attributes.
	 * @param DOMElement|null      $img   The img, when already found.
	 * @return array<string, mixed>|null
	 */
	private static function gallery_image( DOMNode $scope, array $attrs, ?DOMElement $img = null ): ?array {
		$img = $img ?? self::first( $scope, array( 'img' ) );
		if ( null === $img || '' === trim( $img->getAttribute( 'src' ) ) ) {
			return null;
		}

		$item = array();
		$id   = is_int( $attrs['id'] ?? null ) && $attrs['id'] > 0 ? $attrs['id'] : null;
		if ( null === $id && '' !== $img->getAttribute( 'data-id' ) ) {
			$id = (int) $img->getAttribute( 'data-id' );
		}
		if ( null === $id && 1 === preg_match( '/\bwp-image-(\d+)\b/', $img->getAttribute( 'class' ), $match ) ) {
			$id = (int) $match[1];
		}
		if ( null !== $id && $id > 0 ) {
			$item['id'] = $id;
		}
		$item['src'] = trim( $img->getAttribute( 'src' ) );
		$item['alt'] = $img->getAttribute( 'alt' );
		$caption     = self::first( $scope, array( 'figcaption' ) );
		if ( null !== $caption && '' !== trim( $caption->textContent ) ) {
			$item['caption'] = trim( $caption->textContent );
		}
		if ( $img->parentNode instanceof DOMElement && 'a' === $img->parentNode->nodeName && '' !== trim( $img->parentNode->getAttribute( 'href' ) ) ) {
			$item['href'] = trim( $img->parentNode->getAttribute( 'href' ) );
		}

		return $item;
	}

	/**
	 * The text of a figure's own caption (a `figcaption` that is a child of the outer figure).
	 *
	 * @param DOMNode $body Parsed inner HTML.
	 */
	private static function direct_caption( DOMNode $body ): ?string {
		$figure = self::first( $body, array( 'figure' ) );
		if ( null === $figure ) {
			return null;
		}
		foreach ( $figure->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'figcaption' === $child->nodeName && '' !== trim( $child->textContent ) ) {
				return trim( $child->textContent );
			}
		}

		return null;
	}

	/**
	 * A pullquote node: its text (paragraphs joined with line breaks) and its citation.
	 *
	 * @param array<string, mixed> $block Block.
	 * @param string               $html  Inner HTML.
	 * @return array<string, mixed>
	 */
	private function pullquote( array $block, string $html ): array {
		$body  = self::body( $html );
		$quote = self::first( $body, array( 'blockquote' ) ) ?? $body;

		$text = array();
		foreach ( $quote->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'p' === $child->nodeName ) {
				$inline = $this->inline_of( $child );
				if ( array() !== $inline ) {
					if ( array() !== $text ) {
						$text[] = array( 'type' => 'hardBreak' );
					}
					array_push( $text, ...$inline );
				}
			}
		}
		$cite     = self::first( $quote, array( 'cite' ) );
		$citation = null === $cite ? array() : $this->inline_of( $cite );

		$parts = array(
			array() === $text ? array( 'type' => 'pullquoteText' ) : array(
				'type'    => 'pullquoteText',
				'content' => $text,
			),
			array() === $citation ? array( 'type' => 'pullquoteCitation' ) : array(
				'type'    => 'pullquoteCitation',
				'content' => $citation,
			),
		);

		return array(
			'type'    => 'pullquote',
			'attrs'   => array( 'raw' => self::raw_of( $block ) ),
			'content' => $parts,
		);
	}

	/**
	 * A video node from a `core/video` block, or null without a source.
	 *
	 * @param array<string, mixed> $block Block.
	 * @param array<string, mixed> $attrs Block attributes.
	 * @param string               $html  Inner HTML.
	 * @return array<string, mixed>|null
	 */
	private function video( array $block, array $attrs, string $html ): ?array {
		$body  = self::body( $html );
		$video = self::first( $body, array( 'video' ) );
		if ( null === $video || '' === trim( $video->getAttribute( 'src' ) ) ) {
			return null;
		}

		$node = array( 'src' => trim( $video->getAttribute( 'src' ) ) );
		if ( is_int( $attrs['id'] ?? null ) && $attrs['id'] > 0 ) {
			$node['id'] = $attrs['id'];
		}
		$caption = self::first( $body, array( 'figcaption' ) );
		if ( null !== $caption && '' !== trim( $caption->textContent ) ) {
			$node['caption'] = trim( $caption->textContent );
		}
		if ( '' !== trim( $video->getAttribute( 'poster' ) ) ) {
			$node['poster'] = trim( $video->getAttribute( 'poster' ) );
		}
		foreach ( array(
			'autoplay'    => 'autoplay',
			'loop'        => 'loop',
			'muted'       => 'muted',
			'playsInline' => 'playsinline',
		) as $key => $attribute ) {
			if ( $video->hasAttribute( $attribute ) ) {
				$node[ $key ] = true;
			}
		}
		if ( ! $video->hasAttribute( 'controls' ) ) {
			$node['controls'] = false;
		}
		if ( '' !== $video->getAttribute( 'preload' ) ) {
			$node['preload'] = $video->getAttribute( 'preload' );
		}
		$node['raw'] = self::raw_of( $block );

		return array(
			'type'  => 'video',
			'attrs' => $node,
		);
	}

	/**
	 * A list block: list-item inner blocks, or (older markup) `<li>` elements.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 * @param string               $html  Inner HTML.
	 * @param array<int, mixed>    $inner Inner blocks.
	 * @return array<string, mixed>
	 */
	private function list_block( array $attrs, string $html, array $inner ): array {
		$body    = self::body( $html );
		$element = self::first( $body, array( 'ul', 'ol' ) );
		$ordered = true === ( $attrs['ordered'] ?? null ) || ( null !== $element && 'ol' === $element->nodeName && ! isset( $attrs['ordered'] ) );
		$start   = is_int( $attrs['start'] ?? null ) ? $attrs['start'] : ( null !== $element && $element->hasAttribute( 'start' ) ? (int) $element->getAttribute( 'start' ) : 1 );

		$items = array();
		if ( array() === $inner && null !== $element ) {
			return $this->html_list( $element );
		}
		foreach ( $inner as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( 'core/list-item' !== ( $item['blockName'] ?? null ) ) {
				array_push( $items, ...array_map( static fn( array $node ): array => self::list_item( array( $node ) ), $this->block( $item ) ) );
				continue;
			}

			$li      = self::first( self::body( is_string( $item['innerHTML'] ?? null ) ? $item['innerHTML'] : '' ), array( 'li' ) );
			$content = null === $li ? array() : $this->html_nodes( $li );
			foreach ( is_array( $item['innerBlocks'] ?? null ) ? $item['innerBlocks'] : array() as $nested ) {
				if ( is_array( $nested ) ) {
					array_push( $content, ...$this->block( $nested ) );
				}
			}
			$items[] = self::list_item( $content );
		}

		return self::list_node( $ordered, $start, $items );
	}

	/**
	 * A quote block: inner blocks, or (older markup) the blockquote's children; a citation becomes a paragraph.
	 *
	 * @param string            $html  Inner HTML.
	 * @param array<int, mixed> $inner Inner blocks.
	 * @return array<string, mixed>
	 */
	private function quote( string $html, array $inner ): array {
		$body  = self::body( $html );
		$quote = self::first( $body, array( 'blockquote' ) );

		if ( array() !== $inner ) {
			$content = $this->blocks( $inner );
			$cite    = null === $quote ? null : self::first( $quote, array( 'cite' ) );
			if ( null !== $cite ) {
				$inline = $this->inline_of( $cite );
				if ( array() !== $inline ) {
					$content[] = self::paragraph( $inline );
				}
			}
		} else {
			$content = $this->html_nodes( $quote ?? $body );
		}

		return array(
			'type'    => 'blockquote',
			'content' => array() === $content ? array( array( 'type' => 'paragraph' ) ) : $content,
		);
	}

	/**
	 * An image node from a figure or img, or null without a source.
	 *
	 * @param DOMNode              $scope Where the image is.
	 * @param array<string, mixed> $attrs Block attributes (`id`, `width`, `height`).
	 * @return array<string, mixed>|null
	 */
	private function image( DOMNode $scope, array $attrs ): ?array {
		$img = 'img' === $scope->nodeName && $scope instanceof DOMElement ? $scope : self::first( $scope, array( 'img' ) );
		if ( null === $img || '' === trim( $img->getAttribute( 'src' ) ) ) {
			return null;
		}

		$id = is_int( $attrs['id'] ?? null ) && $attrs['id'] > 0 ? $attrs['id'] : null;
		if ( null === $id && 1 === preg_match( '/\bwp-image-(\d+)\b/', $img->getAttribute( 'class' ), $match ) ) {
			$id = (int) $match[1];
		}

		$node = array(
			'src' => trim( $img->getAttribute( 'src' ) ),
			'alt' => $img->getAttribute( 'alt' ),
		);
		if ( '' !== $img->getAttribute( 'title' ) ) {
			$node['title'] = $img->getAttribute( 'title' );
		}
		if ( null !== $id ) {
			$node['id'] = $id;
		}
		$caption = self::first( $scope, array( 'figcaption' ) );
		if ( null !== $caption && '' !== trim( $caption->textContent ) ) {
			$node['caption'] = trim( $caption->textContent );
		}
		foreach ( array( 'width', 'height' ) as $key ) {
			if ( is_int( $attrs[ $key ] ?? null ) && $attrs[ $key ] > 0 ) {
				$node[ $key ] = $attrs[ $key ];
			}
		}
		if ( $img->parentNode instanceof DOMElement && 'a' === $img->parentNode->nodeName ) {
			$this->warn( 'image', __( 'The link on an image was left out: the editor doesn\'t link images yet.', 'editorialorbit' ) );
		}

		return array(
			'type'  => 'image',
			'attrs' => $node,
		);
	}

	/**
	 * An embed node, or null without a URL.
	 *
	 * @param array<string, mixed> $attrs Block attributes (`url`, `type`, `providerNameSlug`).
	 * @param DOMNode              $scope The figure.
	 * @return array<string, mixed>|null
	 */
	private function embed( array $attrs, DOMNode $scope ): ?array {
		$url = is_string( $attrs['url'] ?? null ) ? trim( $attrs['url'] ) : '';
		if ( '' === $url ) {
			$wrapper = self::first( $scope, array( 'div' ) );
			$url     = null === $wrapper ? '' : trim( $wrapper->textContent );
		}
		if ( '' === $url ) {
			return null;
		}

		$node = array( 'url' => $url );
		if ( is_string( $attrs['providerNameSlug'] ?? null ) && '' !== $attrs['providerNameSlug'] ) {
			$node['provider'] = $attrs['providerNameSlug'];
		}
		if ( is_string( $attrs['type'] ?? null ) && '' !== $attrs['type'] ) {
			$node['type'] = $attrs['type'];
		}
		$caption = self::first( $scope, array( 'figcaption' ) );
		if ( null !== $caption && '' !== trim( $caption->textContent ) ) {
			$node['caption'] = trim( $caption->textContent );
		}

		return array(
			'type'  => 'embed',
			'attrs' => $node,
		);
	}

	/**
	 * An embed node for a YouTube or Vimeo player URL, or null for any other frame.
	 *
	 * @param string $src The iframe's `src`.
	 * @return array<string, mixed>|null
	 */
	private static function player_embed( string $src ): ?array {
		$src = trim( $src );
		if ( 1 === preg_match( '#^(?:https?:)?//(?:www\.)?(?:youtube(?:-nocookie)?\.com/embed/|youtu\.be/)([A-Za-z0-9_-]{6,})#', $src, $found ) ) {
			return array(
				'type'  => 'embed',
				'attrs' => array(
					'url'      => 'https://www.youtube.com/watch?v=' . $found[1],
					'provider' => 'youtube',
					'type'     => 'video',
				),
			);
		}
		if ( 1 === preg_match( '#^(?:https?:)?//player\.vimeo\.com/video/(\d+)#', $src, $found ) ) {
			return array(
				'type'  => 'embed',
				'attrs' => array(
					'url'      => 'https://vimeo.com/' . $found[1],
					'provider' => 'vimeo',
					'type'     => 'video',
				),
			);
		}

		return null;
	}

	/**
	 * A table node.
	 *
	 * @param DOMElement $table `table`.
	 * @return array<string, mixed>
	 */
	private function table( DOMElement $table ): array {
		$rows = array();
		foreach ( self::rows( $table ) as $tr ) {
			$cells = array();
			foreach ( $tr->childNodes as $cell ) {
				if ( ! $cell instanceof DOMElement || ! in_array( $cell->nodeName, array( 'td', 'th' ), true ) ) {
					continue;
				}
				$node = array( 'type' => 'th' === $cell->nodeName ? 'tableHeader' : 'tableCell' );
				foreach ( array( 'colspan', 'rowspan' ) as $name ) {
					$span = (int) $cell->getAttribute( $name );
					if ( $span > 1 ) {
						$node['attrs'][ $name ] = $span;
					}
				}
				$content         = $this->html_nodes( $cell );
				$node['content'] = array() === $content ? array( array( 'type' => 'paragraph' ) ) : $content;
				$cells[]         = $node;
			}
			if ( array() !== $cells ) {
				$rows[] = array(
					'type'    => 'tableRow',
					'content' => $cells,
				);
			}
		}

		$figure = $table->parentNode;
		if ( $figure instanceof DOMElement && null !== self::first( $figure, array( 'figcaption' ) ) ) {
			$this->warn( 'table', __( 'The table caption was left out: the editor doesn\'t have table captions yet.', 'editorialorbit' ) );
		}

		return array(
			'type'    => 'table',
			'content' => $rows,
		);
	}

	/**
	 * The rows of a table, head then body then foot.
	 *
	 * @param DOMElement $table `table`.
	 * @return list<DOMElement>
	 */
	private static function rows( DOMElement $table ): array {
		$rows = array();
		foreach ( $table->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			if ( 'tr' === $child->nodeName ) {
				$rows[] = $child;
			} elseif ( in_array( $child->nodeName, array( 'thead', 'tbody', 'tfoot' ), true ) ) {
				foreach ( $child->childNodes as $tr ) {
					if ( $tr instanceof DOMElement && 'tr' === $tr->nodeName ) {
						$rows[] = $tr;
					}
				}
			}
		}

		return $rows;
	}

	/**
	 * A block with no editor node of its own (theme, plugin or other core blocks, dynamic or
	 * static): a `wpBlock` node that keeps the block's markup as it is (EO-WF-048, R897).
	 *
	 * @param array<string, mixed> $block Block.
	 * @param string               $name  Block name.
	 * @return list<array<string, mixed>>
	 */
	private function unknown( array $block, string $name ): array {
		return array(
			array(
				'type'  => 'wpBlock',
				'attrs' => array(
					'name' => $name,
					'raw'  => self::raw_of( $block ),
				),
			),
		);
	}

	// HTML.

	/**
	 * Block nodes from the children of an element: runs of inline content become paragraphs.
	 *
	 * @param DOMNode $container Element.
	 * @return list<array<string, mixed>>
	 */
	private function html_nodes( DOMNode $container ): array {
		$nodes = array();
		$run   = array();
		$flush = static function () use ( &$nodes, &$run ): void {
			$inline = self::tidy( $run );
			if ( array() !== $inline ) {
				$nodes[] = self::paragraph( $inline );
			}
			$run = array();
		};

		foreach ( $container->childNodes as $child ) {
			if ( $child instanceof DOMText ) {
				array_push( $run, ...$this->inline( $child, array() ) );
				continue;
			}
			if ( ! $child instanceof DOMElement ) {
				continue; // Comments.
			}

			$tag = $child->nodeName;
			if ( 'br' === $tag || 'a' === $tag || isset( self::INLINE_MARKS[ $tag ] ) || in_array( $tag, self::INLINE_PLAIN, true ) ) {
				array_push( $run, ...$this->inline( $child, array() ) );
				continue;
			}
			if ( 'img' === $tag ) {
				$flush();
				$image = $this->image( $child, array() );
				if ( null !== $image ) {
					$nodes[] = $image;
				}
				continue;
			}

			$flush();
			array_push( $nodes, ...$this->html_block_element( $child ) );
		}
		$flush();

		return $nodes;
	}

	/**
	 * One block-level element of classic HTML.
	 *
	 * @param DOMElement $element Element.
	 * @return list<array<string, mixed>>
	 */
	private function html_block_element( DOMElement $element ): array {
		$tag = $element->nodeName;

		// A YouTube or Vimeo player (alone, or alone in a p, div or figure) is an embed (EO-IMP-011).
		$frame = 'iframe' === $tag ? $element : ( in_array( $tag, array( 'p', 'div', 'figure' ), true ) && '' === trim( $element->textContent ) ? self::first( $element, array( 'iframe' ) ) : null );
		if ( $frame instanceof DOMElement ) {
			$embed = self::player_embed( $frame->getAttribute( 'src' ) );
			if ( null !== $embed ) {
				return array( $embed );
			}
		}

		switch ( $tag ) {
			case 'p':
				$images = $this->only_images( $element );
				if ( array() !== $images ) {
					return $images;
				}
				if ( null !== self::first( $element, self::INLINE_MEDIA ) ) {
					break; // Kept as HTML below.
				}
				$inline = $this->inline_of( $element );
				return array() === $inline ? array() : array( self::paragraph( $inline ) );

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				if ( null !== self::first( $element, self::INLINE_MEDIA ) ) {
					break; // Kept as HTML below.
				}
				return array( self::heading( (int) substr( $tag, 1 ), $this->inline_of( $element ) ) );

			case 'ul':
			case 'ol':
				return array( $this->html_list( $element ) );

			case 'blockquote':
				$content = $this->html_nodes( $element );
				return array(
					array(
						'type'    => 'blockquote',
						'content' => array() === $content ? array( array( 'type' => 'paragraph' ) ) : $content,
					),
				);

			case 'pre':
				return array( self::code_block( $element->textContent ) );

			case 'hr':
				return array( array( 'type' => 'horizontalRule' ) );

			case 'table':
				return array( $this->table( $element ) );

			case 'figure':
				if ( null !== self::first( $element, array( 'img' ) ) ) {
					$image = $this->image( $element, array() );
					if ( null !== $image ) {
						return array( $image );
					}
				}
				$table = self::first( $element, array( 'table' ) );
				if ( null !== $table ) {
					return array( $this->table( $table ) );
				}
				break;
		}

		$this->warn(
			$tag,
			/* translators: %s: HTML element name, e.g. div. */
			sprintf( __( 'The editor has no block for <%s>, so it was kept as HTML.', 'editorialorbit' ), $tag )
		);

		return array( self::html_block( trim( (string) $element->ownerDocument?->saveHTML( $element ) ) ) );
	}

	/**
	 * Image nodes when a paragraph holds only images (optionally linked), as wpautop leaves a
	 * classic image; else none.
	 *
	 * @param DOMElement $paragraph `p`.
	 * @return list<array<string, mixed>>
	 */
	private function only_images( DOMElement $paragraph ): array {
		if ( '' !== trim( $paragraph->textContent ) ) {
			return array();
		}

		$images = array();
		foreach ( $paragraph->childNodes as $child ) {
			if ( $child instanceof DOMText ) {
				continue;
			}
			$img = $child instanceof DOMElement && 'a' === $child->nodeName ? self::first( $child, array( 'img' ) ) : $child;
			if ( ! $img instanceof DOMElement || 'img' !== $img->nodeName ) {
				return array();
			}
			$image = $this->image( $img, array() );
			if ( null !== $image ) {
				$images[] = $image;
			}
		}

		return $images;
	}

	/**
	 * A list from `ul`/`ol` and its `li` children.
	 *
	 * @param DOMElement $element `ul` or `ol`.
	 * @return array<string, mixed>
	 */
	private function html_list( DOMElement $element ): array {
		$items = array();
		foreach ( $element->childNodes as $li ) {
			if ( $li instanceof DOMElement && 'li' === $li->nodeName ) {
				$items[] = self::list_item( $this->html_nodes( $li ) );
			}
		}

		return self::list_node( 'ol' === $element->nodeName, $element->hasAttribute( 'start' ) ? (int) $element->getAttribute( 'start' ) : 1, $items );
	}

	/**
	 * The inline content of an element, tidied.
	 *
	 * @param DOMNode $element Element.
	 * @return list<array<string, mixed>>
	 */
	private function inline_of( DOMNode $element ): array {
		$nodes = array();
		foreach ( $element->childNodes as $child ) {
			array_push( $nodes, ...$this->inline( $child, array() ) );
		}

		return self::tidy( $nodes );
	}

	/**
	 * Inline nodes (text with marks, hard breaks) from a DOM node.
	 *
	 * @param DOMNode                             $node  Node.
	 * @param array<string, array<string, mixed>> $marks Marks in effect, by type.
	 * @return list<array<string, mixed>>
	 */
	private function inline( DOMNode $node, array $marks ): array {
		if ( $node instanceof DOMText ) {
			$text = (string) preg_replace( '/ *[\r\n\t]+[ \r\n\t]*/', ' ', $node->data );
			if ( '' === $text ) {
				return array();
			}
			if ( array() === $marks && null !== $this->shortcodes && str_contains( $text, '[' ) ) {
				return $this->text_with_shortcodes( $text );
			}
			$out = array(
				'type' => 'text',
				'text' => $text,
			);
			if ( array() !== $marks ) {
				$out['marks'] = self::ordered_marks( $marks );
			}
			return array( $out );
		}
		if ( ! $node instanceof DOMElement ) {
			return array();
		}

		$tag = $node->nodeName;
		if ( 'br' === $tag ) {
			return array( array( 'type' => 'hardBreak' ) );
		}
		if ( in_array( $tag, self::INLINE_DROPPED, true ) ) {
			$this->warn(
				$tag,
				/* translators: %s: HTML element name, e.g. img. */
				sprintf( __( 'A <%s> inside text was left out.', 'editorialorbit' ), $tag )
			);
			return array();
		}

		if ( isset( self::INLINE_MARKS[ $tag ] ) ) {
			$marks[ self::INLINE_MARKS[ $tag ] ] = array( 'type' => self::INLINE_MARKS[ $tag ] );
		} elseif ( 'span' === $tag && 1 === preg_match( '/text-decoration\s*:\s*underline/i', $node->getAttribute( 'style' ) ) ) {
			$marks['underline'] = array( 'type' => 'underline' );
		} elseif ( 'a' === $tag && '' !== trim( $node->getAttribute( 'href' ) ) ) {
			$attrs = array( 'href' => trim( $node->getAttribute( 'href' ) ) );
			if ( '_blank' === $node->getAttribute( 'target' ) ) {
				$attrs['target'] = '_blank';
			}
			$marks['link'] = array(
				'type'  => 'link',
				'attrs' => $attrs,
			);
		}

		$out = array();
		foreach ( $node->childNodes as $child ) {
			array_push( $out, ...$this->inline( $child, $marks ) );
		}

		return $out;
	}

	/**
	 * Plain text with each registered shortcode in it as a `shortcodeInline` node (escaped
	 * shortcodes, `[[like this]]`, stay text).
	 *
	 * @param string $text Text without marks.
	 * @return list<array<string, mixed>>
	 */
	private function text_with_shortcodes( string $text ): array {
		$out  = array();
		$rest = 0;
		if ( null !== $this->shortcodes && false !== preg_match_all( $this->shortcodes, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $match ) {
				if ( '[' === $match[1][0] && ']' === $match[6][0] ) {
					continue;
				}
				$start = (int) $match[0][1];
				if ( $start > $rest ) {
					$out[] = array(
						'type' => 'text',
						'text' => substr( $text, $rest, $start - $rest ),
					);
				}
				$out[] = array(
					'type'  => 'shortcodeInline',
					'attrs' => array( 'text' => (string) $match[0][0] ),
				);
				$rest  = $start + strlen( (string) $match[0][0] );
			}
		}
		if ( $rest < strlen( $text ) ) {
			$out[] = array(
				'type' => 'text',
				'text' => substr( $text, $rest ),
			);
		}

		return $out;
	}

	/**
	 * Merge neighbouring text with the same marks; trim spaces at the ends and after line breaks.
	 *
	 * @param list<array<string, mixed>> $nodes Inline nodes.
	 * @return list<array<string, mixed>>
	 */
	private static function tidy( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			$last = count( $out ) - 1;
			if ( 'text' === $node['type'] && $last >= 0 && 'text' === $out[ $last ]['type'] && ( $out[ $last ]['marks'] ?? null ) === ( $node['marks'] ?? null ) ) {
				$out[ $last ]['text'] .= $node['text'];
				continue;
			}
			if ( 'text' === $node['type'] && ( $last < 0 || 'hardBreak' === $out[ $last ]['type'] ) ) {
				$node['text'] = ltrim( (string) $node['text'], ' ' );
				if ( '' === $node['text'] ) {
					continue;
				}
			}
			if ( 'hardBreak' === $node['type'] && $last >= 0 && 'text' === $out[ $last ]['type'] ) {
				$out[ $last ]['text'] = rtrim( (string) $out[ $last ]['text'], ' ' );
				if ( '' === $out[ $last ]['text'] ) {
					array_pop( $out );
				}
			}
			$out[] = $node;
		}

		$last = count( $out ) - 1;
		if ( $last >= 0 && 'text' === $out[ $last ]['type'] ) {
			$out[ $last ]['text'] = rtrim( (string) $out[ $last ]['text'], ' ' );
			if ( '' === $out[ $last ]['text'] ) {
				array_pop( $out );
			}
		}
		$end = count( $out ) - 1;
		while ( $end >= 0 && 'hardBreak' === $out[ $end ]['type'] ) {
			array_pop( $out ); // wpautop leaves trailing breaks.
			--$end;
		}

		return array_values( $out );
	}

	/**
	 * Marks in MARK_ORDER.
	 *
	 * @param array<string, array<string, mixed>> $marks Marks by type.
	 * @return list<array<string, mixed>>
	 */
	private static function ordered_marks( array $marks ): array {
		$out = array();
		foreach ( self::MARK_ORDER as $type ) {
			if ( isset( $marks[ $type ] ) ) {
				$out[] = $marks[ $type ];
			}
		}

		return $out;
	}

	// Nodes.

	/**
	 * A paragraph.
	 *
	 * @param list<array<string, mixed>> $inline    Inline nodes.
	 * @param string|null                $wp_attrs  The block's `wpAttrs`, if any.
	 * @return array<string, mixed>
	 */
	private static function paragraph( array $inline, ?string $wp_attrs = null ): array {
		$node = array( 'type' => 'paragraph' );
		if ( null !== $wp_attrs ) {
			$node['attrs'] = array( 'wpAttrs' => $wp_attrs );
		}
		if ( array() !== $inline ) {
			$node['content'] = $inline;
		}

		return $node;
	}

	/**
	 * A heading.
	 *
	 * @param int                        $level    1–6.
	 * @param list<array<string, mixed>> $inline   Inline nodes.
	 * @param string|null                $wp_attrs The block's `wpAttrs`, if any.
	 * @return array<string, mixed>
	 */
	private static function heading( int $level, array $inline, ?string $wp_attrs = null ): array {
		$node = array(
			'type'  => 'heading',
			'attrs' => array( 'level' => $level ),
		);
		if ( null !== $wp_attrs ) {
			$node['attrs']['wpAttrs'] = $wp_attrs;
		}
		if ( array() !== $inline ) {
			$node['content'] = $inline;
		}

		return $node;
	}

	/**
	 * The `wpAttrs` of a paragraph or heading block (R947): `{"block", "attrs", "html"}`, the
	 * block's comment attributes as parsed (a heading's `level` included, ContentSync sets it from
	 * the node) and its element's attributes in source order as ` name="value"`; null for a
	 * plain block (no comment attributes but `level`, no element attributes but a heading's
	 * `class="wp-block-heading"`), without an element, or over WP_ATTRS_MAX bytes.
	 *
	 * @param string               $name    `core/paragraph` or `core/heading`.
	 * @param array<string, mixed> $attrs   Block comment attributes.
	 * @param DOMElement|null      $element The block's `p` or `h1`–`h6`.
	 */
	private static function wp_attrs( string $name, array $attrs, ?DOMElement $element ): ?string {
		if ( null === $element ) {
			return null;
		}

		$html = '';
		foreach ( $element->attributes as $attribute ) {
			if ( ! $attribute instanceof DOMAttr ) {
				continue;
			}
			$attribute_name = strtolower( $attribute->name );
			if ( 1 === preg_match( '/\A[a-z][a-z0-9_.:-]*\z/', $attribute_name ) ) {
				$html .= ' ' . $attribute_name . '="' . strtr(
					$attribute->value,
					array(
						'&' => '&amp;',
						'"' => '&quot;',
						'<' => '&lt;',
						'>' => '&gt;',
					)
				) . '"';
			}
		}

		$others = $attrs;
		unset( $others['level'] );
		if ( array() === $others && ( '' === $html || ( 'core/heading' === $name && ' class="wp-block-heading"' === $html ) ) ) {
			return null;
		}

		$json = wp_json_encode(
			array(
				'block' => $name,
				'attrs' => (object) $attrs,
				'html'  => $html,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return is_string( $json ) && strlen( $json ) <= self::WP_ATTRS_MAX ? $json : null;
	}

	/**
	 * A list.
	 *
	 * @param bool                       $ordered Ordered.
	 * @param int                        $start   First number.
	 * @param list<array<string, mixed>> $items   List items.
	 * @return array<string, mixed>
	 */
	private static function list_node( bool $ordered, int $start, array $items ): array {
		$node = array( 'type' => $ordered ? 'orderedList' : 'bulletList' );
		if ( $ordered ) {
			$node['attrs'] = array( 'start' => $start );
		}
		$node['content'] = array() === $items ? array( self::list_item( array() ) ) : $items;

		return $node;
	}

	/**
	 * A list item; it always starts with a paragraph (as in the editor).
	 *
	 * @param list<array<string, mixed>> $content Block nodes.
	 * @return array<string, mixed>
	 */
	private static function list_item( array $content ): array {
		if ( array() === $content || 'paragraph' !== ( $content[0]['type'] ?? null ) ) {
			array_unshift( $content, array( 'type' => 'paragraph' ) );
		}

		return array(
			'type'    => 'listItem',
			'content' => $content,
		);
	}

	/**
	 * A code block.
	 *
	 * @param string $text Code.
	 * @return array<string, mixed>
	 */
	private static function code_block( string $text ): array {
		return '' === $text ? array( 'type' => 'codeBlock' ) : array(
			'type'    => 'codeBlock',
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
	}

	/**
	 * A `shortcode` node.
	 *
	 * @param string $text The shortcode as written.
	 * @return array<string, mixed>
	 */
	private static function shortcode_node( string $text ): array {
		return array(
			'type'  => 'shortcode',
			'attrs' => array( 'text' => $text ),
		);
	}

	/**
	 * An HTML node.
	 *
	 * @param string $html HTML.
	 * @return array<string, mixed>
	 */
	private static function html_block( string $html ): array {
		return array(
			'type'  => 'htmlBlock',
			'attrs' => array( 'html' => $html ),
		);
	}

	// Helpers.

	/**
	 * Record a warning.
	 *
	 * @param string $node    Block or element.
	 * @param string $message What happened.
	 */
	private function warn( string $node, string $message ): void {
		$this->warnings[] = array(
			'node'    => $node,
			'message' => $message,
		);
	}

	/**
	 * The `body` of an HTML fragment, parsed as UTF-8.
	 *
	 * @param string $html Fragment.
	 */
	private static function body( string $html ): DOMNode {
		$dom      = new DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $dom->getElementsByTagName( 'body' )->item( 0 ) ?? $dom;
	}

	/**
	 * Every descendant element with a tag name, in document order.
	 *
	 * @param DOMNode $scope Where to look.
	 * @param string  $tag   Tag name.
	 * @return list<DOMElement>
	 */
	private static function all( DOMNode $scope, string $tag ): array {
		$found = array();
		foreach ( $scope->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			if ( $tag === $child->nodeName ) {
				$found[] = $child;
			}
			array_push( $found, ...self::all( $child, $tag ) );
		}

		return $found;
	}

	/**
	 * The first descendant element with one of the tag names (depth first), or null.
	 *
	 * @param DOMNode  $scope Where to look.
	 * @param string[] $tags  Tag names.
	 */
	private static function first( DOMNode $scope, array $tags ): ?DOMElement {
		foreach ( $scope->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			if ( in_array( $child->nodeName, $tags, true ) ) {
				return $child;
			}
			$found = self::first( $child, $tags );
			if ( null !== $found ) {
				return $found;
			}
		}

		return null;
	}
}
