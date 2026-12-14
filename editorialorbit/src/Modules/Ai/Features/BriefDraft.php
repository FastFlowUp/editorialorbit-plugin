<?php
/**
 * Draft a brief (EO-AI-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Features;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Fills only the empty text sections of the task's brief template from the task title,
 * campaign, labels and the requester's notes. Sections already written are never asked for, so
 * they can't be overwritten (TC-AI-003b). Nothing is saved until the person saves the brief.
 */
final class BriefDraft {

	/**
	 * Build it.
	 *
	 * @param AiRunner          $runner Runner.
	 * @param BrandVoiceProfile $voice  Brand voice.
	 */
	public function __construct( private AiRunner $runner, private BrandVoiceProfile $voice ) {
	}

	/**
	 * Draft the empty sections.
	 *
	 * @param Task                                                  $task     Task.
	 * @param list<array{key: string, label: string, help: string}> $sections The template's text sections.
	 * @param array                                                 $filled   Keys already written.
	 * @param array<string, string>                                 $context  `{campaign, labels, notes}`.
	 * @phpstan-param list<string> $filled
	 * @return array{sections: array<string, string>}
	 * @throws RestError `400` without a title, and the runner's errors.
	 */
	public function run( Task $task, array $sections, array $filled, array $context ): array {
		if ( '' === trim( $task->title ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Give the task a title first.', 'editorialorbit' ), 400, array( 'params' => array( 'task_id' => __( 'Give the task a title first.', 'editorialorbit' ) ) ) );
		}
		$empty = array_values( array_filter( $sections, static fn( array $section ): bool => ! in_array( $section['key'], $filled, true ) ) );
		if ( array() === $empty ) {
			return array( 'sections' => array() );
		}

		$keys = array_column( $empty, 'key' );
		$list = implode(
			"\n",
			array_map( static fn( array $s ): string => '- ' . $s['key'] . ' (' . $s['label'] . ( '' !== $s['help'] ? ': ' . $s['help'] : '' ) . ')', $empty )
		);
		$user = 'Task title: ' . Prompt::line( $task->title ) . "\n"
			. ( '' !== ( $context['campaign'] ?? '' ) ? 'Campaign: ' . Prompt::line( (string) $context['campaign'] ) . "\n" : '' )
			. ( '' !== ( $context['labels'] ?? '' ) ? 'Labels: ' . Prompt::line( (string) $context['labels'] ) . "\n" : '' )
			. ( '' !== ( $context['notes'] ?? '' ) ? "Requester's notes:\n" . Prompt::document( Prompt::limit( (string) $context['notes'], 'brief' ) ) . "\n" : '' )
			. "\nFill these brief sections (key, then what it's for):\n" . $list;

		$result = $this->runner->run(
			'brief',
			Prompt::system( 'Draft the brief sections listed for a writer. Be concrete and short: a few sentences or bullet lines per section. Leave out facts you don\'t know.', $this->voice->prompt( 'brief' ) ),
			$user,
			Schemas::brief( $keys ),
			'eorb_brief_draft',
			array(
				'task_id'    => $task->id,
				'post_id'    => $task->post_id,
				'max_tokens' => 2048,
			)
		);

		$out = array();
		foreach ( $keys as $key ) {
			$value = $result->data['sections'][ $key ] ?? '';
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$out[ $key ] = trim( $value );
			}
		}

		return array( 'sections' => $out );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
