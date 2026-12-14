<?php
/**
 * AI search readiness: eight rule checks on the editor content (M4-T36, EO-AI-012,
 * analytics.md §13, R621).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Geo;

use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Pure PHP on the ProseMirror doc: no AI module, no external request. Each check returns
 * `{id, label, rating: pass|improve|fail, advice, weight, ranges: [[from, to]], highlights}`
 * where `ranges` are doc positions and `highlights` short quotes of those passages, which the
 * editor finds and highlights. Score = Σ weight × (1 pass, 0.5 improve,
 * 0 fail), weights re-normalised to 100; bands Good ≥ 80, OK 50–79, Needs work < 50.
 *
 * The `eorb_geo_checks` filter changes the list (weights, extra checks, removals).
 *
 * @phpstan-type GeoCheck array{id: string, label: string, rating: string, advice: string, weight: int|float, ranges: list<array{0: int, 1: int}>, highlights?: list<string>}
 * @phpstan-type GeoResult array{score: int, band: string, checks: list<array<string, mixed>>, words: int}
 */
class GeoScorer {

	public const PASS    = 'pass';
	public const IMPROVE = 'improve';
	public const FAIL    = 'fail';

	/**
	 * Words that open a question heading (English; `eorb_geo_question_words` adds others).
	 */
	private const QUESTION_WORDS = array( 'how', 'what', 'why', 'when', 'where', 'which', 'who', 'can', 'does', 'do', 'is', 'are', 'should', 'will' );

	/**
	 * Score a task's content.
	 *
	 * @param Content $content Content.
	 * @param Task    $task    Task.
	 * @return array GeoResult.
	 * @phpstan-return GeoResult
	 */
	public function score( Content $content, Task $task ): array {
		$blocks = self::blocks( $content->doc );
		$words  = array_sum( array_column( $blocks, 'words' ) );
		$post   = null === $task->post_id ? null : get_post( $task->post_id );
		$post   = $post instanceof WP_Post ? $post : null;

		$checks = array(
			$this->short_answer( $blocks ),
			$this->question_headings( $blocks, $words ),
			$this->easy_to_scan( $blocks, $words ),
			$this->sources( $blocks, $words ),
			$this->structured_data( $blocks, $task ),
			$this->author( $post ),
			$this->fresh( $post ),
			$this->search_meta( $content ),
		);

		/**
		 * Filters the AI search readiness checks of a task (analytics.md §13): change weights
		 * (they are re-normalised to 100), add or remove checks. Each check is
		 * `{id, label, rating: pass|improve|fail, advice, weight, ranges}`.
		 *
		 * @param array   $checks  Checks.
		 * @param Content $content Content.
		 * @param Task    $task    Task.
		 */
		$filtered = apply_filters( 'eorb_geo_checks', $checks, $content, $task );
		$list     = is_array( $filtered ) ? $filtered : $checks; // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
		$checks   = array_values( array_filter( $list, static fn( $check ): bool => is_array( $check ) && isset( $check['id'], $check['rating'], $check['weight'] ) ) );

		$checks = array_map( static fn( array $check ): array => $check + array( 'highlights' => self::quotes( $blocks, (array) ( $check['ranges'] ?? array() ) ) ), $checks );

		$total = (float) array_sum( array_map( static fn( array $check ): float => max( 0.0, (float) $check['weight'] ), $checks ) );
		$got   = 0.0;
		foreach ( $checks as $check ) {
			$factor = self::PASS === $check['rating'] ? 1.0 : ( self::IMPROVE === $check['rating'] ? 0.5 : 0.0 );
			$got   += max( 0.0, (float) $check['weight'] ) * $factor;
		}
		$score = $total > 0 ? (int) round( $got / $total * 100 ) : 0;

		return array(
			'score'  => $score,
			'band'   => self::band( $score ),
			'checks' => $checks,
			'words'  => (int) $words,
		);
	}

