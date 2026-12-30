<?php
/**
 * Editor content → core blocks in the linked post's `post_content` (EO-WF-028, R35).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Support\Dates;
use Throwable;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Conversion (to_blocks()) is pure and deterministic: the same doc always gives the same bytes,
 * so saving unchanged content never creates a post revision. Nodes map to core blocks:
 * paragraph, heading, list (+ list-item), image, quote, table, embed, separator, plus code
 * (`codeBlock`) and html (`htmlBlock`). A node with no core block becomes a core HTML block and
 * a warning (`eorb_content_node_to_block` can convert it instead). Comment anchors
 * (`eoComment`), AI marks (`eoAi`) and suggestion marks are stripped; text of a pending
 * insertion (`eoInsertion`) is left out, text of a pending deletion (`eoDeletion`) stays
 * (EO-WF-025, EO-WF-026, WF rule 13). Empty paragraphs are left out.
 *
 * M9-T02 (EO-WF-047, EO-WF-048, R895–R897): `shortcode` → `core/shortcode`, `shortcodeInline` →
 * the shortcode as text where it stands, `gallery` → `core/gallery` with `core/image` inner
 * blocks, `pullquote` → `core/pullquote`, `video` → `core/video`, `wpBlock` → its own markup.
 * A gallery, pullquote or video that still says what its `raw` markup says (HtmlToDoc reads the
 * markup back to the same node) is written as that markup, byte for byte; a changed pullquote
 * keeps its figure and only gets new text and citation; otherwise the core markup is written.
 *
 * A paragraph or heading with a valid `wpAttrs` (R947; HtmlToDoc sets it from a styled block)
 * whose `block` matches its type is written with those block attributes and element attributes,
 * so a styled block whose text changed keeps its alignment, colours, size, classes and anchor.
 * `wpAttrs` comes from the client, so it is never trusted: the JSON is decoded strictly, string
 * values go through `filter_block_kses_value()` and the block-attribute escaping, the element
 * attributes are parsed with a strict grammar and only `class` (safe tokens), `id`, `style`
 * (`safecss_filter_attr()`), `dir`, `lang`, `title`, `data-*` and `aria-*` are kept, escaped. An
 * anchor already written earlier in the same doc (Enter in the middle of a styled heading copies
 * its attributes) is left out. Anything else gives the plain block.
 *
 * The sync writes `post_content`, `post_title` (the task title) and `post_excerpt`, marks the post
 * `_eorb_managed`, and records the sync state on the content. When the conversion or the
 * write fails, the post is left unchanged and the state is `error` (EO-WF-028).
 *
 * @phpstan-type Warning array{node: string, message: string}
 * @phpstan-type SyncResult array{sync_state: string, synced_at: string|null, written: bool, warnings: list<Warning>, error: string|null}
 */
class ContentSync {

	/**
	 * Post meta marking a post edited in the EditorialOrbit editor (R35, EO-WF-030).
	 */
	public const MANAGED_META = '_eorb_managed';

	/**
	 * Marks that wrap text, outermost first (so nesting is stable).
	 *
	 * @var list<string>
	 */
	private const MARK_ORDER = array( 'link', 'bold', 'italic', 'underline', 'strike', 'subscript', 'superscript', 'code' );

	/**
	 * Marks that only exist in the editor and never reach the post.
	 *
	 * @var list<string>
	 */
	private const EDITOR_MARKS = array( 'eoComment', 'eoDeletion', 'eoAi' );

	/**
	 * URL schemes allowed in links and images.
	 *
	 * @var list<string>
	 */
	private const URL_SCHEMES = array( 'http', 'https', 'mailto', 'tel' );

	/**
	 * The block a paragraph's or heading's `wpAttrs` must name (R947).
	 *
	 * @var array<string, string>
	 */
	private const WP_ATTRS_BLOCKS = array(
		'paragraph' => 'core/paragraph',
		'heading'   => 'core/heading',
	);

	/**
	 * Posts being written by sync() right now (for the managed-post guard, EO-WF-030).
	 *
	 * @var array<int, int>
	 */
	private static array $syncing = array();

	/**
	 * Content storage (sync state).
	 *
	 * @var ContentRepository|null
	 */
	private ?ContentRepository $contents;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * Warnings of the conversion in progress.
	 *
	 * @var list<Warning>
	 */
	private array $warnings = array();

	/**
	 * Anchors (`id`) written from `wpAttrs` in the conversion in progress.
	 *
	 * @var array<string, true>
	 */
	private array $anchors = array();

	/**
	 * Reads a block's `raw` markup back to a node (made when first needed).
	 *
	 * @var HtmlToDoc|null
	 */
	private ?HtmlToDoc $reader;

	/**
	 * Build the sync. All services are optional so the conversion can run on its own.
	 *
	 * @param ContentRepository|null $contents Content storage.
	 * @param ActivityLogger|null    $activity Activity log.
	 * @param HtmlToDoc|null         $reader   Reads `raw` block markup back (a new one by default).
	 */
	public function __construct( ?ContentRepository $contents = null, ?ActivityLogger $activity = null, ?HtmlToDoc $reader = null ) {
		$this->contents = $contents;
		$this->activity = $activity;
		$this->reader   = $reader;
	}

	/**
	 * Whether ContentSync is writing a post right now.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function is_syncing( int $post_id ): bool {
		return isset( self::$syncing[ $post_id ] );
	}

	/**
	 * Run a write to a post marked as an EditorialOrbit sync (is_syncing() is true meanwhile),
	 * e.g. the SEO slug written after the content (EO-WF-029).
	 *
	 * @template T
	 * @param int      $post_id Post ID.
	 * @param callable $work    The write.
	 * @phpstan-param callable(): T $work
	 * @return T
	 */
	public static function while_syncing( int $post_id, callable $work ) {
		self::$syncing[ $post_id ] = ( self::$syncing[ $post_id ] ?? 0 ) + 1;
		try {
			return $work();
		} finally {
			--self::$syncing[ $post_id ];
			if ( self::$syncing[ $post_id ] <= 0 ) {
				unset( self::$syncing[ $post_id ] );
			}
		}
	}

