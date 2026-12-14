<?php
/**
 * Editorial comments and @mentions: the rules (EO-WF-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Comments;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Security\Kses;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Json;
use WP_User;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

defined( 'ABSPATH' ) || exit;

/**
 * Rules:
 * - Anyone who can view the object comments on it (`eorb_view_task`, `eorb_view_campaign`).
 * - Body 1–5,000 characters, sanitised with `Kses::comment()`; mentions stored as `@[user:ID]`.
 * - A mention counts (stored, notified) only when the user can view the object.
 * - Replies are one level deep: a reply to a reply attaches to the top-level comment.
 * - The author edits a `comment` within 15 minutes (`edited_at` set). The author, or a holder of
 *   `eorb_delete_comments`, deletes it (soft delete, logged).
 * - Comments live in `eorb_comments`, never `wp_comments`, so they never reach the front end.
 *
 * - A task comment can be anchored to text in the editor (EO-WF-025): `anchor` `{mark_id, quote,
 *   version}`; the range itself is an `eoComment` mark in the doc. Only top-level task comments
 *   are anchored. Anyone who can edit the task resolves or reopens it.
 *
 * Other modules post workflow comments through create() with `kind` (e.g. `request_changes`).
 */
class CommentService {

	public const MAX_LENGTH = 5000;

	/**
	 * Seconds the author may edit a comment.
	 */
	public const EDIT_WINDOW = 900;

	/**
	 * Comment kinds (data-model.md §3.10).
	 *
	 * @var list<string>
	 */
	public const KINDS = array( 'comment', 'request_changes', 'send_back', 'skip', 'override', 'reopen' );

	/**
	 * Tags (`brief` for brief comments, EO-BRF-007).
	 *
	 * @var list<string>
	 */
	public const TAGS = array( '', 'brief' );

	/**
	 * Longest anchored quote kept, in characters (EO-WF-025).
	 */
	public const MAX_QUOTE_LENGTH = 1000;

	/**
	 * Excerpt length in notifications (notifications.md: 300 characters).
	 */
	private const EXCERPT_LENGTH = 300;

	/**
	 * Storage.
	 *
	 * @var CommentRepository
	 */
	private CommentRepository $comments;

	/**
	 * Mention handling.
	 *
	 * @var MentionParser
	 */
	private MentionParser $mentions;

	/**
	 * Tasks (titles).
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Notifications.
	 *
	 * @var Notifier
	 */
	private Notifier $notifier;

	/**
	 * Build the service.
	 *
	 * @param CommentRepository $comments Storage.
	 * @param MentionParser     $mentions Mention handling.
	 * @param TaskRepository    $tasks    Tasks.
	 * @param ActivityLogger    $activity Activity log.
	 * @param Notifier          $notifier Notifications.
	 */
	public function __construct( CommentRepository $comments, MentionParser $mentions, TaskRepository $tasks, ActivityLogger $activity, Notifier $notifier ) {
		$this->comments = $comments;
		$this->mentions = $mentions;
		$this->tasks    = $tasks;
		$this->activity = $activity;
		$this->notifier = $notifier;
	}

	/**
	 * Whether a user can view the object a comment belongs to.
	 *
	 * @param int    $user_id     User.
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 */
	public function can_view( int $user_id, string $object_type, int $object_id ): bool {
		if ( $user_id <= 0 || $object_id <= 0 ) {
			return false;
		}

		switch ( $object_type ) {
			case 'task':
				return user_can( $user_id, MetaCaps::VIEW_TASK, $object_id );
			case 'campaign':
				return user_can( $user_id, MetaCaps::VIEW_CAMPAIGN, $object_id );
			default:
				return false;
		}
	}

	/**
	 * Whether the author's edit window is still open.
	 *
	 * @param Comment $comment Comment.
	 */
	public function edit_window_open( Comment $comment ): bool {
		$created = strtotime( $comment->created_at . ' UTC' );

		return false !== $created && time() - $created <= self::EDIT_WINDOW;
	}

	/**
	 * `eorb_edit_comment`: the author, within 15 minutes, of a visible plain comment.
	 *
	 * @param Comment $comment Comment.
	 * @param int     $user_id User.
	 */
	public function can_edit( Comment $comment, int $user_id ): bool {
		return $this->is_author( $comment, $user_id )
			&& 'comment' === $comment->kind
			&& ! $comment->is_deleted()
			&& $this->edit_window_open( $comment )
			&& $this->can_view( $user_id, $comment->object_type, $comment->object_id );
	}

