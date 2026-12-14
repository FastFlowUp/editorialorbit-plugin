<?php
/**
 * The plain text of an editor doc (ProseMirror JSON).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

defined( 'ABSPATH' ) || exit;

/**
 * Text nodes joined, one line per block. Text inside a pending insertion (`eoInsertion`) is
 * left out, as it isn't in the post yet (EO-WF-026).
 */
final class DocText {

	/**
	 * The text of a doc.
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	public static function of( array $doc ): string {
		$lines = array();
		self::walk( $doc, $lines );

		return trim( implode( "\n", array_filter( array_map( 'trim', $lines ), static fn( string $line ): bool => '' !== $line ) ) );
	}

	/**
	 * Collect text, starting a line at each block.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array                $lines Lines so far.
	 * @phpstan-param list<string> $lines
	 */
	private static function walk( array $node, array &$lines ): void {
		if ( 'text' === ( $node['type'] ?? '' ) ) {
			foreach ( (array) ( $node['marks'] ?? array() ) as $mark ) {
				if ( is_array( $mark ) && 'eoInsertion' === ( $mark['type'] ?? '' ) ) {
					return;
				}
			}
			$index           = array() === $lines ? 0 : count( $lines ) - 1;
			$lines[ $index ] = ( $lines[ $index ] ?? '' ) . ( is_string( $node['text'] ?? null ) ? $node['text'] : '' );
			return;
		}
		if ( 'hardBreak' === ( $node['type'] ?? '' ) ) {
			$lines[] = '';
			return;
		}
		$children = is_array( $node['content'] ?? null ) ? $node['content'] : array();
		if ( 'doc' !== ( $node['type'] ?? 'doc' ) ) {
			$lines[] = '';
		}
		foreach ( $children as $child ) {
			if ( is_array( $child ) ) {
				self::walk( $child, $lines );
			}
		}
	}
}
