<?php
/**
 * A task's checklist: which rules apply, what they're checked against, and what happens when
 * they fail (EO-WF-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; screens escape them where they show them.

/**
 * The rules come from the version of the workflow the task's run uses (`settings.checklist`),
 * so editing a workflow never changes the checks of tasks already running on an older version.
 *
 * - Before approval: Approve (and Complete on an approval step) is refused with
 *   `409 eorb_checklist_blocking` and `data.rules[]` while a blocking rule fails (TC-WF-015b).
 * - Before publish: a module adds `checklist:<rule>` reasons to the publish gate (`eorb_gate_check`).
 * - Advisory rules never stop anything; a failing one is logged as `checklist.advisory_failed`.
 */
class ChecklistService {

	/**
	 * Rules.
	 *
	 * @var ChecklistRegistry
	 */
	private ChecklistRegistry $registry;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Workflow versions.
	 *
	 * @var WorkflowRepository
	 */
	private WorkflowRepository $workflows;

	/**
	 * Editor content.
	 *
	 * @var ContentRepository|null
	 */
	private ?ContentRepository $contents;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * `fn( Task ): array<string, list<string>>`, the task's labels.
	 *
	 * @var Closure|null
	 */
	private ?Closure $labels;

	/**
	 * Build the service.
	 *
	 * @param ChecklistRegistry      $registry  Rules.
	 * @param RunRepository          $runs      Runs.
	 * @param WorkflowRepository     $workflows Workflow versions.
	 * @param ContentRepository|null $contents  Editor content.
	 * @param ActivityLogger|null    $activity  Activity log.
	 * @param Closure|null           $labels    `fn( Task ): array<string, list<string>>`.
	 */
	public function __construct( ChecklistRegistry $registry, RunRepository $runs, WorkflowRepository $workflows, ?ContentRepository $contents = null, ?ActivityLogger $activity = null, ?Closure $labels = null ) {
		$this->registry  = $registry;
		$this->runs      = $runs;
		$this->workflows = $workflows;
		$this->contents  = $contents;
		$this->activity  = $activity;
		$this->labels    = $labels;
	}

	/**
	 * The rules.
	 */
	public function registry(): ChecklistRegistry {
		return $this->registry;
	}

	/**
	 * The checklist stored on the version of the workflow the task's run uses.
	 *
	 * @param Task $task Task.
	 * @return array<int, mixed>
	 */
	public function config_for_task( Task $task ): array {
		if ( array() === $this->registry->rules() ) {
			return array(); // Nothing can be checked (Free).
		}
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) {
			return array();
		}
		$settings = $this->workflows->version_settings( $run->workflow_version_id );

