<?php
/**
 * Attach uploads and Media Library items to tasks and campaigns, list and remove them
 * (EO-PLAN-035, EO-PLAN-028).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Attachments;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Dates;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Uploads go through `wp_handle_upload` (site size limit and allowed types) and become Media
 * Library attachments. Removing never deletes the media. The expiry date shows with Library
 * Pro (EO-LIB-010). Changes are logged as `task.attachment_added` / `task.attachment_removed`,
 * or `campaign.attachment_added` / `campaign.attachment_removed` (M1-T105).
 */
class AttachmentService {

	/**
	 * Storage.
	 *
	 * @var AttachmentRepository
	 */
	private AttachmentRepository $attachments;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param AttachmentRepository $attachments Storage.
	 * @param ActivityLogger       $activity    Activity log.
	 */
	public function __construct( AttachmentRepository $attachments, ActivityLogger $activity ) {
		$this->attachments = $attachments;
		$this->activity    = $activity;
	}

	/**
	 * The object's attachments whose media still exists.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @return list<array<string, mixed>>
	 */
	public function list( string $object_type, int $object_id ): array {
		$items = array();
		foreach ( $this->attachments->for_object( $object_type, $object_id ) as $row ) {
			$item = $this->prepare( $row );
			if ( null !== $item ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Link existing Media Library items (`kind = library`).
	 *
	 * @param string          $object_type    `task` or `campaign`.
	 * @param int             $object_id      Object ID.
	 * @param array<int, int> $attachment_ids Media Library attachment IDs.
	 * @return list<array<string, mixed>>
	 * @throws RestError 400 when an ID isn't a Media Library item the user can read.
	 */
	public function attach_existing( string $object_type, int $object_id, array $attachment_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $attachment_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			self::fail_invalid( 'attachment_ids', __( 'Choose at least one file.', 'editorialorbit' ) );
		}
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || ! current_user_can( 'read_post', $id ) ) {
				self::fail_invalid( 'attachment_ids', __( 'One of the files isn\'t in the Media Library.', 'editorialorbit' ) );
			}
		}

		$items = array();
		foreach ( $ids as $id ) {
			$items[] = $this->link( $object_type, $object_id, $id, AttachmentRepository::KIND_LIBRARY );
		}

		return array_values( array_filter( $items ) );
	}

	/**
	 * Upload a file into the Media Library and attach it (`kind = upload`).
	 *
	 * @param string               $object_type `task` or `campaign`.
	 * @param int                  $object_id   Object ID.
	 * @param array<string, mixed> $file        One entry of `$_FILES` (name, type, tmp_name, error, size).
	 * @return list<array<string, mixed>>
	 * @throws RestError 413 `eorb_file_too_large`, 415 `eorb_file_type`, 400 for other upload errors.
	 */
	public function upload( string $object_type, int $object_id, array $file ): array {
		$name  = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';
		$tmp   = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_OK;
		$size  = isset( $file['size'] ) ? (int) $file['size'] : ( '' !== $tmp && is_file( $tmp ) ? (int) filesize( $tmp ) : 0 );

		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error || $size > wp_max_upload_size() ) {
			self::fail_too_large();
		}
		if ( UPLOAD_ERR_OK !== $error || '' === $name || '' === $tmp ) {
			self::fail_invalid( 'file', __( 'The file didn\'t arrive. Try again.', 'editorialorbit' ) );
		}

		$check = wp_check_filetype_and_ext( $tmp, $name );
		if ( false === $check['ext'] || false === $check['type'] ) {
			self::fail_type();
		}

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$overrides = array( 'test_form' => false );
		if ( defined( 'DIR_TESTDATA' ) && DIR_TESTDATA ) {
			$overrides['action'] = 'wp_handle_mock_upload'; // As core's media route does under the test suite.
		}

		$uploaded = wp_handle_upload( $file, $overrides );
		if ( isset( $uploaded['error'] ) || ! isset( $uploaded['file'], $uploaded['type'], $uploaded['url'] ) ) {
			self::fail_invalid( 'file', isset( $uploaded['error'] ) && is_string( $uploaded['error'] ) ? $uploaded['error'] : __( 'The file couldn\'t be saved.', 'editorialorbit' ) );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $uploaded['type'],
				'post_title'     => sanitize_text_field( (string) pathinfo( $name, PATHINFO_FILENAME ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'guid'           => $uploaded['url'],
			),
			$uploaded['file'],
			0,
			true
		);
		if ( is_wp_error( $attachment_id ) ) {
			self::fail_invalid( 'file', __( 'The file couldn\'t be saved.', 'editorialorbit' ) );
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $uploaded['file'] ) );

		$item = $this->link( $object_type, $object_id, $attachment_id, AttachmentRepository::KIND_UPLOAD );

