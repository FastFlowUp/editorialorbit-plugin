<?php
/**
 * Get AI tips for AI search readiness (EO-AI-012, M4-T38).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Features;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile;
use EditorialOrbit\Modules\Ai\Schemas;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * From the post's own text: a short answer-first paragraph (25–80 words), question subheadings
 * and up to 5 question-and-answer pairs (analytics.md §13). The title, headings, body text and
 * the IDs of the failing readiness checks are sent (feature `geo_tips`); the result is only a
 * suggestion: the person adds what they want in the editor (EO-AI-009).
 */
final class GeoTips {

	/**
	 * Readiness check IDs the prompt may name (GeoScorer).
	 */
	public const CHECKS = array( 'short_answer', 'question_headings', 'easy_to_scan', 'sources_cited', 'structured_data', 'author_shown', 'fresh', 'search_meta' );

	/**
	 * Build it.
	 *
	 * @param AiRunner          $runner Runner.
	 * @param BrandVoiceProfile $voice  Brand voice.
	 */
	public function __construct( private AiRunner $runner, private BrandVoiceProfile $voice ) {
	}

	/**
	 * Tips.
	 *
	 * @param string        $title         Title.
	 * @param string        $html          The draft.
	 * @param array<string> $failed_checks Failing check IDs.
	 * @param int|null      $task_id       Task.
	 * @param int|null      $post_id       Post.
	 * @return array{summary: string, question_headings: list<string>, faq: list<array{q: string, a: string}>}
	 * @throws RestError `400 eorb_too_short` and the runner's errors.
	 */
	public function run( string $title, string $html, array $failed_checks, ?int $task_id = null, ?int $post_id = null ): array {
		$text = Prompt::text( $html );
		if ( Prompt::words( $text ) < Seo::MIN_WORDS ) {
			throw new RestError( 'eorb_too_short', __( 'Write at least 100 words to get suggestions.', 'editorialorbit' ), 400 );
		}
		$failed   = array_values( array_intersect( self::CHECKS, array_map( 'strval', $failed_checks ) ) );
		$headings = Prompt::headings( $html );

		$result = $this->runner->run(
			'geo_tips',
			Prompt::system(
				'Help this post get quoted in AI answers (ChatGPT, Perplexity, Google AI Overviews). From the text only: write a short answer-first summary paragraph of 25 to 80 words that answers the title\'s question directly; suggest up to 5 subheadings phrased as the questions readers ask; and up to 5 question-and-answer pairs whose answers come from the text. Never add facts that are not in the text.',
				$this->voice->prompt( 'geo_tips' )
			),
			'Title: ' . $title . "\n"
				. ( array() !== $headings ? "Headings:\n- " . implode( "\n- ", $headings ) . "\n" : '' )
				. ( array() !== $failed ? 'Checks to fix: ' . implode( ', ', $failed ) . "\n" : '' )
				. "\n" . Prompt::document( Prompt::limit( $text, 'geo_tips' ) ),
			Schemas::get( 'eorb_geo_tips' ),
			'eorb_geo_tips',
			array(
				'task_id'       => $task_id,
				'post_id'       => $post_id,
				'max_tokens'    => 2048,
				'model_feature' => 'seo',
			)
		);

		$data = $result->data;
		$faq  = array();
		foreach ( (array) ( $data['faq'] ?? array() ) as $pair ) {
			$q = trim( (string) ( $pair['q'] ?? '' ) );
			$a = trim( (string) ( $pair['a'] ?? '' ) );
			if ( '' !== $q && '' !== $a ) {
				$faq[] = array(
					'q' => $q,
					'a' => $a,
				);
			}
		}

		return array(
			'summary'           => trim( (string) ( $data['summary'] ?? '' ) ),
			'question_headings' => array_slice( array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) ( $data['question_headings'] ?? array() ) ) ) ) ), 0, 5 ),
			'faq'               => array_slice( $faq, 0, 5 ),
		);
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