	/**
	 * Convert a doc to core block markup.
	 *
	 * @param array<string, mixed> $doc      ProseMirror doc.
	 * @param Content|null         $content  The content it belongs to (for the filter).
	 * @param string|null          $original The post's content now: blocks the doc still says
	 *                                       the same as are written as they are (R926).
	 * @return array{markup: string, warnings: list<Warning>}
	 */
	public function to_blocks( array $doc, ?Content $content = null, ?string $original = null ): array {
		$this->warnings = array();
		$this->anchors  = array();

		$markup = null === $original || '' === trim( $original ) ? $this->blocks( self::children( $doc ) ) : $this->keeping( self::children( $doc ), $original );

		/**
		 * Filters the block markup converted from the editor content (EO-WF-028).
		 *
		 * @param string       $block_markup The serialized blocks.
		 * @param array        $doc          The ProseMirror doc.
		 * @param Content|null $content      The content.
		 */
		$filtered = apply_filters( 'eorb_content_to_blocks', $markup, $doc, $content );

		$warnings       = $this->warnings;
		$this->warnings = array();

		return array(
			'markup'   => is_string( $filtered ) ? $filtered : $markup, // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
			'warnings' => $warnings,
		);
	}

	/**
	 * Write the content to the task's linked post.
	 *
	 * @param Content $content Content (as saved).
	 * @param Task    $task    Its task (title, linked post).
	 * @param bool    $force   Write even when the last sync wrote the same bytes.
	 * @phpstan-return SyncResult
	 */
	public function sync( Content $content, Task $task, bool $force = false ): array {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post || $content->is_detached() || $content->hold_sync ) {
			return self::result( $content->sync_state, $content->synced_at, false, array(), null );
		}
		if ( ! $force && OutsideEdits::pending( $post->ID ) ) {
			// Someone changed the post in WordPress since: the editor takes that text first (R1002).
			return self::result( $content->sync_state, $content->synced_at, false, array(), null );
		}

		try {
			$converted = $this->to_blocks( $content->doc, $content, $post->post_content );
		} catch ( Throwable $error ) {
			return $this->failed( $content, new WP_Error( 'eorb_sync_failed', $error->getMessage() ) );
		}

		$title   = $task->title;
		$excerpt = $content->excerpt();
		$hash    = hash( 'sha256', $converted['markup'] . "\0" . $title . "\0" . $excerpt );

		$unchanged = $post->post_content === $converted['markup'] && $post->post_title === $title && $post->post_excerpt === $excerpt;
		$same_sync = Content::SYNC_OK === $content->sync_state && null !== $content->synced_hash && hash_equals( $content->synced_hash, $hash );
		$written   = false;

		if ( ! $unchanged && ( $force || ! $same_sync ) ) {
			$result = $this->write( $post->ID, $converted['markup'], $title, $excerpt );
			if ( $result instanceof WP_Error ) {
				return $this->failed( $content, $result );
			}
			$written = true;
			OutsideEdits::taken( $post->ID );
		}

		if ( '1' !== get_post_meta( $post->ID, self::MANAGED_META, true ) ) {
			update_post_meta( $post->ID, self::MANAGED_META, '1' );
		}

		$now = Dates::now_utc();
		$this->contents?->update(
			$content->id,
			array(
				'post_id'     => $post->ID,
				'sync_state'  => Content::SYNC_OK,
				'sync_error'  => null,
				'synced_at'   => $now,
				'synced_hash' => $hash,
			)
		);

		if ( $written && ( array() !== $converted['warnings'] || Content::SYNC_ERROR === $content->sync_state ) ) {
			$this->activity?->log(
				'content.synced',
				'content',
				$content->id,
				array(
					'task_id' => $content->task_id,
					'meta'    => array(
						'post_id'  => $post->ID,
						'warnings' => $converted['warnings'],
					),
				)
			);
		}

		/**
		 * Fires after the content was written to its post (or found already up to date).
		 *
		 * @param Content $content  The content.
		 * @param int     $post_id  The post.
		 * @param array   $warnings `[{node, message}]` for nodes written as HTML blocks.
		 */
		do_action( 'eorb_content_synced', $content, $post->ID, $converted['warnings'] );

