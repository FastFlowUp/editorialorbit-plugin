<?php
/**
 * The EditorialOrbit editor's back end: content, versions and the block sync (R35).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Previews\PreviewCopies;
use EditorialOrbit\Core\Previews\PreviewLink;
use EditorialOrbit\Core\Seo\SeoFallbackOutput;
use EditorialOrbit\Core\Seo\SeoMetaWriter;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\Cli\TasksCommand;
use EditorialOrbit\Modules\Plan\Tasks\GatedPostTasks;
use EditorialOrbit\Modules\Plan\Tasks\Jobs\EmptyTasksCleanupJob;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskBackfill;
use EditorialOrbit\Modules\Plan\Tasks\TaskMaintenanceRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Writing\WritingServiceProvider;
use EditorialOrbit\Modules\Workflows\Editor\Cli\ContentCommand;
use EditorialOrbit\Modules\Workflows\Editor\Jobs\ContentSyncRetryJob;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Geo\GeoController;
use EditorialOrbit\Modules\Workflows\Rest\ElementsController;
use EditorialOrbit\Modules\Workflows\Geo\GeoService;
use EditorialOrbit\Modules\Workflows\Rest\ContentController;
use EditorialOrbit\Modules\Workflows\Rest\DetachController;
use EditorialOrbit\Modules\Workflows\Rest\EditorController;
use EditorialOrbit\Modules\Workflows\Rest\PreviewsController;
use EditorialOrbit\Modules\Workflows\Rest\RunController;
use EditorialOrbit\Modules\Workflows\Rest\SuggestionsController;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use Throwable;
use WP_CLI;
use WP_REST_Request;

/**
 * A child of WorkflowsServiceProvider (M1-T78 content model and REST, M1-T83 versions and
 * restore, M1-T85 sync to core blocks, M1-T86 sync retries, M1-T87 HTML to editor content,
 * M1-T88 SEO fields to SEO plugin meta and the fallback tags, M1-T93/T94 preview copies on this
 * site and Share preview link, M1-T89 Gutenberg locked for managed posts, M1-T90 Edit in WordPress
 * instead and back, M1-T35 the block editor's Steps panel and locked Publish for moved posts,
 * M1-T91 the Classic Editor notice for them, M1-T82 decisions on suggested edits). Needs Plan's tasks. boot() only adds hooks: every
 * callback resolves its services from the container when it runs.
 */
