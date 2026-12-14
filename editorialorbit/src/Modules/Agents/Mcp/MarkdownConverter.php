<?php
/**
 * Markdown and HTML to editor content, and editor content to Markdown (EO-AGT-004, EO-AGT-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Mcp;

use EditorialOrbit\Modules\Workflows\Editor\HtmlToDoc;

defined( 'ABSPATH' ) || exit;

/**
 * Agents write Markdown (or HTML). Markdown becomes HTML here (the CommonMark blocks and inlines
 * agents use: headings, paragraphs, lists, quotes, fenced code, rules, emphasis, code, links and
 * images), HTML goes through Kses (`wp_kses_post`: no scripts, no event attributes), and the
 * editor's own importer (HtmlToDoc, EO-IMP-011) turns it into the doc. The way back renders the
 * doc as Markdown for `get-task`.
 */
final class MarkdownConverter {

	/**
	 * Build the converter.
	 *
	 * @param HtmlToDoc $html The editor's HTML importer.
	 */
	public function __construct( private HtmlToDoc $html ) {
	}

	/**
	 * Agent text to an editor doc.
	 *
	 * @param string $body   Markdown or HTML.
	 * @param string $format `markdown` or `html`.
	 * @return array<string, mixed> ProseMirror doc.
	 */
	public function to_doc( string $body, string $format ): array {
		$html = 'html' === $format ? $body : self::markdown_to_html( $body );
		$html = (string) preg_replace( '#<(script|style|template|noscript)\b[^>]*>.*?</\1\s*>#is', '', $html );
		$html = wp_kses_post( $html );

		return $this->html->convert( $html, 'import' )['doc'];
	}

