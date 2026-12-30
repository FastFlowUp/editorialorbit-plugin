<?php
/**
 * Editor content rules: load, save with optimistic versions, versions and restore (EO-WF-024, EO-WF-027).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Seo\CanonicalParams;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;
use JsonException;
use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Every task has one content row, created with the task (or on first read). A save
 * (`PUT /tasks/{id}/content`) must name the version it started from; a stale one is refused with
 * `409 eorb_conflict` and nothing is overwritten (EO-WF-024). Each save:
 *
 * 1. validates the doc against DocSchema and writes it with its hash, word count and open
 *    suggestions, raising `version` by one;
 * 2. keeps a version when the last one is older than `editor_version_interval_minutes`
 *    (filter `eorb_version_interval`), logged as `content.saved` (EO-WF-027);
 * 3. fires `eorb_content_saved`, then syncs to the linked post in the same request (EO-WF-028);
 * 4. applies R18: an Approved or Scheduled task whose content changed goes back to In review.
 *
 * Versions are also kept at every step event (submitted, approved, changes requested, sent
 * back) and before and after every restore. The excerpt has no column: it is stored in the
 * `seo` JSON under `excerpt` and written to `post_excerpt` on sync.
 *
 * @phpstan-import-type SyncResult from ContentSync
 */
class ContentService {

	/**
	 * Step events that keep a version (`eorb_content_versions.step_event`).
	 *
	 * @var list<string>
	 */
	public const STEP_EVENTS = array( 'submitted', 'approved', 'changes_requested', 'sent_back' );

	/**
	 * Label of the first version when the linked post already had text (R229).
	 */
	public const IMPORTED_LABEL = 'imported_from_post';

	/**
	 * Longest excerpt kept.
	 */
	public const EXCERPT_MAX = 2000;

	/**
	 * Largest `analysis` JSON kept, in bytes.
	 */
	public const ANALYSIS_MAX = 65536;

	/**
	 * SEO text fields and their longest length.
	 *
	 * @var array<string, int>
	 */
	private const SEO_TEXT = array(
		'title'         => 200,
		'description'   => 500,
		'focus_keyword' => 100,
	);

	/**
	 * Content storage.
	 *
	 * @var ContentRepository
	 */
	private ContentRepository $contents;

	/**
	 * Version storage.
	 *
	 * @var VersionRepository
	 */
	private VersionRepository $versions;

	/**
	 * Doc validation.
	 *
	 * @var DocSchema
	 */
	private DocSchema $schema;

	/**
	 * Block sync.
	 *
	 * @var ContentSync
	 */
	private ContentSync $sync;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Task changes (title).
	 *
	 * @var TaskService
	 */
	private TaskService $task_service;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Settings (version interval).
	 *
	 * @var SettingsRepository|null
	 */
	private ?SettingsRepository $settings;

	/**
	 * Approval reset (R18); resolved when first needed.
	 *
	 * @var Closure(): (ApprovalResetWatcher|null)
	 */
	private Closure $watcher;

	/**
	 * The clock: Unix time now.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Canonical URL parameter rules (EO-WF-029).
	 *
	 * @var CanonicalParams|null
	 */
	private ?CanonicalParams $canonical;

	/**
	 * Post content to editor doc, for posts that already have text (R229).
	 *
	 * @var HtmlToDoc|null
	 */
	private ?HtmlToDoc $html;

	/**
	 * Build the service.
	 *
	 * @param ContentRepository       $contents     Content storage.
	 * @param VersionRepository       $versions     Version storage.
	 * @param DocSchema               $schema       Doc validation.
	 * @param ContentSync             $sync         Block sync.
	 * @param TaskRepository          $tasks        Tasks.
	 * @param TaskService             $task_service Task changes.
	 * @param ActivityLogger          $activity     Activity log.
	 * @param SettingsRepository|null $settings     Settings.
	 * @param Closure|null            $watcher      Returns the approval-reset watcher, or null.
	 * @param Closure|null            $clock        Returns the Unix time (tests).
	 * @param CanonicalParams|null    $canonical    Canonical URL parameter rules (none: kept as sent).
	 * @param HtmlToDoc|null          $html         Post content to editor doc (none: new content starts empty).
	 * @phpstan-param (Closure(): (ApprovalResetWatcher|null))|null $watcher
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( ContentRepository $contents, VersionRepository $versions, DocSchema $schema, ContentSync $sync, TaskRepository $tasks, TaskService $task_service, ActivityLogger $activity, ?SettingsRepository $settings = null, ?Closure $watcher = null, ?Closure $clock = null, ?CanonicalParams $canonical = null, ?HtmlToDoc $html = null ) {
		$this->contents     = $contents;
		$this->versions     = $versions;
		$this->schema       = $schema;
		$this->sync         = $sync;
		$this->tasks        = $tasks;
		$this->task_service = $task_service;
		$this->activity     = $activity;
		$this->settings     = $settings;
		$this->watcher      = $watcher ?? static fn(): ?ApprovalResetWatcher => null;
		$this->clock        = $clock ?? static fn(): int => time();
		$this->canonical    = $canonical;
		$this->html         = $html;
	}

	/**
	 * Replace the clock (tests: "fake clock", TC-WF-027).
	 *
	 * @param Closure $clock Returns the Unix time.
	 * @phpstan-param Closure(): int $clock
	 */
	public function set_clock( Closure $clock ): void {
		$this->clock = $clock;
	}

