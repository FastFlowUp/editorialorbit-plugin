<?php
/**
 * A task's featured image: read, set, change its text, remove, undo (R66, EO-WF-039).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\FeaturedImage;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Media\ImageVersionService;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Support\Dates;
use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * The image lives on the task (`eorb_contents.featured_image_*`), not on the post, and is
 * written to the linked post by FeaturedImageSync. Changing it never changes the content
 * `version` or `content_hash`, so an open editor isn't put out of date.
 *
 * Until the task sets or removes an image, the linked post's own `_thumbnail_id` counts as the
 * task's image (`imported`, source `import`), so posts from before R66 and images set by other
 * plugins show "Needs alt text" when the attachment has none.
 *
 * Every change: `featured_image.set` (another image), `featured_image.alt_changed` (the same
 * image, new alt text or caption) or `featured_image.removed`; `eorb_featured_image_set` /
 * `eorb_featured_image_removed`; and, on an Approved or Scheduled task, the approval reset
 * (R18, R68b). Seams: M1-T134 (`source: link`) and M1-T135 (`source: edit`, set_featured) call
 * set() with their new attachment; M3 IMG replaces allowed_mime_types().
 *
 * @phpstan-type ImageShape array{attachment_id: int, alt: string, caption: string, source: string, file: string, width: int|null, height: int|null, mime: string, thumb_url: string, full_url: string, needs_alt: bool, imported: bool, uploaded_by: array{id: int, name: string, avatar: string}|null, source_url: string|null, edited_from: array{attachment_id: int, file: string}|null, edit: array{editable: bool, reason: string|null, width: int, height: int}, set_by: array{id: int, name: string, avatar: string}|null, set_at: string|null}
 */
class FeaturedImageService {

	/**
	 * Seconds Remove can be undone (R62c, `--eo-motion-delay-undo`).
	 */
	public const UNDO_SECONDS = 8;

	/**
	 * Extra seconds the server allows for a slow network.
	 */
	private const UNDO_GRACE = 4;

	/**
	 * Transient prefix of the undo store.
	 */
	private const UNDO_PREFIX = 'eorb_fi_undo_';

	/**
	 * Activity actions that change the image.
	 *
	 * @var list<string>
	 */
	public const ACTIONS = array( 'featured_image.set', 'featured_image.alt_changed', 'featured_image.removed' );

	/**
	 * Content rules (the task's content row).
	 *
	 * @var ContentService
	 */
	private ContentService $content;

	/**
	 * Content storage.
	 *
	 * @var ContentRepository
	 */
	private ContentRepository $contents;

	/**
	 * Sync to the linked post.
	 *
	 * @var FeaturedImageSync
	 */
	private FeaturedImageSync $sync;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Activity storage (who set the image).
	 *
	 * @var ActivityRepository|null
	 */
	private ?ActivityRepository $history;

	/**
	 * Approval reset (R18); resolved when first needed.
	 *
	 * @var Closure(): (ApprovalResetWatcher|null)
	 */
	private Closure $watcher;

	/**
	 * Build the service.
	 *
	 * @param ContentService          $content  Content rules.
	 * @param ContentRepository       $contents Content storage.
	 * @param FeaturedImageSync       $sync     Sync to the post.
	 * @param ActivityLogger          $activity Activity log.
	 * @param ActivityRepository|null $history  Activity storage.
	 * @param Closure|null            $watcher  Returns the approval-reset watcher, or null.
	 * @phpstan-param (Closure(): (ApprovalResetWatcher|null))|null $watcher
	 */
	public function __construct( ContentService $content, ContentRepository $contents, FeaturedImageSync $sync, ActivityLogger $activity, ?ActivityRepository $history = null, ?Closure $watcher = null ) {
		$this->content  = $content;
		$this->contents = $contents;
		$this->sync     = $sync;
		$this->activity = $activity;
		$this->history  = $history;
		$this->watcher  = $watcher ?? static fn(): ?ApprovalResetWatcher => null;
	}

