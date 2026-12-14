<?php
/**
 * Records accepted AI suggestions and keeps the task's AI share (M3-T45, EO-AI-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Provenance;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * An accepted `eorb_ai_decision` on a task (from `POST /ai/decisions` and the alt-text review;
 * agents use the same action) writes a record with the current content version and fires
 * `eorb_ai_provenance_recorded`. `eorb_content_saved`
 * recomputes `eorb_tasks.ai_share` from the `eoAi` marks; `ai_assisted` is 1 once any record
 * exists.
 */
final class ProvenanceRecorder {

	/**
	 * Build it.
	 *
	 * @param ProvenanceRepository   $records  Records.
	 * @param TaskRepository         $tasks    Tasks.
	 * @param ContentRepository|null $contents Content.
	 */
	public function __construct( private ProvenanceRepository $records, private TaskRepository $tasks, private ?ContentRepository $contents = null ) {
	}

	/**
	 * Record an accepted suggestion.
	 *
	 * @param mixed $record `{task_id, feature, part, chars, user_id, provider, model, attachment_id, agent_client_id?}`.
	 */
	public function accepted( $record ): void {
		if ( ! is_array( $record ) || empty( $record['task_id'] ) ) {
			return;
		}
		$task_id = (int) $record['task_id'];
		$task    = $this->tasks->get( $task_id );
		if ( null === $task ) {
			return;
		}
		$content    = null !== $this->contents ? $this->contents->find_by_task( $task_id ) : null;
		$record_row = array(
			'task_id'         => $task_id,
			'content_version' => null !== $content ? $content->version : 0,
			'feature'         => (string) ( $record['feature'] ?? '' ),
			'part'            => (string) ( $record['part'] ?? 'body' ),
			'chars'           => (int) ( $record['chars'] ?? 0 ),
			'accepted_by'     => (int) ( $record['user_id'] ?? get_current_user_id() ),
			'agent_client_id' => isset( $record['agent_client_id'] ) ? (int) $record['agent_client_id'] : null,
			'provider'        => (string) ( $record['provider'] ?? '' ),
			'model'           => (string) ( $record['model'] ?? '' ),
			'attachment_id'   => (int) ( $record['attachment_id'] ?? 0 ),
		);
		$id         = $this->records->record( $record_row );
		/**
		 * Fires after an AI provenance record is written (EO-AI-015).
		 *
		 * @param int   $provenance_id Record ID.
		 * @param array $record        The record.
		 */
		do_action( 'eorb_ai_provenance_recorded', $id, $record_row );
		$this->records->set_task( $task_id, true, null !== $content ? AiShare::percent( $content->doc ) : $task->ai_share );
		$this->tasks->forget( $task_id );
	}

	/**
	 * `eorb_content_saved`: recompute the share.
	 *
	 * @param mixed $content Content.
	 */
	public function content_saved( $content ): void {
		if ( ! $content instanceof Content ) {
			return;
		}
		$task = $this->tasks->get( $content->task_id );
		if ( null === $task ) {
			return;
		}
		$share    = AiShare::percent( $content->doc );
		$assisted = $task->ai_assisted || $share > 0;
		if ( $share !== $task->ai_share || $assisted !== $task->ai_assisted ) {
			$this->records->set_task( $task->id, $assisted, $share );
			$this->tasks->forget( $task->id );
		}
	}
}