	/**
	 * The content of a task, created when it has none yet. Content that was never saved and is
	 * still blank while its linked post has text takes the post's text first (R229), so the
	 * first save can't write an empty doc over the post. Text changed in WordPress since is
	 * taken the same way (OutsideEdits, R1002).
	 *
	 * @param Task $task Task.
	 */
	public function for_task( Task $task ): Content {
		$content = $this->contents->find_by_task( $task->id );

		return null === $content ? $this->create( $task ) : $this->take_outside_edit( $task, $this->import_into_blank( $task, $content ) );
	}

	/**
	 * The content of a task, if it has one.
	 *
	 * @param int $task_id Task.
	 */
	public function find( int $task_id ): ?Content {
		return $this->contents->find_by_task( $task_id );
	}

	/**
	 * Create the content of a task (with the task: rest-api.md `POST /tasks`). It starts empty,
	 * unless the linked post already has text (REST, XML-RPC, imports, older drafts): then the
	 * post's content and excerpt are converted with HtmlToDoc (`reattach`) and kept as the
	 * first version, "Imported from the post" (R229). Nothing is written to the post and the
	 * approval reset (R18) doesn't run.
	 *
	 * @param Task $task Task.
	 */
	public function create( Task $task ): Content {
		$post     = $this->post_with_text( $task );
		$imported = null === $post ? null : $this->import_post( $post );
		$doc      = $imported['doc'] ?? DocSchema::empty_doc();
		$seo      = $imported['seo'] ?? array();

		$content = $this->contents->create(
			array(
				'task_id'           => $task->id,
				'post_id'           => $task->post_id,
				'doc'               => DocSchema::canonical( $doc ),
				'schema_version'    => DocSchema::VERSION,
				'version'           => 1,
				'content_hash'      => self::hash( $doc, $task->title, is_string( $seo['excerpt'] ?? null ) ? $seo['excerpt'] : '' ),
				'seo'               => self::seo_json( $seo ),
				'word_count'        => DocSchema::word_count( $doc ),
				'open_suggestions'  => DocSchema::open_suggestions( $doc ),
				'sync_state'        => Content::SYNC_PENDING,
				'locale'            => $task->locale,
				'translation_group' => $task->translation_group,
				'updated_by'        => get_current_user_id(),
			) + ( $imported['detached'] ?? array() )
		);

		if ( null !== $imported && null === $this->versions->latest( $content->id ) ) {
			$this->keep_version( $content, self::imported_title( $task, $post ), self::IMPORTED_LABEL, null, null );
		}

		return $content;
	}

	/**
	 * Save the editor content (`PUT /tasks/{id}/content`).
	 *
	 * @param Task                 $task  Task.
	 * @param array<string, mixed> $input `doc`, `expected_version` (required), `title?`, `excerpt?`, `seo?`, `analysis?`.
	 * @return array{content: Content, sync: SyncResult, version: ContentVersion|null, removed_code: bool, removed_canonical_params: list<string>}
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_invalid_doc`, `409 eorb_conflict`, `409 eorb_detached`.
	 */
	public function save( Task $task, array $input ): array {
		$content = $this->for_task( $task );
		if ( $content->is_detached() ) {
			self::fail_detached();
		}

		$expected = $input['expected_version'] ?? null;
		if ( ! is_int( $expected ) && ! ( is_string( $expected ) && ctype_digit( $expected ) ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s): expected_version', 'editorialorbit' ), 400, array( 'params' => array( 'expected_version' => __( 'Send the version you started editing from.', 'editorialorbit' ) ) ) );
		}
		if ( (int) $expected !== $content->version ) {
			self::fail_conflict( $content );
		}
		if ( ! array_key_exists( 'doc', $input ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s): doc', 'editorialorbit' ), 400, array( 'params' => array( 'doc' => __( 'Send the content.', 'editorialorbit' ) ) ) );
		}

		$doc     = $this->schema->validate( $input['doc'] );
		$title   = array_key_exists( 'title', $input ) ? $this->valid_title( $task, $input['title'] ) : null;
		$seo     = $content->seo;
		$errors  = array();
		$excerpt = $content->excerpt();
		if ( array_key_exists( 'excerpt', $input ) ) {
			$excerpt = self::valid_excerpt( $input['excerpt'], $errors );
		}
		$removed = array();
		if ( array_key_exists( 'seo', $input ) ) {
			$seo = self::valid_seo( $input['seo'], $errors );
			if ( null !== $this->canonical && is_string( $seo['canonical'] ?? null ) ) {
				$clean            = $this->canonical->clean( $seo['canonical'] );
				$seo['canonical'] = $clean['url'];
				$removed          = $clean['removed'];
			}
		}
		$seo['excerpt'] = $excerpt;
		if ( '' === $excerpt ) {
			unset( $seo['excerpt'] );
		}
		$analysis = array_key_exists( 'analysis', $input ) ? self::valid_analysis( $input['analysis'], $errors ) : false;
		if ( array() !== $errors ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
				400,
				array( 'params' => $errors )
			);
		}

