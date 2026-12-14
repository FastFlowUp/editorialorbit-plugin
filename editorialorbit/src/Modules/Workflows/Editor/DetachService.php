<?php
/**
 * Edit in WordPress instead (detach) and Edit in EditorialOrbit again (re-attach), EO-WF-031.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Support\Dates;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * **Detach** (`POST /tasks/{id}/detach`, `wp editorialorbit content detach`): needs a reason of
 * 10–5,000 characters. The post keeps its last synced `post_content`; the content row gets
 * `detached_at/by/reason` (so ContentSync, saves, restores and the edit lock stop) and the post
 * gets `_eorb_detached` `{at, by, reason}` (so ManagedPostGuard lets the block editor and the
 * Classic Editor load). The run, its approval and the approval check are untouched: the gate
 * still applies to the post, and ApprovalResetWatcher resets an approval when the post's text
 * changes in WordPress (R18). Comments, suggestions and versions stay on the task. Logged as
 * `content.detached` with the reason; fires `eorb_post_detached`.
 *
 * **Re-attach** (`POST /tasks/{id}/reattach`): the post's current `post_content` is converted
 * by HtmlToDoc (context `reattach`, R125) and saved as the content and a new version, the
 * post's title and excerpt come along, `_eorb_detached` is removed and the content syncs to the
 * post again. Logged as `content.reattached`; fires `eorb_post_reattached`.
 *
 * @phpstan-import-type SyncResult from ContentSync
 */
class DetachService {

	/**
	 * Shortest reason.
	 */
	public const REASON_MIN = 10;

	/**
	 * Longest reason.
	 */
	public const REASON_MAX = 5000;

	/**
	 * Build the service.
	 *
	 * @param ContentRepository   $contents Content storage.
	 * @param ContentService      $content  Content rules (re-attach saves through them).
	 * @param HtmlToDoc           $html     Post content to editor doc.
	 * @param ActivityLogger|null $activity Activity log.
	 */
	public function __construct( private ContentRepository $contents, private ContentService $content, private HtmlToDoc $html, private ?ActivityLogger $activity = null ) {}

	/**
	 * The reason, trimmed, or `400 eorb_reason_required`.
	 *
	 * @param mixed $reason Reason as sent.
	 * @throws RestError `400 eorb_reason_required`.
	 */
	public static function valid_reason( $reason ): string {
		$text   = is_string( $reason ) ? trim( sanitize_textarea_field( $reason ) ) : '';
		$length = mb_strlen( $text );
		if ( $length < self::REASON_MIN || $length > self::REASON_MAX ) {
			throw new RestError(
				'eorb_reason_required',
				/* translators: 1: shortest length, 2: longest length. */
				sprintf( __( 'Add a reason of %1$d to %2$s characters.', 'editorialorbit' ), self::REASON_MIN, number_format_i18n( self::REASON_MAX ) ),
				400,
				array( 'params' => array( 'reason' => __( 'Say why this post is edited in WordPress instead.', 'editorialorbit' ) ) )
			);
		}

		return $text;
	}

	/**
	 * Move the task's post to WordPress.
	 *
	 * @param Task  $task    Task.
	 * @param mixed $reason  Reason (10–5,000 characters).
	 * @param int   $user_id Who moves it (0 = System, e.g. WP-CLI without `--user`).
	 * @return array{content: Content, detached: array{at: string, by: int, reason: string}}
	 * @throws RestError `400 eorb_reason_required`, `409 eorb_not_managed`.
	 */
	public function detach( Task $task, $reason, int $user_id ): array {
		$reason  = self::valid_reason( $reason );
		$post    = null === $task->post_id ? null : get_post( $task->post_id );
		$content = $this->content->find( $task->id );
		if ( ! $post instanceof WP_Post || null === $content || $content->is_detached() || '1' !== (string) get_post_meta( $post->ID, ContentSync::MANAGED_META, true ) ) {
			throw new RestError( 'eorb_not_managed', __( 'This post isn\'t edited in EditorialOrbit, so there\'s nothing to move.', 'editorialorbit' ), 409 );
		}

		$now = Dates::now_utc();
		$this->contents->update(
			$content->id,
			array(
				'detached_at'     => $now,
				'detached_by'     => $user_id,
				'detach_reason'   => $reason,
				'editing_user_id' => null,
				'editing_at'      => null,
			)
		);

		$detached = array(
			'at'     => (string) Dates::to_iso( $now ),
			'by'     => $user_id,
			'reason' => $reason,
		);
		update_post_meta( $post->ID, ManagedPostGuard::DETACHED_META, wp_slash( (string) wp_json_encode( $detached ) ) );

		$this->activity?->log(
			'content.detached',
			'content',
			$content->id,
			array(
				'task_id' => $task->id,
				'meta'    => array(
					'post_id' => $post->ID,
					'reason'  => $reason,
				),
			)
		);

		/**
		 * Fires after a post was moved to WordPress (EO-WF-031): EditorialOrbit stops updating it.
		 *
		 * @param Task   $task    The task.
		 * @param int    $user_id Who moved it.
		 * @param string $reason  Why.
		 */
		do_action( 'eorb_post_detached', $task, $user_id, $reason );

		return array(
			'content'  => $this->contents->find( $content->id ) ?? $content,
			'detached' => $detached,
		);
	}

	/**
	 * Bring the task's post back to the EditorialOrbit editor.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id Who brings it back.
	 * @return array{content: Content, sync: SyncResult, version: ContentVersion|null, warnings: list<array{node: string, message: string}>}
	 * @throws RestError `409 eorb_not_detached`, `400 eorb_invalid_doc`, `409 eorb_conflict`.
	 */
	public function reattach( Task $task, int $user_id ): array {
		$content = $this->content->find( $task->id );
		$post    = null === $task->post_id ? null : get_post( $task->post_id );
		if ( null === $content || ! $content->is_detached() || ! $post instanceof WP_Post ) {
			throw new RestError( 'eorb_not_detached', __( 'This post is already edited in EditorialOrbit.', 'editorialorbit' ), 409 );
		}

		if ( DocSchema::html_too_large( $post->post_content ) ) {
			DocSchema::fail_too_large();
		}

		$reason    = (string) $content->detach_reason;
		$converted = $this->html->convert( $post->post_content, 'reattach' );
		$title     = trim( $post->post_title );
		$title     = '' === $title ? null : mb_substr( sanitize_text_field( $title ), 0, 200 );

		$result = $this->content->reattach( $task, $converted['doc'], $title, $post->post_excerpt );

		delete_post_meta( $post->ID, ManagedPostGuard::DETACHED_META );

		$warnings = $converted['warnings'];

		$this->activity?->log(
			'content.reattached',
			'content',
			$content->id,
			array(
				'task_id' => $task->id,
				'meta'    => array(
					'post_id'  => $post->ID,
					'version'  => $result['version']?->version,
					'warnings' => count( $warnings ),
				),
			)
		);

		/**
		 * Fires after a post edited in WordPress came back to the EditorialOrbit editor (EO-WF-031).
		 *
		 * @param Task   $task    The task.
		 * @param int    $user_id Who brought it back.
		 * @param string $reason  The reason it was moved to WordPress.
		 */
		do_action( 'eorb_post_reattached', $task, $user_id, $reason );

		return $result + array( 'warnings' => $warnings );
	}
}