final class EditorServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the editor services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		// Content, versions, sync, SEO, lock, held syncs and suggested edits: shared with
		// Plan's writing provider, which registers them when Workflows is off (R815).
		WritingServiceProvider::services( $container );
		$container->singleton(
			ContentSyncRetryJob::class,
			static fn( Container $c ): ContentSyncRetryJob => new ContentSyncRetryJob(
				$c->get( ContentService::class ),
				$c->get( TaskRepository::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : new JobScheduler()
			)
		);
		$container->singleton(
			ContentCommand::class,
			static fn( Container $c ): ContentCommand => new ContentCommand(
				$c->get( ContentService::class ),
				$c->get( ContentRepository::class ),
				$c->get( TaskRepository::class ),
				static fn(): DetachService => $c->get( DetachService::class )
			)
		);
		$container->singleton(
			TaskPreview::class,
			static fn( Container $c ): TaskPreview => new TaskPreview(
				$c->get( ContentService::class ),
				$c->get( ContentSync::class ),
				$c->get( PreviewCopies::class ),
				$c->get( PreviewLink::class ),
				$c->get( ActivityLogger::class ),
				$c->get( SeoMetaWriter::class )
			)
		);
		$container->singleton(
			ManagedPostGuard::class,
			static fn( Container $c ): ManagedPostGuard => new ManagedPostGuard( $c->get( TaskRepository::class ), $c->get( ActivityLogger::class ), $c->get( ContentRepository::class ), $c->get( PostLinker::class ) )
		);
		$container->singleton(
			ManagedPostNotice::class,
			static fn( Container $c ): ManagedPostNotice => new ManagedPostNotice( $c->get( ManagedPostGuard::class ), $c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null )
		);
		$container->singleton(
			ManagedPostsList::class,
			static fn( Container $c ): ManagedPostsList => new ManagedPostsList(
				$c->get( ManagedPostGuard::class ),
				$c->get( PostLinker::class ),
				static fn(): ?WorkflowService => $c->has( WorkflowService::class ) ? $c->get( WorkflowService::class ) : null
			)
		);
		$container->singleton(
			DetachService::class,
			static fn( Container $c ): DetachService => new DetachService(
				$c->get( ContentRepository::class ),
				$c->get( ContentService::class ),
				$c->get( HtmlToDoc::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			DetachController::class,
			static fn( Container $c ): DetachController => new DetachController(
				$c->get( DetachService::class ),
				$c->get( TaskRepository::class ),
				$c->has( TasksController::class ) ? $c->get( TasksController::class ) : null
			)
		);
		$container->singleton(
			DetachedEditorSidebar::class,
			static fn( Container $c ): DetachedEditorSidebar => new DetachedEditorSidebar( $c->get( ManagedPostGuard::class ), $c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null )
		);
		$container->singleton(
			ClassicNotice::class,
			static fn( Container $c ): ClassicNotice => new ClassicNotice( $c->get( ManagedPostGuard::class ), $c->get( PublishGate::class ) )
		);
		$container->singleton(
			EditorController::class,
			static fn( Container $c ): EditorController => new EditorController(
				$c->get( TaskRepository::class ),
				$c->get( PublishGate::class ),
				$c->get( ManagedPostGuard::class ),
				$c->get( TasksController::class ),
				$c->get( RunController::class )
			)
		);
		$container->singleton(
			PreviewsController::class,
			static fn( Container $c ): PreviewsController => new PreviewsController( $c->get( TaskPreview::class ), $c->get( TaskRepository::class ) )
		);
		$this->register_task_maintenance( $container );
	}

	/**
	 * The task backfill (R230) and the empty Add New clean-up (R231). Both are about gated
	 * posts (EO-WF-018), so they come with the Workflows module.
	 *
	 * @param Container $container The plugin container.
	 */
	private function register_task_maintenance( Container $container ): void {
		$container->singleton( TaskMaintenanceRepository::class, static fn(): TaskMaintenanceRepository => new TaskMaintenanceRepository() );
		$container->singleton(
			TaskBackfill::class,
			static fn( Container $c ): TaskBackfill => new TaskBackfill(
				$c->get( TaskMaintenanceRepository::class ),
				$c->get( PostLinker::class ),
				$c->get( GatedPostTasks::class ),
				$c->get( TaskRepository::class )
			)
		);
		$container->singleton(
			EmptyTasksCleanupJob::class,
			static fn( Container $c ): EmptyTasksCleanupJob => new EmptyTasksCleanupJob( $c->get( TaskMaintenanceRepository::class ), $c->get( TaskRepository::class ) )
		);
		$container->singleton(
			TasksCommand::class,
			static fn( Container $c ): TasksCommand => new TasksCommand( static fn(): TaskBackfill => $c->get( TaskBackfill::class ), static fn(): TaskRepository => $c->get( TaskRepository::class ) )
		);
	}

	/**
	 * Hook the routes, content creation with tasks, versions at step events, the task include,
	 * sync retries, SEO meta on sync and the SEO fallback tags.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'eorb_task_created', array( $this, 'task_created' ), 20, 1 );
		add_action( 'eorb_task_submitted', array( $this, 'task_submitted' ), 10, 1 );
		add_action( 'eorb_step_approved', array( $this, 'step_approved' ), 10, 2 );
		add_action( 'eorb_changes_requested', array( $this, 'changes_requested' ), 10, 2 );
		add_action( 'eorb_step_sent_back', array( $this, 'step_sent_back' ), 10, 3 );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 3 );
		add_action( 'eorb_content_saved', array( $this, 'score_geo' ), 20, 3 );
		add_action( 'eorb_content_synced', array( $this, 'content_synced' ), 10, 2 );
		add_action( 'eorb_content_sync_failed', array( $this, 'content_sync_failed' ), 10, 1 );
		add_action( ContentSyncRetryJob::HOOK, array( $this, 'run_sync_retry' ) );
		add_action( EmptyTasksCleanupJob::HOOK, array( $this, 'run_empty_tasks_cleanup' ) );
		add_action( 'action_scheduler_init', array( $this, 'schedule_empty_tasks_cleanup' ) );
		add_filter( 'pre_get_document_title', array( $this, 'document_title' ), 20 );
		add_action( 'wp_head', array( $this, 'seo_tags' ), 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_media' ), 20 );
		add_action( 'post_updated', array( OutsideEdits::class, 'on_post_updated' ), 10, 3 );
		$this->boot_managed_posts();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'editorialorbit content', $this->container()->get( ContentCommand::class ) );
			WP_CLI::add_command( 'editorialorbit tasks', $this->container()->get( TasksCommand::class ) );
		}
	}

	/**
	 * Lock managed posts to the EditorialOrbit editor (M1-T89, EO-WF-030, hooks.md §2).
	 */
	private function boot_managed_posts(): void {
		add_filter( 'get_edit_post_link', array( $this, 'managed_edit_link' ), 10, 3 );
		add_action( 'admin_bar_menu', array( $this, 'managed_admin_bar' ), 90 );
		add_action( 'load-post.php', array( $this, 'managed_load_post' ), 1 );
		add_action( 'admin_menu', array( $this, 'managed_post_page' ) );
		add_filter( 'replace_editor', array( $this, 'managed_replace_editor' ), 1, 2 );
		add_filter( 'post_row_actions', array( $this, 'managed_row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'managed_row_actions' ), 10, 2 );
		add_filter( 'manage_posts_columns', array( $this, 'managed_columns' ), 10, 2 );
		add_filter( 'manage_pages_columns', array( $this, 'managed_columns' ), 10, 1 );
		add_action( 'manage_posts_custom_column', array( $this, 'managed_column' ), 10, 2 );
		add_action( 'manage_pages_custom_column', array( $this, 'managed_column' ), 10, 2 );
		add_action( 'add_inline_data', array( $this, 'managed_inline_data' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'managed_list_assets' ), 10, 1 );
		add_filter( 'wp_insert_post_data', array( $this, 'managed_keep_content' ), 10, 3 );
		add_action( 'xmlrpc_call', array( $this, 'managed_xmlrpc_call' ), 5, 3 );
		add_action( 'rest_api_init', array( $this, 'managed_rest_filters' ), 99 );

		// Posts moved to WordPress (M1-T35, M1-T91, hooks.md §2).
		add_action( 'enqueue_block_editor_assets', array( $this, 'detached_block_editor' ) );
		add_filter( 'use_block_editor_for_post', array( $this, 'detached_use_block_editor' ), 10, 2 );
		add_action( 'edit_form_top', array( $this, 'detached_classic_notice' ), 10, 1 );
	}

	/**
	 * `enqueue_block_editor_assets`: the Steps panel and the Publish lock for a moved post.
	 */
	public function detached_block_editor(): void {
		$this->container()->get( DetachedEditorSidebar::class )->enqueue();
	}

	/**
	 * `use_block_editor_for_post`: moved posts open in Classic Editor when it's the site's choice.
	 *
	 * @param mixed $use_block_editor Whether the block editor loads.
	 * @param mixed $post             Post.
	 * @return mixed
	 */
	public function detached_use_block_editor( $use_block_editor, $post = null ) {
		return $this->container()->get( ClassicNotice::class )->use_block_editor( $use_block_editor, $post );
	}

	/**
	 * `edit_form_top`: the Classic Editor notice for a moved post.
	 *
	 * @param mixed $post Post.
	 */
	public function detached_classic_notice( $post ): void {
		$this->container()->get( ClassicNotice::class )->render( $post );
	}

	/**
	 * `rest_api_init` (99): `rest_pre_insert_{post_type}` (priority 5) for every post type.
	 */
	public function managed_rest_filters(): void {
		foreach ( get_post_types() as $type ) {
			if ( false === has_filter( 'rest_pre_insert_' . $type, array( $this, 'managed_rest_pre_insert' ) ) ) {
				add_filter( 'rest_pre_insert_' . $type, array( $this, 'managed_rest_pre_insert' ), 5, 2 );
			}
		}
	}

	/**
	 * `rest_pre_insert_{post_type}`: refuse outside content writes to managed posts.
	 *
	 * @param mixed $prepared Prepared post.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function managed_rest_pre_insert( $prepared, $request = null ) {
		return $this->container()->get( ManagedPostGuard::class )->rest_pre_insert( $prepared, $request );
	}

	/**
	 * `get_edit_post_link`: managed posts open the task page.
	 *
	 * @param mixed $link    Link.
	 * @param mixed $post_id Post ID.
	 * @param mixed $context Context.
	 * @return mixed
	 */
	public function managed_edit_link( $link, $post_id = 0, $context = 'display' ) {
		return $this->container()->get( ManagedPostGuard::class )->edit_post_link( $link, $post_id, $context );
	}

	/**
	 * `admin_bar_menu` (90): "Edit in EditorialOrbit".
	 *
	 * @param mixed $admin_bar Admin bar.
	 */
	public function managed_admin_bar( $admin_bar ): void {
		$this->container()->get( ManagedPostGuard::class )->admin_bar_menu( $admin_bar );
	}

	/**
	 * `load-post.php` (1): get the managed-post notice ready.
	 */
	public function managed_load_post(): void {
		$this->container()->get( ManagedPostNotice::class )->load();
	}

	/**
	 * `admin_menu`: the managed-post notice's hidden page.
	 */
	public function managed_post_page(): void {
		$this->container()->get( ManagedPostNotice::class )->register();
	}

	/**
	 * `replace_editor` (1): the managed-post notice instead of the editor.
	 *
	 * @param mixed $replace Replace.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public function managed_replace_editor( $replace, $post = null ) {
		return $this->container()->get( ManagedPostNotice::class )->replace_editor( $replace, $post );
	}

	/**
	 * `post_row_actions` / `page_row_actions`.
	 *
	 * @param mixed $actions Actions.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public function managed_row_actions( $actions, $post = null ) {
		return $this->container()->get( ManagedPostsList::class )->row_actions( $actions, $post );
	}

	/**
	 * `manage_posts_columns` / `manage_pages_columns`.
	 *
	 * @param mixed $columns   Columns.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public function managed_columns( $columns, $post_type = 'page' ) {
		return $this->container()->get( ManagedPostsList::class )->columns( $columns, $post_type );
	}

	/**
	 * `manage_posts_custom_column` / `manage_pages_custom_column`.
	 *
	 * @param mixed $column  Column.
	 * @param mixed $post_id Post ID.
	 */
	public function managed_column( $column, $post_id = 0 ): void {
		$this->container()->get( ManagedPostsList::class )->column( $column, $post_id );
	}

	/**
	 * `add_inline_data`: mark managed rows for Quick Edit.
	 *
	 * @param mixed $post Post.
	 */
	public function managed_inline_data( $post ): void {
		$this->container()->get( ManagedPostsList::class )->inline_data( $post );
	}

	/**
	 * `admin_enqueue_scripts`: Quick Edit for managed rows.
	 *
	 * @param mixed $hook_suffix Admin page.
	 */
	public function managed_list_assets( $hook_suffix = '' ): void {
		$this->container()->get( ManagedPostsList::class )->enqueue( $hook_suffix );
	}

	/**
	 * `wp_insert_post_data`: keep the stored text of managed posts.
	 *
	 * @param mixed $data        Data.
	 * @param mixed $postarr     Post array.
	 * @param mixed $unsanitized Unsanitised post array.
	 * @return mixed
	 */
	public function managed_keep_content( $data, $postarr = array(), $unsanitized = array() ) {
		return $this->container()->get( ManagedPostGuard::class )->keep_content( $data, $postarr, $unsanitized );
	}

	/**
	 * `xmlrpc_call` (5): refuse XML-RPC edits of managed posts.
	 *
	 * @param mixed $method Method.
	 * @param mixed $args   Arguments.
	 * @param mixed $server Server.
	 */
	public function managed_xmlrpc_call( $method, $args = array(), $server = null ): void {
		$this->container()->get( ManagedPostGuard::class )->xmlrpc_call( $method, $args, $server );
	}

	/**
	 * `admin_enqueue_scripts` on the task page: the Media Library frame for the editor's
	 * images (EO-WF-024, M1-T79), for people who can upload files.
	 */
	public function enqueue_media(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-task' === $page && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
	}

	/**
	 * `eorb_content_synced`: write the SEO fields and slug, and cancel a pending retry.
	 *
	 * @param mixed $content Content.
	 * @param mixed $post_id Post.
	 */
	public function content_synced( $content, $post_id = 0 ): void {
		if ( ! $content instanceof Content || ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			return;
		}

		$this->container()->get( SeoSync::class )->sync( $content, (int) $post_id );
		try {
			$this->container()->get( ContentSyncRetryJob::class )->synced( $content );
		} catch ( Throwable $error ) {
			unset( $error ); // A stale retry exits on its own.
		}
	}

	/**
	 * `eorb_content_sync_failed`: queue a retry.
	 *
	 * @param mixed $content Content.
	 */
	public function content_sync_failed( $content ): void {
		if ( $content instanceof Content ) {
			$this->container()->get( ContentSyncRetryJob::class )->sync_failed( $content );
		}
	}

	/**
	 * Job `eorb_content_sync_retry` (`{task_id, attempt}`).
	 *
	 * @param mixed $payload Job payload.
	 */
	public function run_sync_retry( $payload ): void {
		$this->container()->get( ContentSyncRetryJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * Job `eorb_empty_tasks_cleanup` (`{}`, R231).
	 *
	 * @param mixed $payload Job payload.
	 */
	public function run_empty_tasks_cleanup( $payload = array() ): void {
		$this->container()->get( EmptyTasksCleanupJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * `action_scheduler_init`: keep the daily clean-up scheduled (admin, cron and WP-CLI
	 * requests only, like the other recurring jobs).
	 */
	public function schedule_empty_tasks_cleanup(): void {
		if ( ! ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}

		$container = $this->container();
		$scheduler = $container->has( JobScheduler::class ) ? $container->get( JobScheduler::class ) : new JobScheduler();
		$scheduler->schedule_daily( EmptyTasksCleanupJob::HOOK, EmptyTasksCleanupJob::TIME, EmptyTasksCleanupJob::MODULE );
	}

	/**
	 * `pre_get_document_title`: the SEO title when no SEO plugin is active.
	 *
	 * @param mixed $title Title so far.
	 * @return mixed
	 */
	public function document_title( $title ) {
		return $this->container()->get( SeoFallbackOutput::class )->document_title( $title );
	}

	/**
	 * `wp_head` priority 1: the SEO fallback tags.
	 */
	public function seo_tags(): void {
		$this->container()->get( SeoFallbackOutput::class )->print_tags();
	}

	/**
	 * Nothing to install: the tables come with the schema (R74).
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * `rest_api_init`: the content routes.
	 */
	public function register_routes(): void {
		$this->container()->get( ContentController::class )->register_routes();
		$this->container()->get( PreviewsController::class )->register_routes();
		$this->container()->get( DetachController::class )->register_routes();
		$this->container()->get( EditorController::class )->register_routes();
		$this->container()->get( SuggestionsController::class )->register_routes();
		$this->container()->get( GeoController::class )->register_routes();
		$this->container()->get( ElementsController::class )->register_routes();
	}

	/**
	 * `eorb_content_saved`: the AI search readiness checks for the saved content (M4-T36).
	 *
	 * @param mixed $content Content.
	 * @param mixed $version Save counter.
	 * @param mixed $user_id Who saved.
	 */
	public function score_geo( $content, $version = 0, $user_id = 0 ): void {
		$this->container()->get( GeoService::class )->on_saved( $content, $version, $user_id );
	}

	/**
	 * `eorb_task_created`: create the task's (empty) content (rest-api.md `POST /tasks`).
	 *
	 * @param mixed $task Task.
	 */
	public function task_created( $task ): void {
		if ( ! $task instanceof Task ) {
			return;
		}

		try {
			$this->container()->get( ContentService::class )->for_task( $task );
		} catch ( Throwable $error ) {
			// Created on first read instead.
			unset( $error );
		}
	}

	/**
	 * `eorb_task_submitted`: keep a version (EO-WF-027).
	 *
	 * @param mixed $task Task.
	 */
	public function task_submitted( $task ): void {
		if ( $task instanceof Task ) {
			$this->step_event( $task->id, 'submitted', null );
		}
	}

	/**
	 * `eorb_step_approved`: keep a version.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function step_approved( $step_run, $run ): void {
		if ( $step_run instanceof StepRun ) {
			$this->step_event( $step_run->task_id, 'approved', $step_run->step_id );
		} elseif ( $run instanceof Run ) {
			$this->step_event( $run->task_id, 'approved', $run->current_step_id );
		}
	}

	/**
	 * `eorb_changes_requested`: keep a version.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function changes_requested( $step_run, $run ): void {
		if ( $step_run instanceof StepRun ) {
			$this->step_event( $step_run->task_id, 'changes_requested', $step_run->step_id );
		} elseif ( $run instanceof Run ) {
			$this->step_event( $run->task_id, 'changes_requested', $run->current_step_id );
		}
	}

	/**
	 * `eorb_step_sent_back`: keep a version.
	 *
	 * @param mixed $from Step run sent back from.
	 * @param mixed $to   Step run sent back to.
	 * @param mixed $run  Run.
	 */
	public function step_sent_back( $from, $to, $run ): void {
		unset( $to );
		if ( $from instanceof StepRun ) {
			$this->step_event( $from->task_id, 'sent_back', $from->step_id );
		} elseif ( $run instanceof Run ) {
			$this->step_event( $run->task_id, 'sent_back', $run->current_step_id );
		}
	}

	/**
	 * `eorb_task_rest_response`: `content` summary when included (rest-api.md Task shape).
	 *
	 * @param mixed $data    Task shape.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task, $request = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task || ! $request instanceof WP_REST_Request ) {
			return $data;
		}

		// Edit in WordPress instead / Edit in EditorialOrbit again (EO-WF-031, More menu).
		if ( isset( $data['can'] ) && is_array( $data['can'] ) ) {
			$data['can']['detach'] = null !== $task->post_id && current_user_can( 'eorb_detach_post' ) && current_user_can( 'eorb_view_task', $task->id ) && current_user_can( 'edit_post', $task->post_id );
		}

		// A refresh task's edits wait for Update on site (M4-T43): the task page shows the button.
		if ( null !== $task->post_id && 'GET' === $request->get_method() && 1 === preg_match( '#/tasks/\d+$#', $request->get_route() ) ) {
			$data['hold_sync'] = $this->container()->get( HoldRelease::class )->is_held( $task );
		}

		return WritingServiceProvider::with_content( $data, $task, $request, $this->container()->get( ContentService::class ) );
	}

	/**
	 * Keep a version at a step event; never break the step action.
	 *
	 * @param int      $task_id Task.
	 * @param string   $event   Event.
	 * @param int|null $step_id Step.
	 */
	private function step_event( int $task_id, string $event, ?int $step_id ): void {
		try {
			$this->container()->get( ContentService::class )->step_event( $task_id, $event, $step_id );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
