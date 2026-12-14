<?php
/**
 * The optional public AI-use note and `_eorb_ai_assisted` (EO-AI-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use Closure;
use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

/**
 * The note shows when it is switched on and the task meets the rule (AI share ≥ N%, or any
 * accepted AI help); the task's own choice (`eorb_tasks.ai_disclosure`: `always`, `never`,
 * `auto`) wins over the rule. It is a `core/paragraph` with the class `eo-ai-disclosure`; as
 * it is added each time the content is converted, it disappears on the next update once it no
 * longer applies. `_eorb_ai_assisted = 1` is kept on the post whenever the task had AI help,
 * whether or not the note is on, so themes and reports can use it.
 *
 * @phpstan-import-type AiNoteSettings from BrandRulesTab
 */
final class AiNote {

	public const CLASS_NAME = 'eo-ai-disclosure';
	public const META       = '_eorb_ai_assisted';
	public const CHOICES    = array( 'auto', 'always', 'never' );

	/**
	 * Build it.
	 *
	 * @param Closure $settings `fn(): array` the `ai_note` setting.
	 */
	public function __construct( private Closure $settings ) {}

	/**
	 * The `ai_note` setting.
	 *
	 * @phpstan-return AiNoteSettings
	 */
	public function settings(): array {
		return BrandRulesTab::normalize_ai_note( ( $this->settings )() );
	}

	/**
	 * Whether the task meets the rule, before its own choice.
	 *
	 * @param Task $task Task.
	 */
	public function meets_rule( Task $task ): bool {
		$note = $this->settings();
		if ( 'any' === $note['when'] ) {
			return $task->ai_assisted;
		}

		return $task->ai_assisted && $task->ai_share >= $note['min_share_pct'];
	}

	/**
	 * Whether the note is added to this task's post.
	 *
	 * @param Task $task Task.
	 */
	public function will_show( Task $task ): bool {
		if ( ! $this->settings()['enabled'] ) {
			return false;
		}

		return match ( $task->ai_disclosure ) {
			'always' => true,
			'never'  => false,
			default  => $this->meets_rule( $task ),
		};
	}

	/**
	 * The note block for a task, or null.
	 *
	 * @param Task   $task     Task.
	 * @param string $site_url The site it is published on.
	 * @return array{position: string, markup: string}|null
	 */
	public function block( Task $task, string $site_url ): ?array {
		if ( ! $this->will_show( $task ) ) {
			return null;
		}
		$note = $this->settings();

		/**
		 * Filters the AI-use note text (EO-AI-016).
		 *
		 * @param string $text     Note text.
		 * @param Task   $task     The task.
		 * @param string $site_url The site it is published on.
		 */
		$text = apply_filters( 'eorb_ai_disclosure_text', $note['text'], $task, $site_url );
		$text = is_string( $text ) ? trim( $text ) : ''; // @phpstan-ignore ternary.elseUnreachable
		if ( '' === $text ) {
			return null;
		}

		$html = '<p class="' . self::CLASS_NAME . '">' . esc_html( $text ) . '</p>';

		return array(
			'position' => $note['position'],
			'markup'   => serialize_block(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array( 'className' => self::CLASS_NAME ),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				)
			),
		);
	}

	/**
	 * Keep `_eorb_ai_assisted` on a post in step with its task.
	 *
	 * @param Task $task    Task.
	 * @param int  $post_id Post.
	 */
	public static function mark_post( Task $task, int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		if ( $task->ai_assisted ) {
			if ( '1' !== get_post_meta( $post_id, self::META, true ) ) {
				update_post_meta( $post_id, self::META, '1' );
			}
		}
	}
}