	/**
	 * The task's featured image: its own, else the linked post's (imported), else null.
	 *
	 * @param Content      $content Content.
	 * @param WP_Post|null $post    Linked post.
	 */
	public static function effective( Content $content, ?WP_Post $post ): ?FeaturedImage {
		$own = FeaturedImage::from_content( $content );
		if ( null !== $own || null === $post || $content->is_detached() || metadata_exists( 'post', $post->ID, FeaturedImageSync::META ) ) {
			return $own;
		}

		$thumbnail = (int) get_post_thumbnail_id( $post );
		if ( $thumbnail <= 0 || 'attachment' !== get_post_type( $thumbnail ) ) {
			return null;
		}

		return new FeaturedImage(
			$thumbnail,
			(string) get_post_meta( $thumbnail, '_wp_attachment_image_alt', true ),
			(string) wp_get_attachment_caption( $thumbnail ),
			'import',
			true
		);
	}

	/**
	 * The featured image of a task.
	 *
	 * @param Task $task Task.
	 */
	public function current( Task $task ): ?FeaturedImage {
		return self::effective( $this->content->for_task( $task ), self::linked_post( $task ) );
	}

	/**
	 * Set or change the featured image (`PUT /tasks/{id}/featured-image`).
	 *
	 * @param Task                 $task  Task.
	 * @param array<string, mixed> $input `attachment_id`, `alt`, `caption?`, `source?`, `save_to_attachment?`; or `undo_token`.
	 * @return FeaturedImage The image as saved.
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_featured_alt_required`, `400 eorb_featured_alt_too_long`,
	 *                   `400 eorb_featured_image_not_allowed`, `404 eorb_attachment_not_found`, `415 eorb_not_an_image`,
	 *                   `409 eorb_detached`, `410 eorb_undo_expired`.
	 */
	public function set( Task $task, array $input ): FeaturedImage {
		$content = $this->content->for_task( $task );
		if ( $content->is_detached() ) {
			self::fail_detached();
		}

		$token = $input['undo_token'] ?? null;
		if ( is_string( $token ) && '' !== $token ) {
			$image = $this->take_undo( $task, $token );
			$this->valid_attachment( $image->attachment_id, $task );
			return $this->store( $task, $content, $image, false, true );
		}

		$image = $this->valid_input( $task, $input );

		return $this->store( $task, $content, $image, in_array( $input['save_to_attachment'] ?? false, array( true, 1, '1', 'true' ), true ), false );
	}

	/**
	 * Remove the featured image (`DELETE /tasks/{id}/featured-image`): it leaves the task and the
	 * post, never the Library.
	 *
	 * @param Task $task Task.
	 * @return array{previous: FeaturedImage|null, undo_token: string|null, undo_expires_at: int|null}
	 * @throws RestError `409 eorb_detached`.
	 */
	public function remove( Task $task ): array {
		$content = $this->content->for_task( $task );
		if ( $content->is_detached() ) {
			self::fail_detached();
		}

		$post     = self::linked_post( $task );
		$previous = self::effective( $content, $post );
		if ( null === $previous ) {
			return array(
				'previous'        => null,
				'undo_token'      => null,
				'undo_expires_at' => null,
			);
		}

		$this->contents->update(
			$content->id,
			array(
				'featured_image_id'      => null,
				'featured_image_alt'     => '',
				'featured_image_caption' => null,
				'featured_image_source'  => null,
			)
		);
		$saved = $this->contents->find( $content->id ) ?? $content;
		$this->sync->apply( $saved, $task, true );

		$user_id = get_current_user_id();
		$this->activity->log(
			'featured_image.removed',
			'content',
			$content->id,
			array(
				'task_id' => $task->id,
				'before'  => $previous->to_array(),
				'meta'    => array( 'attachment_id' => $previous->attachment_id ),
			)
		);

		/**
		 * Fires after a task's featured image was removed (EO-WF-039).
		 *
		 * @param Task               $task     The task.
		 * @param FeaturedImage|null $image    Null.
		 * @param FeaturedImage|null $previous The removed image.
		 * @param int                $user_id  Who removed it.
		 */
		do_action( 'eorb_featured_image_removed', $task, null, $previous, $user_id );

		$this->reset_approval( $task );

		$expires = time() + self::UNDO_SECONDS;
		$token   = wp_generate_password( 32, false, false );
		set_transient(
			self::UNDO_PREFIX . $token,
			array(
				'task_id' => $task->id,
				'user_id' => $user_id,
				'expires' => $expires,
				'image'   => $previous->to_array(),
			),
			MINUTE_IN_SECONDS
		);

		return array(
			'previous'        => $previous,
			'undo_token'      => $token,
			'undo_expires_at' => $expires,
		);
	}