		return null === $item ? array() : array( $item );
	}

	/**
	 * Remove an attachment row from the object; the media stays in the Media Library.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param int    $row_id      Row ID.
	 * @return bool False when the row doesn't belong to the object.
	 */
	public function remove( string $object_type, int $object_id, int $row_id ): bool {
		$row = $this->attachments->find( $object_type, $object_id, $row_id );
		if ( null === $row || ! $this->attachments->delete( $row_id ) ) {
			return false;
		}

		$this->activity->log(
			$object_type . '.attachment_removed',
			$object_type,
			$object_id,
			array(
				'before' => array(
					'attachment_id' => $row['attachment_id'],
					'title'         => get_the_title( $row['attachment_id'] ),
				),
			)
		);

		return true;
	}

	/**
	 * Add one row, log it when new, and return its shape.
	 *
	 * @param string $object_type   `task` or `campaign`.
	 * @param int    $object_id     Object ID.
	 * @param int    $attachment_id Media Library item.
	 * @param string $kind          `upload` or `library`.
	 * @return array<string, mixed>|null
	 */
	private function link( string $object_type, int $object_id, int $attachment_id, string $kind ): ?array {
		$added = $this->attachments->add( $object_type, $object_id, $attachment_id, $kind, get_current_user_id() );
		if ( $added['created'] ) {
			$this->activity->log(
				$object_type . '.attachment_added',
				$object_type,
				$object_id,
				array(
					'after' => array(
						'attachment_id' => $attachment_id,
						'kind'          => $kind,
						'title'         => get_the_title( $attachment_id ),
					),
				)
			);
		}

		$row = $this->attachments->find( $object_type, $object_id, $added['id'] );

		return null === $row ? null : $this->prepare( $row );
	}

	/**
	 * The Attachment shape: `{id, attachment_id, kind, title, mime, size, thumb, url, added_by,
	 * created_at, expires_on?, expired?}`; null when the media is gone.
	 *
	 * @param array{id: int, attachment_id: int, kind: string, added_by: int, created_at: string, expires_on: string|null} $row Row.
	 * @return array<string, mixed>|null
	 */
	private function prepare( array $row ): ?array {
		$post = get_post( $row['attachment_id'] );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return null;
		}

		$id = $post->ID;
		/**
		 * Attachment metadata; `filesize` is missing on older uploads.
		 *
		 * @var array<string, mixed>|false $meta
		 */
		$meta = wp_get_attachment_metadata( $id );
		$size = is_array( $meta ) && isset( $meta['filesize'] ) && is_numeric( $meta['filesize'] ) ? (int) $meta['filesize'] : 0;
		if ( 0 === $size ) {
			$path = get_attached_file( $id );
			$size = is_string( $path ) && is_file( $path ) ? (int) filesize( $path ) : 0;
		}

		$thumb = wp_attachment_is_image( $id ) ? wp_get_attachment_image_url( $id, 'thumbnail' ) : wp_mime_type_icon( $id );
		$user  = $row['added_by'] > 0 ? get_userdata( $row['added_by'] ) : false;

		$item = array(
			'id'            => $row['id'],
			'attachment_id' => $id,
			'kind'          => $row['kind'],
			'title'         => get_the_title( $post ),
			'mime'          => (string) $post->post_mime_type,
			'size'          => $size,
			'thumb'         => is_string( $thumb ) ? $thumb : '',
			'url'           => (string) wp_get_attachment_url( $id ),
			'added_by'      => $user instanceof WP_User ? array(
				'id'     => $user->ID,
				'name'   => $user->display_name,
				'avatar' => (string) get_avatar_url( $user->ID ),
			) : null,
			'created_at'    => Dates::to_iso( $row['created_at'] ),
		);

		// Rights expiry comes from the Library (EO-LIB-010); with Library off it is left out.
		$rights = 'EditorialOrbit\\Modules\\Library\\Rights\\RightsService';
		if ( Plugin::instance()->container()->has( $rights ) ) {
			$badge              = $rights::badge( $row['expires_on'] );
			$item['expires_on'] = $row['expires_on'];
			$item['expired']    = 'expired' === $badge['state'];
			$item['expiry']     = $badge;
		}

		return $item;
	}

	/**
	 * Throw `413 eorb_file_too_large`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_too_large(): never {
		throw new RestError(
			'eorb_file_too_large',
			/* translators: %s: maximum upload size, e.g. "2 MB". */
			sprintf( __( 'That file is too big. The most this site takes is %s.', 'editorialorbit' ), size_format( wp_max_upload_size() ) ),
			413
		);
	}

	/**
	 * Throw `415 eorb_file_type`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_type(): never {
		throw new RestError( 'eorb_file_type', __( 'This site doesn\'t accept that type of file.', 'editorialorbit' ), 415 );
	}

	/**
	 * Throw `400 rest_invalid_param` for one field.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 * @throws RestError Always.
	 */
	private static function fail_invalid( string $field, string $message ): never {
		throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( $field => $message ) ) );
	}
}
