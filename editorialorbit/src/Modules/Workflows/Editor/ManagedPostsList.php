<?php
/**
 * Managed posts in the Posts list: row actions, the EditorialOrbit column and Quick Edit (SCR-WF-08).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use Throwable;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * - Row action **Edit** becomes **Edit in EditorialOrbit** (the task page's Write tab) for
 *   managed posts whose task the user can view; Quick Edit, Trash and Preview stay.
 * - Column **EditorialOrbit** on gated post types: "Managed · {step}" or "Edited in WordPress"
 *   for detached posts (UI words, ux-guidelines §3: never "detached").
 * - Quick Edit hides the title and slug of managed posts (`add_inline_data` marks the row);
 *   ManagedPostGuard keeps them on the server whatever is sent (EO-WF-030 AC4).
 */
class ManagedPostsList {

	/**
	 * The column key.
	 */
	public const COLUMN = 'eorb_managed';

	/**
	 * Build the list helpers.
	 *
	 * @param ManagedPostGuard             $guard    Which posts are managed.
	 * @param PostLinker                   $linker   Which post types are gated.
	 * @param callable(): ?WorkflowService $workflows The current step (resolved when needed).
	 */
	public function __construct( private ManagedPostGuard $guard, private PostLinker $linker, private $workflows ) {}

	/**
	 * Posts whose rows were read already, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $primed = array();

	/**
	 * Whether the page's read scope is open.
	 *
	 * @var bool
	 */
	private bool $scoped = false;

	/**
	 * `post_row_actions` / `page_row_actions`.
	 *
	 * @param mixed $actions Row actions.
	 * @param mixed $post    The row's post.
	 * @return mixed
	 */
	public function row_actions( $actions, $post = null ) {
		if ( ! is_array( $actions ) || ! $post instanceof WP_Post || ! isset( $actions['edit'] ) ) {
			return $actions;
		}

		$url = $this->guard->write_url( $post->ID );
		if ( null === $url ) {
			return $actions;
		}

		$actions['edit'] = sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( $url ),
			/* translators: %s: post title. */
			esc_attr( sprintf( __( 'Edit “%s” in EditorialOrbit', 'editorialorbit' ), get_the_title( $post ) ) ),
			esc_html__( 'Edit in EditorialOrbit', 'editorialorbit' )
		);

