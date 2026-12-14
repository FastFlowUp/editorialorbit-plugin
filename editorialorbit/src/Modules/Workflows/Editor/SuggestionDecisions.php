<?php
/**
 * Accepting and rejecting suggested edits (EO-WF-026, M1-T82).
 *
 * The editor applies a decision in the doc itself (an accepted insertion loses its mark, a
 * rejected one its text; an accepted deletion loses its text, a rejected one its mark) and saves
 * it with `PUT /tasks/{id}/content`; `POST /tasks/{id}/content/suggestions/decisions` then
 * records each decision: activity `suggestion.accepted` / `suggestion.rejected` and the action
 * `eorb_suggestion_decided`. Pending suggestions never reach the post (ContentSync).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Validates and records decisions on suggestions.
 *
 * @phpstan-type Decision array{mark_id: string, decision: string, kind: string|null, text: string}
 */
final class SuggestionDecisions {

	/** Most decisions in one call ("Accept all" on a long text). */
	public const MAX_DECISIONS = 500;

	/** Longest text kept with a decision in the activity entry. */
	public const MAX_TEXT = 200;

	private const MARK_ID = '/^[A-Za-z0-9_-]{1,64}$/';

	/**
	 * Content rules.
	 *
	 * @var ContentService
	 */
	private ContentService $content;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param ContentService $content  Content rules.
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( ContentService $content, ActivityLogger $activity ) {
		$this->content  = $content;
		$this->activity = $activity;
	}

	/**
	 * Record decisions: one activity entry and one `eorb_suggestion_decided` per mark.
	 *
	 * @param Task  $task      Task.
	 * @param mixed $decisions `[{mark_id, decision: accept|reject, kind?: insertion|deletion, text?}]`.
	 * @param int   $user_id   Who decided.
	 * @return list<Decision> The decisions recorded (a repeated mark ID counts once).
	 * @throws RestError `400 rest_invalid_param`, `409 eorb_detached`.
	 */
	public function decide( Task $task, $decisions, int $user_id ): array {
		$valid   = self::validate( $decisions );
		$content = $this->content->for_task( $task );
		if ( $content->is_detached() ) {
			throw new RestError( 'eorb_detached', __( 'This post is edited in WordPress now. Edit it in EditorialOrbit again to change it here.', 'editorialorbit' ), 409 );
		}

		foreach ( $valid as $decision ) {
			$meta = array( 'mark_id' => $decision['mark_id'] );
			if ( null !== $decision['kind'] ) {
				$meta['kind'] = $decision['kind'];
			}
			if ( '' !== $decision['text'] ) {
				$meta['text'] = $decision['text'];
			}

			$this->activity->log(
				'accept' === $decision['decision'] ? 'suggestion.accepted' : 'suggestion.rejected',
				'content',
				$content->id,
				array(
					'task_id' => $task->id,
					'meta'    => $meta,
				)
			);

			/**
			 * A suggested edit was accepted or rejected (EO-WF-026).
			 *
			 * @param int    $task_id  Task.
			 * @param string $mark_id  The suggestion's mark ID.
			 * @param string $decision `accept` or `reject`.
			 * @param int    $user_id  Who decided.
			 */
			do_action( 'eorb_suggestion_decided', $task->id, $decision['mark_id'], $decision['decision'], $user_id );
		}

		return $valid;
	}

	/**
	 * Check the `decisions` body: 1–500 items, each a valid mark ID and `accept` or `reject`.
	 *
	 * @param mixed $decisions Body.
	 * @return list<Decision>
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public static function validate( $decisions ): array {
		if ( ! is_array( $decisions ) || array() === $decisions || count( $decisions ) > self::MAX_DECISIONS || ! array_is_list( $decisions ) ) {
			self::fail( __( 'Send between 1 and 500 decisions.', 'editorialorbit' ) );
		}

		$valid = array();
		foreach ( $decisions as $item ) {
			$mark_id  = is_array( $item ) && is_string( $item['mark_id'] ?? null ) ? $item['mark_id'] : '';
			$decision = is_array( $item ) && is_string( $item['decision'] ?? null ) ? $item['decision'] : '';
			if ( 1 !== preg_match( self::MARK_ID, $mark_id ) || ! in_array( $decision, array( 'accept', 'reject' ), true ) ) {
				self::fail( __( 'Each decision needs a suggestion and "accept" or "reject".', 'editorialorbit' ) );
			}

			$kind = is_array( $item ) && is_string( $item['kind'] ?? null ) ? $item['kind'] : null;
			if ( null !== $kind && ! in_array( $kind, array( 'insertion', 'deletion' ), true ) ) {
				self::fail( __( 'A suggestion is an insertion or a deletion.', 'editorialorbit' ) );
			}

			$text = is_array( $item ) && is_string( $item['text'] ?? null ) ? $item['text'] : '';
			$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
			if ( mb_strlen( $text ) > self::MAX_TEXT ) {
				$text = rtrim( mb_substr( $text, 0, self::MAX_TEXT - 1 ) ) . '…';
			}

			if ( isset( $valid[ $mark_id ] ) ) {
				continue;
			}
			$valid[ $mark_id ] = array(
				'mark_id'  => $mark_id,
				'decision' => $decision,
				'kind'     => $kind,
				'text'     => $text,
			);
		}

		return array_values( $valid );
	}

	/**
	 * `400 rest_invalid_param` on `decisions`.
	 *
	 * @param string $message Message.
	 * @throws RestError Always.
	 */
	private static function fail( string $message ): never {
		throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'decisions' => $message ) ) );
	}
}
