<?php
/**
 * Tasks, linked posts, editor content and runs (importer-bundle.md §4.2, §2.6; M2-T12,
 * M2-T22, M2-T23).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Locale\LocaleDefaults;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Seo\SeoMetaWriter;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Modules\Workflows\Editor\HtmlToDoc;
use EditorialOrbit\Modules\Workflows\Editor\SeoSync;
use EditorialOrbit\Modules\Workflows\Editor\VersionRepository;
use EditorialOrbit\Modules\Workflows\Engine\SingleStepEngine;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Json;
use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * For each task:
 *
 * 1. The `eorb_tasks` row (title, type, status, campaign, assignee, dates, archived) with
 *    `origin = import`; linked campaigns in `eorb_task_campaigns`.
 * 2. A linked post when the task has article content or was published: the master
 *    destination's existing post when its ID is on this site, else a new post (gated post
 *    types only: other types fail with `eorb_post_type_not_gated`).
 * 3. Editor content (EO-IMP-011): CMP asset URLs replaced, HTML → ProseMirror JSON with
 *    HtmlToDoc (`import`), stored in `eorb_contents` with a first version "Imported from CMP",
 *    then synced to core blocks; markup kept as HTML is listed in the report. SEO (EO-IMP-010,
 *    R37): the bundle's values, else the Yoast or Rank Math meta already on the post.
 * 4. The run (R8, EO-IMP-009): at the current step, earlier steps with their imported state;
 *    a finished CMP run, or a task published or scheduled in CMP, gets `gate_state =
 *    passed_imported`, and a published task's post is published with its original date inside
 *    GateGuard::allow() (`gate.passed_imported`, source `import`).
 * 5. Labels and custom fields.
 */
final class TasksImporter extends AbstractImporter {

	/**
	 * Label of the first content version.
	 */
	public const IMPORTED_VERSION = 'Imported from CMP';

	/**
	 * Old asset URLs → attachments, built once per batch.
	 *
	 * @var array<string, array{url: string, id: int}>|null
	 */
	private ?array $urls = null;