	/**
	 * Markdown to HTML.
	 *
	 * @param string $markdown Markdown.
	 */
	public static function markdown_to_html( string $markdown ): string {
		$lines = preg_split( '/\r\n|\r|\n/', $markdown );
		$lines = is_array( $lines ) ? $lines : array();
		$out   = array();
		$count = count( $lines );
		$i     = 0;

		while ( $i < $count ) {
			$line = $lines[ $i ];

			if ( '' === trim( $line ) ) {
				++$i;
				continue;
			}

			// Fenced code.
			if ( 1 === preg_match( '/^\s*(```|~~~)\s*([\w+-]*)\s*$/', $line, $fence ) ) {
				$code = array();
				++$i;
				while ( $i < $count && 1 !== preg_match( '/^\s*' . preg_quote( $fence[1], '/' ) . '\s*$/', $lines[ $i ] ) ) {
					$code[] = $lines[ $i ];
					++$i;
				}
				++$i;
				$class = '' !== $fence[2] ? ' class="language-' . esc_attr( $fence[2] ) . '"' : '';
				$out[] = '<pre><code' . $class . '>' . esc_html( implode( "\n", $code ) ) . '</code></pre>';
				continue;
			}

			// Heading.
			if ( 1 === preg_match( '/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $heading ) ) {
				$level = strlen( $heading[1] );
				$out[] = "<h{$level}>" . self::inline( $heading[2] ) . "</h{$level}>";
				++$i;
				continue;
			}

			// Rule.
			if ( 1 === preg_match( '/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line ) ) {
				$out[] = '<hr />';
				++$i;
				continue;
			}

			// Quote.
			if ( 1 === preg_match( '/^\s{0,3}>/', $line ) ) {
				$quote = array();
				while ( $i < $count && 1 === preg_match( '/^\s{0,3}>\s?(.*)$/', $lines[ $i ], $q ) ) {
					$quote[] = $q[1];
					++$i;
				}
				$out[] = '<blockquote>' . self::markdown_to_html( implode( "\n", $quote ) ) . '</blockquote>';
				continue;
			}

			// List.
			if ( 1 === preg_match( '/^(\s*)([-*+]|\d+[.)])\s+/', $line, $marker ) ) {
				$ordered = 1 === preg_match( '/^\d/', $marker[2] );
				$items   = array();
				$depth   = strlen( $marker[1] ) + 1;
				while ( $i < $count && 1 === preg_match( '/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $lines[ $i ], $item ) && self::indent( $item[1] ) <= $depth && ( 1 === preg_match( '/^\d/', $item[2] ) ) === $ordered ) {
					$text = array( $item[3] );
					++$i;
					// Continuation and nested lines are indented.
					while ( $i < $count && '' !== trim( $lines[ $i ] ) && 1 === preg_match( '/^\s{2,}/', $lines[ $i ] ) ) {
						$text[] = substr( $lines[ $i ], min( strlen( $item[1] ) + 2, strlen( $lines[ $i ] ) - strlen( ltrim( $lines[ $i ] ) ) ) );
						++$i;
					}
					$items[] = $text;
				}
				$tag  = $ordered ? 'ol' : 'ul';
				$html = '<' . $tag . '>';
				foreach ( $items as $text ) {
					$first = array_shift( $text );
					$html .= '<li>' . self::inline( (string) $first ) . ( array() === $text ? '' : self::markdown_to_html( implode( "\n", $text ) ) ) . '</li>';
				}
				$out[] = $html . '</' . $tag . '>';
				continue;
			}

			// Paragraph: lines until a blank line or another block.
			$para = array();
			while ( $i < $count && '' !== trim( $lines[ $i ] ) && 1 !== preg_match( '/^\s{0,3}(#{1,6}\s|>|```|~~~|([-*_])(\s*\2){2,}\s*$)|^(\s*)([-*+]|\d+[.)])\s+/', $lines[ $i ] ) ) {
				$para[] = $lines[ $i ];
				++$i;
			}
			if ( array() === $para ) {
				$para[] = $line;
				++$i;
			}
			$joined = '';
			foreach ( $para as $index => $text ) {
				$hard    = 1 === preg_match( '/( {2,}|\\\\)$/', $text );
				$joined .= self::inline( rtrim( $text, ' \\' ) ) . ( $index < count( $para ) - 1 ? ( $hard ? '<br />' : ' ' ) : '' );
			}
			$out[] = '<p>' . $joined . '</p>';
		}

		return implode( "\n", $out );
	}

	/**
	 * Width of a leading indent.
	 *
	 * @param string $space Spaces.
	 */
	private static function indent( string $space ): int {
		return strlen( $space );
	}

	/**
	 * Inline Markdown to HTML (escaped first).
	 *
	 * @param string $text Text.
	 */
	private static function inline( string $text ): string {
		$codes = array();
		$text  = (string) preg_replace_callback(
			'/`([^`]+)`/',
			static function ( array $m ) use ( &$codes ): string {
				$codes[] = '<code>' . esc_html( $m[1] ) . '</code>';
				return "\x1A" . ( count( $codes ) - 1 ) . "\x1A";
			},
			$text
		);
		$text  = esc_html( $text );
		$text  = (string) preg_replace_callback(
			'/!\[([^\]]*)\]\(([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\)/',
			static fn( array $m ): string => '<img src="' . esc_url( html_entity_decode( $m[2] ) ) . '" alt="' . esc_attr( html_entity_decode( $m[1] ) ) . '" />',
			$text
		);
		$text  = (string) preg_replace_callback(
			'/\[([^\]]+)\]\(([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\)/',
			static fn( array $m ): string => '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '">' . $m[1] . '</a>',
			$text
		);
		$text  = (string) preg_replace( '/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/', '<strong>$2</strong>', $text );
		$text  = (string) preg_replace( '/(?<![\w*])(\*|_)(?=\S)(.+?)(?<=\S)\1(?![\w*])/', '<em>$2</em>', $text );
		$text  = (string) preg_replace( '/~~(?=\S)(.+?)(?<=\S)~~/', '<s>$1</s>', $text );

		return (string) preg_replace_callback( "/\x1A(\d+)\x1A/", static fn( array $m ): string => $codes[ (int) $m[1] ] ?? '', $text );
	}

	/**
	 * An editor doc as Markdown.
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	public static function doc_to_markdown( array $doc ): string {
		$blocks = array();
		foreach ( is_array( $doc['content'] ?? null ) ? $doc['content'] : array() as $node ) {
			if ( is_array( $node ) ) {
				$blocks[] = self::block_markdown( $node, '' );
			}
		}

		return trim( implode( "\n\n", array_filter( $blocks, static fn( string $b ): bool => '' !== $b ) ) ) . "\n";
	}

	/**
	 * One block as Markdown.
	 *
	 * @param array<string, mixed> $node   Node.
	 * @param string               $indent Indent for nested lists.
	 */
	private static function block_markdown( array $node, string $indent ): string {
		$type     = (string) ( $node['type'] ?? '' );
		$children = is_array( $node['content'] ?? null ) ? $node['content'] : array();
		$attrs    = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();

		switch ( $type ) {
			case 'heading':
				return str_repeat( '#', max( 1, min( 6, (int) ( $attrs['level'] ?? 2 ) ) ) ) . ' ' . self::inline_markdown( $children );
			case 'paragraph':
				return self::inline_markdown( $children );
			case 'bulletList':
			case 'orderedList':
				$lines = array();
				$n     = (int) ( $attrs['start'] ?? 1 );
				foreach ( $children as $item ) {
					$marker = 'orderedList' === $type ? ( $n++ ) . '. ' : '- ';
					$parts  = array();
					foreach ( is_array( $item['content'] ?? null ) ? $item['content'] : array() as $child ) {
						$parts[] = self::block_markdown( $child, $indent . '  ' );
					}
					$lines[] = $indent . $marker . ltrim( implode( "\n" . $indent . '  ', $parts ) );
				}
				return implode( "\n", $lines );
			case 'blockquote':
				$inner = array();
				foreach ( $children as $child ) {
					$inner[] = self::block_markdown( $child, '' );
				}
				return '> ' . str_replace( "\n", "\n> ", implode( "\n\n", $inner ) );
			case 'codeBlock':
				return '```' . (string) ( $attrs['language'] ?? '' ) . "\n" . self::plain( $children ) . "\n```";
			case 'horizontalRule':
				return '---';
			case 'image':
				return '![' . (string) ( $attrs['alt'] ?? '' ) . '](' . (string) ( $attrs['src'] ?? '' ) . ')';
			default:
				$inner = array();
				foreach ( $children as $child ) {
					if ( is_array( $child ) ) {
						$inner[] = 'text' === ( $child['type'] ?? '' ) ? self::inline_markdown( array( $child ) ) : self::block_markdown( $child, $indent );
					}
				}
				return implode( "\n\n", $inner );
		}
	}

	/**
	 * Inline nodes as Markdown.
	 *
	 * @param array<int, mixed> $nodes Inline nodes.
	 */
	private static function inline_markdown( array $nodes ): string {
		$out = '';
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( 'hardBreak' === ( $node['type'] ?? '' ) ) {
				$out .= "  \n";
				continue;
			}
			if ( 'text' !== ( $node['type'] ?? '' ) ) {
				continue;
			}
			$text = (string) ( $node['text'] ?? '' );
			foreach ( is_array( $node['marks'] ?? null ) ? $node['marks'] : array() as $mark ) {
				$kind = is_array( $mark ) ? (string) ( $mark['type'] ?? '' ) : '';
				$text = match ( $kind ) {
					'bold' => '**' . $text . '**',
					'italic' => '*' . $text . '*',
					'strike' => '~~' . $text . '~~',
					'code' => '`' . $text . '`',
					'link' => '[' . $text . '](' . (string) ( $mark['attrs']['href'] ?? '' ) . ')',
					default => $text,
				};
			}
			$out .= $text;
		}

		return $out;
	}

	/**
	 * Text of nodes without marks.
	 *
	 * @param array<int, mixed> $nodes Nodes.
	 */
	private static function plain( array $nodes ): string {
		$out = '';
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) ) {
				$out .= 'text' === ( $node['type'] ?? '' ) ? (string) ( $node['text'] ?? '' ) : self::plain( is_array( $node['content'] ?? null ) ? $node['content'] : array() );
			}
		}

		return $out;
	}
}
