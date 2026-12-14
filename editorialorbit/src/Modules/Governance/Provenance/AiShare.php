<?php
/**
 * The share of a doc's text under the invisible AI mark (EO-AI-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Provenance;

defined( 'ABSPATH' ) || exit;

/**
 * Accepted AI text in the body carries the `eoAi` mark (`{pid}`); human edits inside it
 * remove the mark from what they change, so the share shrinks (TC-AI-015b). The mark never
 * reaches `post_content`: ContentSync strips it (WF rule 13).
 */
final class AiShare {

	/**
	 * `[marked characters, all characters]` of a doc.
	 *
	 * @param array<string, mixed> $doc Doc.
	 * @return array{0: int, 1: int}
	 */
	public static function count( array $doc ): array {
		$marked = 0;
		$all    = 0;
		$walk   = static function ( array $node ) use ( &$walk, &$marked, &$all ): void {
			if ( 'text' === ( $node['type'] ?? '' ) && is_string( $node['text'] ?? null ) ) {
				$length = mb_strlen( $node['text'] );
				$all   += $length;
				foreach ( is_array( $node['marks'] ?? null ) ? $node['marks'] : array() as $mark ) {
					if ( is_array( $mark ) && 'eoAi' === ( $mark['type'] ?? '' ) ) {
						$marked += $length;
						break;
					}
				}
				return;
			}
			foreach ( is_array( $node['content'] ?? null ) ? $node['content'] : array() as $child ) {
				if ( is_array( $child ) ) {
					$walk( $child );
				}
			}
		};
		$walk( $doc );

		return array( $marked, $all );
	}

	/**
	 * The percent of marked text, rounded.
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	public static function percent( array $doc ): int {
		[ $marked, $all ] = self::count( $doc );

		return $all > 0 ? (int) round( $marked * 100 / $all ) : 0;
	}
}
