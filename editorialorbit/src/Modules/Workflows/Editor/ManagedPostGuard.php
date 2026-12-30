<?php
/**
 * Gutenberg, Classic Editor, Quick Edit, REST and XML-RPC are locked for managed posts (EO-WF-030, R35).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Url;
use Throwable;
use WP_Admin_Bar;
use WP_CLI;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * A post is managed when the EditorialOrbit editor writes it (`_eorb_managed = '1'`, set by
 * ContentSync) and it isn't detached (`_eorb_detached`, M1-T90); `eorb_is_managed_post` can
 * change the answer. Its title, content and excerpt are written only by ContentSync
 * (`ContentSync::is_syncing()`):
 *
 * - Edit links (`get_edit_post_link`: Posts list, admin bar, front-end edit links) open the
 *   task page's Write tab for people who can view the task; others get `post.php`, where
 *   ManagedPostNotice explains (EO-WF-030 AC1, AC2).
 * - `wp/v2` REST writes that change the title, content or excerpt are refused with
 *   `409 eorb_managed_post` and logged (`content.write_refused`); so are XML-RPC edits
 *   (`wp.editPost`, `metaWeblog.editPost`, `blogger.editPost`, `wp.restoreRevision`) (AC3).
 * - Every other write (Quick Edit, Bulk Edit, WP-CLI, revisions, other plugins) keeps the stored
 *   title, content, excerpt and slug; status (through the approval check), date, terms and the
 *   rest still save (AC4). WP-CLI gets a warning.
 *
 * Nobody edits a managed post in WordPress: an administrator (`eorb_detach_post`) moves it to
 * WordPress first ("Edit in WordPress instead", M1-T90), which makes it unmanaged.
 */
class ManagedPostGuard {

	/**
	 * Post meta set while a post is detached (EO-WF-031).
	 */
	public const DETACHED_META = '_eorb_detached';

	/**
	 * The refusal's error code (rest-api.md).
	 */
	public const ERROR_CODE = 'eorb_managed_post';

	/**
	 * Fields only ContentSync writes: post field => REST and XML-RPC field names.
	 *
	 * @var array<string, list<string>>
	 */
	private const CONTENT_FIELDS = array(
		'post_title'   => array( 'title', 'post_title' ),
		'post_content' => array( 'content', 'post_content', 'description' ),
		'post_excerpt' => array( 'excerpt', 'post_excerpt', 'mt_excerpt' ),
	);

	/**
	 * Build the guard.
	 *
	 * @param TaskRepository      $tasks    Tasks (the post's task).
	 * @param ActivityLogger|null $activity Activity log for refusals.
	 * @param ContentRepository   $contents Content (the refusal's object).
	 * @param PostLinker          $linker   Which post types have review steps.
	 */
	public function __construct( private TaskRepository $tasks, private ?ActivityLogger $activity, private ContentRepository $contents, private PostLinker $linker ) {}

	/**
	 * Whether a post is edited only in EditorialOrbit: written there, not moved back to
	 * WordPress, and of a type an administrator gave review steps (R1002). Any other post keeps
	 * WordPress's own editor and list.
	 *
	 * @param int $post_id Post ID.
	 */
	public function is_managed( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$managed = '1' === (string) get_post_meta( $post_id, ContentSync::MANAGED_META, true )
			&& '' === (string) get_post_meta( $post_id, self::DETACHED_META, true )
			&& $this->linker->is_gated( (string) get_post_type( $post_id ) );

		/**
		 * Filters whether a post is managed by EditorialOrbit: its block editor, Classic Editor
		 * and content writes from outside EditorialOrbit are locked (EO-WF-030).
		 *
		 * @param bool $managed Whether the post is managed.
		 * @param int  $post_id Post ID.
		 */
		return (bool) apply_filters( 'eorb_is_managed_post', $managed, $post_id );
	}

