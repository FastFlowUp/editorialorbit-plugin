<?php
/**
 * The "Managed in EditorialOrbit" notice on `post.php` for managed posts (SCR-WF-08, EO-WF-030).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Support\Url;
use Throwable;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * `post.php?post=<id>&action=edit` for a managed post never loads the block editor or the
 * Classic Editor: `replace_editor` returns true and this prints the admin header and a centred
 * notice instead. WP_Screen also asks `replace_editor` (to know whether the screen is the block
 * editor), so the notice prints only on post.php's own call: after the last `load-post.php`
 * callback (ready()), once. The notice is server-rendered (links work without JavaScript); the
 * `managed-post-notice` script mounts the Orbit UI version over it from `data-eo-managed`.
 *
 * - With the task readable: its ref and title, campaign, status, current step and who is on it,
 *   and the sites it publishes to (from `GET /tasks/{id}?include[]=run`), plus
 *   **Open in EditorialOrbit** (the Write tab).
 * - Without `eorb_view_task`: the notice without the task summary.
 * - Task deleted: "This post's task was deleted."
 * - People with `eorb_detach_post` also get **Edit in WordPress instead…**: the script opens
 *   SCR-WF-07 in place (`POST /tasks/{id}/detach`, then the block editor loads); without
 *   JavaScript the link opens the task page with `detach=1`, which opens the same dialog.
 */
class ManagedPostNotice {

	/**
	 * The script's entry (assets/src/managed-post-notice).
	 */
	public const ENTRY = 'managed-post-notice';

	/**
	 * The notice's root element.
	 */
	public const ROOT_ID = 'eo-managed-post';

	/**
	 * The notice's own admin page: hidden from the menu, opened from `post.php`.
	 */
	public const PAGE = 'eorb-managed-post';

	/**
	 * Leaves for another address (replaceable in tests).
	 *
	 * @var callable(string): void
	 */
	private $redirect;

	/**
	 * Build the notice.
	 *
	 * @param ManagedPostGuard $guard    Which posts are managed, and their tasks.
	 * @param AssetLoader|null $assets   Enqueues the script (absent outside wp-admin).
	 * @param callable|null    $redirect Leaves for an address; defaults to wp_safe_redirect() and exit.
	 */
	public function __construct( private ManagedPostGuard $guard, private ?AssetLoader $assets, ?callable $redirect = null ) {
		$this->redirect = $redirect ?? static function ( string $url ): void {
			wp_safe_redirect( $url );
			exit;
		};
	}