	/**
	 * `eorb_delete_comment`: the author, or `eorb_delete_comments`.
	 *
	 * @param Comment $comment Comment.
	 * @param int     $user_id User.
	 */
	public function can_delete( Comment $comment, int $user_id ): bool {
		if ( $comment->is_deleted() || ! $this->can_view( $user_id, $comment->object_type, $comment->object_id ) ) {
			return false;
		}

		return $this->is_author( $comment, $user_id ) || user_can( $user_id, 'eorb_delete_comments' );
	}

	/**
	 * `eorb_edit_task` on the task of an anchored, visible comment: may resolve or reopen it.
	 *
	 * @param Comment $comment Comment.
	 * @param int     $user_id User.
	 */
	public function can_resolve( Comment $comment, int $user_id ): bool {
		return $user_id > 0
			&& 'task' === $comment->object_type
			&& $comment->is_anchored()
			&& ! $comment->is_deleted()
			&& user_can( $user_id, MetaCaps::EDIT_TASK, $comment->object_id );
	}

	/**
	 * A comment, or null.
	 *
	 * @param int $id Comment ID.
	 */
	public function find( int $id ): ?Comment {
		return $this->comments->find( $id );
	}

	/**
	 * A page of threads: top-level comments oldest first, each with its replies.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param array  $filters     `tag`, `anchored`, `resolved` (null = any).
	 * @param int    $page        Page, from 1.
	 * @param int    $per_page    Threads per page.
	 * @phpstan-param array{tag?: string|null, anchored?: bool|null, resolved?: bool|null} $filters
	 * @return array{threads: list<array{comment: Comment, replies: list<Comment>}>, total: int}
	 */
	public function threads( string $object_type, int $object_id, array $filters, int $page, int $per_page ): array {
		$per_page = max( 1, $per_page );
		$top      = $this->comments->threads( $object_type, $object_id, $filters, $per_page, ( max( 1, $page ) - 1 ) * $per_page );
		$replies  = $this->comments->replies( array_map( static fn( Comment $c ): int => $c->id, $top ) );

		$by_parent = array();
		foreach ( $replies as $reply ) {
			$by_parent[ (int) $reply->parent_id ][] = $reply;
		}

		$threads = array();
		foreach ( $top as $comment ) {
			$threads[] = array(
				'comment' => $comment,
				'replies' => $by_parent[ $comment->id ] ?? array(),
			);
		}

		return array(
			'threads' => $threads,
			'total'   => $this->comments->count_threads( $object_type, $object_id, $filters ),
		);
	}

	/**
	 * Visible replies of one top-level comment.
	 *
	 * @param Comment $comment Top-level comment.
	 * @return list<Comment>
	 */
	public function replies_of( Comment $comment ): array {
		return $comment->is_reply() ? array() : $this->comments->replies( array( $comment->id ) );
	}

