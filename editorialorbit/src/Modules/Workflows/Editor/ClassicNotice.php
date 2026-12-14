<?php
/**
 * The Classic Editor notice for posts edited in WordPress instead (M1-T91, EO-WF-032, R64e).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Support\Url;
use Closure;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A post moved to WordPress (`_eorb_detached`, EO-WF-031) shows one small core notice above the
 * Classic Editor: "Editing in WordPress", "Needs approval before publishing" while the approval
 * check hasn't passed, a link to the task for people who can see it, and **Edit in
 * EditorialOrbit again…** for people with `eorb_detach_post` (the task page opens the
 * confirmation, `reattach=1`). There is no metabox and no workflow control (R64e): Classic's
 * own buttons save as WordPress always does, and the publish gate still refuses an unapproved
 * Publish or Schedule on the server (EO-WF-004).
 *
 * `use_block_editor_for_post`: while the Classic Editor plugin is the site's choice, a moved
 * post opens in it (the plugin's per-post "last editor" memory doesn't apply to posts that were
 * only ever written in EditorialOrbit). Otherwise WordPress decides.
 */
final class ClassicNotice {

	/**
	 * The Classic Editor plugin's site option: `classic` (default) or `block`.
	 */
	private const CLASSIC_OPTION = 'classic-editor-replace';

	/**
	 * Whether the Classic Editor plugin is active (tests replace it).
	 *
	 * @var Closure(): bool
	 */
	private Closure $classic_active;

	/**
	 * Build the service.
	 *
	 * @param ManagedPostGuard $guard          Managed and moved posts.
	 * @param PublishGate      $gate           The publish gate.
	 * @param Closure|null     $classic_active Whether the Classic Editor plugin is active; default: its class exists.
	 * @phpstan-param (Closure(): bool)|null $classic_active
	 */
	public function __construct( private ManagedPostGuard $guard, private PublishGate $gate, ?Closure $classic_active = null ) {
		$this->classic_active = $classic_active ?? static fn(): bool => class_exists( 'Classic_Editor' );
	}

	/**
	 * Whether the Classic Editor plugin is active and set to replace the block editor.
	 */
	public function classic_is_site_choice(): bool {
		if ( ! ( $this->classic_active )() ) {
			return false;
		}

		return 'block' !== (string) get_option( self::CLASSIC_OPTION, 'classic' );
	}

	/**
	 * `use_block_editor_for_post`: `false` for moved posts while Classic Editor is the site's
	 * choice; unchanged otherwise.
	 *
	 * @param mixed $use_block_editor Whether the block editor loads.
	 * @param mixed $post             Post.
	 * @return mixed
	 */
	public function use_block_editor( $use_block_editor, $post = null ) {
		$post = $post instanceof WP_Post ? $post : get_post( is_numeric( $post ) ? (int) $post : 0 );
		if ( ! $post instanceof WP_Post || ! DetachedEditorSidebar::is_detached( $post->ID ) || ! $this->classic_is_site_choice() ) {
			return $use_block_editor;
		}

		return false;
	}

	/**
	 * `edit_form_top`: print the notice for a moved post.
	 *
	 * @param mixed $post The post being edited.
	 */
	public function render( $post ): void {
		$data = $post instanceof WP_Post ? $this->data( $post ) : null;
		if ( null === $data ) {
			return;
		}

		$class = '' === $data['lockMessage'] ? 'notice-info' : 'notice-warning';
		?>
		<div class="notice <?php echo esc_attr( $class ); ?> inline eo-classic-notice">
			<p class="eo-classic-notice__text">
				<strong class="eo-classic-notice__title"><?php esc_html_e( 'Editing in WordPress', 'editorialorbit' ); ?></strong>
				<?php esc_html_e( 'EditorialOrbit doesn’t update this post while it’s edited here. Its steps and approval stay on the task.', 'editorialorbit' ); ?>
			</p>
			<?php if ( '' !== $data['lockMessage'] ) : ?>
				<p class="eo-classic-notice__gate"><strong><?php echo esc_html( $data['lockMessage'] ); ?></strong></p>
			<?php endif; ?>
			<?php if ( null !== $data['taskUrl'] || null !== $data['reattachUrl'] ) : ?>
				<p class="eo-classic-notice__actions">
					<?php if ( null !== $data['taskUrl'] ) : ?>
						<a class="eo-classic-notice__link" href="<?php echo esc_url( $data['taskUrl'] ); ?>"><?php esc_html_e( 'Open the task', 'editorialorbit' ); ?></a>
					<?php endif; ?>
					<?php if ( null !== $data['taskUrl'] && null !== $data['reattachUrl'] ) : ?>
						<span aria-hidden="true">·</span>
					<?php endif; ?>
					<?php if ( null !== $data['reattachUrl'] ) : ?>
						<a class="eo-classic-notice__link" href="<?php echo esc_url( $data['reattachUrl'] ); ?>"><?php esc_html_e( 'Edit in EditorialOrbit again…', 'editorialorbit' ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * What the notice shows, or null when the post doesn't get one (not moved, or no task).
	 *
	 * @param WP_Post $post The post being edited.
	 * @return array{lockMessage: string, taskUrl: string|null, reattachUrl: string|null}|null
	 */
	public function data( WP_Post $post ): ?array {
		if ( ! DetachedEditorSidebar::is_detached( $post->ID ) ) {
			return null;
		}

		$task = $this->guard->task_of( $post->ID );
		if ( null === $task ) {
			return null;
		}

		$can_view = current_user_can( MetaCaps::VIEW_TASK, $task->id );
		$reattach = $can_view && current_user_can( 'eorb_detach_post' ) && current_user_can( 'edit_post', $post->ID );

		return array(
			'lockMessage' => $this->lock_message( $post ),
			'taskUrl'     => $can_view ? Url::task( $task->id, 'write' ) : null,
			// The task page opens the "Edit in EditorialOrbit again" confirmation for `reattach=1`.
			'reattachUrl' => $reattach ? add_query_arg( 'reattach', '1', Url::task( $task->id, 'write' ) ) : null,
		);
	}

	/**
	 * "Needs approval before publishing" (or the failing checklist rule) while the approval
	 * check hasn't passed; '' when it has, when it doesn't apply (published, or a post type
	 * without steps) or when only this user's publish permission is missing (their button is
	 * Submit for Review).
	 *
	 * @param WP_Post $post Post.
	 */
	private function lock_message( WP_Post $post ): string {
		$result = $this->gate->evaluate( $post, get_current_user_id(), 'ui', (string) $post->post_status );
		if ( ! $result->applies || $result->passed() ) {
			return '';
		}

		$reasons = array_values( array_diff( $result->reasons(), array( GateResult::NO_PUBLISH_CAP ) ) );
		if ( array() === $reasons ) {
			return '';
		}

		return $result->message();
	}
}
