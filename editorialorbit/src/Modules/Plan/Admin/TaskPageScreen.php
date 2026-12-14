<?php
/**
 * The task page (`admin.php?page=eorb-task&id=…&tab=…&rail=…`, M1-T70, EO-PLAN-033, R44, R48).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Admin;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Server side of the task page. The screen itself (`eorb-task`, hidden, entry `task`) is
 * registered with the others in Core/Admin; this adds what needs the Plan module:
 *
 * - `eorb-editor&post=N` (retired, R44) opens the task of post N on Write;
 * - the menu marks Plan as the current item, and the browser tab names the task;
 * - the tabs the page shows, through the `eorb_task_page_tabs` filter (hooks.md).
 *
 * The page never refuses with WordPress's "not allowed" screen for a task: the script asks
 * `GET /tasks/{id}` and shows "not found" for a task that doesn't exist or that the user
 * can't view (the route answers both with `404 eorb_not_found`, so nothing leaks).
 */
final class TaskPageScreen implements ServiceProvider {

	public const SLUG = 'eorb-task';

	/**
	 * Work tabs (R48) and the tabs under More, in order.
	 *
	 * @var list<string>
	 */
	public const TABS = array( 'write', 'details', 'publish', 'related', 'history' );

	/**
	 * Right panel sections (R48).
	 *
	 * @var list<string>
	 */
	public const RAILS = array( 'steps', 'comments', 'files' );

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Keep the container for the hooks.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;
	}

	/**
	 * Add the hooks. Every one of them only fires in wp-admin, and boot() itself doesn't
	 * call WordPress (unit tests boot modules without it).
	 */
	public function boot(): void {
		// Before Core's LegacyRedirects (priority 1), which can't resolve a post to its task.
		// `eorb-editor` isn't a registered page, so WordPress refuses it before admin_init:
		// `wp_admin_page_not_found` (WordPress 7.2+) or `admin_page_access_denied` fires
		// just before that.
		add_action( 'admin_init', array( $this, 'redirect_editor_post' ), 0 );
		add_action( 'wp_admin_page_not_found', array( $this, 'redirect_editor_post' ), 0 );
		add_action( 'admin_page_access_denied', array( $this, 'redirect_editor_post' ), 0 );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ) );
		add_filter( 'admin_title', array( $this, 'admin_title' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'print_tabs' ), 20 );
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * `admin.php?page=eorb-editor&post=N` → the task page of post N on Write (TC-PLAN-033e).
	 * A post without a task falls through to Core's redirect (Home, "not managed").
	 */
	public function redirect_editor_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect of a GET URL.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;
		// phpcs:enable

		if ( 'eorb-editor' !== $page || $post_id < 1 ) {
			return;
		}

		$target = self::editor_target( $this->tasks()?->find_by_post( $post_id ) );
		if ( null !== $target ) {
			wp_safe_redirect( $target, 302 );
			exit;
		}
	}

	/**
	 * Where `eorb-editor&post=…` goes for a post's task, or null without one.
	 *
	 * @param Task|null $task The post's task.
	 */
	public static function editor_target( ?Task $task ): ?string {
		return null === $task ? null : Url::task( $task->id, 'write' );
	}

	/**
	 * `submenu_file`: the task page lives under Plan, so Plan is the current menu item.
	 *
	 * @param mixed $file Current submenu file.
	 * @return mixed
	 */
	public function submenu_file( $file ) {
		return self::is_task_page() ? 'eorb-plan' : $file;
	}

	/**
	 * `admin_title`: "TSK-9 · Title" in the browser tab, for a task the user can view.
	 *
	 * @param mixed $admin_title Full title.
	 * @param mixed $title       Page title ("Task").
	 * @return mixed
	 */
	public function admin_title( $admin_title, $title ) {
		$task = self::is_task_page() ? $this->current_task() : null;
		if ( null === $task || ! is_string( $admin_title ) || ! is_string( $title ) || '' === $title ) {
			return $admin_title;
		}

		$name = $task->ref() . ' · ' . $task->display_title();
		$pos  = strpos( $admin_title, $title );

		return false === $pos ? $admin_title : substr_replace( $admin_title, $name, $pos, strlen( $title ) );
	}

	/**
	 * Hand the page its tabs (`eorb_task_page_tabs`) before its script runs.
	 */
	public function print_tabs(): void {
		$task = self::is_task_page() ? $this->current_task() : null;
		if ( null === $task || ! wp_script_is( 'editorialorbit-task', 'enqueued' ) ) {
			return;
		}

		wp_add_inline_script(
			'editorialorbit-task',
			'window.eorbTaskPageTabs = ' . wp_json_encode( self::tabs( $task ) ) . ';',
			'before'
		);
	}

	/**
	 * The task page's tabs after `eorb_task_page_tabs`: `[{key, label, more}]`, `more` for
	 * the ones under the More menu. Unknown or malformed entries are dropped.
	 *
	 * @param Task $task Task.
	 * @return list<array{key: string, label: string, more: bool}>
	 */
	public static function tabs( Task $task ): array {
		$tabs = array(
			'write'    => array(
				'label' => __( 'Write', 'editorialorbit' ),
				'more'  => false,
			),
			'details'  => array(
				'label' => __( 'Details', 'editorialorbit' ),
				'more'  => false,
			),
			'publish'  => array(
				'label' => __( 'Publish', 'editorialorbit' ),
				'more'  => false,
			),
			'related'  => array(
				'label' => __( 'Related tasks', 'editorialorbit' ),
				'more'  => true,
			),
			'history'  => array(
				'label' => __( 'History', 'editorialorbit' ),
				'more'  => true,
			),
			'versions' => array(
				'label' => __( 'Version history', 'editorialorbit' ),
				'more'  => true,
			),
		);

		/**
		 * Filters the task page's tabs (EO-PLAN-033, R48). Keys `write`, `details`, `publish`,
		 * plus `related` and `history` under More (`more => true`). Add-ons add their own keys.
		 *
		 * @param array<string, array{label: string, more: bool}> $tabs Tabs by key.
		 * @param Task                                             $task The task.
		 */
		return self::clean_tabs( apply_filters( 'eorb_task_page_tabs', $tabs, $task ) );
	}

	/**
	 * Filtered tabs as `[{key, label, more}]`, dropping malformed entries.
	 *
	 * @param mixed $tabs What the filter returned.
	 * @return list<array{key: string, label: string, more: bool}>
	 */
	private static function clean_tabs( $tabs ): array {
		$out = array();
		foreach ( is_array( $tabs ) ? $tabs : array() as $key => $tab ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/', $key ) || ! is_array( $tab ) || ! isset( $tab['label'] ) || ! is_string( $tab['label'] ) ) {
				continue;
			}
			$out[] = array(
				'key'   => $key,
				'label' => $tab['label'],
				'more'  => ! empty( $tab['more'] ),
			);
		}

		return $out;
	}

	/**
	 * Whether this request is the task page.
	 */
	private static function is_task_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		return isset( $_GET['page'] ) && self::SLUG === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	/**
	 * The task in `id`, when it exists and the user can view it.
	 */
	private function current_task(): ?Task {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the task ID only.
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		if ( $id < 1 || ! current_user_can( 'eorb_view_task', $id ) ) {
			return null;
		}

		return $this->tasks()?->get( $id );
	}

	/**
	 * The task repository.
	 */
	private function tasks(): ?TaskRepository {
		$container = $this->container ?? Plugin::instance()->container();

		return $container->has( TaskRepository::class ) ? $container->get( TaskRepository::class ) : null;
	}
}
