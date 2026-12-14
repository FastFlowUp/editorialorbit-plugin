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
	 * The post this request shows the notice for (set on `load-post.php`).
	 *
	 * @var int
	 */
	private int $post_id = 0;

	/**
	 * Whether `post.php` is about to pick its editor (the last `load-post.php` callback ran).
	 *
	 * @var bool
	 */
	private bool $ready = false;

	/**
	 * Whether the notice was printed in this request.
	 *
	 * @var bool
	 */
	private bool $printed = false;

	/**
	 * Prints the admin header (replaceable in tests).
	 *
	 * @var callable(): void
	 */
	private $header;

	/**
	 * Build the notice.
	 *
	 * @param ManagedPostGuard $guard  Which posts are managed, and their tasks.
	 * @param AssetLoader|null $assets Enqueues the script (absent outside wp-admin).
	 * @param callable|null    $header Prints the admin header; defaults to core's admin-header.php.
	 */
	public function __construct( private ManagedPostGuard $guard, private ?AssetLoader $assets, ?callable $header = null ) {
		$this->header = $header ?? static function (): void {
			require_once ABSPATH . 'wp-admin/admin-header.php';
		};
	}

	/**
	 * `load-post.php`: on `action=edit` of a managed post, enqueue the notice's script and
	 * mark the screen, before the admin header prints.
	 */
	public function load(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading which screen loads.
		$action  = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$post_id = isset( $_GET['post'] ) && is_numeric( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'edit' !== $action || ! $this->guard->is_managed( $post_id ) ) {
			return;
		}

		$this->post_id = $post_id;
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );

		// No editor and no meta boxes here: Yoast SEO's editor scripts would look for them and
		// throw (its documented per-post-type switch, read when it enqueues).
		$post_type = get_post_type( $post_id );
		if ( is_string( $post_type ) ) {
			add_filter( 'wpseo_enable_editor_features_' . $post_type, '__return_false' );
		}
	}

	/**
	 * `load-post.php` (last priority): post.php picks its editor next.
	 */
	public function ready(): void {
		$this->ready = true;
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
	 * `replace_editor` (priority 1): show the notice instead of the block editor or the
	 * Classic Editor (EO-WF-030 AC2, TC-WF-032d).
	 *
	 * @param mixed $replace Whether another plugin replaces the editor.
	 * @param mixed $post    The post.
	 * @return mixed
	 */
	public function replace_editor( $replace, $post = null ) {
		if ( true === $replace || ! $post instanceof WP_Post || ! $this->guard->is_managed( $post->ID ) ) {
			return $replace;
		}

		if ( ! $this->ready || $this->printed ) {
			return true; // WP_Screen asking, or already shown.
		}
		$this->printed = true;

		if ( 0 === $this->post_id ) {
			// `load-post.php` didn't set it up (the post came another way): enqueue before the header prints.
			$this->post_id = $post->ID;
			$this->enqueue();
			add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		}

		$GLOBALS['title'] = __( 'Managed in EditorialOrbit', 'editorialorbit' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin page title.
		( $this->header )();
		$this->render( $post );

		return true;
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
	 * @return array{postId: int, postTitle: string, postExcerpt: string, postsUrl: string, taskMissing: bool, taskUrl: string|null, summary: array{ref: string, title: string, campaign: string, status: string, statusLabel: string, step: string, people: list<array{id: int, name: string, avatar: string}>, sites: int}|null, canDetach: bool, detachUrl: string|null, taskId: int|null}
	 */
	public function data( WP_Post $post ): array {
		$task       = $this->guard->task_of( $post->ID );
		$can_view   = null !== $task && current_user_can( 'eorb_view_task', $task->id );
		$can_detach = current_user_can( 'eorb_detach_post' );
		$text       = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $post->post_content ) ) ) ) );

		return array(
			'postId'      => $post->ID,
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
