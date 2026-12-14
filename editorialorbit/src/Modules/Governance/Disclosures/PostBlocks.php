<?php
/**
 * Adds the "Add it for me" disclosures and the AI-use note to the post's blocks
 * (EO-SET-018 AC3, EO-AI-016 AC2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use Closure;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * On `eorb_content_to_blocks`, which both the sync to the linked post and the payloads for
 * connected sites use, so every site gets the same blocks. The blocks are never in the
 * editor doc: they are added on each conversion, so they go away on the next update when
 * the task stops matching or the rule is deleted. Order: disclosures in the list's order,
 * then the AI-use note, at the start or end of the post.
 */
final class PostBlocks {

	/**
	 * Build it.
	 *
	 * @param DisclosureRules $rules Rules.
	 * @param AiNote          $note  AI-use note.
	 * @param Closure         $task  `fn( int $id ): ?Task`.
	 */
	public function __construct( private DisclosureRules $rules, private AiNote $note, private Closure $task ) {}

	/**
	 * `eorb_content_to_blocks`.
	 *
	 * @param mixed $markup  Block markup.
	 * @param mixed $doc     Doc.
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public function filter( $markup, $doc, $content ) {
		unset( $doc );
		if ( ! is_string( $markup ) || ! $content instanceof Content ) {
			return $markup;
		}
		$task = ( $this->task )( $content->task_id );
		if ( ! $task instanceof Task ) {
			return $markup;
		}

		try {
			return $this->add( $markup, $task );
		} catch ( Throwable $error ) {
			return $markup; // A broken rule never stops the post from saving.
		}
	}

	/**
	 * The markup with the task's blocks added.
	 *
	 * @param string $markup Block markup.
	 * @param Task   $task   Task.
	 */
	public function add( string $markup, Task $task ): string {
		$blocks = $this->rules->insert_blocks( $task );
		$note   = $this->note->block( $task, home_url() );
		if ( null !== $note ) {
			$side              = 'start' === $note['position'] ? 'start' : 'end';
			$blocks[ $side ][] = $note['markup'];
		}
		if ( array() === $blocks['start'] && array() === $blocks['end'] ) {
			return $markup;
		}

		$body  = trim( $markup );
		$parts = array_merge( $blocks['start'], '' === $body ? array() : array( $markup ), $blocks['end'] );

		return implode( "\n\n", $parts );
	}
}