	/**
	 * Post a comment.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param array  $input       `body` (required), `parent_id`, `tag`, `anchor` (`{mark_id, quote, version}`, top-level task comments), and for internal callers `kind`, `origin`.
	 * @param int    $user_id     Author.
	 * @phpstan-param array<string, mixed> $input
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function create( string $object_type, int $object_id, array $input, int $user_id ): Comment {
		if ( ! in_array( $object_type, Comment::OBJECT_TYPES, true ) ) {
			throw self::invalid( 'object_type', __( 'Comments can\'t be added here.', 'editorialorbit' ) );
		}

		$kind = isset( $input['kind'] ) && is_string( $input['kind'] ) ? $input['kind'] : 'comment';
		$tag  = isset( $input['tag'] ) && is_string( $input['tag'] ) ? $input['tag'] : '';
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw self::invalid( 'kind', __( 'Unknown comment kind.', 'editorialorbit' ) );
		}
		if ( ! in_array( $tag, self::TAGS, true ) ) {
			throw self::invalid( 'tag', __( 'Unknown comment tag.', 'editorialorbit' ) );
		}

		$parent = null;
		if ( isset( $input['parent_id'] ) && (int) $input['parent_id'] > 0 ) {
			$parent = $this->comments->find( (int) $input['parent_id'] );
			if ( null === $parent || $parent->is_deleted() || $parent->object_type !== $object_type || $parent->object_id !== $object_id ) {
				throw self::invalid( 'parent_id', __( 'The comment you\'re replying to isn\'t here any more.', 'editorialorbit' ) );
			}
		}

		$anchor = $this->prepare_anchor( $input['anchor'] ?? null, $object_type, null !== $parent, $kind );

		list( $body, $mentioned ) = $this->prepare_body( $input['body'] ?? null, $object_type, $object_id );

		$origin = isset( $input['origin'] ) && is_string( $input['origin'] ) ? substr( $input['origin'], 0, 10 ) : ( 'agent' === ActivityLogger::detect_source() ? 'agent' : 'ui' );

		$top_id = null === $parent ? null : ( $parent->parent_id ?? $parent->id );
		if ( null !== $parent && '' === $tag ) {
			$tag = $parent->tag;
		}

		$id = $this->comments->insert(
			array(
				'object_type'  => $object_type,
				'object_id'    => $object_id,
				'task_id'      => 'task' === $object_type ? $object_id : null,
				'parent_id'    => $top_id,
				'author_id'    => $user_id,
				'body'         => $body,
				'kind'         => $kind,
				'tag'          => $tag,
				'mentions'     => (string) wp_json_encode( $mentioned ),
				'anchor'       => $anchor,
				'origin'       => $origin,
				// An agent's comment keeps the agent's name next to the person (EO-AGT-005, R513).
				'author_label' => 'agent' === $origin ? mb_substr( (string) apply_filters( 'eorb_agent_name', '' ), 0, 100 ) : null,
			)
		);

		$comment = $this->must_find( $id );

		$this->activity->log(
			'comment.created',
			'comment',
			$comment->id,
			$this->scope( $comment ) + array(
				'actor_id' => $user_id,
				'meta'     => array(
					'object_type' => $object_type,
					'object_id'   => $object_id,
					'parent_id'   => $comment->parent_id,
					'kind'        => $kind,
					'mentions'    => $mentioned,
					'anchored'    => null !== $anchor,
				),
			)
		);

		$this->notify( $comment, $mentioned, $parent, $user_id );

		/**
		 * Fires after a comment is saved (EO-WF-007, EO-WF-025, EO-PLAN-028).
		 *
		 * @param Comment $comment            The comment.
		 * @param int[]   $mentioned_user_ids Users mentioned who can view the object.
		 */
		do_action( 'eorb_comment_created', $comment, $mentioned );

