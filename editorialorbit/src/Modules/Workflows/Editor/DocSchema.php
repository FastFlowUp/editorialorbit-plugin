<?php
/**
 * The editor's document schema: which ProseMirror nodes and marks a stored doc may hold.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Security\Kses;
use EditorialOrbit\Support\Json;
use JsonException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Mirrors the Tiptap extensions of the EditorialOrbit editor (R35, EO-WF-024). The server
 * validates every saved doc against it (`PUT /tasks/{id}/content`, `400 eorb_invalid_doc`), so
 * a client can't store nodes the block sync doesn't know about. Extend it with the filter
 * `eorb_editor_schema` (an extension that adds a node also adds its conversion with
 * `eorb_content_node_to_block`).
 *
 * Each node has a `group` (`block`, `inline` or its own name), the group its children must
 * belong to (`content`, null = no children) and its attributes with their allowed types. Marks
 * only sit on text nodes. Custom names: `embed` and `htmlBlock` nodes; `eoComment` (comment
 * anchors, EO-WF-025), `eoInsertion` / `eoDeletion` (suggestions, EO-WF-026) and `eoAi`
 * (AI provenance, EO-AI-015) marks, all stripped on sync. M9-T02 (EO-WF-047, EO-WF-048, R895)
 * adds `shortcode` (a `core/shortcode` block) and `shortcodeInline` (a shortcode inside text),
 * `gallery`, `pullquote` (with `pullquoteText` and `pullquoteCitation`), `video` and `wpBlock`
 * (any other block, kept as its own markup). `raw` attributes hold a block's markup as it came,
 * written back unchanged while the node is unchanged (`long_string`: up to MAX_BYTES).
 *
 * @phpstan-type AttrSpec array<string, list<string>>
 * @phpstan-type NodeSpec array{group: string, content: string|null, attrs: AttrSpec}
 * @phpstan-type MarkSpec array{attrs: AttrSpec}
 * @phpstan-type Schema array{nodes: array<string, NodeSpec>, marks: array<string, MarkSpec>}
 */
class DocSchema {

	/**
	 * Largest doc accepted, in bytes of JSON (EO-WF-024: ≤ 2 MB).
	 */
	public const MAX_BYTES = 2097152;

	/**
	 * Deepest nesting accepted (lists in lists in tables…).
	 */
	public const MAX_DEPTH = 40;

	/**
	 * The schema version stored with each doc (`eorb_contents.schema_version`).
	 */
	public const VERSION = 1;

	/**
	 * Attribute types: JSON types an attribute value may have.
	 */
	private const STRING   = array( 'string', 'null' );
	private const INTEGER  = array( 'integer', 'null' );
	private const INT_LIST = array( 'int_list', 'null' );
	private const BOOLEAN  = array( 'boolean', 'null' );
	private const LONG     = array( 'long_string', 'null' );
	private const OBJ_LIST = array( 'object_list', 'null' );

	/**
	 * Most items in an `object_list` attribute (a gallery's images), and keys per item.
	 */
	private const MAX_ITEMS     = 500;
	private const MAX_ITEM_KEYS = 20;

	/**
	 * The schema after `eorb_editor_schema`, built once.
	 *
	 * @var array|null
	 * @phpstan-var Schema|null
	 */
	private ?array $schema = null;