	/**
	 * Build it.
	 *
	 * @param TaskRepository $tasks  Tasks.
	 * @param PostLinker     $linker Linked posts.
	 */
	public function __construct( private TaskRepository $tasks, private PostLinker $linker ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'tasks';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return null !== $this->tasks->find( $local_id );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$this->tasks->forget( $local_id );
		$task = $this->tasks->get( $local_id );

		return null === $task ? null : array(
			'title'       => $task->title,
			'planned_at'  => $task->planned_at,
			'due_at'      => $task->due_at,
			'assignee_id' => $task->assignee_id,
			'campaign_id' => $task->campaign_id,
		);
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$this->guard(
			$context,
			$record,
			$file,
			function () use ( $record, $context ): void {
				$decision = $this->decide( $record, $context );
				$action   = $decision['action'];
				$id       = $decision['local_id'];

				if ( self::CONFLICT === $action && null !== $id ) {
					$this->conflicted( $context, $record, $id );
				} elseif ( self::CREATE === $action ) {
					$id = $this->create( $record, $context );
				} elseif ( self::UPDATE === $action && null !== $id ) {
					$this->update( $id, $record, $context );
				}

				if ( null === $id ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The task could not be saved.', 'editorialorbit' ) );
				}
				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->remember( $context, $record, 'task', $id, $decision['source_hash'] );
				}
				$this->counted( $context, $action );
			}
		);
	}

	/**
	 * Create a task with its post, content and run.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 * @throws ImportFailure When tasks can't be for the post type.
	 */
	private function create( array $record, ImportContext $context ): int {
		$post_type = self::str( $record['post_type'] ?? null ) ?? 'post';
		if ( ! $this->linker->takes_tasks( $post_type ) ) {
			/* translators: %s: post type. */
			throw new ImportFailure( 'eorb_post_type_not_gated', sprintf( __( 'Post type \'%s\' isn\'t gated', 'editorialorbit' ), $post_type ) );
		}

		$status = $this->status( $record, $context );

		// The master destination's post is on this site and already has a task: that task is the
		// import's (no duplicate), updated like a re-import.
		$master = self::master_post( $record, $post_type );
		$owner  = null === $master ? null : $this->tasks->find_by_post( $master );
		if ( null !== $owner ) {
			$this->update( $owner->id, $record, $context );
			if ( ! empty( $record['published_in_source'] ) ) {
				$run = $context->has( RunRepository::class ) ? $context->get( RunRepository::class )->open_for_task( $owner->id ) : null;
				if ( null !== $run ) {
					$context->get( RunRepository::class )->update( $run->id, array( 'gate_state' => Run::GATE_PASSED_IMPORTED ) );
				}
				$this->finish_status( $this->require_task( $owner->id ), $status, $record, $run, $context );
			}

			return $owner->id;
		}

		$id   = $this->tasks->insert(
			$this->columns( $record, $context ) + array(
				'post_type'  => $post_type,
				'status'     => StatusRegistry::DRAFT,
				'created_by' => $context->author( self::str( $record['created_by_user_source_id'] ?? null ) ),
				'origin'     => 'import',
				'created_at' => self::utc( $record['created_at'] ?? null ),
			)
		);
		$task = $this->require_task( $id );

		$this->link_campaigns( $task, $record, $context );

		$content = is_array( $record['content'] ?? null ) ? $record['content'] : null;
		if ( null !== $content || ! empty( $record['published_in_source'] ) ) {
			$task = $this->attach_post( $task, $record, $context );
			$this->content( $task, $record, $context, true );
		}

		$run = $this->start_run( $task, $record, $context );
		$this->finish_status( $this->require_task( $id ), $status, $record, $run, $context );

		$task = $this->require_task( $id );
		LabelWriter::write( is_array( $record['labels'] ?? null ) ? $record['labels'] : array(), 'task', $task->id, $task->post_id, $context );
		FieldsImporter::write( is_array( $record['fields'] ?? null ) ? $record['fields'] : array(), 'task', $task->id, $task->post_type, $task->post_id, $context );

		if ( ! empty( $record['archived'] ) ) {
			$this->tasks->update( $id, array( 'archived_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}

		return $id;
	}

	/**
	 * Update a task imported before (fields, campaigns, content, labels; the run stays).
	 *
	 * @param int                  $id      Task.
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function update( int $id, array $record, ImportContext $context ): void {
		$this->tasks->update( $id, $this->columns( $record, $context ) );
		$task = $this->require_task( $id );
		$this->link_campaigns( $task, $record, $context );
		if ( null !== $task->post_id && is_array( $record['content'] ?? null ) ) {
			$this->content( $task, $record, $context, false );
		}
		$task = $this->require_task( $id );
		LabelWriter::write( is_array( $record['labels'] ?? null ) ? $record['labels'] : array(), 'task', $task->id, $task->post_id, $context );
		FieldsImporter::write( is_array( $record['fields'] ?? null ) ? $record['fields'] : array(), 'task', $task->id, $task->post_type, $task->post_id, $context );
	}

	/**
	 * Columns written on create and update.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 * @return array<string, string|int|null>
	 */
	private function columns( array $record, ImportContext $context ): array {
		$columns = array(
			'title'       => $this->fit( $context, sanitize_text_field( (string) $record['title'] ), 200, __( 'Task titles', 'editorialorbit' ) ),
			'campaign_id' => $context->local( 'campaigns', self::str( $record['campaign_source_id'] ?? null ) ),
			'assignee_id' => $context->user( self::str( $record['assignee_user_source_id'] ?? null ) ),
			'planned_at'  => self::utc( $record['planned_at'] ?? null ),
			'due_at'      => self::utc( $record['due_at'] ?? null ),
		);
		// A bundle task's locale is kept (EO-CORE-016); without one, or with one WordPress
		// can't use, TaskRepository::insert() gives the site's on create and a re-run keeps it.
		$locale = self::str( $record['locale'] ?? null );
		if ( null !== $locale && LocaleDefaults::is_valid_locale( $locale ) ) {
			$columns['locale'] = $locale;
		}

		return $columns;
	}

	/**
	 * The task status to end with: the bundle's when the site has it, else Draft.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function status( array $record, ImportContext $context ): string {
		$status   = (string) ( $record['status'] ?? StatusRegistry::DRAFT );
		$statuses = $context->get( StatusRegistry::class );
		if ( $statuses->exists( $status ) ) {
			return $status;
		}
		/* translators: %s: status slug. */
		$context->report->notice( sprintf( __( 'Tasks with the status "%s" start in Draft: this site has no such status.', 'editorialorbit' ), $status ) );

		return StatusRegistry::DRAFT;
	}

	/**
	 * Main and linked campaigns.
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function link_campaigns( Task $task, array $record, ImportContext $context ): void {
		if ( ! $context->has( CampaignRepository::class ) ) {
			return;
		}
		$ids = array();
		foreach ( (array) ( $record['linked_campaign_source_ids'] ?? array() ) as $source_id ) {
			$id = $context->local( 'campaigns', is_scalar( $source_id ) ? (string) $source_id : null );
			if ( null !== $id && $id !== $task->campaign_id ) {
				$ids[] = $id;
			}
		}
		if ( array() !== $ids ) {
			$context->get( CampaignRepository::class )->set_linked( $task->id, array_values( array_unique( $ids ) ) );
		}
	}

	/**
	 * Link the master destination's post when it is on this site, else create a post.
	 *
	 * @param Task                 $task    Task without a post.
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function attach_post( Task $task, array $record, ImportContext $context ): Task {
		$existing = self::master_post( $record, $task->post_type );
		if ( null !== $existing && null === $this->tasks->find_by_post( $existing ) ) {
			try {
				return $this->linker->link( $task, $existing, 'import' );
			} catch ( RestError $error ) {
				unset( $error ); // Fall back to a new post.
			}
		}

		$task    = $this->linker->create_post( $task );
		$content = is_array( $record['content'] ?? null ) ? $record['content'] : array();
		$changes = array(
			'ID'          => (int) $task->post_id,
			'post_author' => $context->author( self::str( $record['created_by_user_source_id'] ?? null ) ),
		);
		$slug    = self::str( $content['slug'] ?? null );
		if ( null !== $slug ) {
			$changes['post_name'] = sanitize_title( $slug );
		}
		ContentSync::while_syncing( (int) $task->post_id, static fn() => wp_update_post( $changes ) );

		return $this->require_task( $task->id );
	}

	/**
	 * The ID of a post on this site that the master destination points at.
	 *
	 * @param array<string, mixed> $record    Record.
	 * @param string               $post_type Expected post type.
	 */
	public static function master_post( array $record, string $post_type ): ?int {
		foreach ( (array) ( $record['destinations'] ?? array() ) as $destination ) {
			if ( ! is_array( $destination ) || ! self::is_this_site( (string) ( $destination['site_url'] ?? '' ) ) ) {
				continue;
			}
			$id   = is_numeric( $destination['remote_post_id'] ?? null ) ? (int) $destination['remote_post_id'] : 0;
			$post = $id > 0 ? get_post( $id ) : null;
			if ( $post instanceof WP_Post && $post->post_type === $post_type && ! in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * Whether a URL is this site (same host and path as the home URL).
	 *
	 * @param string $url URL.
	 */
	public static function is_this_site( string $url ): bool {
		return '' !== $url && self::normal_url( $url ) === self::normal_url( home_url( '/' ) );
	}

	/**
	 * Host and path of a site URL, lower case, no scheme, `www.` or trailing slash.
	 *
	 * @param string $url URL.
	 */
	public static function normal_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return strtolower( rtrim( $url, '/' ) );
		}
		$host = strtolower( (string) $parts['host'] );
		$host = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		return $host . $port . rtrim( strtolower( (string) ( $parts['path'] ?? '' ) ), '/' );
	}

	/**
	 * Editor content and SEO (EO-IMP-011, EO-IMP-010).
	 *
	 * @param Task                 $task    Task with a post.
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 * @param bool                 $first   First import (else an update).
	 */
	private function content( Task $task, array $record, ImportContext $context, bool $first ): void {
		if ( null === $task->post_id || ! $context->has( ContentRepository::class ) || ! $context->has( HtmlToDoc::class ) ) {
			return;
		}
		$source = is_array( $record['content'] ?? null ) ? $record['content'] : array();
		$html   = is_string( $source['html'] ?? null ) ? $source['html'] : '';
		$html   = AssetsImporter::replace_urls( $html, $this->urls( $context ) );

		$converted = $context->get( HtmlToDoc::class )->convert( $html, 'import' );
		$doc       = DocSchema::filter_markup( $this->valid_doc( $converted['doc'], $html, $context ) ); // A bundle never brings a script in.
		$kept      = array();
		foreach ( $converted['warnings'] as $warning ) {
			$kept[] = $warning['node'];
		}
		if ( array() !== $kept ) {
			$context->report->kept_as_html( (string) $record['source_id'], $task->id, $kept );
		}

		$seo     = $this->seo( $record, (int) $task->post_id );
		$excerpt = is_string( $source['excerpt'] ?? null ) ? trim( sanitize_textarea_field( mb_substr( $source['excerpt'], 0, ContentService::EXCERPT_MAX ) ) ) : '';
		if ( '' !== $excerpt ) {
			$seo['excerpt'] = $excerpt;
		}
		$featured = $context->local( 'assets', self::str( $source['featured_asset_source_id'] ?? null ) );

		$contents = $context->get( ContentRepository::class );
		$versions = $context->get( VersionRepository::class );
		$existing = $contents->find_by_task( $task->id );
		$columns  = array(
			'post_id'           => $task->post_id,
			'doc'               => DocSchema::canonical( $doc ),
			'schema_version'    => DocSchema::VERSION,
			'content_hash'      => ContentService::hash( $doc, $task->title, $excerpt ),
			'seo'               => array() === $seo ? null : Json::encode( $seo ),
			'word_count'        => DocSchema::word_count( $doc ),
			'featured_image_id' => $featured,
			'sync_state'        => Content::SYNC_PENDING,
			'updated_by'        => $context->run_as(),
		);

		if ( null === $existing ) {
			$content = $contents->create(
				$columns + array(
					'task_id' => $task->id,
					'version' => 1,
					'locale'  => $task->locale,
				)
			);
		} else {
			$contents->update( $existing->id, $columns + array( 'version' => $existing->version + 1 ) );
			$content = $contents->find( $existing->id ) ?? $existing;
		}
		$versions->add( $content->id, DocSchema::canonical( $doc ), $task->title, $first ? self::IMPORTED_VERSION : 'Updated from CMP', null, null, $context->run_as() );

		if ( null !== $featured ) {
			set_post_thumbnail( (int) $task->post_id, $featured );
		}

		$context->get( ContentSync::class )->sync( $content, $task, true );
		if ( $context->has( SeoSync::class ) && array() !== array_diff_key( $seo, array( 'excerpt' => true ) ) ) {
			$content = $contents->find( $content->id ) ?? $content;
			$context->get( SeoSync::class )->sync( $content, (int) $task->post_id );
		}
	}

	/**
	 * A doc the editor accepts: the converted one, else the whole HTML as one HTML node.
	 *
	 * @param array<string, mixed> $doc     Converted doc.
	 * @param string               $html    Source HTML.
	 * @param ImportContext        $context Run.
	 * @return array<string, mixed>
	 */
	private function valid_doc( array $doc, string $html, ImportContext $context ): array {
		if ( ! $context->has( DocSchema::class ) ) {
			return $doc;
		}
		$schema = $context->get( DocSchema::class );
		try {
			return $schema->validate( $doc );
		} catch ( Throwable $error ) {
			try {
				return $schema->validate(
					array(
						'type'    => 'doc',
						'content' => array(
							array(
								'type'  => 'htmlBlock',
								'attrs' => array( 'html' => $html ),
							),
						),
					)
				);
			} catch ( Throwable $second ) {
				return DocSchema::empty_doc();
			}
		}
	}

	/**
	 * SEO fields: the task's `seo`, else the master destination's, else what Yoast or Rank Math
	 * already has on the post (R37).
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param int                  $post_id Linked post.
	 * @return array<string, mixed>
	 */
	private function seo( array $record, int $post_id ): array {
		$source = is_array( $record['seo'] ?? null ) ? $record['seo'] : null;
		if ( null === $source ) {
			foreach ( (array) ( $record['destinations'] ?? array() ) as $destination ) {
				if ( is_array( $destination ) && self::is_this_site( (string) ( $destination['site_url'] ?? '' ) ) && is_array( $destination['seo'] ?? null ) ) {
					$source = $destination['seo'];
				}
			}
		}

		$seo = null === $source ? self::existing_seo( $post_id ) : self::clean_seo( $source );

		return array_filter( $seo, static fn( $value ): bool => null !== $value && '' !== $value && array() !== $value );
	}

	/**
	 * Clean SEO fields from the bundle.
	 *
	 * @param array<string, mixed> $source Bundle SEO.
	 * @return array<string, mixed>
	 */
	public static function clean_seo( array $source ): array {
		$seo = array(
			'title'         => mb_substr( sanitize_text_field( (string) ( $source['title'] ?? '' ) ), 0, 200 ),
			'description'   => mb_substr( sanitize_textarea_field( (string) ( $source['description'] ?? '' ) ), 0, 500 ),
			'focus_keyword' => mb_substr( sanitize_text_field( (string) ( $source['focus_keyword'] ?? '' ) ), 0, 100 ),
			'canonical'     => esc_url_raw( (string) ( $source['canonical'] ?? '' ), array( 'http', 'https' ) ),
		);
		if ( is_array( $source['og'] ?? null ) ) {
			$og = array_filter(
				array(
					'title'       => mb_substr( sanitize_text_field( (string) ( $source['og']['title'] ?? '' ) ), 0, 200 ),
					'description' => mb_substr( sanitize_textarea_field( (string) ( $source['og']['description'] ?? '' ) ), 0, 500 ),
				)
			);
			if ( array() !== $og ) {
				$seo['og'] = $og;
			}
		}

		return $seo;
	}

	/**
	 * SEO already on the post from Yoast or Rank Math.
	 *
	 * @param int $post_id Post.
	 * @return array<string, mixed>
	 */
	public static function existing_seo( int $post_id ): array {
		$writer = new SeoMetaWriter();
		foreach ( array( SeoMetaWriter::YOAST, SeoMetaWriter::RANK_MATH ) as $plugin ) {
			$map = $writer->map( $plugin );
			$seo = array();
			foreach ( array( 'title', 'description', 'focus_keyword', 'canonical' ) as $field ) {
				$value = isset( $map[ $field ] ) ? get_post_meta( $post_id, $map[ $field ], true ) : '';
				if ( is_string( $value ) && '' !== $value ) {
					$seo[ $field ] = $value;
				}
			}
			if ( array() !== $seo ) {
				return self::clean_seo( $seo );
			}
		}

		return array();
	}

	/**
	 * Start the task's run at its current step (R8).
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function start_run( Task $task, array $record, ImportContext $context ): ?Run {
		if ( ! $context->has( WorkflowRepository::class ) || ! $context->has( RunRepository::class ) ) {
			return null;
		}
		$workflows = $context->get( WorkflowRepository::class );
		$runs      = $context->get( RunRepository::class );
		$step_runs = $context->get( StepRunRepository::class );
		$service   = $context->has( WorkflowService::class ) ? $context->get( WorkflowService::class ) : null;

		$source      = is_array( $record['run'] ?? null ) ? $record['run'] : null;
		$workflow_id = null === $source ? null : $context->local( 'workflows', self::str( $source['workflow_source_id'] ?? null ) );
		if ( null === $workflow_id && null !== $service ) {
			$workflow_id = $service->workflow_for_task( $task );
		}
		$workflow = null === $workflow_id ? null : $workflows->find( $workflow_id );
		if ( null === $workflow || null === $workflow->current_version_id ) {
			return null;
		}
		$steps = $workflows->steps( $workflow->current_version_id );
		if ( array() === $steps ) {
			return null;
		}

		$status    = (string) ( $record['status'] ?? '' );
		$published = ! empty( $record['published_in_source'] ) || in_array( $status, array( StatusRegistry::PUBLISHED, StatusRegistry::SCHEDULED ), true );
		$completed = $published || ( null !== $source && ! empty( $source['completed'] ) ) || StatusRegistry::APPROVED === $status;

		$states = array();
		foreach ( (array) ( $source['step_states'] ?? array() ) as $state ) {
			if ( is_array( $state ) && isset( $state['step_source_id'] ) ) {
				$states[ WorkflowsImporter::step_key( (string) $state['step_source_id'] ) ] = $state;
			}
		}
		$current_key = null === $source ? null : self::str( $source['current_step_source_id'] ?? null );
		$current_key = null === $current_key ? null : WorkflowsImporter::step_key( $current_key );

		$current = null;
		if ( ! $completed ) {
			foreach ( $steps as $step ) {
				if ( $step->step_key === $current_key ) {
					$current = $step;
				}
			}
			$current = $current ?? $steps[0];
		}

		$started = self::utc( $record['created_at'] ?? null ) ?? gmdate( 'Y-m-d H:i:s' );
		$single  = null !== $service && $service->engine() instanceof SingleStepEngine;
		$run_id  = $runs->insert(
			array(
				'task_id'             => $task->id,
				'workflow_id'         => $workflow->id,
				'workflow_version_id' => $workflow->current_version_id,
				'status'              => $completed ? Run::COMPLETED : Run::ACTIVE,
				'current_step_id'     => $current?->id,
				'gate_state'          => $completed ? Run::GATE_PASSED_IMPORTED : Run::GATE_PENDING,
				'approved_at'         => $completed ? $started : null,
				'fallback_free'       => $single && count( $steps ) > 1 ? 1 : 0,
				'started_at'          => $started,
				'completed_at'        => $completed ? gmdate( 'Y-m-d H:i:s' ) : null,
			)
		);
		if ( $single && count( $steps ) > 1 ) {
			$context->report->notice( __( 'Sets of steps with more than one step use a single approval step on this site until multi-step approvals are on. Past steps were added to each task\'s history.', 'editorialorbit' ) );
		}

		$before_current = true;
		foreach ( $steps as $step ) {
			$state = $states[ $step->step_key ] ?? array();
			if ( null !== $current && $step->id === $current->id ) {
				$before_current = false;
				$status_of      = StepRun::IN_PROGRESS;
			} elseif ( $completed ) {
				$status_of = self::step_status( (string) ( $state['status'] ?? '' ), $step->is_approval ? StepRun::APPROVED : StepRun::COMPLETED );
			} elseif ( $before_current ) {
				$status_of = self::step_status( (string) ( $state['status'] ?? '' ), StepRun::COMPLETED );
			} else {
				$status_of = StepRun::NOT_STARTED;
			}

			$done = in_array( $status_of, array( StepRun::COMPLETED, StepRun::APPROVED, StepRun::SKIPPED ), true );
			$step_runs->insert(
				array(
					'run_id'         => $run_id,
					'step_id'        => $step->id,
					'task_id'        => $task->id,
					'attempt'        => 1,
					'status'         => $status_of,
					'started_at'     => StepRun::NOT_STARTED === $status_of ? null : $started,
					'completed_at'   => $done ? ( self::utc( $state['completed_at'] ?? null ) ?? $started ) : null,
					'completed_by'   => $done ? $context->user( self::str( $state['completed_by_user_source_id'] ?? null ) ) : null,
					'skipped_reason' => StepRun::SKIPPED === $status_of ? sanitize_textarea_field( (string) ( $state['skipped_reason'] ?? '' ) ) : null,
					'origin'         => 'import',
				) + self::assignee_columns( $step, $task )
			);
		}

		$this->tasks->update( $task->id, array( 'current_run_id' => $run_id ) );

		return $runs->find( $run_id );
	}

	/**
	 * A step-state status from the bundle, or a default.
	 *
	 * @param string $status   Bundle status.
	 * @param string $fallback Default.
	 */
	private static function step_status( string $status, string $fallback ): string {
		$map = array(
			'completed' => StepRun::COMPLETED,
			'approved'  => StepRun::APPROVED,
			'skipped'   => StepRun::SKIPPED,
		);

		return $map[ $status ] ?? $fallback;
	}

	/**
	 * Step-run assignee columns.
	 *
	 * @param Step $step Step.
	 * @param Task $task Task.
	 * @return array<string, int|string|null>
	 */
	private static function assignee_columns( Step $step, Task $task ): array {
		$user = $step->assignee_of( 'user' );
		if ( is_int( $user ) ) {
			return array( 'assignee_id' => $user );
		}
		$team = $step->assignee_of( 'team' );
		if ( is_int( $team ) ) {
			return array( 'assignee_team_id' => $team );
		}
		$role = $step->assignee_of( 'role' );
		if ( is_string( $role ) ) {
			return array( 'assignee_role' => $role );
		}

		return array( 'assignee_id' => $task->assignee_id ?? $task->created_by );
	}

	/**
	 * Set the final status; publish a task published in CMP with its original date (EO-IMP-009).
	 *
	 * @param Task                 $task    Task.
	 * @param string               $status  Final status.
	 * @param array<string, mixed> $record  Record.
	 * @param Run|null             $run     Its run.
	 * @param ImportContext        $context Run.
	 */
	private function finish_status( Task $task, string $status, array $record, ?Run $run, ImportContext $context ): void {
		$content   = is_array( $record['content'] ?? null ) ? $record['content'] : array();
		$published = ! empty( $record['published_in_source'] ) || StatusRegistry::PUBLISHED === $status;
		$date      = self::utc( $content['published_at'] ?? null ) ?? self::utc( $record['planned_at'] ?? null );

		if ( null === $task->post_id ) {
			$this->tasks->update( $task->id, array( 'status' => $published ? StatusRegistry::PUBLISHED : $status ) );
			return;
		}

		$post_id     = (int) $task->post_id;
		$post_status = StatusRegistry::post_status_of( $status );
		$changes     = array( 'ID' => $post_id );
		if ( $published ) {
			$post_status = 'publish';
			$status      = StatusRegistry::PUBLISHED;
		} elseif ( StatusRegistry::SCHEDULED === $status ) {
			$post_status = null !== $date && strtotime( $date . ' UTC' ) > time() ? 'future' : 'publish';
			$status      = 'publish' === $post_status ? StatusRegistry::PUBLISHED : $status;
		}
		$changes['post_status'] = $post_status;
		if ( null !== $date && in_array( $post_status, array( 'publish', 'future' ), true ) ) {
			$changes['post_date_gmt'] = $date;
			$changes['post_date']     = get_date_from_gmt( $date );
			$changes['edit_date']     = true;
		}

		$this->tasks->update(
			$task->id,
			array(
				'status'       => $status,
				'published_at' => 'publish' === $post_status ? $date ?? gmdate( 'Y-m-d H:i:s' ) : null,
			)
		);

		if ( in_array( $post_status, array( 'publish', 'future' ), true ) ) {
			GateGuard::allow( $post_id, static fn() => ContentSync::while_syncing( $post_id, static fn() => wp_update_post( $changes ) ) );
			if ( null !== $run && $context->has( ActivityLogger::class ) ) {
				$context->get( ActivityLogger::class )->log(
					'gate.passed_imported',
					'task',
					$task->id,
					array(
						'workflow_id' => $run->workflow_id,
						'source'      => 'import',
						'meta'        => array(
							'post_id' => $post_id,
							'path'    => 'import',
						),
					)
				);
			}
		} else {
			ContentSync::while_syncing( $post_id, static fn() => wp_update_post( $changes ) );
		}

		// The post's status change may have pulled another status into the task: set ours again.
		$this->tasks->update( $task->id, array( 'status' => $status ) );
	}

	/**
	 * Old asset URLs → attachments.
	 *
	 * @param ImportContext $context Run.
	 * @return array<string, array{url: string, id: int}>
	 */
	private function urls( ImportContext $context ): array {
		if ( null === $this->urls ) {
			$this->urls = AssetsImporter::url_map( $context );
		}

		return $this->urls;
	}

	/**
	 * A task that must exist.
	 *
	 * @param int $id Task.
	 * @throws ImportFailure When it doesn't.
	 */
	private function require_task( int $id ): Task {
		$this->tasks->forget( $id );
		$task = $this->tasks->get( $id );
		if ( null === $task ) {
			throw new ImportFailure( 'eorb_import_failed', __( 'The task could not be read back.', 'editorialorbit' ) );
		}

		return $task;
	}
}