		return self::result( Content::SYNC_OK, $now, $written, $converted['warnings'], null );
	}

	/**
	 * Write the post (unwatched by the approval reset; ContentService checks R18 itself).
	 *
	 * @param int    $post_id Post.
	 * @param string $markup  Blocks.
	 * @param string $title   Title.
	 * @param string $excerpt Excerpt.
	 * @return int|WP_Error
	 */
	private function write( int $post_id, string $markup, string $title, string $excerpt ) {
		$work = static fn() => self::while_syncing(
			$post_id,
			static function () use ( $post_id, $markup, $title, $excerpt ) {
				try {
					return wp_update_post(
						wp_slash(
							array(
								'ID'           => $post_id,
								'post_content' => $markup,
								'post_title'   => $title,
								'post_excerpt' => $excerpt,
							)
						),
						true
					);
				} catch ( Throwable $error ) {
					return new WP_Error( 'eorb_sync_failed', $error->getMessage() );
				}
			}
		);

		$result = class_exists( ApprovalResetWatcher::class ) ? ApprovalResetWatcher::without_watching( $post_id, $work ) : $work();
		if ( is_int( $result ) && 0 === $result ) {
			return new WP_Error( 'eorb_sync_failed', __( 'The post couldn\'t be updated.', 'editorialorbit' ) );
		}

		return $result;
	}

	/**
	 * Record a failed sync: the post is unchanged, the state is `error`.
	 *
	 * @param Content  $content Content.
	 * @param WP_Error $error   What went wrong.
	 * @phpstan-return SyncResult
	 */
	private function failed( Content $content, WP_Error $error ): array {
		$this->warnings = array();
		$message        = $error->get_error_message();

		$this->contents?->update(
			$content->id,
			array(
				'sync_state' => Content::SYNC_ERROR,
				'sync_error' => mb_substr( $message, 0, 2000 ),
			)
		);
		$this->activity?->log(
			'content.sync_failed',
			'content',
			$content->id,
			array(
				'task_id' => $content->task_id,
				'meta'    => array( 'error' => mb_substr( $message, 0, 500 ) ),
			)
		);

		/**
		 * Fires when the content couldn't be written to its post (the post is unchanged).
		 *
		 * @param Content  $content The content.
		 * @param WP_Error $error   What went wrong.
		 */
		do_action( 'eorb_content_sync_failed', $content, $error );

		return self::result( Content::SYNC_ERROR, $content->synced_at, false, array(), $message );
	}

	/**
	 * A sync result.
	 *
	 * @param string      $state     Sync state.
	 * @param string|null $synced_at Last sync.
	 * @param bool        $written   Whether the post was written.
	 * @param array       $warnings  Warnings.
	 * @param string|null $error     Error message.
	 * @phpstan-param list<Warning> $warnings
	 * @phpstan-return SyncResult
	 */
	private static function result( string $state, ?string $synced_at, bool $written, array $warnings, ?string $error ): array {
		return array(
			'sync_state' => $state,
			'synced_at'  => $synced_at,
			'written'    => $written,
			'warnings'   => $warnings,
			'error'      => $error,
		);
	}

	// Conversion.

	/**
	 * Serialize the top-level nodes against the post's content now (R926): a doc that says what
	 * the whole post says gives the post's content, byte for byte (classic content too), so an
	 * unchanged save writes nothing; otherwise each node that still equals one of the post's
	 * blocks is written as that block's markup, and only the others are converted.
	 *
	 * @param list<array<string, mixed>> $nodes    Top-level nodes.
	 * @param string                     $original The post's content.
	 */
	private function keeping( array $nodes, string $original ): string {
		$this->reader ??= new HtmlToDoc();
		$pieces         = $this->reader->pieces( $original );

		$key_of = static fn( array $node ): string => self::comparable( $node );
		$filled = static fn( array $node ): bool => 'paragraph' !== ( $node['type'] ?? null ) || array() !== self::children( $node );
		$keys   = array_map( $key_of, $nodes );
		if ( array_values( array_map( $key_of, array_filter( $nodes, $filled ) ) ) === array_values( array_map( $key_of, array_filter( $pieces['nodes'], $filled ) ) ) ) {
			return $original;
		}

		$kept = array();
		foreach ( $pieces['blocks'] as $piece ) {
			$kept[ self::comparable( $piece['node'] ) ][] = $piece['raw'];
		}

		$out = array();
		foreach ( $nodes as $index => $node ) {
			$key   = $keys[ $index ];
			$block = isset( $kept[ $key ] ) && array() !== $kept[ $key ] && null === apply_filters( 'eorb_content_node_to_block', null, $node )
				? (string) array_shift( $kept[ $key ] )
				: $this->block( $node );
			if ( '' !== $block ) {
				$out[] = $block;
			}
		}

		return implode( "\n\n", $out );
	}

	/**
	 * Serialize a list of block nodes, separated like the block editor does.
	 *
	 * @param list<array<string, mixed>> $nodes Block nodes.
	 */
	private function blocks( array $nodes ): string {
		$out = array();
		foreach ( $nodes as $node ) {
			$block = $this->block( $node );
			if ( '' !== $block ) {
				$out[] = $block;
			}
		}

		return implode( "\n\n", $out );
	}

	/**
	 * Serialize one block node.
	 *
	 * @param array<string, mixed> $node Node.
	 */
	private function block( array $node ): string {
		/**
		 * Filters the block markup of one editor node; return null for the default conversion
		 * (a node with no core block becomes a core HTML block and a warning).
		 *
		 * @param string|null $markup Null.
		 * @param array       $node   The ProseMirror node.
		 */
		$custom = apply_filters( 'eorb_content_node_to_block', null, $node );
		if ( is_string( $custom ) ) {
			return $custom;
		}

		$type  = is_string( $node['type'] ?? null ) ? $node['type'] : '';
		$attrs = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();

		switch ( $type ) {
			case 'paragraph':
				$inline = $this->inline( self::children( $node ) );
				if ( '' === $inline ) {
					return '';
				}
				$styled = $this->styled( $type, $attrs );
				return null === $styled
					? self::wrap( 'paragraph', array(), '<p>' . $inline . '</p>' )
					: self::wrap( 'paragraph', $styled['attrs'], '<p' . $styled['html'] . '>' . $inline . '</p>' );

			case 'heading':
				$level  = is_int( $attrs['level'] ?? null ) ? max( 1, min( 6, $attrs['level'] ) ) : 2;
				$tag    = 'h' . $level;
				$inline = $this->inline( self::children( $node ) );
				$styled = $this->styled( $type, $attrs );
				if ( null === $styled ) {
					return self::wrap( 'heading', 2 === $level ? array() : array( 'level' => $level ), '<' . $tag . ' class="wp-block-heading">' . $inline . '</' . $tag . '>' );
				}
				$block = $styled['attrs'];
				if ( 2 === $level ) {
					unset( $block['level'] );
				} else {
					$block['level'] = $level; // In place when the block had it, else last.
				}
				return self::wrap( 'heading', $block, '<' . $tag . $styled['html'] . '>' . $inline . '</' . $tag . '>' );

			case 'bulletList':
			case 'orderedList':
				return $this->list_block( $node );

			case 'blockquote':
				return self::wrap( 'quote', array(), '<blockquote class="wp-block-quote">' . $this->blocks( self::children( $node ) ) . '</blockquote>' );

			case 'codeBlock':
				return self::wrap( 'code', array(), '<pre class="wp-block-code"><code>' . self::text( DocSchema::text_of( $node ) ) . '</code></pre>' );

			case 'horizontalRule':
				return self::wrap( 'separator', array(), '<hr class="wp-block-separator has-alpha-channel-opacity"/>' );

			case 'image':
				return $this->image( $node, $attrs );

			case 'table':
				return $this->table( $node );

			case 'embed':
				return $this->embed( $node, $attrs );

			case 'htmlBlock':
				return self::wrap( 'html', array(), is_string( $attrs['html'] ?? null ) ? $attrs['html'] : '' );

			case 'shortcode':
				$text = is_string( $attrs['text'] ?? null ) ? $attrs['text'] : '';
				return '' === trim( $text ) ? '' : self::wrap( 'shortcode', array(), self::no_delimiters( $text ) );

			case 'gallery':
				return $this->unchanged_raw( $node ) ?? $this->gallery( $node, $attrs );

			case 'pullquote':
				return $this->unchanged_raw( $node ) ?? $this->pullquote( $node, $attrs );

			case 'video':
				return $this->unchanged_raw( $node ) ?? $this->video( $node, $attrs );

			case 'wpBlock':
				return $this->wp_block( $node, $attrs );
		}

		return $this->fallback( $node, $type );
	}

	/**
	 * A paragraph's or heading's `wpAttrs` as block attributes and element attributes to write
	 * (R947), or null when it has none, it isn't valid or it names another block.
	 *
	 * @param string               $type  `paragraph` or `heading`.
	 * @param array<string, mixed> $attrs The node's attributes.
	 * @return array{attrs: array<string, mixed>, html: string}|null
	 */
	private function styled( string $type, array $attrs ): ?array {
		$raw = $attrs['wpAttrs'] ?? null;
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > HtmlToDoc::WP_ATTRS_MAX ) {
			return null;
		}

		$data = json_decode( $raw, true, 16 );
		if ( ! is_array( $data ) || array_is_list( $data ) || ( self::WP_ATTRS_BLOCKS[ $type ] ?? null ) !== ( $data['block'] ?? null ) ) {
			return null;
		}
		$block = $data['attrs'] ?? array();
		$html  = $data['html'] ?? '';
		if ( ! is_array( $block ) || ( array() !== $block && array_is_list( $block ) ) || ! is_string( $html ) ) {
			return null;
		}
		$element = self::element_attrs( $html );
		if ( null === $element ) {
			return null;
		}
		$block = filter_block_kses_value( $block, 'post' );
		if ( ! is_array( $block ) ) {
			return null;
		}

		if ( isset( $element['id'] ) ) {
			if ( isset( $this->anchors[ $element['id'] ] ) ) {
				unset( $element['id'], $block['anchor'] );
			} else {
				$this->anchors[ $element['id'] ] = true;
			}
		}

		$out = '';
		foreach ( $element as $name => $value ) {
			$out .= ' ' . $name . '="' . self::attr( $value ) . '"';
		}

		return array(
			'attrs' => $block,
			'html'  => $out,
		);
	}

	/**
	 * The element attributes of a `wpAttrs` (` name="value"` pairs, nothing else) that are
	 * allowed, with their values decoded and cleaned; null when the text isn't only such pairs.
	 *
	 * @param string $html Attributes.
	 * @return array<string, string>|null
	 */
	private static function element_attrs( string $html ): ?array {
		$out    = array();
		$offset = 0;
		$length = strlen( $html );
		while ( $offset < $length ) {
			if ( 1 !== preg_match( '/\G[ \t\n\r]+([a-z][a-z0-9_.:-]*)="([^"]*)"/', $html, $match, 0, $offset ) ) {
				return null;
			}
			$offset += strlen( $match[0] );
			$name    = $match[1];
			if ( isset( $out[ $name ] ) ) {
				continue;
			}
			$value = self::element_attr( $name, html_entity_decode( $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( null !== $value ) {
				$out[ $name ] = $value;
			}
		}

		return $out;
	}

	/**
	 * An allowed element attribute's value, cleaned, or null to leave the attribute out.
	 *
	 * @param string $name  Attribute name (lower case).
	 * @param string $value Value (decoded).
	 */
	private static function element_attr( string $name, string $value ): ?string {
		if ( 1 === preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value ) ) {
			return null;
		}

		switch ( $name ) {
			case 'class':
				$tokens = preg_split( '/\s+/', trim( $value ) );
				$tokens = array_filter( false === $tokens ? array() : $tokens, static fn( string $token ): bool => 1 === preg_match( '/\A[A-Za-z0-9_-]+\z/', $token ) );
				$value  = implode( ' ', $tokens );
				break;
			case 'id':
				$value = 1 === preg_match( '/\A[^\s"\'<>`]+\z/', $value ) ? $value : '';
				break;
			case 'style':
				$value = safecss_filter_attr( $value );
				break;
			case 'dir':
				$value = in_array( strtolower( $value ), array( 'ltr', 'rtl', 'auto' ), true ) ? strtolower( $value ) : '';
				break;
			case 'lang':
				$value = 1 === preg_match( '/\A[A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*\z/', $value ) ? $value : '';
				break;
			case 'title':
				break;
			default:
				if ( 1 !== preg_match( '/\A(?:data(?:-[a-z0-9_]+)+|aria-[a-z]+)\z/', $name ) ) {
					return null;
				}
		}

		return '' === $value && 'title' !== $name && ! str_starts_with( $name, 'data-' ) && ! str_starts_with( $name, 'aria-' ) ? null : $value;
	}

	/**
	 * The node's `raw` markup when the node still says what the markup says, else null.
	 *
	 * @param array<string, mixed> $node Gallery, pullquote or video node.
	 */
	private function unchanged_raw( array $node ): ?string {
		$raw = is_array( $node['attrs'] ?? null ) && is_string( $node['attrs']['raw'] ?? null ) ? $node['attrs']['raw'] : '';
		if ( '' === trim( $raw ) || ! function_exists( 'parse_blocks' ) ) {
			return null;
		}

		$this->reader ??= new HtmlToDoc();
		$read           = $this->reader->element_node( $raw );

		return null !== $read && self::comparable( $read ) === self::comparable( $node ) ? $raw : null;
	}

	/**
	 * A node as compared with its `raw` markup: no `raw`, no `wpAttrs` (R947: a doc stored
	 * before a block got `wpAttrs` still matches it), no null attributes, no editor-only
	 * marks (comment anchors, AI), marks sorted and neighbouring text merged, keys sorted.
	 *
	 * @param array<string, mixed> $node Node.
	 */
	private static function comparable( array $node ): string {
		return DocSchema::canonical( self::comparable_node( $node ) );
	}

	/**
	 * See comparable().
	 *
	 * @param array<string, mixed> $node Node.
	 * @return array<string, mixed>
	 */
	private static function comparable_node( array $node ): array {
		$out = array( 'type' => $node['type'] ?? '' );

		$attrs = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();
		unset( $attrs['raw'], $attrs['wpAttrs'] );
		$attrs = self::without_nulls( $attrs );
		if ( array() !== $attrs ) {
			$out['attrs'] = $attrs;
		}

		if ( 'text' === $out['type'] ) {
			$out['text'] = is_string( $node['text'] ?? null ) ? $node['text'] : '';
			$marks       = array();
			foreach ( is_array( $node['marks'] ?? null ) ? $node['marks'] : array() as $mark ) {
				if ( is_array( $mark ) && ! in_array( $mark['type'] ?? '', array( 'eoComment', 'eoAi' ), true ) ) {
					$marks[] = self::without_nulls( $mark );
				}
			}
			usort( $marks, static fn( array $a, array $b ): int => strcmp( (string) ( $a['type'] ?? '' ), (string) ( $b['type'] ?? '' ) ) );
			if ( array() !== $marks ) {
				$out['marks'] = $marks;
			}
			return $out;
		}

		$children = array();
		foreach ( self::children( $node ) as $child ) {
			$child = self::comparable_node( $child );
			$last  = count( $children ) - 1;
			if ( 'text' === $child['type'] && $last >= 0 && 'text' === $children[ $last ]['type'] && ( $children[ $last ]['marks'] ?? null ) === ( $child['marks'] ?? null ) ) {
				$children[ $last ]['text'] .= $child['text'];
				continue;
			}
			$children[] = $child;
		}
		if ( array() !== $children ) {
			$out['content'] = $children;
		}

		return $out;
	}

	/**
	 * An array without null values, at every level.
	 *
	 * @param array<int|string, mixed> $values Values.
	 * @return array<int|string, mixed>
	 */
	private static function without_nulls( array $values ): array {
		$out = array();
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				continue;
			}
			$out[ $key ] = is_array( $value ) ? self::without_nulls( $value ) : $value;
		}

		return array_is_list( $values ) ? array_values( $out ) : $out;
	}

	/**
	 * A gallery block with an image block per image (the block editor's format since WordPress
	 * 5.9); nothing when no image has a usable source.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array<string, mixed> $attrs Its attributes.
	 */
	private function gallery( array $node, array $attrs ): string {
		$link = is_string( $attrs['linkTo'] ?? null ) && in_array( $attrs['linkTo'], array( 'none', 'media', 'attachment' ), true ) ? $attrs['linkTo'] : 'none';

		$images = array();
		foreach ( is_array( $attrs['images'] ?? null ) ? $attrs['images'] : array() as $item ) {
			$image = is_array( $item ) ? $this->gallery_image( $item, $link ) : '';
			if ( '' !== $image ) {
				$images[] = $image;
			}
		}
		if ( array() === $images ) {
			$this->warnings[] = array(
				'node'    => 'gallery',
				'message' => __( 'A gallery with no images was left out.', 'editorialorbit' ),
			);
			return '';
		}

		$columns = is_int( $attrs['columns'] ?? null ) && $attrs['columns'] >= 1 && $attrs['columns'] <= 8 ? $attrs['columns'] : null;
		$crop    = false !== ( $attrs['imageCrop'] ?? null );
		$align   = is_string( $attrs['align'] ?? null ) && in_array( $attrs['align'], array( 'wide', 'full', 'left', 'center', 'right' ), true ) ? $attrs['align'] : null;
		$extra   = is_string( $attrs['className'] ?? null ) ? trim( (string) preg_replace( '/[^A-Za-z0-9_ -]+/', '', $attrs['className'] ) ) : '';

		$block_attrs = array();
		if ( null !== $columns ) {
			$block_attrs['columns'] = $columns;
		}
		if ( ! $crop ) {
			$block_attrs['imageCrop'] = false;
		}
		$block_attrs['linkTo'] = $link;
		if ( null !== $align ) {
			$block_attrs['align'] = $align;
		}
		if ( '' !== $extra ) {
			$block_attrs['className'] = $extra;
		}

		$classes = 'wp-block-gallery has-nested-images columns-' . ( null === $columns ? 'default' : $columns ) . ( $crop ? ' is-cropped' : '' ) . ( null === $align ? '' : ' align' . $align ) . ( '' === $extra ? '' : ' ' . $extra );
		$caption = is_string( $attrs['caption'] ?? null ) ? trim( $attrs['caption'] ) : '';
		$caption = '' === $caption ? '' : '<figcaption class="blocks-gallery-caption wp-element-caption">' . self::text( $caption ) . '</figcaption>';

		return self::wrap( 'gallery', $block_attrs, '<figure class="' . $classes . '">' . implode( "\n\n", $images ) . $caption . '</figure>' );
	}

	/**
	 * One image block of a gallery, or nothing without a usable source.
	 *
	 * @param array<string, mixed> $item `{id?, src, alt?, caption?, href?, full?, link?}`.
	 * @param string               $link The gallery's link: `none`, `media` or `attachment`.
	 */
	private function gallery_image( array $item, string $link ): string {
		$src = is_string( $item['src'] ?? null ) ? self::safe_url( $item['src'] ) : null;
		if ( null === $src ) {
			return '';
		}
		$id = is_int( $item['id'] ?? null ) && $item['id'] > 0 ? $item['id'] : null;

		$href = null;
		if ( 'media' === $link ) {
			$href = $item['full'] ?? $item['href'] ?? $src;
		} elseif ( 'attachment' === $link ) {
			$href = $item['link'] ?? $item['href'] ?? null;
		}
		$href = is_string( $href ) ? self::safe_url( $href ) : null;

		$block_attrs = null === $id ? array() : array( 'id' => $id );

		$block_attrs['sizeSlug']        = 'large';
		$block_attrs['linkDestination'] = null === $href ? 'none' : $link;

		$img = '<img src="' . self::attr( $src ) . '" alt="' . self::attr( is_string( $item['alt'] ?? null ) ? $item['alt'] : '' ) . '"' . ( null === $id ? '' : ' class="wp-image-' . $id . '"' ) . '/>';
		if ( null !== $href ) {
			$img = '<a href="' . self::attr( $href ) . '">' . $img . '</a>';
		}

		return self::wrap( 'image', $block_attrs, '<figure class="wp-block-image size-large">' . $img . self::caption( $item ) . '</figure>' );
	}

	/**
	 * A pullquote block: its text and citation. A pullquote that came from the post keeps its
	 * own figure (classes, colours, alignment) and only gets the new text and citation.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array<string, mixed> $attrs Its attributes.
	 */
	private function pullquote( array $node, array $attrs ): string {
		$text     = '';
		$citation = '';
		foreach ( self::children( $node ) as $part ) {
			if ( 'pullquoteText' === ( $part['type'] ?? '' ) ) {
				$text = $this->inline( self::children( $part ) );
			} elseif ( 'pullquoteCitation' === ( $part['type'] ?? '' ) ) {
				$citation = $this->inline( self::children( $part ) );
			}
		}
		if ( '' === $text && '' === $citation ) {
			return '';
		}

		$quote = '<p>' . $text . '</p>' . ( '' === $citation ? '' : '<cite>' . $citation . '</cite>' );
		$raw   = is_string( $attrs['raw'] ?? null ) ? $attrs['raw'] : '';
		if ( 1 === preg_match( '#\A<!--\s+wp:(?:core/)?pullquote\s.*<blockquote\b[^>]*>.*</blockquote>.*<!--\s+/wp:(?:core/)?pullquote\s+-->\z#s', $raw ) ) {
			$kept = preg_replace_callback(
				'#(<blockquote\b[^>]*>).*(</blockquote>)#s',
				static fn( array $found ): string => $found[1] . $quote . $found[2],
				$raw,
				1
			);
			if ( is_string( $kept ) ) {
				return $kept;
			}
		}

		return self::wrap( 'pullquote', array(), '<figure class="wp-block-pullquote"><blockquote>' . $quote . '</blockquote></figure>' );
	}

	/**
	 * A video block (attributes in the block editor's order).
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array<string, mixed> $attrs Its attributes.
	 */
	private function video( array $node, array $attrs ): string {
		$src = is_string( $attrs['src'] ?? null ) ? self::safe_url( $attrs['src'] ) : null;
		if ( null === $src ) {
			return $this->fallback( $node, 'video' );
		}
		$id     = is_int( $attrs['id'] ?? null ) && $attrs['id'] > 0 ? $attrs['id'] : null;
		$poster = is_string( $attrs['poster'] ?? null ) ? self::safe_url( $attrs['poster'] ) : null;

		$tag  = '<video';
		$tag .= true === ( $attrs['autoplay'] ?? null ) ? ' autoplay' : '';
		$tag .= false === ( $attrs['controls'] ?? null ) ? '' : ' controls';
		$tag .= true === ( $attrs['loop'] ?? null ) ? ' loop' : '';
		$tag .= true === ( $attrs['muted'] ?? null ) ? ' muted' : '';
		$tag .= null === $poster ? '' : ' poster="' . self::attr( $poster ) . '"';
		if ( is_string( $attrs['preload'] ?? null ) && in_array( $attrs['preload'], array( 'auto', 'none' ), true ) ) {
			$tag .= ' preload="' . $attrs['preload'] . '"';
		}
		$tag .= ' src="' . self::attr( $src ) . '"';
		$tag .= true === ( $attrs['playsInline'] ?? null ) ? ' playsinline' : '';
		$tag .= '></video>';

		return self::wrap( 'video', null === $id ? array() : array( 'id' => $id ), '<figure class="wp-block-video">' . $tag . self::caption( $attrs ) . '</figure>' );
	}

	/**
	 * Any other block, written as its own markup (EO-WF-048). Markup that isn't one block of
	 * the node's name is written as an HTML block instead, with a warning.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array<string, mixed> $attrs `{name, raw}`.
	 */
	private function wp_block( array $node, array $attrs ): string {
		$name = is_string( $attrs['name'] ?? null ) ? $attrs['name'] : '';
		$raw  = is_string( $attrs['raw'] ?? null ) ? $attrs['raw'] : '';
		if ( self::is_block_markup( $raw, $name ) ) {
			return $raw;
		}
		if ( '' === trim( $raw ) ) {
			return '';
		}

		$this->warnings[] = array(
			'node'    => '' === $name ? 'wpBlock' : $name,
			'message' => __( 'A block\'s markup couldn\'t be read, so it was saved as HTML.', 'editorialorbit' ),
		);

		return self::wrap( 'html', array(), self::no_delimiters( $raw ) );
	}

	/**
	 * Whether markup is one block named `$name`: it opens with that block's delimiter and is
	 * void or ends with its closer.
	 *
	 * @param string $raw  Markup.
	 * @param string $name Block name (`core/columns`, `acme/carousel`).
	 */
	private static function is_block_markup( string $raw, string $name ): bool {
		if ( 1 !== preg_match( '#\A(?:core/)?([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)\z#', $name ) ) {
			return false;
		}
		$short = str_starts_with( $name, 'core/' ) ? substr( $name, 5 ) : $name;
		$names = '(?:' . preg_quote( $short, '#' ) . ( $short === $name ? '' : '|' . preg_quote( $name, '#' ) ) . ')';

		if ( 1 !== preg_match( '#\A<!--\s+wp:' . $names . '\s#', $raw ) ) {
			return false;
		}

		$shape = 1 === preg_match( '#\A<!--\s+wp:' . $names . '\s+(?:\{.*?\}\s+)?/-->\z#s', $raw )
			|| 1 === preg_match( '#<!--\s+/wp:' . $names . '\s+-->\z#', $raw );

		return $shape && self::is_one_block( $raw );
	}

	/**
	 * Whether markup parses as exactly one block with nothing around it, so `<!-- wp:a -->…
	 * <!-- /wp:a --><!-- wp:html -->…<!-- /wp:html --><!-- wp:a -->…<!-- /wp:a -->` can't pass
	 * as one block of `a` (R897).
	 *
	 * @param string $raw Markup.
	 */
	private static function is_one_block( string $raw ): bool {
		if ( ! function_exists( 'parse_blocks' ) ) {
			return false;
		}
		$named = 0;
		foreach ( parse_blocks( $raw ) as $block ) {
			if ( null !== ( $block['blockName'] ?? null ) ) {
				++$named;
			} elseif ( '' !== trim( $block['innerHTML'] ) ) {
				return false;
			}
		}

		return 1 === $named;
	}

	/**
	 * Text that can't open or close an HTML comment (so not a block delimiter either).
	 *
	 * @param string $text Text.
	 */
	private static function no_delimiters( string $text ): string {
		return str_replace( array( '<!--', '-->' ), array( '&lt;!--', '--&gt;' ), $text );
	}

	/**
	 * A node with no core block: a core HTML block with its text, and a warning.
	 *
	 * @param array<string, mixed> $node Node.
	 * @param string               $type Its type.
	 */
	private function fallback( array $node, string $type ): string {
		$this->warnings[] = array(
			'node'    => '' === $type ? 'unknown' : $type,
			/* translators: %s: editor node type. */
			'message' => sprintf( __( '"%s" has no matching WordPress block, so it was saved as HTML.', 'editorialorbit' ), '' === $type ? 'unknown' : $type ),
		);

		$children = self::children( $node );
		$inline   = array() !== $children && in_array( $children[0]['type'] ?? '', array( 'text', 'hardBreak' ), true );
		$html     = $inline
			? '<div>' . $this->inline( $children ) . '</div>'
			: '<div>' . str_replace( "\n", '<br>', self::text( DocSchema::text_of( $node ) ) ) . '</div>';

		return self::wrap( 'html', array(), $html );
	}

	/**
	 * A list block with list-item inner blocks.
	 *
	 * @param array<string, mixed> $node `bulletList` or `orderedList`.
	 */
	private function list_block( array $node ): string {
		$ordered = 'orderedList' === ( $node['type'] ?? '' );
		$attrs   = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();
		$start   = is_int( $attrs['start'] ?? null ) ? $attrs['start'] : 1;

		$block_attrs = array();
		$tag_attrs   = '';
		if ( $ordered ) {
			$block_attrs['ordered'] = true;
			if ( 1 !== $start ) {
				$block_attrs['start'] = $start;
				$tag_attrs            = ' start="' . $start . '"';
			}
		}

		$items = array();
		foreach ( self::children( $node ) as $item ) {
			$items[] = self::wrap( 'list-item', array(), '<li>' . $this->list_item( $item ) . '</li>' );
		}

		$tag = $ordered ? 'ol' : 'ul';

		return self::wrap( 'list', $block_attrs, '<' . $tag . ' class="wp-block-list"' . $tag_attrs . '>' . implode( "\n\n", $items ) . '</' . $tag . '>' );
	}

	/**
	 * The inside of one list item: its paragraphs as text (joined with line breaks), then nested lists.
	 *
	 * @param array<string, mixed> $item `listItem`.
	 */
	private function list_item( array $item ): string {
		$text   = array();
		$nested = array();
		foreach ( self::children( $item ) as $child ) {
			$type = $child['type'] ?? '';
			if ( 'bulletList' === $type || 'orderedList' === $type ) {
				$nested[] = $this->list_block( $child );
			} elseif ( 'paragraph' === $type || 'heading' === $type ) {
				$text[] = $this->inline( self::children( $child ) );
			} else {
				$this->warnings[] = array(
					'node'    => is_string( $type ) ? $type : 'unknown',
					'message' => __( 'A list item can only hold text and lists, so this part was saved as text.', 'editorialorbit' ),
				);
				$text[]           = self::text( DocSchema::text_of( $child, ' ' ) );
			}
		}

		return implode( '<br>', $text ) . implode( '', $nested );
	}

	/**
	 * An image block.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array<string, mixed> $attrs Its attributes.
	 */
	private function image( array $node, array $attrs ): string {
		$src = is_string( $attrs['src'] ?? null ) ? self::safe_url( $attrs['src'] ) : null;
		if ( null === $src ) {
			return $this->fallback( $node, 'image' );
		}

		$id          = is_int( $attrs['id'] ?? null ) && $attrs['id'] > 0 ? $attrs['id'] : null;
		$block_attrs = null === $id ? array() : array( 'id' => $id );

		$block_attrs['sizeSlug']        = 'large';
		$block_attrs['linkDestination'] = 'none';

		$img = '<img src="' . self::attr( $src ) . '" alt="' . self::attr( is_string( $attrs['alt'] ?? null ) ? $attrs['alt'] : '' ) . '"';
		if ( null !== $id ) {
			$img .= ' class="wp-image-' . $id . '"';
		}
		if ( is_string( $attrs['title'] ?? null ) && '' !== $attrs['title'] ) {
			$img .= ' title="' . self::attr( $attrs['title'] ) . '"';
		}
		$img .= '/>';

		return self::wrap( 'image', $block_attrs, '<figure class="wp-block-image size-large">' . $img . self::caption( $attrs ) . '</figure>' );
	}

	/**
	 * A table block (fixed layout, the core default). A first row of header cells becomes `thead`.
	 *
	 * @param array<string, mixed> $node `table`.
	 */
	private function table( array $node ): string {
		$rows = self::children( $node );
		if ( array() === $rows ) {
			return '';
		}

		$head  = '';
		$first = self::children( $rows[0] );
		if ( array() !== $first && array() === array_filter( $first, static fn( array $cell ): bool => 'tableHeader' !== ( $cell['type'] ?? '' ) ) ) {
			$head = '<thead>' . $this->table_row( array_shift( $rows ) ) . '</thead>';
		}

		$body = '';
		foreach ( $rows as $row ) {
			$body .= $this->table_row( $row );
		}

		return self::wrap( 'table', array(), '<figure class="wp-block-table"><table class="has-fixed-layout">' . $head . ( '' === $body ? '' : '<tbody>' . $body . '</tbody>' ) . '</table></figure>' );
	}

	/**
	 * One table row.
	 *
	 * @param array<string, mixed> $row `tableRow`.
	 */
	private function table_row( array $row ): string {
		$cells = '';
		foreach ( self::children( $row ) as $cell ) {
			$tag   = 'tableHeader' === ( $cell['type'] ?? '' ) ? 'th' : 'td';
			$attrs = is_array( $cell['attrs'] ?? null ) ? $cell['attrs'] : array();
			$span  = '';
			foreach ( array( 'colspan', 'rowspan' ) as $name ) {
				if ( is_int( $attrs[ $name ] ?? null ) && $attrs[ $name ] > 1 ) {
					$span .= ' ' . $name . '="' . $attrs[ $name ] . '"';
				}
			}

			$parts = array();
			foreach ( self::children( $cell ) as $child ) {
				$parts[] = 'paragraph' === ( $child['type'] ?? '' ) || 'heading' === ( $child['type'] ?? '' )
					? $this->inline( self::children( $child ) )
					: self::text( DocSchema::text_of( $child, ' ' ) );
			}

			$cells .= '<' . $tag . $span . '>' . implode( '<br>', array_filter( $parts, static fn( string $part ): bool => '' !== $part ) ) . '</' . $tag . '>';
		}

		return '<tr>' . $cells . '</tr>';
	}

	/**
	 * An embed block (oEmbed resolves on the front end).
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array<string, mixed> $attrs Its attributes.
	 */
	private function embed( array $node, array $attrs ): string {
		$url = is_string( $attrs['url'] ?? null ) ? self::safe_url( $attrs['url'] ) : null;
		if ( null === $url || ! str_starts_with( $url, 'http' ) ) {
			return $this->fallback( $node, 'embed' );
		}

		$type     = is_string( $attrs['type'] ?? null ) ? (string) preg_replace( '/[^a-z0-9-]/', '', strtolower( $attrs['type'] ) ) : '';
		$provider = is_string( $attrs['provider'] ?? null ) ? (string) preg_replace( '/[^a-z0-9-]/', '', strtolower( $attrs['provider'] ) ) : '';

		$block_attrs = array( 'url' => $url );
		$classes     = 'wp-block-embed';
		if ( '' !== $type ) {
			$block_attrs['type'] = $type;
			$classes            .= ' is-type-' . $type;
		}
		if ( '' !== $provider ) {
			$block_attrs['providerNameSlug'] = $provider;
			$classes                        .= ' is-provider-' . $provider . ' wp-block-embed-' . $provider;
		}

		return self::wrap( 'embed', $block_attrs, '<figure class="' . $classes . '"><div class="wp-block-embed__wrapper">' . "\n" . self::text( $url ) . "\n" . '</div>' . self::caption( $attrs ) . '</figure>' );
	}

	/**
	 * A figure caption, or nothing.
	 *
	 * @param array<string, mixed> $attrs Attributes with `caption`.
	 */
	private static function caption( array $attrs ): string {
		$caption = is_string( $attrs['caption'] ?? null ) ? trim( $attrs['caption'] ) : '';

		return '' === $caption ? '' : '<figcaption class="wp-element-caption">' . self::text( $caption ) . '</figcaption>';
	}

	/**
	 * Inline content (text with marks, hard breaks) as HTML. Marks open and close as few times
	 * as possible, in MARK_ORDER.
	 *
	 * @param list<array<string, mixed>> $nodes Inline nodes.
	 */
	private function inline( array $nodes ): string {
		$html   = '';
		$active = array(); // List of [key, close tag].

		foreach ( $nodes as $node ) {
			$type = $node['type'] ?? '';
			if ( 'hardBreak' === $type ) {
				$html  .= self::close( $active, 0 ) . '<br>';
				$active = array();
				continue;
			}
			if ( 'shortcodeInline' === $type ) {
				$text = is_array( $node['attrs'] ?? null ) && is_string( $node['attrs']['text'] ?? null ) ? $node['attrs']['text'] : '';
				if ( '' !== $text ) {
					$html  .= self::close( $active, 0 ) . self::text( $text );
					$active = array();
				}
				continue;
			}
			if ( 'text' !== $type || ! is_string( $node['text'] ?? null ) ) {
				continue;
			}

			$wanted = $this->marks_of( $node );
			if ( null === $wanted ) {
				continue; // A pending insertion: not content yet.
			}

			$keep  = 0;
			$depth = min( count( $active ), count( $wanted ) );
			while ( $keep < $depth && $active[ $keep ][0] === $wanted[ $keep ][0] ) {
				++$keep;
			}
			$html  .= self::close( $active, $keep );
			$active = array_slice( $active, 0, $keep );
			for ( $i = $keep, $n = count( $wanted ); $i < $n; $i++ ) {
				$html    .= $wanted[ $i ][1];
				$active[] = array( $wanted[ $i ][0], $wanted[ $i ][2] );
			}

			$html .= self::text( $node['text'] );
		}

		return $html . self::close( $active, 0 );
	}

	/**
	 * The HTML marks of a text node in MARK_ORDER, as [key, open tag, close tag]; null when the
	 * text is a pending insertion.
	 *
	 * @param array<string, mixed> $node Text node.
	 * @return list<array{0: string, 1: string, 2: string}>|null
	 */
	private function marks_of( array $node ): ?array {
		$found = array();
		foreach ( is_array( $node['marks'] ?? null ) ? $node['marks'] : array() as $mark ) {
			$type = is_array( $mark ) && is_string( $mark['type'] ?? null ) ? $mark['type'] : '';
			if ( 'eoInsertion' === $type ) {
				return null;
			}
			if ( in_array( $type, self::EDITOR_MARKS, true ) ) {
				continue;
			}

			$attrs = is_array( $mark['attrs'] ?? null ) ? $mark['attrs'] : array();
			$tags  = $this->mark_tags( $type, $attrs );
			if ( null === $tags ) {
				continue;
			}

			$rank           = (int) array_search( $type, self::MARK_ORDER, true );
			$found[ $rank ] = array( $type . ':' . $tags[0], $tags[0], $tags[1] );
		}
		ksort( $found );

		return array_values( $found );
	}

	/**
	 * Open and close tags of a mark; null to drop it (with a warning for unknown marks).
	 *
	 * @param string               $type  Mark type.
	 * @param array<string, mixed> $attrs Its attributes.
	 * @return array{0: string, 1: string}|null
	 */
	private function mark_tags( string $type, array $attrs ): ?array {
		switch ( $type ) {
			case 'bold':
				return array( '<strong>', '</strong>' );
			case 'italic':
				return array( '<em>', '</em>' );
			case 'underline':
				return array( '<span style="text-decoration: underline;">', '</span>' );
			case 'strike':
				return array( '<s>', '</s>' );
			case 'code':
				return array( '<code>', '</code>' );
			case 'subscript':
				return array( '<sub>', '</sub>' );
			case 'superscript':
				return array( '<sup>', '</sup>' );
			case 'link':
				$href = is_string( $attrs['href'] ?? null ) ? self::safe_url( $attrs['href'] ) : null;
				if ( null === $href ) {
					return null;
				}
				$open = '<a href="' . self::attr( $href ) . '"';
				if ( '_blank' === ( $attrs['target'] ?? null ) ) {
					$open .= ' target="_blank" rel="noreferrer noopener"';
				}
				return array( $open . '>', '</a>' );
		}

		$this->warnings[] = array(
			'node'    => $type,
			/* translators: %s: editor formatting (mark) name. */
			'message' => sprintf( __( 'The "%s" formatting has no WordPress equivalent and was left out.', 'editorialorbit' ), $type ),
		);

		return null;
	}

	/**
	 * Close the open marks above a depth.
	 *
	 * @param list<array{0: string, 1: string}> $active Open marks: [key, close tag].
	 * @param int                               $keep   How many stay open.
	 */
	private static function close( array $active, int $keep ): string {
		$html = '';
		for ( $i = count( $active ) - 1; $i >= $keep; $i-- ) {
			$html .= $active[ $i ][1];
		}

		return $html;
	}

	/**
	 * Wrap markup in block delimiters (as the block editor's serializer does).
	 *
	 * @param string               $name  Core block name without `core/`.
	 * @param array<string, mixed> $attrs Block attributes (non-default ones only).
	 * @param string               $html  Inner HTML.
	 */
	private static function wrap( string $name, array $attrs, string $html ): string {
		$json = array() === $attrs ? '' : ' ' . self::block_attrs( $attrs );

		return '<!-- wp:' . $name . $json . ' -->' . "\n" . $html . "\n" . '<!-- /wp:' . $name . ' -->';
	}

	/**
	 * Block attributes as JSON, escaped like core's serialize_block_attributes().
	 *
	 * @param array<string, mixed> $attrs Attributes.
	 */
	private static function block_attrs( array $attrs ): string {
		$json = (string) json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- same flags as core's serialize_block_attributes().

		return strtr(
			$json,
			array(
				'--'  => '\\u002d\\u002d',
				'<'   => '\\u003c',
				'>'   => '\\u003e',
				'&'   => '\\u0026',
				'\\"' => '\\u0022',
			)
		);
	}

	/**
	 * Text for HTML content.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		return strtr(
			$text,
			array(
				'&' => '&amp;',
				'<' => '&lt;',
				'>' => '&gt;',
			)
		);
	}

	/**
	 * Text for an HTML attribute value.
	 *
	 * @param string $value Value.
	 */
	private static function attr( string $value ): string {
		return strtr(
			$value,
			array(
				'&' => '&amp;',
				'"' => '&quot;',
				'<' => '&lt;',
				'>' => '&gt;',
			)
		);
	}

	/**
	 * A URL with an allowed scheme (or relative, or an anchor); null otherwise.
	 *
	 * @param string $url URL.
	 */
	private static function safe_url( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url || 1 === preg_match( '/[\x00-\x1f\x7f]/', $url ) ) {
			return null;
		}
		if ( 1 === preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $match ) ) {
			return in_array( strtolower( $match[1] ), self::URL_SCHEMES, true ) ? $url : null;
		}

		return $url;
	}

	/**
	 * The child nodes of a node.
	 *
	 * @param array<string, mixed> $node Node.
	 * @return list<array<string, mixed>>
	 */
	private static function children( array $node ): array {
		$children = is_array( $node['content'] ?? null ) ? $node['content'] : array();

		return array_values( array_filter( $children, 'is_array' ) );
	}
}