	/**
	 * `admin_menu`: the hidden page. Anyone signed in may ask for it; page() checks the post.
	 */
	public function register(): void {
		$hook = add_submenu_page( 'options.php', __( 'Managed in EditorialOrbit', 'editorialorbit' ), '', 'read', self::PAGE, array( $this, 'page' ) );
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( $this, 'open' ) );
		}
	}

	/**
	 * The notice's address for a post.
	 *
	 * @param int $post_id Post.
	 */
	public static function url( int $post_id ): string {
		return Url::admin( self::PAGE, array( 'post' => $post_id ) );
	}

	/**
	 * `load-post.php`: `action=edit` of a managed post opens the notice instead of an editor.
	 */
	public function load(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen loads.
		$action  = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$post_id = self::requested_post();

		if ( 'edit' === $action && $this->guard->is_managed( $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
			( $this->redirect )( self::url( $post_id ) );
		}
	}

	/**
	 * `replace_editor` (priority 1): a managed post never opens an editor (EO-WF-030 AC2,
	 * TC-WF-032d). load() has left the page before core asks here; this answers WP_Screen, and
	 * keeps the lock when another plugin opens an editor its own way.
	 *
	 * @param mixed $replace Whether another plugin replaces the editor.
	 * @param mixed $post    The post.
	 * @return mixed
	 */
	public function replace_editor( $replace, $post = null ) {
		return true !== $replace && $post instanceof WP_Post && $this->guard->is_managed( $post->ID ) ? true : $replace;
	}

	/**
	 * `load-{page}`: a post that isn't managed (any more) goes to its editor, someone who can't
	 * edit it is refused; else enqueue the script and mark the screen.
	 */
	public function open(): void {
		$post_id = self::requested_post();
		if ( $post_id > 0 && ! $this->guard->is_managed( $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
			( $this->redirect )( self::editor_url( $post_id ) );
			return;
		}
		$this->managed_post(); // Refuses here, before any output, so the answer is a real 403.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * The page's content.
	 */
	public function page(): void {
		$this->render( $this->managed_post() );
	}

	/**
	 * The managed post in the address; anyone who can't edit it is refused.
	 */
	private function managed_post(): WP_Post {
		$post = get_post( self::requested_post() );
		if ( ! $post instanceof WP_Post || ! $this->guard->is_managed( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			wp_die( esc_html__( 'Sorry, you can\'t edit this post.', 'editorialorbit' ), '', array( 'response' => 403 ) );
		}
		return $post;
	}

	/**
	 * `admin_enqueue_scripts`: the notice's script and Orbit UI.
	 */
	public function enqueue(): void {
		$this->assets?->enqueue_entry( self::ENTRY );
	}

	/**
	 * `admin_body_class`.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public function body_class( $classes ) {
		return is_string( $classes ) ? $classes . ' eo-managed-post-screen' : $classes;
	}

	/**
	 * The post in the address.
	 */
	private static function requested_post(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which post to show.
		return isset( $_GET['post'] ) && is_numeric( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;
	}

	/**
	 * WordPress's own editor address for a post (get_edit_post_link() goes to the task).
	 *
	 * @param int $post_id Post.
	 */
	private static function editor_url( int $post_id ): string {
		return add_query_arg(
			array(
				'post'   => $post_id,
				'action' => 'edit',
			),
			admin_url( 'post.php' )
		);
	}

	/**
	 * Print the notice (server-rendered; the script mounts over it).
	 *
	 * @param WP_Post $post The managed post.
	 */
	public function render( WP_Post $post ): void {
		$data    = $this->data( $post );
		$summary = is_array( $data['summary'] ) ? $data['summary'] : null;
		?>
		<div class="wrap eo-managed-post-wrap">
			<div id="<?php echo esc_attr( self::ROOT_ID ); ?>" class="eo-managed-post" data-eo-managed="<?php echo esc_attr( (string) wp_json_encode( $data ) ); ?>">
				<div class="eo-managed-post__paper" inert aria-hidden="true">
					<p class="eo-managed-post__paper-title"><?php echo esc_html( $data['postTitle'] ); ?></p>
					<p class="eo-managed-post__paper-text"><?php echo esc_html( $data['postExcerpt'] ); ?></p>
				</div>
				<div class="eo-managed-post__dialog" role="dialog" aria-labelledby="eo-managed-post-title" aria-describedby="eo-managed-post-text">
					<h1 id="eo-managed-post-title" class="eo-managed-post__title"><?php esc_html_e( 'Managed in EditorialOrbit', 'editorialorbit' ); ?></h1>
					<p id="eo-managed-post-text" class="eo-managed-post__text">
						<?php
						echo esc_html(
							$data['taskMissing']
								? __( 'This post is edited in EditorialOrbit, but this post\'s task was deleted.', 'editorialorbit' )
								: __( 'This post is edited in EditorialOrbit. It\'s written and approved there, then sent here. Changes made in WordPress\'s editor would be overwritten, so it\'s locked.', 'editorialorbit' )
						);
						?>
					</p>
					<?php if ( null !== $summary ) : ?>
						<dl class="eo-managed-post__summary">
							<dt><?php esc_html_e( 'Task', 'editorialorbit' ); ?></dt>
							<dd><?php echo esc_html( trim( $summary['ref'] . ' · ' . $summary['title'], ' ·' ) ); ?></dd>
							<?php if ( '' !== $summary['step'] ) : ?>
								<dt><?php esc_html_e( 'Step', 'editorialorbit' ); ?></dt>
								<dd><?php echo esc_html( $summary['step'] ); ?></dd>
							<?php endif; ?>
						</dl>
					<?php endif; ?>
					<p class="eo-managed-post__actions">
						<?php if ( null !== $data['taskUrl'] ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( $data['taskUrl'] ); ?>"><?php esc_html_e( 'Open in EditorialOrbit', 'editorialorbit' ); ?></a>
						<?php endif; ?>
						<a class="button" href="<?php echo esc_url( $data['postsUrl'] ); ?>"><?php esc_html_e( 'Back to posts', 'editorialorbit' ); ?></a>
						<?php if ( null !== $data['detachUrl'] ) : ?>
							<a class="eo-managed-post__detach" href="<?php echo esc_url( $data['detachUrl'] ); ?>"><?php esc_html_e( 'Edit in WordPress instead…', 'editorialorbit' ); ?></a>
						<?php endif; ?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * What the notice shows (also the script's data).
	 *
	 * @param WP_Post $post The managed post.
	 * @return array{postId: int, editorUrl: string, postTitle: string, postExcerpt: string, postsUrl: string, taskMissing: bool, taskUrl: string|null, summary: array{ref: string, title: string, campaign: string, status: string, statusLabel: string, step: string, people: list<array{id: int, name: string, avatar: string}>, sites: int}|null, canDetach: bool, detachUrl: string|null, taskId: int|null}
	 */
	public function data( WP_Post $post ): array {
		$task       = $this->guard->task_of( $post->ID );
		$can_view   = null !== $task && current_user_can( 'eorb_view_task', $task->id );
		$can_detach = current_user_can( 'eorb_detach_post' );
		$text       = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $post->post_content ) ) ) ) );

		return array(
			'postId'      => $post->ID,
			'editorUrl'   => self::editor_url( $post->ID ), // Where the script goes once the post is moved to WordPress.
			'postTitle'   => '' === $post->post_title ? __( '(no title)', 'editorialorbit' ) : $post->post_title,
			'postExcerpt' => wp_trim_words( $text, 60 ),
			'postsUrl'    => 'post' === $post->post_type ? admin_url( 'edit.php' ) : add_query_arg( 'post_type', $post->post_type, admin_url( 'edit.php' ) ),
			'taskMissing' => null === $task,
			'taskUrl'     => $can_view ? Url::task( $task->id, 'write' ) : null,
			'summary'     => $can_view ? $this->summary( $task->id ) : null,
			'canDetach'   => $can_detach,
			// Without JavaScript: the task page opens SCR-WF-07 for `detach=1`. Without a task, there's nothing to move.
			'detachUrl'   => $can_detach && null !== $task ? add_query_arg( 'detach', '1', Url::task( $task->id, 'write' ) ) : null,
			// The script's dialog posts to `/tasks/{id}/detach` (M1-T90).
			'taskId'      => $can_detach && null !== $task ? $task->id : null,
		);
	}

	/**
	 * The task summary from the Task shape (`GET /tasks/{id}?include[]=run`), as the user may see it.
	 *
	 * @param int $task_id Task.
	 * @return array{ref: string, title: string, campaign: string, status: string, statusLabel: string, step: string, people: list<array{id: int, name: string, avatar: string}>, sites: int}|null
	 */
	private function summary( int $task_id ): ?array {
		try {
			$request = new WP_REST_Request( 'GET', '/editorialorbit/v1/tasks/' . $task_id );
			$request->set_param( 'include', array( 'run' ) );
			$response = rest_do_request( $request );
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}

		if ( $response->is_error() || 200 !== $response->get_status() ) {
			return null;
		}

		$task = $response->get_data();
		if ( ! is_array( $task ) ) {
			return null;
		}

		$run     = is_array( $task['run'] ?? null ) ? $task['run'] : array();
		$current = is_array( $run['current_step'] ?? null ) ? $run['current_step'] : array();
		$people  = array();
		foreach ( is_array( $current['assignees'] ?? null ) ? $current['assignees'] : array() as $person ) {
			if ( is_array( $person ) && isset( $person['id'], $person['name'] ) ) {
				$people[] = array(
					'id'     => (int) $person['id'],
					'name'   => (string) $person['name'],
					'avatar' => (string) ( $person['avatar'] ?? '' ),
				);
			}
		}
		if ( array() === $people && is_array( $task['assignee'] ?? null ) && isset( $task['assignee']['id'], $task['assignee']['name'] ) ) {
			$people[] = array(
				'id'     => (int) $task['assignee']['id'],
				'name'   => (string) $task['assignee']['name'],
				'avatar' => (string) ( $task['assignee']['avatar'] ?? '' ),
			);
		}

		$status = (string) ( $task['status'] ?? 'draft' );
		if ( 'draft' === $status && ! empty( $task['is_sent_back'] ) ) {
			$status = 'needs-changes';
		}
		$campaign = is_array( $task['campaign'] ?? null ) ? (string) ( $task['campaign']['title'] ?? '' ) : '';

		return array(
			'ref'         => (string) ( $task['ref'] ?? '' ),
			'title'       => (string) ( $task['display_title'] ?? $task['title'] ?? '' ),
			'campaign'    => $campaign,
			'status'      => $status,
			'statusLabel' => (string) ( $task['status_label'] ?? '' ),
			'step'        => (string) ( $current['name'] ?? '' ),
			'people'      => array_slice( $people, 0, 3 ),
			'sites'       => is_array( $task['targets'] ?? null ) ? count( $task['targets'] ) : 0,
		);
	}
}
