<?php
/**
 * The automatic brand-voice check when a task is submitted (EO-AI-014, M3-T40).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Checks;

use Closure;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\AiSettings;
use EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile;
use EditorialOrbit\Modules\Ai\Features\BrandCheck;
use EditorialOrbit\Modules\Governance\Disclosures\DocText;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * On `eorb_task_submitted` the submit has already committed; this only queues
 * `eorb_brand_check_on_submit` (submit never waits) when the AI module is on, a brand voice
 * exists and "Check brand voice when a task is submitted" is on. A `queued` row shows
 * "Checking the brand voice…" in the Steps panel meanwhile.
 *
 * The job reuses the last finished result for the same content hash (no second provider call,
 * TC-AI-014e), else runs the brand check (EO-AI-004) and stores it with the trigger; issues
 * notify the writer once (`brand_check_issues`). A failure or a used-up cap stores `failed`
 * ("Brand voice check didn't run", with Run again). It never blocks submit or approval: only
 * the checklist rule "Brand check run with no blocking issues" can.
 */
final class BrandCheckOnSubmit {

	public const HOOK = 'eorb_brand_check_on_submit';

	/**
	 * Build it.
	 *
	 * @param CheckResultsRepository $checks   Check results.
	 * @param TaskRepository         $tasks    Tasks.
	 * @param ContentRepository|null $contents Editor content.
	 * @param JobScheduler|null      $jobs     Jobs.
	 * @param Notifier|null          $notifier Notifications.
	 * @param Closure                $ai       `fn(): ?array{0: BrandCheck, 1: BrandVoiceProfile, 2: AiSettings}` while the AI module is on.
	 * @phpstan-param Closure(): ?array{0: BrandCheck, 1: BrandVoiceProfile, 2: AiSettings} $ai
	 */
	public function __construct(
		private CheckResultsRepository $checks,
		private TaskRepository $tasks,
		private ?ContentRepository $contents,
		private ?JobScheduler $jobs,
		private ?Notifier $notifier,
		private Closure $ai
	) {
	}

	/**
	 * Whether the check runs on submit for this site.
	 */
	public function enabled(): bool {
		$ai = ( $this->ai )();

		return null !== $ai && $ai[2]->check_on_submit() && $ai[1]->exists();
	}

	/**
	 * `eorb_task_submitted`: queue the check.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $user_id Who submitted.
	 */
	public function submitted( $task, $user_id ): void {
		if ( ! $task instanceof Task || ! $this->enabled() ) {
			return;
		}
		$this->queue( $task, 'submit', (int) $user_id );
	}

	/**
	 * Queue a run (`submit` or `manual`).
	 *
	 * @param Task   $task    Task.
	 * @param string $trigger Trigger.
	 * @param int    $user_id Who.
	 * @return bool Whether it was queued.
	 */
	public function queue( Task $task, string $trigger, int $user_id ): bool {
		if ( null === $this->jobs ) {
			return false;
		}
		$content = null !== $this->contents ? $this->contents->find_by_task( $task->id ) : null;
		$this->checks->record( $task->id, 'brand_voice', $trigger, 'queued', 0, null, null !== $content ? $content->version : 0, null !== $content ? $content->content_hash : '', $user_id );
		$this->jobs->schedule_single(
			time(),
			self::HOOK,
			array(
				'task_id' => $task->id,
				'trigger' => $trigger,
				'user_id' => $user_id,
			),
			'governance',
			false
		);

		return true;
	}

	/**
	 * Run the check now, in this request (`POST /tasks/{id}/checks/brand-voice` with `wait`,
	 * used by the `run-checks` ability, EO-AGT-006). Same rules as the job: the same content
	 * hash reuses the last finished result, and the AI runner's cap, rate limits and timeout
	 * apply. Returns the stored row, or null when the AI module is off.
	 *
	 * @param Task   $task    Task.
	 * @param string $trigger Trigger (`agent` or `manual`).
	 * @param int    $user_id Who.
	 * @return array<string, mixed>|null
	 */
	public function run_now( Task $task, string $trigger, int $user_id ): ?array {
		if ( null === ( $this->ai )() ) {
			return null;
		}
		$this->run(
			array(
				'task_id' => $task->id,
				'trigger' => $trigger,
				'user_id' => $user_id,
			)
		);
		foreach ( $this->checks->latest_each( $task->id ) as $row ) {
			if ( 'brand_voice' === $row['check'] ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The job.
	 *
	 * @param mixed $payload `{task_id, trigger, user_id}`.
	 */
	public function run( $payload ): void {
		$task_id = is_array( $payload ) ? (int) ( $payload['task_id'] ?? 0 ) : 0;
		$trigger = is_array( $payload ) && is_string( $payload['trigger'] ?? null ) ? $payload['trigger'] : 'submit';
		$user_id = is_array( $payload ) ? (int) ( $payload['user_id'] ?? 0 ) : 0;
		$task    = $this->tasks->get( $task_id );
		$ai      = ( $this->ai )();
		if ( null === $task || null === $ai ) {
			return;
		}
		$content = null !== $this->contents ? $this->contents->find_by_task( $task->id ) : null;
		$version = null !== $content ? $content->version : 0;
		$hash    = null !== $content ? $content->content_hash : '';

		$done = '' !== $hash ? $this->checks->finished_for_hash( $task->id, 'brand_voice', $hash ) : null;
		if ( null !== $done ) {
			$this->checks->record( $task->id, 'brand_voice', $trigger, $done['status'], $done['issues'], $done['result'], $version, $hash, $user_id );
			return;
		}

		$before = get_current_user_id();
		if ( $user_id > 0 ) {
			wp_set_current_user( $user_id );
		}
		try {
			$text   = null !== $content ? DocText::of( $content->doc ) : '';
			$result = $ai[0]->run( wpautop( $task->title . "\n\n" . $text ), 'full', $task->post_id, $task->id, $user_id );
			$ai[0]->store( $task->id, $result, $trigger, $version, $hash, $user_id );
			$count = count( $result['issues'] );
			if ( $count > 0 && null !== $this->notifier && 'submit' === $trigger && $user_id > 0 ) {
				$this->notifier->notify(
					'brand_check_issues',
					array( $user_id ),
					array(
						'actor_id' => 0,
						'task_id'  => $task->id,
						'vars'     => array(
							'n'    => (string) $count,
							'task' => $task->title,
						),
					)
				);
			}
		} catch ( RestError $error ) {
			$this->checks->record(
				$task->id,
				'brand_voice',
				$trigger,
				'failed',
				0,
				array(
					'error'   => $error->error_code(),
					'message' => $error->getMessage(),
				),
				$version,
				$hash,
				$user_id
			);
		} catch ( Throwable $error ) {
			$this->checks->record( $task->id, 'brand_voice', $trigger, 'failed', 0, array( 'error' => 'internal' ), $version, $hash, $user_id );
		} finally {
			wp_set_current_user( $before );
		}
	}
}