	/**
	 * The built-in nodes and marks.
	 *
	 * @phpstan-return Schema
	 */
	public static function defaults(): array {
		$cell = array(
			'group'   => 'tableCell',
			'content' => 'block',
			'attrs'   => array(
				'colspan'  => self::INTEGER,
				'rowspan'  => self::INTEGER,
				'colwidth' => self::INT_LIST,
			),
		);

		return array(
			'nodes' => array(
				'doc'               => array(
					'group'   => 'doc',
					'content' => 'block',
					'attrs'   => array(),
				),
				// `wpAttrs` (R947): a styled block's attributes, written back by ContentSync.
				'paragraph'         => array(
					'group'   => 'block',
					'content' => 'inline',
					'attrs'   => array( 'wpAttrs' => self::STRING ),
				),
				'heading'           => array(
					'group'   => 'block',
					'content' => 'inline',
					'attrs'   => array(
						'level'   => self::INTEGER,
						'wpAttrs' => self::STRING,
					),
				),
				'bulletList'        => array(
					'group'   => 'block',
					'content' => 'listItem',
					'attrs'   => array(),
				),
				'orderedList'       => array(
					'group'   => 'block',
					'content' => 'listItem',
					'attrs'   => array(
						'start' => self::INTEGER,
						'type'  => self::STRING,
					),
				),
				'listItem'          => array(
					'group'   => 'listItem',
					'content' => 'block',
					'attrs'   => array(),
				),
				'blockquote'        => array(
					'group'   => 'block',
					'content' => 'block',
					'attrs'   => array(),
				),
				'codeBlock'         => array(
					'group'   => 'block',
					'content' => 'text',
					'attrs'   => array( 'language' => self::STRING ),
				),
				'horizontalRule'    => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array(),
				),
				'image'             => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array(
						'src'     => self::STRING,
						'alt'     => self::STRING,
						'title'   => self::STRING,
						'id'      => self::INTEGER,
						'caption' => self::STRING,
						'width'   => self::INTEGER,
						'height'  => self::INTEGER,
					),
				),
				'table'             => array(
					'group'   => 'block',
					'content' => 'tableRow',
					'attrs'   => array(),
				),
				'tableRow'          => array(
					'group'   => 'tableRow',
					'content' => 'tableCell',
					'attrs'   => array(),
				),
				'tableCell'         => $cell,
				'tableHeader'       => $cell,
				'embed'             => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array(
						'url'      => self::STRING,
						'provider' => self::STRING,
						'type'     => self::STRING,
						'caption'  => self::STRING,
					),
				),
				'htmlBlock'         => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array( 'html' => self::STRING ),
				),
				'shortcode'         => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array( 'text' => self::STRING ),
				),
				'shortcodeInline'   => array(
					'group'   => 'inline',
					'content' => null,
					'attrs'   => array( 'text' => self::STRING ),
				),
				'gallery'           => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array(
						'images'    => self::OBJ_LIST,
						'columns'   => self::INTEGER,
						'linkTo'    => self::STRING,
						'caption'   => self::STRING,
						'align'     => self::STRING,
						'className' => self::STRING,
						'imageCrop' => self::BOOLEAN,
						'raw'       => self::LONG,
					),
				),
				'pullquote'         => array(
					'group'   => 'block',
					'content' => 'pullquotePart',
					'attrs'   => array( 'raw' => self::LONG ),
				),
				'pullquoteText'     => array(
					'group'   => 'pullquotePart',
					'content' => 'inline',
					'attrs'   => array(),
				),
				'pullquoteCitation' => array(
					'group'   => 'pullquotePart',
					'content' => 'inline',
					'attrs'   => array(),
				),
				'video'             => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array(
						'src'         => self::STRING,
						'id'          => self::INTEGER,
						'caption'     => self::STRING,
						'poster'      => self::STRING,
						'autoplay'    => self::BOOLEAN,
						'loop'        => self::BOOLEAN,
						'muted'       => self::BOOLEAN,
						'controls'    => self::BOOLEAN,
						'playsInline' => self::BOOLEAN,
						'preload'     => self::STRING,
						'raw'         => self::LONG,
					),
				),
				'wpBlock'           => array(
					'group'   => 'block',
					'content' => null,
					'attrs'   => array(
						'name' => self::STRING,
						'raw'  => self::LONG,
					),
				),
				'text'              => array(
					'group'   => 'inline',
					'content' => null,
					'attrs'   => array(),
				),
				'hardBreak'         => array(
					'group'   => 'inline',
					'content' => null,
					'attrs'   => array(),
				),
			),
			'marks' => array(
				'bold'        => array( 'attrs' => array() ),
				'italic'      => array( 'attrs' => array() ),
				'strike'      => array( 'attrs' => array() ),
				'underline'   => array( 'attrs' => array() ),
				'code'        => array( 'attrs' => array() ),
				'subscript'   => array( 'attrs' => array() ),
				'superscript' => array( 'attrs' => array() ),
				'link'        => array(
					'attrs' => array(
						'href'   => self::STRING,
						'target' => self::STRING,
						'rel'    => self::STRING,
						'class'  => self::STRING,
					),
				),
				'eoComment'   => array( 'attrs' => array( 'mark_id' => self::STRING ) ),
				'eoInsertion' => array(
					'attrs' => array(
						'mark_id' => self::STRING,
						'user_id' => self::INTEGER,
						'at'      => self::STRING,
					),
				),
				'eoDeletion'  => array(
					'attrs' => array(
						'mark_id' => self::STRING,
						'user_id' => self::INTEGER,
						'at'      => self::STRING,
					),
				),
				'eoAi'        => array( 'attrs' => array( 'pid' => self::STRING ) ),
			),
		);
	}

	/**
	 * The schema in use (`eorb_editor_schema` applied once).
	 *
	 * @phpstan-return Schema
	 */
	public function schema(): array {
		if ( null === $this->schema ) {
			$defaults = self::defaults();

			/**
			 * Filters the nodes and marks a saved editor doc may contain (EO-WF-024).
			 *
			 * @param array $nodes_and_marks `{nodes: {type: {group, content, attrs}}, marks: {type: {attrs}}}`;
			 *                               attribute types are lists of `string`, `integer`, `number`,
			 *                               `boolean`, `int_list`, `long_string`, `object_list` and `null`.
			 */
			$filtered = apply_filters( 'eorb_editor_schema', $defaults );

			$this->schema = self::valid_schema( $filtered ) ? $filtered : $defaults;
		}

		return $this->schema;
	}

	/**
	 * Forget the filtered schema (tests, filters added late).
	 */
	public function flush(): void {
		$this->schema = null;
	}

	/**
	 * An empty doc (one empty paragraph, as Tiptap starts).
	 *
	 * @return array<string, mixed>
	 */
	public static function empty_doc(): array {
		return array(
			'type'    => 'doc',
			'content' => array( array( 'type' => 'paragraph' ) ),
		);
	}

	/**
	 * Whether a post's HTML is over the editor's limit before converting it. Converting it
	 * would only end in fail_too_large() (the HTML block fallback is at least as large) after
	 * using about 50 MB of memory per MB of HTML, so callers don't try.
	 *
	 * @param string $html Post content.
	 */
	public static function html_too_large( string $html ): bool {
		return strlen( $html ) > self::MAX_BYTES;
	}

	/**
	 * Validate a doc from a request and return it normalised (empty `attrs`, `marks` and
	 * `content` dropped), ready to store.
	 *
	 * @param mixed $doc The doc: a decoded array or a JSON string.
	 * @return array<string, mixed>
	 * @throws RestError `400 eorb_invalid_doc` with `data.reason` `too_large` (over 2 MB), `not_json`, or `schema` (and `data.path`).
	 */
	public function validate( $doc ): array {
		if ( is_string( $doc ) ) {
			if ( strlen( $doc ) > self::MAX_BYTES ) {
				self::fail_too_large();
			}
			try {
				$doc = Json::decode( $doc );
			} catch ( JsonException $error ) {
				throw new RestError( 'eorb_invalid_doc', __( 'The content couldn\'t be read. Reload and try again.', 'editorialorbit' ), 400, array( 'reason' => 'not_json' ) );
			}
		}

		if ( ! is_array( $doc ) ) {
			self::fail_schema( 'doc', __( 'The content must be an editor document.', 'editorialorbit' ) );
		}

		try {
			$size = strlen( Json::encode( $doc ) );
		} catch ( JsonException $error ) {
			throw new RestError( 'eorb_invalid_doc', __( 'The content couldn\'t be read. Reload and try again.', 'editorialorbit' ), 400, array( 'reason' => 'not_json' ) );
		}
		if ( $size > self::MAX_BYTES ) {
			self::fail_too_large();
		}

		if ( 'doc' !== ( $doc['type'] ?? null ) ) {
			self::fail_schema( 'doc', __( 'The content must start with a document node.', 'editorialorbit' ) );
		}

		return $this->node( $doc, 'doc', 0 );
	}

	/**
	 * Attributes written into the post as markup, not escaped by ContentSync: an HTML block's
	 * `html`, a shortcode block's `text` and every `raw` block markup.
	 *
	 * @var array<string, list<string>>
	 */
	private const MARKUP_ATTRS = array(
		'htmlBlock' => array( 'html' ),
		'shortcode' => array( 'text' ),
		'gallery'   => array( 'raw' ),
		'pullquote' => array( 'raw' ),
		'video'     => array( 'raw' ),
		'wpBlock'   => array( 'raw' ),
	);

	/**
	 * A submitted doc with the markup it carries filtered by `wp_kses_post()` (which also filters
	 * block attributes), whoever submits it: nobody saves a script through EditorialOrbit, not
	 * even with `unfiltered_html`. The stored doc is written to the post later, possibly while
	 * someone else saves or syncs it, so it is filtered when it is saved, not when it is written
	 * (security.md §5, M9 security review, R998).
	 *
	 * Markup in `$keep` (markup_of() of what is stored now) stays byte for byte: a block nobody
	 * touched in a post that already had, say, an embed script isn't broken by editing the text
	 * around it. One changed character makes it new markup, which is filtered.
	 *
	 * @param array<string, mixed>               $doc  A valid doc.
	 * @param array<string, array<string, true>> $keep Markup kept as it is.
	 * @return array<string, mixed>
	 */
	public static function filter_markup( array $doc, array $keep = array() ): array {
		$type = is_string( $doc['type'] ?? null ) ? $doc['type'] : '';
		if ( isset( self::MARKUP_ATTRS[ $type ] ) && is_array( $doc['attrs'] ?? null ) ) {
			foreach ( self::MARKUP_ATTRS[ $type ] as $name ) {
				if ( is_string( $doc['attrs'][ $name ] ?? null ) && '' !== $doc['attrs'][ $name ] && ! isset( $keep[ $type ][ hash( 'sha256', $doc['attrs'][ $name ] ) ] ) ) {
					$doc['attrs'][ $name ] = wp_kses_post( $doc['attrs'][ $name ] );
				}
			}
		}
		if ( is_array( $doc['content'] ?? null ) ) {
			foreach ( $doc['content'] as $index => $child ) {
				if ( is_array( $child ) ) {
					$doc['content'][ $index ] = self::filter_markup( $child, $keep );
				}
			}
		}

		return $doc;
	}

	/**
	 * The markup a stored doc carries, as filter_markup() takes it: `[node type => [sha256 => true]]`.
	 *
	 * @param array<string, mixed> $doc A stored doc.
	 * @return array<string, array<string, true>>
	 */
	public static function markup_of( array $doc ): array {
		$found = array();
		self::walk(
			$doc,
			static function ( array $node ) use ( &$found ): void {
				$type = is_string( $node['type'] ?? null ) ? $node['type'] : '';
				foreach ( self::MARKUP_ATTRS[ $type ] ?? array() as $name ) {
					$markup = is_array( $node['attrs'] ?? null ) ? ( $node['attrs'][ $name ] ?? null ) : null;
					if ( is_string( $markup ) && '' !== $markup ) {
						$found[ $type ][ hash( 'sha256', $markup ) ] = true;
					}
				}
			}
		);

		return $found;
	}

	/**
	 * Whether filtering a doc took code out of it (not only tidied its spacing), so the writer
	 * can be told.
	 *
	 * @param array<string, mixed> $before Submitted doc.
	 * @param array<string, mixed> $after  Filtered doc.
	 */
	public static function lost_markup( array $before, array $after ): bool {
		$markup = static function ( array $doc ): string {
			$all = '';
			self::walk(
				$doc,
				static function ( array $node ) use ( &$all ): void {
					foreach ( self::MARKUP_ATTRS[ is_string( $node['type'] ?? null ) ? $node['type'] : '' ] ?? array() as $name ) {
						$all .= is_array( $node['attrs'] ?? null ) && is_string( $node['attrs'][ $name ] ?? null ) ? $node['attrs'][ $name ] : '';
					}
				}
			);
			return $all;
		};

		return Kses::removed_code( $markup( $before ), $markup( $after ) );
	}

	/**
	 * The canonical JSON of a doc (keys sorted at every level), for hashing.
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	public static function canonical( array $doc ): string {
		try {
			return Json::encode( self::sorted( $doc ) );
		} catch ( JsonException $error ) {
			return '';
		}
	}

	/**
	 * Count of words in the doc's text (pending insertions included: the writer sees them).
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	public static function word_count( array $doc ): int {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', self::text_of( $doc, ' ' ) ) );

		return '' === $text ? 0 : count( (array) preg_split( '/\s+/u', $text ) );
	}

	/**
	 * Count of open suggestions (distinct `mark_id`s of `eoInsertion` and `eoDeletion` marks).
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	public static function open_suggestions( array $doc ): int {
		$ids = array();
		self::walk(
			$doc,
			static function ( array $node ) use ( &$ids ): void {
				foreach ( is_array( $node['marks'] ?? null ) ? $node['marks'] : array() as $mark ) {
					if ( is_array( $mark ) && in_array( $mark['type'] ?? '', array( 'eoInsertion', 'eoDeletion' ), true ) ) {
						$attrs = is_array( $mark['attrs'] ?? null ) ? $mark['attrs'] : array();
						$ids[ (string) ( $attrs['mark_id'] ?? '' ) . ':' . $mark['type'] ] = true;
					}
				}
			}
		);

		return count( $ids );
	}

	/**
	 * The plain text of a node.
	 *
	 * @param array<string, mixed> $node      Node.
	 * @param string               $separator Between blocks.
	 */
	public static function text_of( array $node, string $separator = "\n" ): string {
		if ( 'text' === ( $node['type'] ?? '' ) ) {
			return is_string( $node['text'] ?? null ) ? $node['text'] : '';
		}
		if ( 'hardBreak' === ( $node['type'] ?? '' ) ) {
			return ' ';
		}

		$parts = array();
		foreach ( is_array( $node['content'] ?? null ) ? $node['content'] : array() as $child ) {
			if ( is_array( $child ) ) {
				$parts[] = self::text_of( $child, $separator );
			}
		}

		$inline = isset( $node['content'][0]['type'] ) && in_array( $node['content'][0]['type'], array( 'text', 'hardBreak' ), true );

		return implode( $inline ? '' : $separator, $parts );
	}

	/**
	 * Visit every node, depth first.
	 *
	 * @param array<string, mixed> $node    Node.
	 * @param callable             $visitor Called with each node.
	 * @phpstan-param callable(array<string, mixed>): void $visitor
	 */
	public static function walk( array $node, callable $visitor ): void {
		$visitor( $node );
		foreach ( is_array( $node['content'] ?? null ) ? $node['content'] : array() as $child ) {
			if ( is_array( $child ) ) {
				self::walk( $child, $visitor );
			}
		}
	}

	/**
	 * Validate one node and its children.
	 *
	 * @param array<mixed> $node  Node.
	 * @param string       $path  Where it is, for the error (e.g. `doc.content[3]`).
	 * @param int          $depth Nesting depth.
	 * @return array<string, mixed>
	 * @throws RestError `400 eorb_invalid_doc`.
	 */
	private function node( array $node, string $path, int $depth ): array {
		if ( $depth > self::MAX_DEPTH ) {
			self::fail_schema( $path, __( 'The content is nested too deeply.', 'editorialorbit' ) );
		}

		$schema = $this->schema();
		$type   = $node['type'] ?? null;
		if ( ! is_string( $type ) || ! isset( $schema['nodes'][ $type ] ) ) {
			/* translators: %s: node type name. */
			self::fail_schema( $path, sprintf( __( 'The editor doesn\'t support "%s" here.', 'editorialorbit' ), is_string( $type ) ? $type : '?' ) );
		}

		$unknown = array_diff( array_keys( $node ), array( 'type', 'attrs', 'content', 'marks', 'text' ) );
		if ( array() !== $unknown ) {
			/* translators: %s: key name. */
			self::fail_schema( $path, sprintf( __( 'Unknown key "%s" in the content.', 'editorialorbit' ), (string) reset( $unknown ) ) );
		}

		$spec = $schema['nodes'][ $type ];
		$out  = array( 'type' => $type );

		$attrs = $this->attrs( $node['attrs'] ?? null, $spec['attrs'], $path . '.attrs' );
		if ( array() !== $attrs ) {
			$out['attrs'] = $attrs;
		}

		if ( 'text' === $type ) {
			if ( ! is_string( $node['text'] ?? null ) || '' === $node['text'] ) {
				self::fail_schema( $path, __( 'Text nodes need text.', 'editorialorbit' ) );
			}
			$out['text'] = $node['text'];
			$marks       = $this->marks( $node['marks'] ?? null, $path . '.marks' );
			if ( array() !== $marks ) {
				$out['marks'] = $marks;
			}
			return $out;
		}

		if ( isset( $node['text'] ) || ( isset( $node['marks'] ) && array() !== $node['marks'] ) ) {
			self::fail_schema( $path, __( 'Only text can have text and marks.', 'editorialorbit' ) );
		}

		$children = $node['content'] ?? array();
		if ( ! is_array( $children ) || ! array_is_list( $children ) ) {
			self::fail_schema( $path . '.content', __( 'Content must be a list.', 'editorialorbit' ) );
		}
		if ( array() === $children ) {
			return $out;
		}
		if ( null === $spec['content'] ) {
			self::fail_schema( $path . '.content', __( 'This node can\'t hold content.', 'editorialorbit' ) );
		}

		$content = array();
		foreach ( $children as $index => $child ) {
			$child_path = $path . '.content[' . $index . ']';
			if ( ! is_array( $child ) ) {
				self::fail_schema( $child_path, __( 'Each child must be a node.', 'editorialorbit' ) );
			}
			$child_type = is_string( $child['type'] ?? null ) ? $child['type'] : '';
			$group      = $schema['nodes'][ $child_type ]['group'] ?? null;
			$allowed    = 'text' === $spec['content'] ? 'text' === $child_type : $group === $spec['content'];
			if ( null !== $group && ! $allowed ) {
				/* translators: 1: child node type, 2: parent node type. */
				self::fail_schema( $child_path, sprintf( __( '"%1$s" can\'t go inside "%2$s".', 'editorialorbit' ), $child_type, $type ) );
			}
			if ( 'text' === $spec['content'] && isset( $child['marks'] ) && array() !== $child['marks'] ) {
				self::fail_schema( $child_path, __( 'Code blocks can\'t have formatting.', 'editorialorbit' ) );
			}
			$content[] = $this->node( $child, $child_path, $depth + 1 );
		}
		$out['content'] = $content;

		return $out;
	}

	/**
	 * Validate the marks of a text node.
	 *
	 * @param mixed  $marks Marks.
	 * @param string $path  Path for errors.
	 * @return list<array<string, mixed>>
	 * @throws RestError `400 eorb_invalid_doc`.
	 */
	private function marks( $marks, string $path ): array {
		if ( null === $marks ) {
			return array();
		}
		if ( ! is_array( $marks ) || ! array_is_list( $marks ) ) {
			self::fail_schema( $path, __( 'Marks must be a list.', 'editorialorbit' ) );
		}

		$schema = $this->schema();
		$out    = array();
		foreach ( $marks as $index => $mark ) {
			$type = is_array( $mark ) ? ( $mark['type'] ?? null ) : null;
			if ( ! is_array( $mark ) || ! is_string( $type ) || ! isset( $schema['marks'][ $type ] ) ) {
				/* translators: %s: mark type name. */
				self::fail_schema( $path . '[' . $index . ']', sprintf( __( 'The editor doesn\'t support the "%s" formatting.', 'editorialorbit' ), is_string( $type ) ? $type : '?' ) );
			}
			if ( array() !== array_diff( array_keys( $mark ), array( 'type', 'attrs' ) ) ) {
				self::fail_schema( $path . '[' . $index . ']', __( 'Unknown key in a mark.', 'editorialorbit' ) );
			}
			$entry = array( 'type' => $type );
			$attrs = $this->attrs( $mark['attrs'] ?? null, $schema['marks'][ $type ]['attrs'], $path . '[' . $index . '].attrs' );
			if ( array() !== $attrs ) {
				$entry['attrs'] = $attrs;
			}
			$out[] = $entry;
		}

		return $out;
	}

	/**
	 * Validate attributes against their spec. Null values are kept (Tiptap sends defaults).
	 *
	 * @param mixed  $attrs Attributes.
	 * @param array  $spec  Allowed attributes and types.
	 * @param string $path  Path for errors.
	 * @phpstan-param AttrSpec $spec
	 * @return array<string, mixed>
	 * @throws RestError `400 eorb_invalid_doc`.
	 */
	private function attrs( $attrs, array $spec, string $path ): array {
		if ( null === $attrs || array() === $attrs ) {
			return array();
		}
		if ( ! is_array( $attrs ) || array_is_list( $attrs ) ) {
			self::fail_schema( $path, __( 'Attributes must be an object.', 'editorialorbit' ) );
		}

		$out = array();
		foreach ( $attrs as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $spec[ $name ] ) ) {
				/* translators: %s: attribute name. */
				self::fail_schema( $path . '.' . $name, sprintf( __( 'Unknown attribute "%s".', 'editorialorbit' ), $name ) );
			}
			if ( ! self::type_matches( $value, $spec[ $name ] ) ) {
				/* translators: %s: attribute name. */
				self::fail_schema( $path . '.' . $name, sprintf( __( 'The attribute "%s" has the wrong type.', 'editorialorbit' ), $name ) );
			}
			$out[ $name ] = $value;
		}

		return $out;
	}

	/**
	 * Whether a value has one of the allowed types.
	 *
	 * @param mixed $value Value.
	 * @param array $types Allowed types.
	 * @phpstan-param list<string> $types
	 */
	private static function type_matches( $value, array $types ): bool {
		foreach ( $types as $type ) {
			$ok = match ( $type ) {
				'string'      => is_string( $value ) && strlen( $value ) <= 65535,
				'long_string' => is_string( $value ) && strlen( $value ) <= self::MAX_BYTES,
				'object_list' => self::is_object_list( $value ),
				'integer'  => is_int( $value ),
				'number'   => is_int( $value ) || is_float( $value ),
				'boolean'  => is_bool( $value ),
				'null'     => null === $value,
				'int_list' => is_array( $value ) && array_is_list( $value ) && count( $value ) <= 100 && array() === array_filter( $value, static fn( $item ): bool => ! is_int( $item ) && null !== $item ),
				default    => false,
			};
			if ( $ok ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a value is a list of flat objects (a gallery's images): at most MAX_ITEMS items,
	 * each with at most MAX_ITEM_KEYS string keys and scalar or null values.
	 *
	 * @param mixed $value Value.
	 */
	private static function is_object_list( $value ): bool {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_ITEMS ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) || ( array() !== $item && array_is_list( $item ) ) || count( $item ) > self::MAX_ITEM_KEYS ) {
				return false;
			}
			foreach ( $item as $key => $field ) {
				if ( ! is_string( $key ) || ! ( null === $field || is_bool( $field ) || is_int( $field ) || is_float( $field ) || ( is_string( $field ) && strlen( $field ) <= 65535 ) ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether a filtered schema has the expected shape.
	 *
	 * @param mixed $schema Filtered schema.
	 * @phpstan-assert-if-true Schema $schema
	 */
	private static function valid_schema( $schema ): bool {
		if ( ! is_array( $schema ) || ! is_array( $schema['nodes'] ?? null ) || ! is_array( $schema['marks'] ?? null ) || ! isset( $schema['nodes']['doc'], $schema['nodes']['text'] ) ) {
			return false;
		}
		foreach ( $schema['nodes'] as $spec ) {
			if ( ! is_array( $spec ) || ! is_string( $spec['group'] ?? null ) || ! array_key_exists( 'content', $spec ) || ! is_array( $spec['attrs'] ?? null ) ) {
				return false;
			}
		}
		foreach ( $schema['marks'] as $spec ) {
			if ( ! is_array( $spec ) || ! is_array( $spec['attrs'] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sort keys of objects at every level (lists keep their order).
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function sorted( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}

		return array_map( array( self::class, 'sorted' ), $value );
	}

	/**
	 * `400 eorb_invalid_doc`, too large.
	 *
	 * @throws RestError Always.
	 */
	public static function fail_too_large(): never {
		throw new RestError( 'eorb_invalid_doc', __( 'This content is too large to save (2 MB at most). Split it into smaller pieces.', 'editorialorbit' ), 400, array( 'reason' => 'too_large' ) );
	}

	/**
	 * `400 eorb_invalid_doc`, schema mismatch.
	 *
	 * @param string $path    Where.
	 * @param string $message What.
	 * @throws RestError Always.
	 */
	private static function fail_schema( string $path, string $message ): never {
		throw new RestError(
			'eorb_invalid_doc',
			$message,
			400,
			array(
				'reason' => 'schema',
				'path'   => $path,
			)
		);
	}
}
