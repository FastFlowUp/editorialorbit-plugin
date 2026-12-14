<?php
/**
 * Learn the brand voice from 3–5 sample posts (EO-AI-013, R54c).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\BrandVoice;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Ai\AiTab;
use EditorialOrbit\Modules\Ai\Features\Prompt;
use EditorialOrbit\Modules\Ai\Schemas;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Only the picked posts' titles and text go out, at most 6,000 words in total, trimmed evenly
 * (each post gets the same share; a shorter post's unused share goes to the others). Each post
 * must be published, readable by the person and at least 300 words. The answer is a set of
 * suggestions: tone words from the fixed list only, an audience line, do and don't lines and up
 * to 20 preferred terms. Nothing is saved here: accepted parts go through `PUT /ai/brand-voice`.
 */
final class VoiceLearner {

	public const MIN_POSTS = 3;
	public const MAX_POSTS = 5;
	public const MIN_WORDS = 300;
	public const MAX_WORDS = 6000;

	/**
	 * Build it.
	 *
	 * @param AiRunner $runner Runner.
	 */
	public function __construct( private AiRunner $runner ) {
	}

	/**
	 * Suggestions from the posts.
	 *
	 * @param array $post_ids Posts.
	 * @phpstan-param list<int> $post_ids
	 * @return array{suggestions: array{tone: list<string>, audience: string, do: list<string>, dont: list<string>, preferred_terms: list<array{term: string, replacement: string}>}, usage: array<string, mixed>}
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_post_too_short` and the runner's errors.
	 */
	public function learn( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_map( 'intval', $post_ids ) ) );
		if ( count( $post_ids ) < self::MIN_POSTS || count( $post_ids ) > self::MAX_POSTS ) {
			throw new RestError( 'rest_invalid_param', __( 'Pick 3 to 5 posts.', 'editorialorbit' ), 400, array( 'params' => array( 'post_ids' => __( 'Pick 3 to 5 posts.', 'editorialorbit' ) ) ) );
		}

		$texts = array();
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( null === $post || 'publish' !== $post->post_status || ! current_user_can( 'read_post', $post_id ) ) {
				throw new RestError( 'rest_invalid_param', __( 'Pick published posts.', 'editorialorbit' ), 400, array( 'params' => array( 'post_ids' => __( 'Pick published posts.', 'editorialorbit' ) ) ) );
			}
			$text = Prompt::text( (string) $post->post_content );
			if ( Prompt::words( $text ) < self::MIN_WORDS ) {
				throw new RestError( 'eorb_post_too_short', __( 'Pick a longer post (300 words or more).', 'editorialorbit' ), 400, array( 'post_id' => $post_id ) );
			}
			$texts[ $post_id ] = array( wp_strip_all_tags( get_the_title( $post ) ), $text );
		}

		$trimmed = self::trim_evenly( array_map( static fn( array $pair ): string => $pair[1], $texts ), self::MAX_WORDS );
		$user    = '';
		foreach ( $texts as $post_id => $pair ) {
			$user .= 'Title: ' . Prompt::line( $pair[0] ) . "\n" . Prompt::document( $trimmed[ $post_id ] ) . "\n\n";
		}

		$result = $this->runner->run(
			'brand_voice_learn',
			Prompt::system(
				'Describe the brand voice shared by these posts so other writers can match it. Pick up to 5 tone words from this list only: ' . implode( ', ', AiTab::TONES ) . '. Write one audience line, up to 10 "do" and 10 "don\'t" guidelines, and up to 20 preferred terms (a word writers might use → the word these posts use instead).'
			),
			trim( $user ),
			Schemas::get( 'eorb_brand_voice_learn' ),
			'eorb_brand_voice_learn',
			array(
				'max_tokens'    => 2048,
				'model_feature' => 'brand_check',
			)
		);

		$data = $result->data;
		$tone = array_values( array_intersect( array_map( 'strtolower', (array) ( $data['tone'] ?? array() ) ), AiTab::TONES ) );

		return array(
			'suggestions' => array(
				'tone'            => array_slice( $tone, 0, 5 ),
				'audience'        => (string) ( $data['audience'] ?? '' ),
				'do'              => array_values( (array) ( $data['do'] ?? array() ) ),
				'dont'            => array_values( (array) ( $data['dont'] ?? array() ) ),
				'preferred_terms' => array_values( array_filter( (array) ( $data['preferred_terms'] ?? array() ), static fn( $pair ): bool => is_array( $pair ) && '' !== ( $pair['term'] ?? '' ) && '' !== ( $pair['replacement'] ?? '' ) ) ),
			),
			'usage'       => array(
				'input_tokens'  => $result->usage->input_tokens,
				'output_tokens' => $result->usage->output_tokens,
				'cost_usd'      => $result->usage->cost_usd,
			),
		);
	}

	/**
	 * Trim texts to a word budget shared evenly.
	 *
	 * @param array<int, string> $texts Key => text.
	 * @param int                $total Words in all.
	 * @return array<int, string>
	 */
	public static function trim_evenly( array $texts, int $total ): array {
		$words = array();
		foreach ( $texts as $key => $text ) {
			$split         = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
			$words[ $key ] = is_array( $split ) ? $split : array();
		}
		$budget = array();
		$left   = $total;
		$open   = array_keys( $words );
		uasort( $words, static fn( array $a, array $b ): int => count( $a ) <=> count( $b ) );
		foreach ( array_keys( $words ) as $index => $key ) {
			$share          = intdiv( $left, max( 1, count( $open ) - $index ) );
			$budget[ $key ] = min( count( $words[ $key ] ), $share );
			$left          -= $budget[ $key ];
		}
		$out = array();
		foreach ( $texts as $key => $text ) {
			$out[ $key ] = implode( ' ', array_slice( $words[ $key ], 0, $budget[ $key ] ) );
		}

		return $out;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