	/**
	 * Image types a featured image may have: WordPress's allowed upload types that are images
	 * (M3 Image optimisation narrows this to Settings › Images, R60).
	 *
	 * @return list<string>
	 */
	public function allowed_mime_types(): array {
		$types = array();
		foreach ( get_allowed_mime_types() as $mime ) {
			if ( str_starts_with( $mime, 'image/' ) && 'image/svg+xml' !== $mime ) {
				$types[] = $mime;
			}
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * The `FeaturedImage` REST shape (rest-api.md `PUT /tasks/{id}/featured-image`).
	 *
	 * @param FeaturedImage $image   Image.
	 * @param Content|null  $content Its content (for who set it).
	 * @phpstan-return ImageShape
	 */
	public function shape( FeaturedImage $image, ?Content $content = null ): array {
		$id       = $image->attachment_id;
		$meta     = wp_get_attachment_metadata( $id );
		$meta     = is_array( $meta ) ? $meta : array();
		$file     = get_attached_file( $id );
		$set      = null === $content || $image->imported ? null : $this->last_change( $content );
		$edited   = (int) get_post_meta( $id, '_eorb_edited_from', true );
		$source   = get_post_meta( $id, '_eorb_source_url', true );
		$uploader = 'upload' === $image->source ? (int) get_post_field( 'post_author', $id ) : 0;

		return array(
			'attachment_id' => $id,
			'alt'           => $image->alt,
			'caption'       => $image->caption,
			'source'        => $image->source,
			'file'          => is_string( $file ) && '' !== $file ? wp_basename( $file ) : '',
			'width'         => is_numeric( $meta['width'] ?? null ) ? (int) $meta['width'] : null,
			'height'        => is_numeric( $meta['height'] ?? null ) ? (int) $meta['height'] : null,
			'mime'          => (string) get_post_mime_type( $id ),
			'thumb_url'     => (string) wp_get_attachment_image_url( $id, 'medium_large' ),
			'full_url'      => (string) wp_get_attachment_url( $id ),
			'needs_alt'     => $image->needs_alt(),
			'imported'      => $image->imported,
			'uploaded_by'   => self::person( $uploader ),
			'source_url'    => is_string( $source ) && '' !== $source ? $source : null,
			'edited_from'   => $edited > 0 ? array(
				'attachment_id' => $edited,
				'file'          => wp_basename( (string) get_attached_file( $edited ) ),
			) : null,
			'edit'          => ImageVersionService::support( $id ), // M1-T135: Edit image on or off, with the reason.
			'set_by'        => null === $set ? null : self::person( $set['actor_id'] ),
			'set_at'        => null === $set ? null : Dates::to_iso( $set['created_at'] ),
		);
	}

	/**
	 * The task's featured image as its REST shape, or null.
	 *
	 * @param Content $content Content.
	 * @param Task    $task    Its task.
	 * @phpstan-return ImageShape|null
	 */
	public function shape_for( Content $content, Task $task ): ?array {
		$image = self::effective( $content, self::linked_post( $task ) );

		return null === $image ? null : $this->shape( $image, $content );
	}

	/**
	 * The featured image of a task as its REST shape, or null.
	 *
	 * @param Task $task Task.
	 * @phpstan-return ImageShape|null
	 */
	public function shape_for_task( Task $task ): ?array {
		return $this->shape_for( $this->content->for_task( $task ), $task );
	}

	/**
	 * `eorb_content_synced`: the content reached the post, so the image does too.
	 *
	 * @param Content $content Content.
	 * @param Task    $task    Its task.
	 */
	public function content_synced( Content $content, Task $task ): void {
		$this->sync->apply( $content, $task );
	}

	/**
	 * Save an image on the task, write it to the post, log it and apply R18.
	 *
	 * @param Task          $task               Task.
	 * @param Content       $content            Content.
	 * @param FeaturedImage $image              New image.
	 * @param bool          $save_to_attachment Also write alt and caption to the attachment where it has none.
	 * @param bool          $undo               Whether this puts a removed image back.
	 */
	private function store( Task $task, Content $content, FeaturedImage $image, bool $save_to_attachment, bool $undo ): FeaturedImage {
		$post     = self::linked_post( $task );
		$previous = self::effective( $content, $post );

		if ( $save_to_attachment ) {
			$this->save_to_attachment( $image, $post );
		}

		$unchanged = null !== $previous && ! $previous->imported && ! $image->differs_from( $previous ) && $previous->source === $image->source;
		if ( $unchanged ) {
			return $image;
		}

		$this->contents->update(
			$content->id,
			array(
				'featured_image_id'      => $image->attachment_id,
				'featured_image_alt'     => $image->alt,
				'featured_image_caption' => '' === $image->caption ? null : $image->caption,
				'featured_image_source'  => $image->source,
			)
		);
		$saved = $this->contents->find( $content->id ) ?? $content;
		$this->sync->apply( $saved, $task );

		$user_id = get_current_user_id();
		if ( null === $previous || $previous->attachment_id !== $image->attachment_id ) {
			$this->activity->log(
				'featured_image.set',
				'content',
				$content->id,
				array(
					'task_id' => $task->id,
					'before'  => $previous?->to_array(),
					'after'   => $image->to_array(),
					'meta'    => array(
						'source'        => $image->source,
						'attachment_id' => $image->attachment_id,
					) + ( $undo ? array( 'undo' => true ) : array() ),
				)
			);
		} elseif ( $image->differs_from( $previous ) ) {
			$this->activity->log(
				'featured_image.alt_changed',
				'content',
				$content->id,
				array(
					'task_id' => $task->id,
					'before'  => array(
						'alt'     => $previous->alt,
						'caption' => $previous->caption,
					),
					'after'   => array(
						'alt'     => $image->alt,
						'caption' => $image->caption,
					),
					'meta'    => array( 'attachment_id' => $image->attachment_id ),
				)
			);
		}

		/**
		 * Fires after a task's featured image was set, replaced, or its alt text or caption
		 * changed (EO-WF-039).
		 *
		 * @param Task               $task     The task.
		 * @param FeaturedImage      $image    The image as saved.
		 * @param FeaturedImage|null $previous The image before (imported: the post's own).
		 * @param int                $user_id  Who changed it.
		 */
		do_action( 'eorb_featured_image_set', $task, $image, $previous, $user_id );

		if ( $image->differs_from( $previous ) ) {
			$this->reset_approval( $task );
		}

		return $image;
	}

	/**
	 * Validate a PUT body into an image (attachment first, then the text).
	 *
	 * @param Task                 $task  Task.
	 * @param array<string, mixed> $input Body.
	 * @throws RestError See set().
	 */
	private function valid_input( Task $task, array $input ): FeaturedImage {
		$id = $input['attachment_id'] ?? null;
		if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id <= 0 ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s): attachment_id', 'editorialorbit' ), 400, array( 'params' => array( 'attachment_id' => __( 'Choose an image.', 'editorialorbit' ) ) ) );
		}
		$id = (int) $id;

		$source = $input['source'] ?? 'library';
		if ( ! is_string( $source ) || ! in_array( $source, FeaturedImage::SENDABLE_SOURCES, true ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s): source', 'editorialorbit' ), 400, array( 'params' => array( 'source' => __( 'Say where the image came from.', 'editorialorbit' ) ) ) );
		}

		$caption = $input['caption'] ?? '';
		if ( ! is_string( $caption ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s): caption', 'editorialorbit' ), 400, array( 'params' => array( 'caption' => __( 'Send the caption as text.', 'editorialorbit' ) ) ) );
		}
		$caption = self::clean_caption( $caption );
		if ( mb_strlen( $caption ) > FeaturedImage::CAPTION_MAX ) {
			/* translators: %d: maximum length. */
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s): caption', 'editorialorbit' ), 400, array( 'params' => array( 'caption' => sprintf( __( 'Keep the caption under %d characters.', 'editorialorbit' ), FeaturedImage::CAPTION_MAX ) ) ) );
		}