		return $actions;
	}

	/**
	 * `manage_posts_columns` / `manage_pages_columns`: the EditorialOrbit column on gated types.
	 *
	 * @param mixed $columns   Columns.
	 * @param mixed $post_type Post type (`manage_pages_columns` passes none: `page`).
	 * @return mixed
	 */
	public function columns( $columns, $post_type = 'page' ) {
		if ( ! is_array( $columns ) || ! is_string( $post_type ) || ! $this->linker->is_gated( $post_type ) ) {
			return $columns;
		}

		$this->prime_rows();

		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$out[ self::COLUMN ] = __( 'EditorialOrbit', 'editorialorbit' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'EditorialOrbit', 'editorialorbit' );
		}

		return $out;
	}

	/**
	 * Before the rows render (the column headers come first): read the tasks of the posts on
	 * this page at once, and keep their runs for the rest of the page (a ReadMemo scope, ended
	 * on `admin_footer`; any write forgets what it kept). Each row then asks the edit link,
	 * row actions and column without a query of its own.
	 */
	private function prime_rows(): void {
		global $wp_query;

		if ( ! is_admin() || wp_doing_ajax() || ! $wp_query instanceof WP_Query || ! is_array( $wp_query->posts ) ) {
			return;
		}

		$post_ids = array();
		foreach ( $wp_query->posts as $post ) {
			$id = $post instanceof WP_Post ? $post->ID : (int) $post;
			if ( $id > 0 && ! isset( $this->primed[ $id ] ) ) {
				$post_ids[]          = $id;
				$this->primed[ $id ] = true;
			}
		}
		if ( array() === $post_ids ) {
			return;
		}

		if ( ! $this->scoped ) {
			$this->scoped = true;
			ReadMemo::begin();
			add_action( 'admin_footer', array( $this, 'end_scope' ), 1, 0 );
		}
		$this->guard->prime( $post_ids );
	}

	/**
	 * `admin_footer`: close the read scope prime_rows() opened.
	 */
	public function end_scope(): void {
		if ( $this->scoped ) {
			$this->scoped = false;
			ReadMemo::end();
		}
	}

	/**
	 * `manage_posts_custom_column` / `manage_pages_custom_column`.
	 *
	 * @param mixed $column  Column key.
	 * @param mixed $post_id Post ID.
	 */
	public function column( $column, $post_id = 0 ): void {
		if ( self::COLUMN !== $column || ! is_numeric( $post_id ) ) {
			return;
		}

		echo wp_kses_post( $this->column_text( (int) $post_id ) );
	}

	/**
	 * The column's HTML for a post: empty for posts EditorialOrbit doesn't edit.
	 *
	 * @param int $post_id Post ID.
	 */
	public function column_text( int $post_id ): string {
		if ( $this->guard->is_managed( $post_id ) ) {
			$step = $this->step_name( $post_id );
			$text = '' === $step
				? __( 'Managed', 'editorialorbit' )
				/* translators: %s: current step name, e.g. "Editorial review". */
				: sprintf( __( 'Managed · %s', 'editorialorbit' ), $step );

			return '<span class="eo-managed-tag">' . esc_html( $text ) . '</span>';
		}

		$detached = get_post_meta( $post_id, ManagedPostGuard::DETACHED_META, true );
		if ( '' === $detached || false === $detached ) {
			return '';
		}

		$info = is_string( $detached ) ? json_decode( $detached, true ) : $detached;
		$user = is_array( $info ) && isset( $info['by'] ) && is_numeric( $info['by'] ) ? get_userdata( (int) $info['by'] ) : false;
		$text = false === $user
			? __( 'Edited in WordPress', 'editorialorbit' )
			/* translators: %s: name of the person who moved the post to WordPress. */
			: sprintf( __( 'Moved to WordPress by %s', 'editorialorbit' ), $user->display_name );

		return '<span class="eo-managed-tag eo-managed-tag--detached">' . esc_html( $text ) . '</span>';
	}

	/**
	 * `add_inline_data`: mark managed rows for Quick Edit.
	 *
	 * @param mixed $post The row's post.
	 */
	public function inline_data( $post ): void {
		if ( $post instanceof WP_Post && $this->guard->is_managed( $post->ID ) ) {
			echo '<div class="eorb_managed">1</div>';
		}
	}

	/**
	 * `admin_enqueue_scripts` on `edit.php`: Quick Edit hides the title and slug of managed rows
	 * and says where they're edited; the column's tag style.
	 *
	 * @param mixed $hook_suffix Admin page.
	 */
	public function enqueue( $hook_suffix = '' ): void {
		if ( 'edit.php' !== $hook_suffix || ! wp_script_is( 'inline-edit-post', 'registered' ) ) {
			return;
		}

		$note = (string) wp_json_encode( __( 'The title and web address are edited in EditorialOrbit.', 'editorialorbit' ) );
		$js   = implode(
			"\n",
			array(
				'( function ( $ ) {',
				'if ( ! $ || ! window.inlineEditPost ) { return; }',
				'var edit = window.inlineEditPost.edit;',
				'window.inlineEditPost.edit = function ( id ) {',
				'var result = edit.apply( this, arguments );',
				'var postId = typeof id === \'object\' ? this.getId( id ) : id;',
				'var row = $( \'#edit-\' + postId );',
				'var managed = $( \'#inline_\' + postId + \' .eorb_managed\' ).text() === \'1\';',
				'row.find( \'.eo-managed-note\' ).remove();',
				'row.find( \'input[name="post_title"], input[name="post_name"]\' ).closest( \'label\' ).toggle( ! managed );',
				'if ( managed ) {',
				'row.find( \'.inline-edit-col-left .inline-edit-col\' ).first().prepend( $( \'<p class="eo-managed-note"></p>\' ).text( ' . $note . ' ) );',
				'}',
				'return result;',
				'};',
				'} )( window.jQuery );',
			)
		);
		wp_add_inline_script( 'inline-edit-post', $js );
		wp_add_inline_style(
			'list-tables',
			'.column-' . self::COLUMN . '{width:12em}.eo-managed-tag{display:inline-block;padding:2px 8px;border-radius:999px;background:#efe9fd;color:#4a2a9c;font-size:12px;line-height:18px}.eo-managed-tag--detached{background:#f0f0f1;color:#50575e}.eo-managed-note{margin:0 0 8px;color:#50575e;font-style:italic}'
		);
	}

	/**
	 * The current step's name of a managed post's task.
	 *
	 * @param int $post_id Post ID.
	 */
	private function step_name( int $post_id ): string {
		$task = $this->guard->task_of( $post_id );
		if ( null === $task || ! current_user_can( 'eorb_view_task', $task->id ) ) {
			return '';
		}

		try {
			$service = ( $this->workflows )();
			$summary = null === $service ? null : $service->run_summary( $task );
		} catch ( Throwable $error ) {
			unset( $error );
			return '';
		}

		$current = is_array( $summary ) && is_array( $summary['current_step'] ?? null ) ? $summary['current_step'] : array();

		return (string) ( $current['name'] ?? '' );
	}
}
