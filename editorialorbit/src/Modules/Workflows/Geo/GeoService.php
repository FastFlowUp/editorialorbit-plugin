<?php
/**
 * AI search readiness results: computed on save, stored by content hash (M4-T36, R621).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Geo;

use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Support\Dates;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * After each content save (`eorb_content_saved`, autosaves included) the checks run in PHP
 * and the result goes to `eorb_check_results` (`check_key = geo`, `run_trigger = save`,
 * keyed by `content_hash`); a save with an unchanged hash reuses the stored row.
 * `GET /tasks/{id}/geo-score` and the checklist rule read the result for the current hash,
 * computing it when it's missing. Needs no AI module.
 *
 * @phpstan-import-type GeoResult from GeoScorer
 */
class GeoService {

	/**
	 * `check_key` of the rows.
	 */
	public const CHECK = 'geo';

	/**
	 * Build the service.
	 *
	 * @param GeoScorer              $scorer   Scorer.
	 * @param CheckResultsRepository $results  Results.
	 * @param ContentRepository      $contents Contents.
	 * @param TaskRepository         $tasks    Tasks.
	 */
	public function __construct(
		private GeoScorer $scorer,
		private CheckResultsRepository $results,
		private ContentRepository $contents,
		private TaskRepository $tasks
	) {
	}

	/**
	 * `eorb_content_saved`: score the saved content unless this hash was scored already.
	 *
	 * @param mixed $content Saved content.
	 * @param mixed $version Save counter.
	 * @param mixed $user_id Who saved.
	 */
	public function on_saved( $content, $version = 0, $user_id = 0 ): void {
		unset( $version );
		if ( ! $content instanceof Content ) {
			return;
		}
		$task = $this->tasks->get( $content->task_id );
		if ( null === $task ) {
			return;
		}
		try {
			$this->result( $task, $content, 'save', (int) $user_id );
		} catch ( Throwable $error ) {
			unset( $error ); // A failed score never breaks a save.
		}
	}

	/**
	 * The result for a task's current content, or null when it has no editor content.
	 *
	 * @param Task $task Task.
	 * @return array<string, mixed>|null
	 */
	public function for_task( Task $task ): ?array {
		$content = $this->contents->find_by_task( $task->id );
		if ( null === $content || $content->is_detached() ) {
			return null;
		}

		return $this->result( $task, $content, 'manual', get_current_user_id() );
	}

	/**
	 * The stored result for the content's hash, or a new one.
	 *
	 * @param Task    $task    Task.
	 * @param Content $content Content.
	 * @param string  $trigger `save` or `manual`.
	 * @param int     $user_id User.
	 * @return array<string, mixed>
	 */
	private function result( Task $task, Content $content, string $trigger, int $user_id ): array {
		$stored = '' === $content->content_hash ? null : $this->results->finished_for_hash( $task->id, self::CHECK, $content->content_hash );
		if ( null !== $stored && is_array( $stored['result'] ) ) {
			return self::shape( $stored['result'], $content->content_hash, $stored['created_at'] );
		}

		$result = $this->scorer->score( $content, $task );
		$issues = count( array_filter( $result['checks'], static fn( array $check ): bool => GeoScorer::PASS !== $check['rating'] ) );
		$this->results->record( $task->id, self::CHECK, $trigger, $issues > 0 ? 'issues' : 'ok', $issues, $result, $content->version, $content->content_hash, $user_id, $result['score'] );

		return self::shape( $result, $content->content_hash, Dates::now_utc() );
	}

	/**
	 * The REST shape.
	 *
	 * @param array<string, mixed> $result Stored result.
	 * @param string               $hash   Content hash.
	 * @param string               $at     When it ran (UTC).
	 * @return array<string, mixed>
	 */
	private static function shape( array $result, string $hash, string $at ): array {
		$score = (int) ( $result['score'] ?? 0 );

		return array(
			'score'        => $score,
			'band'         => GeoScorer::band( $score ),
			'checks'       => array_values( is_array( $result['checks'] ?? null ) ? $result['checks'] : array() ),
			'words'        => (int) ( $result['words'] ?? 0 ),
			'content_hash' => $hash,
			'checked_at'   => Dates::to_iso( $at ),
		);
	}
}