		return is_array( $settings['checklist'] ?? null ) ? array_values( $settings['checklist'] ) : array();
	}

	/**
	 * Evaluate the task's checklist.
	 *
	 * @param Task                 $task    Task.
	 * @param string|null          $when    `before_approval`, `before_publish` or null for all.
	 * @param array<string, mixed> $changes Unsaved editor state (ChecklistSubject property => value).
	 * @return list<array<string, mixed>> Results.
	 */
	public function check( Task $task, ?string $when = null, array $changes = array() ): array {
		$config  = $this->config_for_task( $task );
		$subject = $this->subject_for_task( $task );
		if ( array() !== $changes ) {
			$subject = $subject->with( $changes );
		}

		$results = array() === $config ? array() : $this->registry->evaluate( $config, $subject, $when );

		return self::with_alt_warning( $results, $config, $subject, $when );
	}

	/**
	 * The approval check's "Featured image has no alt text" warning (EO-WF-039, R66), in Free and
	 * whenever the workflow has no `featured_image_alt` rule of its own: advisory, before approval,
	 * fixed on the Details tab. It never blocks.
	 *
	 * @param list<array<string, mixed>> $results Rule results so far.
	 * @param array<int, mixed>          $config  The workflow's checklist.
	 * @param ChecklistSubject           $subject What is checked.
	 * @param string|null                $when    Only this moment, or null for all.
	 * @return list<array<string, mixed>>
	 */
	private static function with_alt_warning( array $results, array $config, ChecklistSubject $subject, ?string $when ): array {
		if ( ( null !== $when && ChecklistRegistry::BEFORE_APPROVAL !== $when ) || null === $subject->featured_image_id || $subject->featured_image_id <= 0 || '' !== trim( $subject->featured_image_alt ) ) {
			return $results;
		}
		foreach ( $config as $item ) {
			if ( is_array( $item ) && 'featured_image_alt' === ( $item['rule'] ?? null ) ) {
				return $results;
			}
		}

		$results[] = array(
			'rule'   => 'featured_image_alt',
			'label'  => __( 'Featured image has no alt text', 'editorialorbit' ),
			'mode'   => ChecklistRegistry::ADVISORY,
			'when'   => ChecklistRegistry::BEFORE_APPROVAL,
			'status' => ChecklistOutcome::FAIL,
			'passed' => false,
			'detail' => __( 'Describe the featured image for people using screen readers.', 'editorialorbit' ),
			'fix'    => 'details',
		);

		return $results;
	}

	/**
	 * Before an approval: refuse while a blocking rule fails; return the failing advisory rules.
	 *
	 * @param Task $task Task.
	 * @return list<array<string, mixed>> Failing advisory results, to log once the approval is saved.
	 * @throws RestError `409 eorb_checklist_blocking` with `data.rules[]` and `data.missing[]`.
	 */
	public function guard_approval( Task $task ): array {
		$results  = $this->check( $task, ChecklistRegistry::BEFORE_APPROVAL );
		$blocking = ChecklistRegistry::failing( $results, ChecklistRegistry::BLOCKING );
		if ( array() !== $blocking ) {
			throw self::refusal( $blocking, __( 'Fix what the checklist marks before you approve.', 'editorialorbit' ) );
		}

		return ChecklistRegistry::failing( $results, ChecklistRegistry::ADVISORY );
	}

	/**
	 * Log failing advisory rules (`checklist.advisory_failed`, TC-WF-015d).
	 *
	 * @param Task                             $task     Task.
	 * @param array<int, array<string, mixed>> $failures Failing advisory results.
	 * @param string                           $at       `approve` or `publish`.
	 */
	public function log_advisory( Task $task, array $failures, string $at ): void {
		if ( array() === $failures || null === $this->activity ) {
			return;
		}

		$this->activity->log(
			'checklist.advisory_failed',
			'task',
			$task->id,
			array(
				'meta' => array(
					'at'    => $at,
					'rules' => array_map(
						static fn( array $result ): array => array(
							'rule'   => (string) ( $result['rule'] ?? '' ),
							'label'  => (string) ( $result['label'] ?? '' ),
							'detail' => (string) ( $result['detail'] ?? '' ),
						),
						array_values( $failures )
					),
				),
			)
		);
	}

	/**
	 * The `409 eorb_checklist_blocking` refusal.
	 *
	 * @param array<int, array<string, mixed>> $failing Failing blocking results.
	 * @param string                           $message Message.
	 */
	public static function refusal( array $failing, string $message ): RestError {
		$failing = array_values( $failing );

		return new RestError(
			'eorb_checklist_blocking',
			$message,
			409,
			array(
				'rules'   => $failing,
				// The same list in the `missing[]` shape the task page already shows (R159).
				'missing' => array_map(
					static fn( array $result ): array => array(
						'type'  => 'checklist',
						'key'   => (string) ( $result['rule'] ?? '' ),
						'label' => (string) ( $result['label'] ?? '' ),
					),
					$failing
				),
			)
		);
	}

	/**
	 * What the checklist reads for a task: the editor's content for a managed post, else the
	 * linked post.
	 *
	 * @param Task $task Task.
	 */
	public function subject_for_task( Task $task ): ChecklistSubject {
		$labels = null === $this->labels ? null : fn(): array => ( $this->labels )( $task );
		$post   = null === $task->post_id ? null : get_post( $task->post_id );
		$post   = $post instanceof WP_Post ? $post : null;

		$content = null === $this->contents ? null : $this->contents->find_by_task( $task->id );
		if ( null !== $content && ! $content->is_detached() ) {
			$seo = $content->seo;
			// The task's own featured image (R66); until it sets or removes one, the post's own.
			$featured = FeaturedImageService::effective( $content, $post );
			$image    = $featured?->attachment_id;
			$alt      = null === $featured ? '' : $featured->alt;

			return new ChecklistSubject(
				$task,
				$content->doc,
				null,
				$task->title,
				$content->excerpt(),
				is_string( $seo['description'] ?? null ) ? $seo['description'] : '',
				is_string( $seo['focus_keyword'] ?? null ) ? $seo['focus_keyword'] : '',
				$image,
				$alt,
				$labels
			);
		}

		if ( null === $post ) {
			return new ChecklistSubject( $task, array(), null, $task->title, '', '', '', null, '', $labels );
		}

		return self::subject_for_post( $post, $task, $labels );
	}

	/**
	 * What the checklist reads for a post edited in WordPress.
	 *
	 * @param WP_Post      $post   Post.
	 * @param Task|null    $task   Its task.
	 * @param Closure|null $labels Label reader.
	 */
	public static function subject_for_post( WP_Post $post, ?Task $task, ?Closure $labels = null ): ChecklistSubject {
		$thumbnail = (int) get_post_thumbnail_id( $post );

		return new ChecklistSubject(
			$task,
			null,
			(string) $post->post_content,
			(string) $post->post_title,
			(string) $post->post_excerpt,
			self::first_meta( $post->ID, array( '_yoast_wpseo_metadesc', 'rank_math_description', '_eorb_seo_description' ) ),
			self::first_meta( $post->ID, array( '_yoast_wpseo_focuskw', 'rank_math_focus_keyword', '_eorb_seo_focus_keyword' ) ),
			$thumbnail > 0 ? $thumbnail : null,
			$thumbnail > 0 ? (string) get_post_meta( $thumbnail, '_wp_attachment_image_alt', true ) : '',
			$labels
		);
	}

	/**
	 * The first non-empty post meta value of a list of keys.
	 *
	 * @param int      $post_id Post.
	 * @param string[] $keys    Meta keys.
	 */
	private static function first_meta( int $post_id, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return $value;
			}
		}

		return '';
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
