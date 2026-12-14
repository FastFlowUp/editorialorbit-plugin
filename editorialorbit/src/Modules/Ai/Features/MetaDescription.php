<?php
/**
 * Meta description options (EO-AI-006).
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
 * 1–3 options of at most 155 characters for a post of at least 100 words. Accepting one fills
 * the editor's search description; it is written to Yoast, Rank Math or EditorialOrbit meta on
 * the next content save (EO-WF-029).
 */
final class MetaDescription {

	public const MAX = 155;

	/**
	 * Build it.
	 *
	 * @param AiRunner          $runner Runner.
	 * @param BrandVoiceProfile $voice  Brand voice.
	 */
	public function __construct( private AiRunner $runner, private BrandVoiceProfile $voice ) {
	}

	/**
	 * Options.
	 *
	 * @param int      $post_id Post.
	 * @param string   $title   Title.
	 * @param string   $excerpt Excerpt.
	 * @param string   $html    Content.
	 * @param int|null $task_id Task.
	 * @return array{options: list<array{text: string, length: int}>}
	 * @throws RestError `400 eorb_too_short` and the runner's errors.
	 */
	public function run( int $post_id, string $title, string $excerpt, string $html, ?int $task_id = null ): array {
		$text = Prompt::text( $html );
		if ( Prompt::words( $text ) < Seo::MIN_WORDS ) {
			throw new RestError( 'eorb_too_short', __( 'Write at least 100 words to get suggestions.', 'editorialorbit' ), 400 );
		}

		$result = $this->runner->run(
			'meta_description',
			Prompt::system( 'Write 3 different meta descriptions for search results: each at most 155 characters, specific, inviting a click, no quotes around it.', $this->voice->prompt( 'meta_description' ) ),
			'Title: ' . Prompt::line( $title ) . "\n" . ( '' !== trim( $excerpt ) ? 'Excerpt: ' . Prompt::line( $excerpt, 1000 ) . "\n" : '' ) . "\n" . Prompt::document( Prompt::limit( $text, 'meta_description' ) ),
			Schemas::get( 'eorb_meta_descriptions' ),
			'eorb_meta_descriptions',
			array(
				'post_id'    => $post_id > 0 ? $post_id : null,
				'task_id'    => $task_id,
				'max_tokens' => 1024,
			)
		);

		$options = array();
		foreach ( (array) ( $result->data['options'] ?? array() ) as $option ) {
			$option = Schemas::trim_to( (string) $option, self::MAX );
			if ( '' !== $option ) {
				$options[] = array(
					'text'   => $option,
					'length' => mb_strlen( $option ),
				);
			}
		}

		return array( 'options' => array_slice( $options, 0, 3 ) );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