	/**
	 * Read the tasks of a page of posts at once (the Posts list).
	 *
	 * @param array<int, int> $post_ids Post IDs.
	 */
	public function prime( array $post_ids ): void {
		try {
			$this->tasks->prime_by_posts( $post_ids );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * The managed post's task, or null (none, or the task was deleted).
	 *
	 * @param int $post_id Post ID.
	 */
	public function task_of( int $post_id ): ?Task {
		try {
			return $this->tasks->find_by_post( $post_id );
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * The Write tab of a managed post's task, when the current user can open it.
	 *
	 * @param int $post_id Post ID.
	 */
	public function write_url( int $post_id ): ?string {
		if ( ! $this->is_managed( $post_id ) ) {
			return null;
		}

		$task = $this->task_of( $post_id );
		if ( null === $task || ! current_user_can( 'eorb_view_task', $task->id ) ) {
			return null;
		}

		return Url::task( $task->id, 'write' );
	}

	/**
	 * `get_edit_post_link`: managed posts open the task page's Write tab (EO-WF-030 AC1).
	 *
	 * @param mixed $link    Edit link.
	 * @param mixed $post_id Post ID.
	 * @param mixed $context `display` (HTML-encoded) or anything else (raw URL).
	 * @return mixed
	 */
	public function edit_post_link( $link, $post_id = 0, $context = 'display' ) {
		if ( ! is_string( $link ) || '' === $link || ! is_numeric( $post_id ) ) {
			return $link;
		}

		$url = $this->write_url( (int) $post_id );
		if ( null === $url ) {
			return $link;
		}

		return 'display' === $context ? esc_url( $url ) : $url;
	}

	/**
	 * `admin_bar_menu` (after core's `edit` node): "Edit in EditorialOrbit" on a managed post.
	 *
	 * @param mixed $admin_bar The admin bar.
	 */
	public function admin_bar_menu( $admin_bar ): void {
		if ( ! $admin_bar instanceof WP_Admin_Bar ) {
			return;
		}

		$node = $admin_bar->get_node( 'edit' );
		$href = is_object( $node ) && isset( $node->href ) && is_string( $node->href ) ? $node->href : '';
		if ( ! str_contains( $href, 'page=eorb-task' ) ) {
			return;
		}

		$admin_bar->add_node(
			array(
				'id'    => 'edit',
				'title' => esc_html__( 'Edit in EditorialOrbit', 'editorialorbit' ),
			)
		);
	}

	/**
	 * `rest_pre_insert_{post_type}` (priority 5): refuse a title, content or excerpt change to a
	 * managed post that doesn't come from EditorialOrbit (EO-WF-030 AC3).
	 *
	 * @param mixed $prepared Prepared post (stdClass) or an error.
	 * @param mixed $request  The request.
	 * @return mixed
	 */
	public function rest_pre_insert( $prepared, $request = null ) {
		if ( ! is_object( $prepared ) || $prepared instanceof WP_Error || ! isset( $prepared->ID ) ) {
			return $prepared;
		}

		$post_id = (int) $prepared->ID;
		if ( $post_id <= 0 || ContentSync::is_syncing( $post_id ) || ! $this->is_managed( $post_id ) ) {
			return $prepared;
		}

		$incoming = array();
		foreach ( array_keys( self::CONTENT_FIELDS ) as $field ) {
			if ( isset( $prepared->{$field} ) && is_scalar( $prepared->{$field} ) ) {
				$incoming[ $field ] = (string) $prepared->{$field};
			}
		}

		$changed = $this->changed_fields( $post_id, $incoming );
		if ( array() === $changed ) {
			return $prepared;
		}

		$route = $request instanceof WP_REST_Request ? $request->get_route() : '';

		return $this->refuse( $post_id, 'rest', $changed, $route );
	}

	/**
	 * Whether an XML-RPC call edits the title, content or excerpt of a managed post.
	 *
	 * @param string $method XML-RPC method.
	 * @param mixed  $args   Its arguments (escaped by the server).
	 * @return WP_Error|null The refusal, or null when the call may go on.
	 */
	public function xmlrpc_refusal( string $method, $args ): ?WP_Error {
		if ( ! is_array( $args ) ) {
			return null;
		}

		$args     = wp_unslash( $args );
		$post_id  = 0;
		$incoming = array();

		switch ( $method ) {
			case 'wp.editPost':
				$post_id  = (int) ( $args[3] ?? 0 );
				$incoming = $this->struct_fields( $args[4] ?? array() );
				break;
			case 'metaWeblog.editPost':
				$post_id  = (int) ( $args[0] ?? 0 );
				$struct   = is_array( $args[3] ?? null ) ? $args[3] : array();
				$incoming = $this->struct_fields( $struct );
				$more     = $struct['mt_text_more'] ?? '';
				if ( is_scalar( $more ) && '' !== (string) $more ) {
					$incoming['post_content'] = ( $incoming['post_content'] ?? '' ) . "\n<!--more-->\n" . (string) $more;
				}
				break;
			case 'blogger.editPost':
				$post_id  = (int) ( $args[1] ?? 0 );
				$incoming = array( 'post_content' => is_scalar( $args[4] ?? null ) ? (string) $args[4] : '' );
				break;
			case 'wp.restoreRevision':
				$revision = get_post( (int) ( $args[3] ?? 0 ) );
				if ( $revision instanceof WP_Post && 'revision' === $revision->post_type ) {
					$post_id  = (int) $revision->post_parent;
					$incoming = array(
						'post_title'   => $revision->post_title,
						'post_content' => $revision->post_content,
						'post_excerpt' => $revision->post_excerpt,
					);
				}
				break;
			default:
				return null;
		}

		if ( $post_id <= 0 || ContentSync::is_syncing( $post_id ) || ! $this->is_managed( $post_id ) ) {
			return null;
		}

		$changed = $this->changed_fields( $post_id, $incoming );

		return array() === $changed ? null : $this->refuse( $post_id, 'xmlrpc', $changed, $method );
	}

	/**
	 * `xmlrpc_call`: answer a refused edit with an XML-RPC fault 409 (the server stops there).
	 *
	 * @param mixed $method XML-RPC method.
	 * @param mixed $args   Arguments.
	 * @param mixed $server The XML-RPC server.
	 */
	public function xmlrpc_call( $method, $args = array(), $server = null ): void {
		if ( ! is_string( $method ) ) {
			return;
		}

		$error = $this->xmlrpc_refusal( $method, $args );
		if ( null === $error || ! is_object( $server ) || ! method_exists( $server, 'error' ) ) {
			return;
		}

		$server->error( new \IXR_Error( 409, $error->get_error_message() ) );
	}

	/**
	 * `wp_insert_post_data`: any other write to a managed post keeps its stored title, content,
	 * excerpt and slug (Quick Edit, Bulk Edit, WP-CLI, revisions, other plugins; EO-WF-030 AC4).
	 *
	 * @param mixed $data        Sanitised, slashed post data.
	 * @param mixed $postarr     Raw post array.
	 * @param mixed $unsanitized Unsanitised post array.
	 * @return mixed
	 */
	public function keep_content( $data, $postarr = array(), $unsanitized = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- hook signature.
		if ( ! is_array( $data ) || ! is_array( $postarr ) ) {
			return $data;
		}

		$post_id = isset( $postarr['ID'] ) && is_numeric( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( $post_id <= 0 || ContentSync::is_syncing( $post_id ) || ! $this->is_managed( $post_id ) ) {
			return $data;
		}

		$stored = get_post( $post_id );
		if ( ! $stored instanceof WP_Post || 'revision' === ( $data['post_type'] ?? '' ) ) {
			return $data;
		}

		$dropped = array();
		foreach ( array_keys( self::CONTENT_FIELDS ) as $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				continue;
			}
			$value = (string) $stored->{$field};
			if ( wp_unslash( (string) $data[ $field ] ) !== $value ) {
				$dropped[] = $field;
			}
			$data[ $field ] = wp_slash( $value );
		}

		// The slug comes from the editor's SEO fields; trashing and restoring still rename it.
		$status = (string) ( $data['post_status'] ?? '' );
		if ( array_key_exists( 'post_name', $data ) && '' !== $stored->post_name && 'trash' !== $status && 'trash' !== $stored->post_status && $data['post_name'] !== $stored->post_name ) {
			$data['post_name'] = $stored->post_name;
			$dropped[]         = 'post_name';
		}

		if ( array() !== $dropped && defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::warning( self::message() );
		}

		return $data;
	}

	/**
	 * The refusal's message.
	 */
	public static function message(): string {
		return __( 'This post is edited in EditorialOrbit. Make changes on its task page.', 'editorialorbit' );
	}

	/**
	 * Fields of an XML-RPC content struct, as post fields.
	 *
	 * @param mixed $struct Content struct.
	 * @return array<string, string>
	 */
	private function struct_fields( $struct ): array {
		if ( ! is_array( $struct ) ) {
			return array();
		}

		$out = array();
		foreach ( self::CONTENT_FIELDS as $field => $names ) {
			foreach ( $names as $name ) {
				if ( isset( $struct[ $name ] ) && is_scalar( $struct[ $name ] ) ) {
					$out[ $field ] = (string) $struct[ $name ];
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * The fields whose incoming value differs from the stored post.
	 *
	 * @param int                   $post_id  Post.
	 * @param array<string, string> $incoming Post field => new value.
	 * @return list<string>
	 */
	private function changed_fields( int $post_id, array $incoming ): array {
		$stored = get_post( $post_id );
		if ( ! $stored instanceof WP_Post ) {
			return array();
		}

		$changed = array();
		foreach ( $incoming as $field => $value ) {
			if ( $value !== (string) $stored->{$field} ) {
				$changed[] = $field;
			}
		}

		return $changed;
	}

	/**
	 * Log and build the `409 eorb_managed_post` refusal.
	 *
	 * @param int      $post_id Post.
	 * @param string   $path    `rest` or `xmlrpc`.
	 * @param string[] $fields  Fields the write tried to change.
	 * @param string   $via     REST route or XML-RPC method.
	 * @phpstan-param list<string> $fields
	 */
	private function refuse( int $post_id, string $path, array $fields, string $via ): WP_Error {
		$task    = $this->task_of( $post_id );
		$content = null;
		if ( null !== $task ) {
			try {
				$content = $this->contents->find_by_task( $task->id );
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}

		$this->activity?->log(
			'content.write_refused',
			null === $content ? 'task' : 'content',
			null === $content ? ( $task?->id ?? 0 ) : $content->id,
			array(
				'task_id' => $task?->id,
				'source'  => $path,
				'meta'    => array(
					'post_id' => $post_id,
					'fields'  => $fields,
					'via'     => mb_substr( $via, 0, 191 ),
				),
			)
		);

		$data = array(
			'status'  => 409,
			'post_id' => $post_id,
		);
		if ( null !== $task ) {
			$data['task_id']  = $task->id;
			$data['task_url'] = Url::task( $task->id, 'write' );
		}

		return new WP_Error( self::ERROR_CODE, self::message(), $data );
	}
}