		return $this->apply( $task, $content, $doc, $title, $seo, $analysis, null, DocSchema::markup_of( $content->doc ) ) + array( 'removed_canonical_params' => $removed );
	}

	/**
	 * Write the stored content to the linked post again (`POST /tasks/{id}/content/sync`, the
	 * retry job, `wp editorialorbit content sync`), even when the last sync wrote the same bytes.
	 * R18 applies to what is written, as for a save.
	 *
	 * @param Task $task Task.
	 * @phpstan-return SyncResult
	 * @throws RestError `409 eorb_detached`.
	 */
	public function resync( Task $task ): array {
		$content = $this->for_task( $task );
		if ( $content->is_detached() ) {
			self::fail_detached();
		}

		$sync = $this->sync->sync( $content, $task, true );
		$this->reset_approval( $task, $content, $content, $sync );

		return $sync;
	}

	/**
	 * Restore a version (`POST /tasks/{id}/content/versions/{v}/restore`): the current content
	 * is kept as a version, the content becomes the old one, and that is kept as a new version.
	 * The approval reset (R18) applies as for any save.
	 *
	 * @param Task $task    Task.
	 * @param int  $version Version number.
	 * @return array{content: Content, sync: SyncResult, version: ContentVersion|null}
	 * @throws RestError `404 eorb_not_found`, `409 eorb_detached`.
	 */
	public function restore( Task $task, int $version ): array {
		$content = $this->for_task( $task );
		$old     = $this->versions->find( $content->id, $version );
		if ( null === $old ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}
		if ( $content->is_detached() ) {
			self::fail_detached();
		}

		$this->keep_version( $content, $task->title, 'before_restore:' . $version, null, null );

		$title  = '' === trim( $old->title ) ? null : $old->title;
		$result = $this->apply( $task, $content, $old->doc, $title, $content->seo, false, 'restored:' . $version, array_replace_recursive( DocSchema::markup_of( $content->doc ), DocSchema::markup_of( $old->doc ) ) );

		$this->activity->log(
			'content.restored',
			'content',
			$content->id,
			array(
				'task_id' => $task->id,
				'meta'    => array(
					'version'     => $version,
					'new_version' => $result['version']?->version,
				),
			)
		);

		return $result;
	}

	/**
	 * Bring a post edited in WordPress back to the editor (`POST /tasks/{id}/reattach`, EO-WF-031):
	 * the editor text is kept as a version first (`before_reattach`), the doc converted from the
	 * post becomes the content and a new version (`reattached`), the detached columns are cleared
	 * and the content syncs to the post again. R18 applies as for any save.
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $doc     The doc converted from the post (HtmlToDoc).
	 * @param string|null          $title   The post's title, or null to keep the task's.
	 * @param string               $excerpt The post's excerpt.
	 * @return array{content: Content, sync: SyncResult, version: ContentVersion|null}
	 * @throws RestError `400 eorb_invalid_doc`, `409 eorb_conflict`.
	 */
	public function reattach( Task $task, array $doc, ?string $title, string $excerpt ): array {
		$content = $this->for_task( $task );
		$doc     = $this->schema->validate( $doc );

		$this->keep_version( $content, $task->title, 'before_reattach', null, null );
		OutsideEdits::taken( (int) $task->post_id );

		$seo            = $content->seo;
		$seo['excerpt'] = trim( sanitize_textarea_field( mb_substr( $excerpt, 0, self::EXCERPT_MAX ) ) );
		if ( '' === $seo['excerpt'] ) {
			unset( $seo['excerpt'] );
		}

		return $this->apply(
			$task,
			$content,
			$doc,
			$title,
			$seo,
			false,
			'reattached',
			DocSchema::markup_of( $doc ), // The post's own blocks, saved in WordPress.
			array(
				'detached_at'   => null,
				'detached_by'   => null,
				'detach_reason' => null,
			)
		);
	}

	/**
	 * Keep a version at a step event (EO-WF-027). Nothing happens for a task without content.
	 *
	 * @param int      $task_id Task.
	 * @param string   $event   One of STEP_EVENTS.
	 * @param int|null $step_id Workflow step.
	 */
	public function step_event( int $task_id, string $event, ?int $step_id ): void {
		if ( ! in_array( $event, self::STEP_EVENTS, true ) ) {
			return;
		}

		$content = $this->contents->find_by_task( $task_id );
		$task    = $this->tasks->get( $task_id );
		if ( null === $content || null === $task ) {
			return;
		}

		$this->keep_version( $content, $task->title, '', $event, $step_id );
	}

	/**
	 * A page of versions, newest first (without docs).
	 *
	 * @param Content $content Content.
	 * @param int     $page    Page (from 1).
	 * @param int     $per_page Page size.
	 * @return array{versions: list<ContentVersion>, total: int}
	 */
	public function versions( Content $content, int $page, int $per_page ): array {
		return array(
			'versions' => $this->versions->page( $content->id, $per_page, ( max( 1, $page ) - 1 ) * $per_page ),
			'total'    => $this->versions->count( $content->id ),
		);
	}

	/**
	 * One version.
	 *
	 * @param Content $content Content.
	 * @param int     $version Version number.
	 */
	public function version( Content $content, int $version ): ?ContentVersion {
		return $this->versions->find( $content->id, $version );
	}

	/**
	 * Seconds between versions kept while editing: `editor_version_interval_minutes` × 60,
	 * filtered by `eorb_version_interval`.
	 */
	public function version_interval(): int {
		$minutes = 10;
		if ( null !== $this->settings ) {
			try {
				$value   = $this->settings->get( 'general', 'editor_version_interval_minutes' );
				$minutes = is_numeric( $value ) ? (int) $value : 10;
			} catch ( Throwable $error ) {
				$minutes = 10;
			}
		}

		/**
		 * Filters the seconds between content versions kept while editing (EO-WF-027).
		 *
		 * @param int $seconds Seconds (600 by default).
		 */
		$seconds = apply_filters( 'eorb_version_interval', max( 1, $minutes ) * 60 );

		return is_numeric( $seconds ) ? max( 1, (int) $seconds ) : 600; // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
	}

	/**
	 * Whether a user may edit the content: `eorb_edit_task` and, with a linked post, `edit_post`
	 * on it (EO-WF-024; read-only otherwise).
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 */
	public static function can_edit( Task $task, int $user_id ): bool {
		if ( $user_id <= 0 || ! user_can( $user_id, 'eorb_edit_task', $task->id ) ) {
			return false;
		}

		return null === $task->post_id || ! get_post( $task->post_id ) instanceof WP_Post || user_can( $user_id, 'edit_post', $task->post_id );
	}

	/**
	 * `sha256( canonical doc \0 title \0 excerpt )` (data-model.md `content_hash`).
	 *
	 * @param array<string, mixed> $doc     Doc.
	 * @param string               $title   Title.
	 * @param string               $excerpt Excerpt.
	 */
	public static function hash( array $doc, string $title, string $excerpt ): string {
		return hash( 'sha256', DocSchema::canonical( $doc ) . "\0" . $title . "\0" . $excerpt );
	}

	/**
	 * Write new content, keep versions, sync and apply R18.
	 *
	 * @param Task                               $task     Task.
	 * @param Content                            $content  Content as loaded.
	 * @param array<string, mixed>               $doc      Valid doc.
	 * @param string|null                        $title    New title, or null to keep it.
	 * @param array<string, mixed>               $seo      SEO fields (+ excerpt).
	 * @param array<string, mixed>|null|false    $analysis New analysis, null to clear, false to keep.
	 * @param string|null                        $restored Label of the version always kept (`restored:{v}`, `reattached`), else null.
	 * @param array<string, array<string, true>> $keep   Markup that is stored already (DocSchema::markup_of()).
	 * @param array<string, null>                $extra    More columns to write with the save (re-attach clears `detached_*`).
	 * @return array{content: Content, sync: SyncResult, version: ContentVersion|null, removed_code: bool}
	 * @throws RestError `409 eorb_conflict`.
	 */
	private function apply( Task $task, Content $content, array $doc, ?string $title, array $seo, $analysis, ?string $restored, array $keep, array $extra = array() ): array {
		$user_id = get_current_user_id();
		// Always filtered. Blocks that are stored already stay as they are for people WordPress
		// lets keep such markup; WordPress filters everyone else's whole post, and so does this.
		$sent      = $doc;
		$doc       = DocSchema::filter_markup( $doc, current_user_can( 'unfiltered_html' ) ? $keep : array() );
		$new_title = $title ?? $task->title;
		$excerpt   = is_string( $seo['excerpt'] ?? null ) ? $seo['excerpt'] : '';
		$hash      = self::hash( $doc, $new_title, $excerpt );

		try {
			$seo_json = array() === $seo ? null : Json::encode( $seo );
		} catch ( JsonException $error ) {
			$seo_json = null;
		}

		$changes = array(
			'doc'              => DocSchema::canonical( $doc ),
			'schema_version'   => DocSchema::VERSION,
			'content_hash'     => $hash,
			'seo'              => $seo_json,
			'word_count'       => DocSchema::word_count( $doc ),
			'open_suggestions' => DocSchema::open_suggestions( $doc ),
			'post_id'          => $task->post_id,
			'updated_by'       => $user_id,
			'updated_at'       => $this->now(),
		) + $extra;
		if ( false !== $analysis ) {
			try {
				$changes['analysis'] = null === $analysis ? null : Json::encode( $analysis );
			} catch ( JsonException $error ) {
				$changes['analysis'] = null;
			}
		}
		if ( ! $content->hold_sync && null !== $task->post_id && $hash !== $content->content_hash ) {
			$changes['sync_state'] = Content::SYNC_PENDING;
		}

		if ( ! $this->contents->save( $content->id, $content->version, $changes ) ) {
			self::fail_conflict( $this->contents->find( $content->id ) ?? $content );
		}

		$saved = $this->contents->find( $content->id );
		if ( null === $saved ) {
			self::fail_conflict( $content );
		}

		if ( $new_title !== $task->title ) {
			$task = $this->task_service->update( $task, array( 'title' => $new_title ) );
		}

		$version = null !== $restored
			? $this->keep_version( $saved, $task->title, $restored, null, null )
			: $this->keep_interval_version( $saved, $task->title );

		/**
		 * Fires after the editor content was saved (before it syncs to the post).
		 *
		 * @param Content $content The content as saved.
		 * @param int     $version Its new version (save counter).
		 * @param int     $user_id Who saved it.
		 */
		do_action( 'eorb_content_saved', $saved, $saved->version, $user_id );

		$sync = $this->sync->sync( $saved, $task );

		$this->reset_approval( $task, $content, $saved, $sync );

		return array(
			'content'      => $this->contents->find( $content->id ) ?? $saved,
			'sync'         => $sync,
			'version'      => $version,
			'removed_code' => DocSchema::lost_markup( $sent, $doc ),
		);
	}

	/**
	 * R18: a changed content of an Approved or Scheduled task resets the approval. When the post
	 * was written, the post's hash is compared with the approved one (as for any post save);
	 * when it couldn't be (no post, held, failed), a changed content hash is enough.
	 *
	 * @param Task    $task   Task.
	 * @param Content $before Content before the save.
	 * @param Content $after  Content after the save.
	 * @param array   $sync   The sync result.
	 * @phpstan-param SyncResult $sync
	 */
	private function reset_approval( Task $task, Content $before, Content $after, array $sync ): void {
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;
		if ( ! in_array( $task->status, array( StatusRegistry::APPROVED, StatusRegistry::SCHEDULED ), true ) ) {
			return;
		}

		$watcher = ( $this->watcher )();
		if ( null === $watcher ) {
			return;
		}

		$source = ActivityLogger::detect_source();
		$post   = null === $task->post_id ? null : get_post( $task->post_id );
		if ( Content::SYNC_OK === $sync['sync_state'] && $post instanceof WP_Post ) {
			clean_post_cache( $post->ID );
			$post = get_post( $post->ID );
			if ( $post instanceof WP_Post ) {
				$watcher->reset_if_changed( $task, ApprovalResetWatcher::post_hash( $post ), $source );
			}
			return;
		}

		if ( $before->content_hash !== $after->content_hash ) {
			// The post wasn't written, so its hash can't tell; the content did change.
			$watcher->featured_image_changed( $task, $source );
		}
	}

	/**
	 * Keep a version when the newest one is older than the interval (or there is none).
	 *
	 * @param Content $content Content as saved.
	 * @param string  $title   Title.
	 */
	private function keep_interval_version( Content $content, string $title ): ?ContentVersion {
		$latest = $this->versions->latest( $content->id );
		if ( null !== $latest ) {
			$kept = strtotime( $latest->created_at . ' UTC' );
			if ( false !== $kept && ( ( $this->clock )() - $kept ) < $this->version_interval() ) {
				return null;
			}
		}

		$version = $this->keep_version( $content, $title, '', null, null );
		$this->activity->log(
			'content.saved',
			'content',
			$content->id,
			array(
				'task_id' => $content->task_id,
				'meta'    => array(
					'version'      => $version->version,
					'save_version' => $content->version,
					'word_count'   => $content->word_count,
				),
			)
		);

		return $version;
	}

	/**
	 * Keep the content as a version.
	 *
	 * @param Content     $content    Content.
	 * @param string      $title      Title.
	 * @param string      $label      Label.
	 * @param string|null $step_event Step event.
	 * @param int|null    $step_id    Step.
	 */
	private function keep_version( Content $content, string $title, string $label, ?string $step_event, ?int $step_id ): ContentVersion {
		return $this->versions->add(
			$content->id,
			DocSchema::canonical( $content->doc ),
			$title,
			$label,
			$step_event,
			$step_id,
			get_current_user_id(),
			$this->now()
		);
	}

	/**
	 * R229 for content created empty before its post had text (Link existing post, rows made
	 * before R229): content never saved (`version` 1), not detached, blank, whose linked post
	 * has content or an excerpt takes the post's text as a save (`version` 2) and a version,
	 * "Imported from the post". An editor that loaded the blank doc then gets `409
	 * eorb_conflict` on save instead of writing it over the post. No sync, no R18.
	 *
	 * @param Task    $task    Task.
	 * @param Content $content Its content.
	 */
	private function import_into_blank( Task $task, Content $content ): Content {
		if ( 1 !== $content->version || $content->is_detached() || '' !== $content->excerpt() || ! self::is_blank( $content->doc ) ) {
			return $content;
		}

		$post = $this->post_with_text( $task );
		if ( null === $post ) {
			return $content;
		}

		$imported = $this->import_post( $post );
		$doc      = $imported['doc'];
		$seo      = $imported['seo'] + $content->seo;
		$excerpt  = is_string( $seo['excerpt'] ?? null ) ? $seo['excerpt'] : '';
		$changes  = array(
			'doc'              => DocSchema::canonical( $doc ),
			'schema_version'   => DocSchema::VERSION,
			'content_hash'     => self::hash( $doc, $task->title, $excerpt ),
			'seo'              => self::seo_json( $seo ),
			'word_count'       => DocSchema::word_count( $doc ),
			'open_suggestions' => DocSchema::open_suggestions( $doc ),
			'post_id'          => $task->post_id,
			'updated_at'       => $this->now(),
		) + $imported['detached'];

		if ( ! $this->contents->save( $content->id, $content->version, $changes ) ) {
			// Someone else saved or imported first: theirs stands.
			return $this->contents->find( $content->id ) ?? $content;
		}

		$saved = $this->contents->find( $content->id ) ?? $content;
		$this->keep_version( $saved, self::imported_title( $task, $post ), self::IMPORTED_LABEL, null, null );

		return $saved;
	}

	/**
	 * The linked post was changed in WordPress (its type has no review steps, or Workflows is
	 * off): the editor text is kept as a version, then the post's text, excerpt and title become
	 * the content as a save, so an editor with the old text gets `409 eorb_conflict`. Nothing is
	 * written to the post.
	 *
	 * @param Task    $task    Task.
	 * @param Content $content Its content.
	 */
	private function take_outside_edit( Task $task, Content $content ): Content {
		$post = null === $task->post_id || null === $this->html || $content->is_detached() || ! OutsideEdits::pending( $task->post_id ) ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			return $content;
		}

		$imported = $this->import_post( $post );
		$doc      = $imported['doc'];
		$seo      = $imported['seo'] + array_diff_key( $content->seo, array( 'excerpt' => true ) );
		$excerpt  = is_string( $seo['excerpt'] ?? null ) ? $seo['excerpt'] : '';
		$title    = mb_substr( trim( sanitize_text_field( $post->post_title ) ), 0, 200 );
		$title    = '' === $title ? $task->title : $title;
		$changes  = array(
			'doc'              => DocSchema::canonical( $doc ),
			'schema_version'   => DocSchema::VERSION,
			'content_hash'     => self::hash( $doc, $title, $excerpt ),
			'seo'              => self::seo_json( $seo ),
			'word_count'       => DocSchema::word_count( $doc ),
			'open_suggestions' => DocSchema::open_suggestions( $doc ),
			'updated_at'       => $this->now(),
		) + $imported['detached'];

		$this->keep_version( $content, $task->title, 'before_reattach', null, null );
		if ( ! $this->contents->save( $content->id, $content->version, $changes ) ) {
			return $this->contents->find( $content->id ) ?? $content;
		}
		OutsideEdits::taken( $post->ID );
		if ( $title !== $task->title ) {
			$this->tasks->update( $task->id, array( 'title' => $title ) );
			$this->tasks->forget( $task->id );
		}

		$saved = $this->contents->find( $content->id ) ?? $content;
		$this->keep_version( $saved, $title, 'reattached', null, null );

		return $saved;
	}

	/**
	 * The task's linked post when it has content or an excerpt to keep (R229), else null.
	 *
	 * @param Task $task Task.
	 */
	private function post_with_text( Task $task ): ?WP_Post {
		if ( null === $this->html || null === $task->post_id ) {
			return null;
		}

		$post = get_post( $task->post_id );
		if ( ! $post instanceof WP_Post || in_array( $post->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
			return null;
		}

		return '' === trim( $post->post_content ) && '' === trim( $post->post_excerpt ) ? null : $post;
	}

	/**
	 * Convert a post's content and excerpt for the editor, as re-attach does (EO-WF-031). Content
	 * the schema refuses is kept whole as one HTML block; content too large for the editor (over
	 * 2 MB) stays in WordPress: the content is created detached, so a save can't write over it.
	 *
	 * @param WP_Post $post Post.
	 * @return array{doc: array<string, mixed>, seo: array<string, string>, detached: array<string, string|int>}
	 */
	private function import_post( WP_Post $post ): array {
		$seo     = array();
		$excerpt = trim( sanitize_textarea_field( mb_substr( $post->post_excerpt, 0, self::EXCERPT_MAX ) ) );
		if ( '' !== $excerpt ) {
			$seo['excerpt'] = $excerpt;
		}

		$html = (string) $post->post_content;
		if ( '' === trim( $html ) || null === $this->html ) {
			return array(
				'doc'      => DocSchema::empty_doc(),
				'seo'      => $seo,
				'detached' => array(),
			);
		}

		$candidates = DocSchema::html_too_large( $html ) ? array() : array(
			$this->html->convert( $html, 'reattach' )['doc'],
			array(
				'type'    => 'doc',
				'content' => array(
					array(
						'type'  => 'htmlBlock',
						'attrs' => array( 'html' => $html ),
					),
				),
			),
		);
		foreach ( $candidates as $candidate ) {
			try {
				return array(
					'doc'      => $this->schema->validate( $candidate ),
					'seo'      => $seo,
					'detached' => array(),
				);
			} catch ( RestError $error ) {
				unset( $error );
			}
		}

		$reason = __( 'This post is too large for the EditorialOrbit editor, so it\'s edited in WordPress.', 'editorialorbit' );
		update_post_meta(
			$post->ID,
			ManagedPostGuard::DETACHED_META,
			wp_slash(
				(string) wp_json_encode(
					array(
						'at'     => (string) Dates::to_iso( Dates::now_utc() ),
						'by'     => 0,
						'reason' => $reason,
					)
				)
			)
		);

		return array(
			'doc'      => DocSchema::empty_doc(),
			'seo'      => $seo,
			'detached' => array(
				'detached_at'   => Dates::now_utc(),
				'detached_by'   => 0,
				'detach_reason' => $reason,
			),
		);
	}

	/**
	 * Whether a doc has nothing in it (no node beyond empty paragraphs).
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	private static function is_blank( array $doc ): bool {
		$nodes = is_array( $doc['content'] ?? null ) ? $doc['content'] : array();
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || 'paragraph' !== ( $node['type'] ?? null ) || ! empty( $node['content'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Title kept with the imported version: the task's, else the post's.
	 *
	 * @param Task         $task Task.
	 * @param WP_Post|null $post Post.
	 */
	private static function imported_title( Task $task, ?WP_Post $post ): string {
		$title = trim( $task->title );

		return '' !== $title || null === $post ? $title : mb_substr( trim( sanitize_text_field( $post->post_title ) ), 0, 200 );
	}

	/**
	 * The `seo` column: JSON, or null when empty.
	 *
	 * @param array<string, mixed> $seo SEO fields (+ excerpt).
	 */
	private static function seo_json( array $seo ): ?string {
		try {
			return array() === $seo ? null : Json::encode( $seo );
		} catch ( JsonException $error ) {
			return null;
		}
	}

	/**
	 * Now, from the clock, as a UTC database date.
	 */
	private function now(): string {
		return gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
	}

	/**
	 * A title from the editor: 1–200 characters; empty only while the task has none (R96).
	 *
	 * @param Task  $task  Task.
	 * @param mixed $value Title.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function valid_title( Task $task, $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		$title = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		if ( '' === $title && '' === $task->title ) {
			return null;
		}
		if ( '' === $title || mb_strlen( $title ) > 200 ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s): title', 'editorialorbit' ), 400, array( 'params' => array( 'title' => __( 'Add a title of 1 to 200 characters.', 'editorialorbit' ) ) ) );
		}

		return $title;
	}

	/**
	 * The excerpt: plain text, at most EXCERPT_MAX characters.
	 *
	 * @param mixed                 $value  Excerpt.
	 * @param array<string, string> $errors Errors so far.
	 */
	private static function valid_excerpt( $value, array &$errors ): string {
		if ( null === $value ) {
			return '';
		}
		if ( ! is_string( $value ) || mb_strlen( $value ) > self::EXCERPT_MAX ) {
			/* translators: %d: maximum length. */
			$errors['excerpt'] = sprintf( __( 'Keep the excerpt under %d characters.', 'editorialorbit' ), self::EXCERPT_MAX );
			return '';
		}

		return trim( sanitize_textarea_field( $value ) );
	}

	/**
	 * The SEO fields (EO-WF-029): `title`, `description`, `slug`, `focus_keyword`, `canonical`,
	 * `og: {title, description, image_id}`. They reach the post's SEO meta on sync (SeoSync).
	 *
	 * @param mixed                 $value  SEO object.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>
	 */
	private static function valid_seo( $value, array &$errors ): array {
		if ( null === $value ) {
			return array();
		}
		if ( ! is_array( $value ) ) {
			$errors['seo'] = __( 'SEO fields must be an object.', 'editorialorbit' );
			return array();
		}

		$seo = array();
		foreach ( self::SEO_TEXT as $key => $max ) {
			if ( ! isset( $value[ $key ] ) ) {
				continue;
			}
			if ( ! is_string( $value[ $key ] ) || mb_strlen( $value[ $key ] ) > $max ) {
				/* translators: 1: field name, 2: maximum length. */
				$errors['seo'] = sprintf( __( 'Keep the SEO %1$s under %2$d characters.', 'editorialorbit' ), $key, $max );
				continue;
			}
			$seo[ $key ] = trim( sanitize_text_field( $value[ $key ] ) );
		}
		if ( isset( $value['slug'] ) ) {
			$seo['slug'] = is_string( $value['slug'] ) ? sanitize_title( mb_substr( $value['slug'], 0, 200 ) ) : '';
		}
		if ( isset( $value['canonical'] ) ) {
			$canonical = is_string( $value['canonical'] ) ? esc_url_raw( trim( $value['canonical'] ), array( 'http', 'https' ) ) : '';
			if ( is_string( $value['canonical'] ) && '' !== trim( $value['canonical'] ) && '' === $canonical ) {
				$errors['seo'] = __( 'Use a full web address (https://…) for the original page.', 'editorialorbit' );
			}
			$seo['canonical'] = $canonical;
		}
		if ( isset( $value['og'] ) && is_array( $value['og'] ) ) {
			$og = array();
			foreach ( array( 'title', 'description' ) as $key ) {
				if ( isset( $value['og'][ $key ] ) && is_string( $value['og'][ $key ] ) ) {
					$og[ $key ] = mb_substr( trim( sanitize_text_field( $value['og'][ $key ] ) ), 0, 500 );
				}
			}
			if ( isset( $value['og']['image_id'] ) && is_numeric( $value['og']['image_id'] ) && (int) $value['og']['image_id'] > 0 ) {
				$og['image_id'] = (int) $value['og']['image_id'];
			}
			$seo['og'] = $og;
		}

		return array_filter( $seo, static fn( $field ): bool => '' !== $field && array() !== $field );
	}

	/**
	 * The yoastseo analysis result, kept as sent (at most ANALYSIS_MAX bytes).
	 *
	 * @param mixed                 $value  Analysis.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>|null
	 */
	private static function valid_analysis( $value, array &$errors ): ?array {
		if ( null === $value ) {
			return null;
		}

		try {
			$size = is_array( $value ) ? strlen( Json::encode( $value ) ) : self::ANALYSIS_MAX + 1;
		} catch ( JsonException $error ) {
			$size = self::ANALYSIS_MAX + 1;
		}
		if ( ! is_array( $value ) || $size > self::ANALYSIS_MAX ) {
			$errors['analysis'] = __( 'The analysis must be an object under 64 KB.', 'editorialorbit' );
			return null;
		}

		return $value;
	}

	/**
	 * `409 eorb_conflict` with the current version.
	 *
	 * @param Content $content Current content.
	 * @throws RestError Always.
	 */
	private static function fail_conflict( Content $content ): never {
		throw new RestError(
			'eorb_conflict',
			__( 'Someone else saved this content. Reload to see their changes.', 'editorialorbit' ),
			409,
			array(
				'version'    => $content->version,
				'updated_by' => $content->updated_by,
			)
		);
	}

	/**
	 * `409 eorb_detached`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_detached(): never {
		throw new RestError( 'eorb_detached', __( 'This post is edited in WordPress now. Edit it in EditorialOrbit again to change it here.', 'editorialorbit' ), 409 );
	}
}
