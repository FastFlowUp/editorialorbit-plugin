<?php
/**
 * SEO suggestions (EO-AI-002).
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
 * Title options, keyword gaps, heading suggestions and internal link ideas for a draft of at
 * least 100 words. The focus keyword is the one sent, else Yoast's or Rank Math's for the post
 * (TC-AI-002c, 002d). Internal links are chosen from up to 50 published posts the user can
 * read, sent as `id: title`; anything else the model answers is dropped (TC-AI-002o).
 */
final class Seo {

	public const MIN_WORDS  = 100;
	public const CANDIDATES = 50;

	/**
	 * Build it.
	 *
	 * @param AiRunner          $runner Runner.
	 * @param BrandVoiceProfile $voice  Brand voice.
	 */
	public function __construct( private AiRunner $runner, private BrandVoiceProfile $voice ) {
	}

	/**
	 * Suggestions.
	 *
	 * @param int         $post_id       Post (0 for none).
	 * @param string      $title         Title.
	 * @param string      $html          Unsaved content (HTML) or the selection.
	 * @param string|null $focus_keyword Keyword.
	 * @param int|null    $task_id       Task.
	 * @return array{suggestions: array<string, mixed>, usage: array{input_tokens: int, output_tokens: int, cost_usd: float|null}}
	 * @throws RestError `400 eorb_too_short` and the runner's errors.
	 */
	public function run( int $post_id, string $title, string $html, ?string $focus_keyword, ?int $task_id = null ): array {
		$text = Prompt::text( $html );
		if ( Prompt::words( $text ) < self::MIN_WORDS ) {
			throw new RestError( 'eorb_too_short', __( 'Write at least 100 words to get suggestions.', 'editorialorbit' ), 400 );
		}
		$keyword    = null !== $focus_keyword && '' !== trim( $focus_keyword ) ? trim( $focus_keyword ) : self::plugin_keyword( $post_id );
		$candidates = $this->candidates( $post_id, $title );
		$headings   = Prompt::headings( $html );

		$user = 'Title: ' . Prompt::line( $title ) . "\n"
			. ( '' !== $keyword ? 'Focus keyword: ' . Prompt::line( $keyword, 100 ) . "\n" : '' )
			. ( array() !== $headings ? "Headings:\n- " . implode( "\n- ", array_map( array( Prompt::class, 'line' ), $headings ) ) . "\n" : '' )
			. "\nPosts on this site you may link to (id: title):\n"
			. ( array() !== $candidates ? implode( "\n", array_map( static fn( $id, $t ): string => $id . ': ' . Prompt::line( (string) $t ), array_keys( $candidates ), $candidates ) ) : '(none)' )
			. "\n\n" . Prompt::document( Prompt::limit( $text, 'seo' ) );

		$system = Prompt::system(
			'Suggest search improvements for a draft: up to 5 title options (under 60 characters where possible), up to 10 keyword gaps (related search terms the text misses), better wording for existing headings (quote the current heading exactly), and up to 5 internal links using only the post ids listed.',
			$this->voice->prompt( 'seo' )
		);

		$result = $this->runner->run(
			'seo',
			$system,
			$user,
			Schemas::get( 'eorb_seo_suggestions' ),
			'eorb_seo_suggestions',
			array(
				'post_id'    => $post_id > 0 ? $post_id : null,
				'task_id'    => $task_id,
				'max_tokens' => 2048,
			)
		);

		$data  = $result->data;
		$links = array();
		foreach ( (array) ( $data['internal_links'] ?? array() ) as $link ) {
			$id = (int) ( $link['post_id'] ?? 0 );
			if ( isset( $candidates[ $id ] ) && $id !== $post_id ) {
				$links[] = array(
					'post_id' => $id,
					'title'   => $candidates[ $id ],
					'url'     => (string) get_permalink( $id ),
					'anchor'  => (string) ( $link['anchor'] ?? '' ),
				);
			}
		}
		$data['internal_links'] = $links;

		return array(
			'suggestions' => $data,
			'usage'       => array(
				'input_tokens'  => $result->usage->input_tokens,
				'output_tokens' => $result->usage->output_tokens,
				'cost_usd'      => $result->usage->cost_usd,
			),
		);
	}

	/**
	 * The SEO plugin's focus keyword for a post ('' when none).
	 *
	 * @param int $post_id Post.
	 */
	public static function plugin_keyword( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		foreach ( array( '_yoast_wpseo_focuskw', 'rank_math_focus_keyword', '_eorb_seo_focus_keyword' ) as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				// Rank Math keeps several, comma separated; the first is the main one.
				return trim( explode( ',', $value )[0] );
			}
		}

		return '';
	}

	/**
	 * Up to 50 published posts the user can read: id => title. Posts sharing words with the
	 * title come first, then the latest.
	 *
	 * @param int    $exclude Post to leave out.
	 * @param string $title   Draft title.
	 * @return array<int, string>
	 */
	private function candidates( int $exclude, string $title ): array {
		$split  = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $title ) );
		$words  = array_filter( is_array( $split ) ? $split : array(), static fn( string $word ): bool => mb_strlen( $word ) > 3 );
		$search = array_values( array_unique( $words ) );
		$out    = array();
		foreach ( array_merge( array_slice( $search, 0, 4 ), array( '' ) ) as $term ) {
			$args = array(
				'post_type'           => array( 'post', 'page' ),
				'post_status'         => 'publish',
				'posts_per_page'      => self::CANDIDATES + 1, // One extra so leaving out $exclude below still fills the list.
				'orderby'             => '' !== $term ? 'relevance' : 'date',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
				'fields'              => 'ids',
			);
			if ( '' !== $term ) {
				$args['s'] = $term;
			}
			foreach ( ( new \WP_Query( $args ) )->posts as $id ) {
				$id = (int) ( is_object( $id ) ? $id->ID : $id );
				if ( $id !== $exclude && ! isset( $out[ $id ] ) && current_user_can( 'read_post', $id ) ) {
					$out[ $id ] = wp_strip_all_tags( get_the_title( $id ) );
				}
				if ( count( $out ) >= self::CANDIDATES ) {
					return $out;
				}
			}
		}

		return $out;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