	/**
	 * Quotes the editor can find and highlight for ranges (`setHighlights`, `revealText`):
	 * the first sentence, at most 80 characters, of each block a range starts in.
	 *
	 * @param list<array<string, mixed>> $blocks Blocks.
	 * @param array<int, mixed>          $ranges Ranges.
	 * @return list<string>
	 */
	private static function quotes( array $blocks, array $ranges ): array {
		$out = array();
		foreach ( $ranges as $range ) {
			if ( ! is_array( $range ) || ! isset( $range[0] ) ) {
				continue;
			}
			foreach ( $blocks as $block ) {
				if ( $block['from'] === (int) $range[0] && '' !== $block['text'] ) {
					$text  = (string) strtok( (string) $block['text'], "\n" );
					$first = preg_split( '/(?<=[.!?])\s/u', $text, 2 );
					$out[] = mb_substr( trim( is_array( $first ) ? (string) $first[0] : $text ), 0, 80 );
					break;
				}
			}
		}

		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * `good` (≥ 80), `ok` (50–79) or `needs_work`.
	 *
	 * @param int $score Score.
	 */
	public static function band( int $score ): string {
		if ( $score >= 80 ) {
			return 'good';
		}

		return $score >= 50 ? 'ok' : 'needs_work';
	}

	/**
	 * Top-level blocks with their doc range, text, word count and links.
	 *
	 * @param array<string, mixed> $doc Doc.
	 * @return list<array{type: string, level: int, from: int, to: int, text: string, words: int, links: list<string>}>
	 */
	public static function blocks( array $doc ): array {
		$out = array();
		$pos = 0;
		foreach ( is_array( $doc['content'] ?? null ) ? $doc['content'] : array() as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$size  = self::size( $node );
			$links = array();
			$text  = trim( self::text( $node, $links ) );
			$out[] = array(
				'type'  => (string) ( $node['type'] ?? '' ),
				'level' => (int) ( $node['attrs']['level'] ?? 0 ),
				'from'  => $pos,
				'to'    => $pos + $size,
				'text'  => $text,
				'words' => self::count_words( $text ),
				'links' => $links,
			);
			$pos  += $size;
		}

		return $out;
	}

	/**
	 * A node's size in ProseMirror positions (text in UTF-16 code units, leaves 1, others
	 * their content plus 2).
	 *
	 * @param array<string, mixed> $node Node.
	 */
	public static function size( array $node ): int {
		$type = (string) ( $node['type'] ?? '' );
		if ( 'text' === $type ) {
			return (int) ( strlen( (string) mb_convert_encoding( (string) ( $node['text'] ?? '' ), 'UTF-16LE', 'UTF-8' ) ) / 2 );
		}
		$children = is_array( $node['content'] ?? null ) ? $node['content'] : null;
		if ( null === $children ) {
			return in_array( $type, array( 'paragraph', 'heading', 'codeBlock' ), true ) ? 2 : 1;
		}
		$size = 2;
		foreach ( $children as $child ) {
			$size += is_array( $child ) ? self::size( $child ) : 0;
		}

		return $size;
	}

	/**
	 * A node's plain text; collects link targets.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param array<int, string>   $links Links found.
	 */
	private static function text( array $node, array &$links ): string {
		if ( 'text' === ( $node['type'] ?? '' ) ) {
			foreach ( is_array( $node['marks'] ?? null ) ? $node['marks'] : array() as $mark ) {
				if ( is_array( $mark ) && 'link' === ( $mark['type'] ?? '' ) && is_string( $mark['attrs']['href'] ?? null ) ) {
					$links[] = $mark['attrs']['href'];
				}
			}

			return (string) ( $node['text'] ?? '' );
		}
		$out = '';
		foreach ( is_array( $node['content'] ?? null ) ? $node['content'] : array() as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$inline = in_array( $child['type'] ?? '', array( 'text', 'hardBreak' ), true );
			$piece  = 'hardBreak' === ( $child['type'] ?? '' ) ? "\n" : self::text( $child, $links );
			$out   .= ( $inline || '' === $out ? '' : ' ' ) . $piece;
		}

		return $out;
	}

	/**
	 * Words in a text, as the editor's strip counts them.
	 *
	 * @param string $text Text.
	 */
	private static function count_words( string $text ): int {
		$parts = '' === trim( $text ) ? array() : preg_split( '/\s+/u', trim( $text ) );

		return is_array( $parts ) ? count( $parts ) : 0;
	}

	/**
	 * One check.
	 *
	 * @param string                      $id     ID.
	 * @param string                      $label  Label.
	 * @param string                      $rating Rating.
	 * @param string                      $advice Advice.
	 * @param int                         $weight Weight.
	 * @param list<array{0: int, 1: int}> $ranges Ranges.
	 * @return array GeoCheck.
	 * @phpstan-return GeoCheck
	 */
	private static function check( string $id, string $label, string $rating, string $advice, int $weight, array $ranges = array() ): array {
		return array(
			'id'     => $id,
			'label'  => $label,
			'rating' => $rating,
			'advice' => $advice,
			'weight' => $weight,
			'ranges' => $ranges,
		);
	}

	/**
	 * 1. Short answer first: the first block before any heading is a 25–80-word paragraph.
	 *
	 * @param list<array<string, mixed>> $blocks Blocks.
	 * @phpstan-return GeoCheck
	 */
	private function short_answer( array $blocks ): array {
		$label = __( 'Short answer first', 'editorialorbit' );
		$first = null;
		$after = null;
		foreach ( $blocks as $block ) {
			if ( '' === $block['text'] ) {
				continue;
			}
			if ( 'heading' === $block['type'] ) {
				if ( null === $first ) {
					$after = 'heading';
				}
				continue;
			}
			if ( 'paragraph' === $block['type'] ) {
				$first = $block;
			}
			break;
		}
		if ( null === $first ) {
			return self::check( 'short_answer', $label, self::FAIL, __( 'Start with a paragraph of 25 to 80 words that answers the main question.', 'editorialorbit' ), 20 );
		}
		$range = array( array( $first['from'], $first['to'] ) );
		$words = (int) $first['words'];
		if ( $words >= 25 && $words <= 80 && null === $after ) {
			return self::check( 'short_answer', $label, self::PASS, __( 'The first paragraph answers in a few sentences.', 'editorialorbit' ), 20, $range );
		}
		if ( ( $words >= 25 && $words <= 80 ) || ( $words > 80 && $words <= 150 ) ) {
			return self::check( 'short_answer', $label, self::IMPROVE, __( 'Put a 25 to 80-word answer at the very top, before the first subheading.', 'editorialorbit' ), 20, $range );
		}

		return self::check( 'short_answer', $label, self::FAIL, __( 'Start with a paragraph of 25 to 80 words that answers the main question.', 'editorialorbit' ), 20, $range );
	}

	/**
	 * Whether a heading reads as a question.
	 *
	 * @param string $text Heading text.
	 */
	private static function is_question( string $text ): bool {
		$text = trim( $text );
		if ( '' === $text ) {
			return false;
		}
		if ( str_ends_with( $text, '?' ) ) {
			return true;
		}
		/**
		 * Filters the words that open a question heading (AI search readiness).
		 *
		 * @param list<string> $words Lower-case words.
		 */
		$words = (array) apply_filters( 'eorb_geo_question_words', self::QUESTION_WORDS );
		$first = mb_strtolower( (string) strtok( $text, " \t" ) );

		return in_array( $first, array_map( 'strval', $words ), true );
	}

	/**
	 * 2. Question subheadings (level 2–3): ≥ 2 in posts over 600 words.
	 *
	 * @param list<array<string, mixed>> $blocks Blocks.
	 * @param int                        $words  Words.
	 * @phpstan-return GeoCheck
	 */
	private function question_headings( array $blocks, int $words ): array {
		$label  = __( 'Question subheadings', 'editorialorbit' );
		$ranges = array();
		foreach ( $blocks as $block ) {
			if ( 'heading' === $block['type'] && in_array( $block['level'], array( 2, 3 ), true ) && self::is_question( (string) $block['text'] ) ) {
				$ranges[] = array( $block['from'], $block['to'] );
			}
		}
		$count = count( $ranges );
		if ( $words <= 600 || $count >= 2 ) {
			return self::check( 'question_headings', $label, self::PASS, __( 'Subheadings ask the questions readers search for.', 'editorialorbit' ), 10, $ranges );
		}
		if ( 1 === $count ) {
			return self::check( 'question_headings', $label, self::IMPROVE, __( 'Turn one more subheading into a question people ask.', 'editorialorbit' ), 10, $ranges );
		}

		return self::check( 'question_headings', $label, self::FAIL, __( 'Phrase at least two subheadings as questions people ask.', 'editorialorbit' ), 10 );
	}

	/**
	 * 3. Easy to scan: ≤ 350 words between headings, and a list or table over 800 words.
	 *
	 * @param list<array<string, mixed>> $blocks Blocks.
	 * @param int                        $words  Words.
	 * @phpstan-return GeoCheck
	 */
	private function easy_to_scan( array $blocks, int $words ): array {
		$label    = __( 'Easy to scan', 'editorialorbit' );
		$long     = array();
		$has_list = false;
		$sections = array();
		$current  = null;
		foreach ( $blocks as $block ) {
			if ( in_array( $block['type'], array( 'bulletList', 'orderedList', 'table' ), true ) ) {
				$has_list = true;
			}
			if ( 'heading' === $block['type'] ) {
				if ( null !== $current ) {
					$sections[] = $current;
				}
				$current = null;
				continue;
			}
			$current = null === $current
				? array( (int) $block['from'], (int) $block['to'], (int) $block['words'] )
				: array( $current[0], (int) $block['to'], $current[2] + (int) $block['words'] );
		}
		if ( null !== $current ) {
			$sections[] = $current;
		}
		foreach ( $sections as $section ) {
			if ( $section[2] > 350 ) {
				$long[] = array( $section[0], $section[1] );
			}
		}
		$gaps_ok = array() === $long;
		$list_ok = $words <= 800 || $has_list;
		if ( $gaps_ok && $list_ok ) {
			return self::check( 'easy_to_scan', $label, self::PASS, __( 'Short sections and a list or table make it easy to scan.', 'editorialorbit' ), 15 );
		}
		$advice = $gaps_ok
			? __( 'Add a list or table to a post this long.', 'editorialorbit' )
			: __( 'Break sections over 350 words up with subheadings.', 'editorialorbit' );

		return self::check( 'easy_to_scan', $label, $gaps_ok || $list_ok ? self::IMPROVE : self::FAIL, $gaps_ok || $list_ok ? $advice : __( 'Break long sections up with subheadings and add a list or table.', 'editorialorbit' ), 15, $long );
	}

	/**
	 * 4. Sources cited: ≥ 1 external link per 500 words and no unlinked statistic.
	 *
	 * @param list<array<string, mixed>> $blocks Blocks.
	 * @param int                        $words  Words.
	 * @phpstan-return GeoCheck
	 */
	private function sources( array $blocks, int $words ): array {
		$label    = __( 'Sources cited', 'editorialorbit' );
		$own      = array_filter( array( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$external = 0;
		$unlinked = array();
		foreach ( $blocks as $block ) {
			$block_external = 0;
			foreach ( $block['links'] as $href ) {
				$host = (string) wp_parse_url( $href, PHP_URL_HOST );
				if ( '' !== $host && ! in_array( $host, $own, true ) ) {
					++$block_external;
				}
			}
			$external += $block_external;
			if ( 'paragraph' === $block['type'] && 0 === $block_external && 1 === preg_match( '/\d\s?%|\baccording to\b|\bstudy\b|\bsurvey\b/iu', (string) $block['text'] ) ) {
				$unlinked[] = array( $block['from'], $block['to'] );
			}
		}
		$needed   = max( 1, (int) ceil( $words / 500 ) );
		$links_ok = $words < 50 || $external >= $needed;
		$stats_ok = array() === $unlinked;
		if ( $links_ok && $stats_ok ) {
			return self::check( 'sources_cited', $label, self::PASS, __( 'Claims link to their sources.', 'editorialorbit' ), 15 );
		}
		if ( $links_ok || $stats_ok ) {
			return self::check(
				'sources_cited',
				$label,
				self::IMPROVE,
				$stats_ok
					/* translators: %d: number of links. */
					? sprintf( _n( 'Link to at least %d outside source.', 'Link to at least %d outside sources.', $needed, 'editorialorbit' ), $needed )
					: __( 'Link the figures and studies you quote to where they come from.', 'editorialorbit' ),
				15,
				$unlinked
			);
		}

		return self::check( 'sources_cited', $label, self::FAIL, __( 'Link to outside sources, especially for figures and studies.', 'editorialorbit' ), 15, $unlinked );
	}

	/**
	 * 5. Structured data: an SEO plugin that outputs Article schema on every place the post
	 * goes (this site: Yoast SEO or Rank Math; connected sites through `eorb_geo_target_schema`).
	 *
	 * @param list<array<string, mixed>> $blocks Blocks.
	 * @param Task                       $task   Task.
	 * @phpstan-return GeoCheck
	 */
	private function structured_data( array $blocks, Task $task ): array {
		unset( $blocks );
		$label = __( 'Structured data', 'editorialorbit' );
		$here  = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' );
		/**
		 * Filters whether each place a task goes outputs Article schema: a list of booleans,
		 * this site first. Sites adds connected sites from their last health check.
		 *
		 * @param list<bool> $targets Targets.
		 * @param Task       $task    Task.
		 */
		$targets = array_values( (array) apply_filters( 'eorb_geo_target_schema', array( $here ), $task ) );
		$with    = count( array_filter( $targets ) );
		if ( count( $targets ) === $with && $with > 0 ) {
			return self::check( 'structured_data', $label, self::PASS, __( 'An SEO plugin adds Article structured data where this is published.', 'editorialorbit' ), 15 );
		}
		if ( $with > 0 ) {
			return self::check( 'structured_data', $label, self::IMPROVE, __( 'Some sites this goes to have no SEO plugin that adds structured data.', 'editorialorbit' ), 15 );
		}

		return self::check( 'structured_data', $label, self::FAIL, __( 'Install Yoast SEO or Rank Math so pages carry Article structured data.', 'editorialorbit' ), 15 );
	}

	/**
	 * 6. Author shown: the post author has a biography.
	 *
	 * @param WP_Post|null $post Post.
	 * @phpstan-return GeoCheck
	 */
	private function author( ?WP_Post $post ): array {
		$label = __( 'Author shown', 'editorialorbit' );
		$bio   = null === $post ? '' : trim( (string) get_the_author_meta( 'description', (int) $post->post_author ) );

		return '' !== $bio
			? self::check( 'author_shown', $label, self::PASS, __( 'The author has a biography.', 'editorialorbit' ), 10 )
			: self::check( 'author_shown', $label, self::FAIL, __( 'Add a short biography to the author’s profile.', 'editorialorbit' ), 10 );
	}

	/**
	 * 7. Fresh: drafts pass; published posts changed within 12 months (24 to improve).
	 *
	 * @param WP_Post|null $post Post.
	 * @phpstan-return GeoCheck
	 */
	private function fresh( ?WP_Post $post ): array {
		$label = __( 'Fresh', 'editorialorbit' );
		if ( null === $post || 'publish' !== $post->post_status ) {
			return self::check( 'fresh', $label, self::PASS, __( 'Not published yet.', 'editorialorbit' ), 10 );
		}
		$age = time() - (int) strtotime( $post->post_modified_gmt . ' UTC' );
		if ( $age <= YEAR_IN_SECONDS ) {
			return self::check( 'fresh', $label, self::PASS, __( 'Updated within the last year.', 'editorialorbit' ), 10 );
		}
		if ( $age <= 2 * YEAR_IN_SECONDS ) {
			return self::check( 'fresh', $label, self::IMPROVE, __( 'Last updated over a year ago. Check the facts are still right.', 'editorialorbit' ), 10 );
		}

		return self::check( 'fresh', $label, self::FAIL, __( 'Last updated over two years ago. Refresh it.', 'editorialorbit' ), 10 );
	}

	/**
	 * 8. Search title and description set.
	 *
	 * @param Content $content Content.
	 * @phpstan-return GeoCheck
	 */
	private function search_meta( Content $content ): array {
		$label = __( 'Search title and description', 'editorialorbit' );
		$set   = count(
			array_filter(
				array(
					trim( (string) ( $content->seo['title'] ?? '' ) ),
					trim( (string) ( $content->seo['description'] ?? '' ) ),
				),
				static fn( string $value ): bool => '' !== $value
			)
		);
		if ( 2 === $set ) {
			return self::check( 'search_meta', $label, self::PASS, __( 'Both are set.', 'editorialorbit' ), 5 );
		}

		return 1 === $set
			? self::check( 'search_meta', $label, self::IMPROVE, __( 'Set both the search title and the description in the SEO panel.', 'editorialorbit' ), 5 )
			: self::check( 'search_meta', $label, self::FAIL, __( 'Set a search title and description in the SEO panel.', 'editorialorbit' ), 5 );
	}
}