		$this->valid_attachment( $id, $task );

		$alt = $input['alt'] ?? '';
		$alt = is_string( $alt ) ? trim( sanitize_text_field( $alt ) ) : '';
		if ( '' === $alt ) {
			throw new RestError( 'eorb_featured_alt_required', __( 'Alt text is required. Describe what the image shows for people who can\'t see it.', 'editorialorbit' ), 400, array( 'params' => array( 'alt' => __( 'Alt text is required. Describe what the image shows for people who can\'t see it.', 'editorialorbit' ) ) ) );
		}
		if ( mb_strlen( $alt ) > FeaturedImage::ALT_MAX ) {
			/* translators: %d: maximum length. */
			$message = sprintf( __( 'Keep the alt text to %d characters or fewer.', 'editorialorbit' ), FeaturedImage::ALT_MAX );
			throw new RestError( 'eorb_featured_alt_too_long', $message, 400, array( 'params' => array( 'alt' => $message ) ) );
		}

		return new FeaturedImage( $id, $alt, $caption, $source );
	}

	/**
	 * An attachment the user can read, of an allowed image type, that the filter allows.
	 *
	 * @param int  $id   Attachment ID.
	 * @param Task $task Task.
	 * @throws RestError `404 eorb_attachment_not_found`, `415 eorb_not_an_image`, `400 eorb_featured_image_not_allowed`.
	 */
	private function valid_attachment( int $id, Task $task ): void {
		$attachment = get_post( $id );
		if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type || 'trash' === $attachment->post_status || ! current_user_can( 'read_post', $id ) ) {
			throw new RestError( 'eorb_attachment_not_found', __( 'We couldn\'t find that image in the Library.', 'editorialorbit' ), 404 );
		}

		if ( ! wp_attachment_is_image( $attachment ) || ! in_array( (string) $attachment->post_mime_type, $this->allowed_mime_types(), true ) ) {
			throw new RestError( 'eorb_not_an_image', __( 'That file isn\'t an image type you can use here. Use JPEG, PNG or WebP.', 'editorialorbit' ), 415 );
		}

		/**
		 * Filters whether an attachment may be a task's featured image (e.g. refuse images
		 * without a licence).
		 *
		 * @param bool $allowed       Whether it may.
		 * @param int  $attachment_id Attachment.
		 * @param Task $task          The task.
		 */
		if ( true !== apply_filters( 'eorb_featured_image_allowed', true, $id, $task ) ) {
			throw new RestError( 'eorb_featured_image_not_allowed', __( 'This image can\'t be used as a featured image.', 'editorialorbit' ), 400 );
		}
	}

	/**
	 * "Also save to the image in the Library": write alt text and caption to the attachment where
	 * it has none of its own, when the user may edit it.
	 *
	 * @param FeaturedImage $image Image.
	 * @param WP_Post|null  $post  Linked post (its approval is handled by store()).
	 */
	private function save_to_attachment( FeaturedImage $image, ?WP_Post $post ): void {
		$id = $image->attachment_id;
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return;
		}

		$work = static function () use ( $id, $image ): void {
			$own_alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
			if ( ( ! is_string( $own_alt ) || '' === trim( $own_alt ) ) && '' !== $image->alt ) {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $image->alt ) );
			}
			$own_caption = get_post_field( 'post_excerpt', $id );
			if ( '' !== $image->caption && ( ! is_string( $own_caption ) || '' === trim( $own_caption ) ) ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $id,
							'post_excerpt' => $image->caption,
						)
					)
				);
			}
		};

		if ( null === $post ) {
			$work();
			return;
		}

		ApprovalResetWatcher::without_watching( $post->ID, $work );
	}

	/**
	 * The image a Remove can put back, once.
	 *
	 * @param Task   $task  Task.
	 * @param string $token Undo token.
	 * @throws RestError `410 eorb_undo_expired`.
	 */
	private function take_undo( Task $task, string $token ): FeaturedImage {
		$key   = self::UNDO_PREFIX . preg_replace( '/[^A-Za-z0-9]/', '', $token );
		$entry = get_transient( $key );
		$valid = is_array( $entry )
			&& (int) ( $entry['task_id'] ?? 0 ) === $task->id
			&& (int) ( $entry['user_id'] ?? 0 ) === get_current_user_id()
			&& time() <= (int) ( $entry['expires'] ?? 0 ) + self::UNDO_GRACE
			&& is_array( $entry['image'] ?? null );
		if ( ! $valid ) {
			throw new RestError( 'eorb_undo_expired', __( 'It\'s too late to undo this.', 'editorialorbit' ), 410 );
		}
		delete_transient( $key );

		$image  = $entry['image'];
		$source = is_string( $image['source'] ?? null ) && in_array( $image['source'], FeaturedImage::SOURCES, true ) ? $image['source'] : 'library';

		return new FeaturedImage(
			(int) ( $image['attachment_id'] ?? 0 ),
			is_string( $image['alt'] ?? null ) ? $image['alt'] : '',
			is_string( $image['caption'] ?? null ) ? $image['caption'] : '',
			$source
		);
	}

	/**
	 * R18 / R68b: a changed featured image of an Approved or Scheduled task resets the approval.
	 *
	 * @param Task $task Task.
	 */
	private function reset_approval( Task $task ): void {
		try {
			$watcher = ( $this->watcher )();
		} catch ( Throwable $error ) {
			$watcher = null;
		}
		$watcher?->featured_image_changed( $task, ActivityLogger::detect_source() );
	}

	/**
	 * The last change to the image (who and when).
	 *
	 * @param Content $content Content.
	 * @return array{actor_id: int, created_at: string}|null
	 */
	private function last_change( Content $content ): ?array {
		if ( null === $this->history ) {
			return null;
		}

		try {
			$row = $this->history->latest_of( 'content', $content->id, array( 'featured_image.set', 'featured_image.alt_changed' ) );
		} catch ( Throwable $error ) {
			return null;
		}

		return null === $row ? null : array(
			'actor_id'   => $row['actor_id'],
			'created_at' => $row['created_at'],
		);
	}

	/**
	 * A caption: plain text with links only.
	 *
	 * @param string $caption Caption as sent.
	 */
	private static function clean_caption( string $caption ): string {
		return trim(
			wp_kses(
				$caption,
				array(
					'a' => array(
						'href'   => true,
						'rel'    => true,
						'target' => true,
					),
				)
			)
		);
	}

	/**
	 * The task's linked post.
	 *
	 * @param Task $task Task.
	 */
	private static function linked_post( Task $task ): ?WP_Post {
		$post = null === $task->post_id ? null : get_post( $task->post_id );

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * `{id, name, avatar}` of a user, or null.
	 *
	 * @param int $user_id User.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	private static function person( int $user_id ): ?array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return null;
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}

	/**
	 * `409 eorb_detached`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_detached(): never {
		throw new RestError( 'eorb_detached', __( 'This post is edited in WordPress now. Set its featured image there, or edit it in EditorialOrbit again.', 'editorialorbit' ), 409 );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
