<?php
/**
 * `add-comment` / `eorb_add_comment`: a comment by the person, tagged "by agent" (EO-AGT-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /tasks/{id}/comments` as the person (mentions with `@login` work). With `quote`, the
 * first place the quoted text appears in one run of the editor text is marked as a comment
 * anchor (`eoComment`) and saved with `PUT /tasks/{id}/content`; when the quote isn't found, or
 * the person can't edit, or someone else is editing, the comment is left unanchored.
 */
final class AddCommentAbility extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'add-comment';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Add a comment', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Add a comment to a task as you, marked "by agent". Use @login to mention someone. With quote, the comment is anchored to that text in the editor when it is found.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function kind(): string {
		return 'write';
	}

	/**
	 * {@inheritDoc}
	 */
	public function refusal_phrase(): string {
		return __( 'add comments', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'task'  => self::task_ref(),
			'text'  => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 5000,
			),
			'quote' => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function required(): array {
		return array( 'task', 'text' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema(): array {
		return self::object(
			array(
				'comment_id' => array( 'type' => 'integer' ),
				'anchored'   => array( 'type' => 'boolean' ),
				'url'        => array( 'type' => 'string' ),
			),
			array( 'comment_id', 'anchored', 'url' )
		);
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_view_plan' );
	}

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws AbilityError On a refusal or failure.
	 */
	public function execute( array $args ): AbilityResult {
		$task  = $this->rest->task( $args['task'] );
		$id    = (int) $task['id'];
		$body  = array( 'body' => (string) $args['text'] );
		$quote = trim( (string) ( $args['quote'] ?? '' ) );

		if ( '' !== $quote && ! empty( $task['can']['edit'] ) ) {
			$anchor = $this->anchor( $id, $quote );
			if ( null !== $anchor ) {
				$body['anchor'] = $anchor;
			}
		}

		$comment = $this->rest->call( 'POST', '/tasks/' . $id . '/comments', $body, true );
		$cid     = is_array( $comment ) ? (int) ( $comment['id'] ?? 0 ) : 0;
		$url     = add_query_arg( 'comment', $cid, (string) ( $task['page_url'] ?? '' ) );

		return new AbilityResult(
			array(
				'comment_id' => $cid,
				'anchored'   => isset( $body['anchor'] ),
				'url'        => $url,
			),
			isset( $body['anchor'] )
				/* translators: %s: task reference. */
				? sprintf( __( 'Added a comment on the quoted text in %s.', 'editorialorbit' ), (string) $task['ref'] )
				/* translators: %s: task reference. */
				: sprintf( __( 'Added a comment to %s.', 'editorialorbit' ), (string) $task['ref'] ),
			$id
		);
	}

	/**
	 * Mark the quote in the editor text; the anchor for the comment, or null.
	 *
	 * @param int    $task_id Task.
	 * @param string $quote   Quoted text.
	 * @return array{mark_id: string, quote: string, version: int}|null
	 */
	private function anchor( int $task_id, string $quote ): ?array {
		$content = $this->rest->dispatch( 'GET', '/tasks/' . $task_id . '/content' );
		$data    = $content->is_error() ? null : $content->get_data();
		if ( ! is_array( $data ) || ! is_array( $data['doc'] ?? null ) ) {
			return null;
		}
		$holder = is_array( $data['editing']['user'] ?? null ) ? (int) ( $data['editing']['user']['id'] ?? 0 ) : 0;
		if ( $holder > 0 && get_current_user_id() !== $holder ) {
			return null;
		}

		$mark_id = 'agt' . strtolower( wp_generate_password( 12, false ) );
		$found   = false;
		$doc     = self::mark_quote( $data['doc'], $quote, $mark_id, $found );
		if ( ! $found ) {
			return null;
		}

		$saved = $this->rest->dispatch(
			'PUT',
			'/tasks/' . $task_id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => (int) $data['version'],
			)
		);
		if ( $saved->is_error() || ! is_array( $saved->get_data() ) ) {
			return null;
		}

		return array(
			'mark_id' => $mark_id,
			'quote'   => $quote,
			'version' => (int) ( $saved->get_data()['version'] ?? 0 ),
		);
	}

	/**
	 * Split the first text node containing the quote and mark the quoted part.
	 *
	 * @param array<string, mixed> $node    Node.
	 * @param string               $quote   Quote.
	 * @param string               $mark_id Mark ID.
	 * @param bool                 $found   Set once marked.
	 * @return array<string, mixed>
	 */
	private static function mark_quote( array $node, string $quote, string $mark_id, bool &$found ): array {
		if ( $found || ! is_array( $node['content'] ?? null ) ) {
			return $node;
		}
		$children = array();
		foreach ( $node['content'] as $child ) {
			if ( ! $found && is_array( $child ) && 'text' === ( $child['type'] ?? '' ) ) {
				$text = (string) ( $child['text'] ?? '' );
				$at   = mb_strpos( $text, $quote );
				if ( false !== $at ) {
					$found  = true;
					$marks  = is_array( $child['marks'] ?? null ) ? $child['marks'] : array();
					$before = mb_substr( $text, 0, $at );
					$after  = mb_substr( $text, $at + mb_strlen( $quote ) );
					if ( '' !== $before ) {
						$children[] = array( 'text' => $before ) + $child;
					}
					$children[] = array(
						'text'  => $quote,
						'marks' => array_merge(
							$marks,
							array(
								array(
									'type'  => 'eoComment',
									'attrs' => array( 'mark_id' => $mark_id ),
								),
							)
						),
					) + $child;
					if ( '' !== $after ) {
						$children[] = array( 'text' => $after ) + $child;
					}
					continue;
				}
			}
			$children[] = is_array( $child ) ? self::mark_quote( $child, $quote, $mark_id, $found ) : $child;
		}
		$node['content'] = $children;

		return $node;
	}
}