		return $comment;
	}

	/**
	 * Edit a comment's body (author, within 15 minutes). Newly mentioned users are notified.
	 *
	 * @param Comment $comment Comment.
	 * @param mixed   $body    New body.
	 * @param int     $user_id Editor.
	 * @throws RestError `403 rest_forbidden`, `403 eorb_edit_window_closed`, `400 rest_invalid_param`.
	 */
	public function update( Comment $comment, $body, int $user_id ): Comment {
		if ( ! $this->is_author( $comment, $user_id ) || 'comment' !== $comment->kind || $comment->is_deleted() ) {
			throw new RestError( 'rest_forbidden', __( 'Only the author can edit this comment.', 'editorialorbit' ), 403 );
		}
		if ( ! $this->edit_window_open( $comment ) ) {
			throw new RestError( 'eorb_edit_window_closed', __( 'Comments can be edited for 15 minutes after posting.', 'editorialorbit' ), 403 );
		}

		list( $clean, $mentioned ) = $this->prepare_body( $body, $comment->object_type, $comment->object_id );

		$this->comments->update(
			$comment->id,
			array(
				'body'      => $clean,
				'mentions'  => (string) wp_json_encode( $mentioned ),
				'edited_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		$updated = $this->must_find( $comment->id );

		$this->activity->log(
			'comment.edited',
			'comment',
			$comment->id,
			$this->scope( $comment ) + array(
				'actor_id' => $user_id,
				'meta'     => array(
					'object_type' => $comment->object_type,
					'object_id'   => $comment->object_id,
				),
			)
		);

		$new_mentions = array_values( array_diff( $mentioned, $comment->mentions ) );
		$this->notify( $updated, $new_mentions, null, $user_id );

		return $updated;
	}

	/**
	 * Delete a comment (removed from view, logged).
	 *
	 * @param Comment $comment Comment.
	 * @param int     $user_id Who deletes it.
	 * @throws RestError `403 rest_forbidden`.
	 */
	public function delete( Comment $comment, int $user_id ): Comment {
		if ( ! $this->can_delete( $comment, $user_id ) ) {
			throw new RestError( 'rest_forbidden', __( 'You can delete only your own comments.', 'editorialorbit' ), 403 );
		}

		$this->comments->update(
			$comment->id,
			array(
				'deleted_at' => gmdate( 'Y-m-d H:i:s' ),
				'deleted_by' => $user_id,
			)
		);

		$deleted = $this->must_find( $comment->id );

		$this->activity->log(
			'comment.deleted',
			'comment',
			$comment->id,
			$this->scope( $comment ) + array(
				'actor_id' => $user_id,
				'meta'     => array(
					'object_type' => $comment->object_type,
					'object_id'   => $comment->object_id,
					'author_id'   => $comment->author_id,
				),
			)
		);

		/**
		 * Fires after a comment is deleted (EO-WF-007).
		 *
		 * @param Comment $comment The comment, with `deleted_at` set.
		 * @param int     $by_user Who deleted it.
		 */
		do_action( 'eorb_comment_deleted', $deleted, $user_id );

		return $deleted;
	}

	/**
	 * Resolve an anchored comment (EO-WF-025): hidden from the text, listed under "Resolved".
	 * Resolving a resolved comment changes nothing.
	 *
	 * @param Comment $comment Comment.
	 * @param int     $user_id Who resolves it.
	 * @throws RestError `409 eorb_not_anchored`, `403 rest_forbidden`.
	 */
	public function resolve( Comment $comment, int $user_id ): Comment {
		return $this->set_resolved( $comment, true, $user_id );
	}

	/**
	 * Reopen a resolved anchored comment (EO-WF-025): highlighted in the text again.
	 *
	 * @param Comment $comment Comment.
	 * @param int     $user_id Who reopens it.
	 * @throws RestError `409 eorb_not_anchored`, `403 rest_forbidden`.
	 */
	public function reopen( Comment $comment, int $user_id ): Comment {
		return $this->set_resolved( $comment, false, $user_id );
	}

	/**
	 * Resolve or reopen, log it and fire `eorb_comment_resolved`.
	 *
	 * @param Comment $comment  Comment.
	 * @param bool    $resolved Resolve (true) or reopen.
	 * @param int     $user_id  Who does it.
	 * @throws RestError `409 eorb_not_anchored`, `403 rest_forbidden`.
	 */
	private function set_resolved( Comment $comment, bool $resolved, int $user_id ): Comment {
		if ( 'task' !== $comment->object_type || ! $comment->is_anchored() || $comment->is_reply() ) {
			throw new RestError( 'eorb_not_anchored', __( 'Only comments on the text can be resolved.', 'editorialorbit' ), 409 );
		}
		if ( ! $this->can_resolve( $comment, $user_id ) ) {
			throw new RestError( 'rest_forbidden', __( 'Only people who can edit this task can resolve its comments.', 'editorialorbit' ), 403 );
		}
		if ( $comment->is_resolved() === $resolved ) {
			return $comment;
		}

		$this->comments->update(
			$comment->id,
			$resolved
				? array(
					'resolved_at' => gmdate( 'Y-m-d H:i:s' ),
					'resolved_by' => $user_id,
				)
				: array(
					'resolved_at' => null,
					'resolved_by' => null,
				)
		);

		$changed = $this->must_find( $comment->id );

		$this->activity->log(
			$resolved ? 'comment.resolved' : 'comment.reopened',
			'comment',
			$comment->id,
			$this->scope( $comment ) + array(
				'actor_id' => $user_id,
				'meta'     => array(
					'object_type' => $comment->object_type,
					'object_id'   => $comment->object_id,
					'mark_id'     => $comment->anchor_data()['mark_id'] ?? '',
				),
			)
		);

		/**
		 * Fires after an anchored comment is resolved or reopened (EO-WF-025).
		 *
		 * @param Comment $comment  The comment after the change.
		 * @param bool    $resolved True when resolved, false when reopened.
		 * @param int     $user_id  Who did it.
		 */
		do_action( 'eorb_comment_resolved', $changed, $resolved, $user_id );

		return $changed;
	}

	/**
	 * Validate a text anchor and return it as stored JSON, or null for none.
	 *
	 * @param mixed  $raw         `{mark_id, quote, version}` or null.
	 * @param string $object_type Object type.
	 * @param bool   $is_reply    Whether the comment replies to another.
	 * @param string $kind        Comment kind.
	 * @throws RestError `400 rest_invalid_param` (`anchor`).
	 */
	private function prepare_anchor( $raw, string $object_type, bool $is_reply, string $kind ): ?string {
		if ( null === $raw || '' === $raw || array() === $raw ) {
			return null;
		}
		if ( is_string( $raw ) ) {
			$raw = Json::decode_or( $raw, null );
		}

		$message = __( 'The comment couldn\'t be anchored to that text.', 'editorialorbit' );
		if ( ! is_array( $raw ) || 'task' !== $object_type || $is_reply || 'comment' !== $kind ) {
			throw self::invalid( 'anchor', $message );
		}

		$mark_id = $raw['mark_id'] ?? null;
		$version = $raw['version'] ?? 0;
		$quote   = isset( $raw['quote'] ) && is_string( $raw['quote'] ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $raw['quote'] ) ) ) : '';
		if ( ! is_string( $mark_id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $mark_id ) || '' === $quote || ! is_numeric( $version ) || (int) $version < 0 ) {
			throw self::invalid( 'anchor', $message );
		}
		if ( mb_strlen( $quote ) > self::MAX_QUOTE_LENGTH ) {
			$quote = rtrim( mb_substr( $quote, 0, self::MAX_QUOTE_LENGTH - 1 ) ) . '…';
		}

		return (string) wp_json_encode(
			array(
				'mark_id' => $mark_id,
				'quote'   => $quote,
				'version' => (int) $version,
			)
		);
	}

	/**
	 * The body as safe HTML: `wp_kses` with the comment allow-list, paragraphs for plain text,
	 * mention markup, then the `eorb_comment_body` filter.
	 *
	 * @param Comment $comment Comment.
	 */
	public function body_html( Comment $comment ): string {
		if ( $comment->is_deleted() ) {
			return '';
		}

		$html = Kses::clean_comment( $comment->body );
		if ( 1 !== preg_match( '/<(p|ul|ol|blockquote)[\s>]/i', $html ) ) {
			$html = wpautop( $html );
		}
		$html = $this->mentions->render( $html, array( self::class, 'display_name' ), 'esc_html' );

		/**
		 * Filters a comment's HTML (after `wp_kses` with the comment allow-list).
		 *
		 * @param string  $html    HTML.
		 * @param Comment $comment The comment.
		 */
		return (string) apply_filters( 'eorb_comment_body', $html, $comment );
	}

	/**
	 * Plain-text excerpt with `@Name` for mentions.
	 *
	 * @param Comment $comment Comment.
	 */
	public function excerpt( Comment $comment ): string {
		$text = $this->mentions->to_text( $comment->body, array( self::class, 'display_name' ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );

		return mb_strlen( $text ) > self::EXCERPT_LENGTH ? rtrim( mb_substr( $text, 0, self::EXCERPT_LENGTH - 1 ) ) . '…' : $text;
	}

	/**
	 * A user's display name, or null.
	 *
	 * @param int $user_id User.
	 */
	public static function display_name( int $user_id ): ?string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		return $user instanceof WP_User ? $user->display_name : null;
	}

	/**
	 * Validate and sanitise a body; resolve its mentions.
	 *
	 * @param mixed  $raw         Input.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return array{0: string, 1: list<int>} Body and allowed mentions.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function prepare_body( $raw, string $object_type, int $object_id ): array {
		if ( ! is_string( $raw ) ) {
			throw self::invalid( 'body', __( 'Write a comment first.', 'editorialorbit' ) );
		}

		$raw = trim( $raw );
		if ( mb_strlen( $raw ) > self::MAX_LENGTH ) {
			/* translators: %s: maximum number of characters. */
			throw self::invalid( 'body', sprintf( __( 'Comments can be up to %s characters.', 'editorialorbit' ), number_format_i18n( self::MAX_LENGTH ) ) );
		}

		$body = Kses::clean_comment( $raw );
		$body = $this->mentions->tokenize_handles( $body, array( self::class, 'user_by_handle' ) );

		$allowed = array();
		foreach ( $this->mentions->extract( $body ) as $id ) {
			if ( null !== self::display_name( $id ) && $this->can_view( $id, $object_type, $object_id ) ) {
				$allowed[] = $id;
			}
		}
		$body = trim(
			$this->mentions->keep_only(
				$body,
				$allowed,
				static function ( int $id ): ?string {
					$name = self::display_name( $id );

					return null === $name ? null : esc_html( $name );
				}
			)
		);

		if ( '' === trim( html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES, 'UTF-8' ) ) ) {
			throw self::invalid( 'body', __( 'Write a comment first.', 'editorialorbit' ) );
		}

		return array( $body, $allowed );
	}

	/**
	 * The user with this login or nicename.
	 *
	 * @param string $handle Handle without `@`.
	 */
	public static function user_by_handle( string $handle ): ?int {
		$user = get_user_by( 'login', $handle );
		if ( ! $user instanceof WP_User ) {
			$user = get_user_by( 'slug', strtolower( $handle ) );
		}

		return $user instanceof WP_User ? $user->ID : null;
	}

	/**
	 * Send `mentioned` and `comment_reply` (notifications.md). Someone mentioned in a reply gets
	 * `mentioned` only.
	 *
	 * @param Comment      $comment   The comment.
	 * @param int[]        $mentioned Users to tell they were mentioned.
	 * @param Comment|null $replied_to The comment replied to.
	 * @param int          $actor_id  Author.
	 */
	private function notify( Comment $comment, array $mentioned, ?Comment $replied_to, int $actor_id ): void {
		$context = $this->notify_context( $comment, $actor_id );

		if ( array() !== $mentioned ) {
			$this->notifier->notify( 'mentioned', $mentioned, $context );
		}

		if ( null !== $replied_to && $replied_to->author_id > 0 && $replied_to->author_id !== $actor_id && ! in_array( $replied_to->author_id, $mentioned, true )
			&& $this->can_view( $replied_to->author_id, $comment->object_type, $comment->object_id ) ) {
			$this->notifier->notify( 'comment_reply', array( $replied_to->author_id ), $context );
		}
	}

	/**
	 * Notifier context for a comment.
	 *
	 * @param Comment $comment  Comment.
	 * @param int     $actor_id Actor.
	 * @return array<string, mixed>
	 */
	private function notify_context( Comment $comment, int $actor_id ): array {
		$context = array(
			'actor_id'    => $actor_id,
			'object_type' => 'comment',
			'object_id'   => $comment->id,
			'source'      => 'import' === $comment->origin ? 'import' : 'ui',
			'vars'        => array(
				'task'    => $this->object_title( $comment ),
				'comment' => $this->excerpt( $comment ),
			),
		);

		if ( 'task' === $comment->object_type ) {
			$context['task_id'] = $comment->object_id;
			$context['link']    = 'admin.php?page=eorb-task&id=' . $comment->object_id . '&rail=comments';
		} else {
			$context['link'] = 'admin.php?page=eorb-campaigns&campaign=' . $comment->object_id . '&rail=comments';
		}

		return $context;
	}

	/**
	 * The title of the commented object, for notification copy.
	 *
	 * @param Comment $comment Comment.
	 */
	private function object_title( Comment $comment ): string {
		if ( 'task' === $comment->object_type ) {
			$task = $this->tasks->get( $comment->object_id );

			return null === $task ? Refs::task( $comment->object_id ) : $task->title;
		}

		return Refs::campaign( $comment->object_id );
	}

	/**
	 * Activity scope (`task_id` or `campaign_id`).
	 *
	 * @param Comment $comment Comment.
	 * @return array{task_id?: int, campaign_id?: int}
	 */
	private function scope( Comment $comment ): array {
		return 'task' === $comment->object_type
			? array( 'task_id' => $comment->object_id )
			: array( 'campaign_id' => $comment->object_id );
	}

	/**
	 * Whether the user wrote the comment.
	 *
	 * @param Comment $comment Comment.
	 * @param int     $user_id User.
	 */
	private function is_author( Comment $comment, int $user_id ): bool {
		return $user_id > 0 && $comment->author_id === $user_id;
	}

	/**
	 * Read back a comment just written.
	 *
	 * @param int $id Comment ID.
	 * @throws RestError `500` when it can't be read.
	 */
	private function must_find( int $id ): Comment {
		$comment = $this->comments->find( $id );
		if ( null === $comment ) {
			throw new RestError( 'eorb_db_error', __( 'The comment couldn\'t be saved. Try again.', 'editorialorbit' ), 500 );
		}

		return $comment;
	}

	/**
	 * `400 rest_invalid_param` for one field.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function invalid( string $field, string $message ): RestError {
		return new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( $field => $message ) ) );
	}
}
