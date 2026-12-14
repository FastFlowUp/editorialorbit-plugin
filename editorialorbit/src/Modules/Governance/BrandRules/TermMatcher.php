<?php
/**
 * Finds blocked and preferred terms in text, locally and without AI (EO-SET-015, EO-AI-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules;

defined( 'ABSPATH' ) || exit;

/**
 * Whole words, case-insensitive, Unicode-aware: "Cheap" matches "cheap" but not "cheapest"
 * (TC-SET-015f). Spaces inside a phrase match any run of white space. A match keeps the
 * text as written (`quote`), the field it was found in and its character offset.
 *
 * @phpstan-type TermMatch array{term: string, reason: string, replacement: string, field: string, quote: string, offset: int, source: string}
 */
final class TermMatcher {

	/**
	 * Most matches reported per term and field.
	 */
	public const MAX_PER_TERM = 20;

	/**
	 * The regex for a term.
	 *
	 * @param string $term Term.
	 */
	public static function pattern( string $term ): string {
		$words = preg_split( '/\s+/u', trim( $term ) );
		$parts = array_map( static fn( string $word ): string => preg_quote( $word, '/' ), is_array( $words ) ? $words : array() );

		return '/(?<![\p{L}\p{N}_])' . implode( '\s+', $parts ) . '(?![\p{L}\p{N}_])/iu';
	}

	/**
	 * Every match of the terms in the fields.
	 *
	 * @param array<string, string>                                          $fields Field key => plain text.
	 * @param list<array{term: string, reason: string, replacement: string}> $terms  Terms.
	 * @param string                                                         $source `blocked_term` or `preferred_term`.
	 * @return list<TermMatch>
	 */
	public static function find( array $fields, array $terms, string $source = 'blocked_term' ): array {
		$matches = array();
		foreach ( $terms as $term ) {
			if ( '' === trim( $term['term'] ) ) {
				continue;
			}
			$pattern = self::pattern( $term['term'] );
			foreach ( $fields as $field => $text ) {
				if ( '' === $text || ! preg_match_all( $pattern, $text, $found, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				foreach ( array_slice( $found[0], 0, self::MAX_PER_TERM ) as $hit ) {
					$matches[] = array(
						'term'        => $term['term'],
						'reason'      => $term['reason'],
						'replacement' => $term['replacement'],
						'field'       => (string) $field,
						'quote'       => (string) $hit[0],
						'offset'      => mb_strlen( substr( $text, 0, (int) $hit[1] ) ),
						'source'      => $source,
					);
				}
			}
		}

		return $matches;
	}

	/**
	 * One line per term (the first match), for warnings: `{term, reason, replacement, count,
	 * fields[], quote}`.
	 *
	 * @param array $matches Matches.
	 * @phpstan-param list<TermMatch> $matches
	 * @return list<array{term: string, reason: string, replacement: string, count: int, fields: list<string>, quote: string}>
	 */
	public static function summarise( array $matches ): array {
		$lines = array();
		foreach ( $matches as $match ) {
			$key = BrandTermsRepository::normalize( $match['term'] );
			if ( ! isset( $lines[ $key ] ) ) {
				$lines[ $key ] = array(
					'term'        => $match['term'],
					'reason'      => $match['reason'],
					'replacement' => $match['replacement'],
					'count'       => 0,
					'fields'      => array(),
					'quote'       => $match['quote'],
				);
			}
			++$lines[ $key ]['count'];
			if ( ! in_array( $match['field'], $lines[ $key ]['fields'], true ) ) {
				$lines[ $key ]['fields'][] = $match['field'];
			}
		}

		return array_values( $lines );
	}
}
