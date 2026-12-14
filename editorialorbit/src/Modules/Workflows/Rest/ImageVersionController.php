<?php
/**
 * `POST /images/{id}/edit`: save an edited image as a new version (R66, EO-WF-045).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Media\ImageVersionService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Needs `upload_files` and `read_post` on the attachment (else `404`). With `set_featured` and a
 * `task_id` it also needs the task's view (`404`) and edit rights, like the featured image PUT
 * (`eorb_edit_task` and `edit_post` on the linked post, else `403`); the task's featured image
 * then moves to the new version with the same alt text and caption (`source: edit`). The body is
 * read in the callback, after the permission check. ImageVersionService is core; this route
 * lives with the featured image because of `set_featured`.
 */
final class ImageVersionController extends RestController {

	/**
	 * Image versions.
	 *
	 * @var ImageVersionService
	 */
	private ImageVersionService $versions;

	/**
	 * Featured image rules.
	 *
	 * @var FeaturedImageService
	 */
	private FeaturedImageService $featured;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param ImageVersionService  $versions Image versions.
	 * @param FeaturedImageService $featured Featured image rules.
	 * @param TaskRepository       $tasks    Tasks.
	 */
	public function __construct( ImageVersionService $versions, FeaturedImageService $featured, TaskRepository $tasks ) {
		parent::__construct();
		$this->versions = $versions;
		$this->featured = $featured;
		$this->tasks    = $tasks;
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/images/(?P<id>\d+)/edit',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);

		// Edit image on a Library image picked in Choose featured image (M1-T136): whether this
		// server can edit it and the original's size the crop is measured in, like
		// `FeaturedImage.edit`. Only built when asked for with `_fields`.
		register_rest_field(
			'attachment',
			'eorb_edit',
			array(
				'get_callback' => array( self::class, 'edit_field' ),
				'schema'       => array(
					'description' => 'Whether Edit image can change this image, why not, and the size of the original.',
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			)
		);
	}

	/**
	 * `eorb_edit` on `wp/v2/media`: `{editable, reason, width, height}` for people who may make
	 * a new version (`upload_files` + `read_post`), else null.
	 *
	 * @param array<string, mixed> $item Prepared attachment.
	 * @return array{editable: bool, reason: string|null, width: int, height: int}|null
	 */
	public static function edit_field( array $item ): ?array {
		$id = isset( $item['id'] ) && is_numeric( $item['id'] ) ? (int) $item['id'] : 0;
		if ( $id <= 0 || ! current_user_can( 'upload_files' ) || ! current_user_can( 'read_post', $id ) ) {
			return null;
		}

		return ImageVersionService::support( $id );
	}

	/**
	 * `upload_files` + `read_post` on the image; with `set_featured` and `task_id`, view and edit
	 * the task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		$allowed = $this->authorize( 'upload_files' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$id         = (int) $request['id'];
		$attachment = get_post( $id );
		if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type || ! current_user_can( 'read_post', $id ) ) {
			return $this->not_found();
		}

		$task_id = $request->get_param( 'task_id' );
		if ( ! self::truthy( $request->get_param( 'set_featured' ) ) || null === $task_id || '' === $task_id ) {
			return true;
		}

		$task_id = is_numeric( $task_id ) ? (int) $task_id : 0;
		$allowed = $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, $task_id );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( $task_id );
		if ( null === $task ) {
			return $this->not_found();
		}

		return ContentService::can_edit( $task, get_current_user_id() ) ? true : $this->forbidden();
	}

	/**
	 * `POST /images/{id}/edit` → `201 {attachment_id, edited_from, url, width, height, mime, file,
	 * featured_image?}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$id    = (int) $request['id'];
		$input = array();
		foreach ( array( 'crop', 'rotate', 'flip', 'resize', 'preset' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		$set_featured = self::truthy( $request->get_param( 'set_featured' ) );
		$task         = null;
		if ( $set_featured ) {
			$task_id = $request->get_param( 'task_id' );
			$task_id = is_numeric( $task_id ) ? (int) $task_id : 0;
			if ( $task_id <= 0 ) {
				return $this->invalid_params( array( 'task_id' => __( 'Say which task gets the new version.', 'editorialorbit' ) ) );
			}
			$this->tasks->forget( $task_id );
			$task = $this->tasks->get( $task_id );
			if ( null === $task ) {
				return $this->not_found();
			}
		}

		$response = $this->respond(
			function () use ( $id, $input, $task ): array {
				$text = null === $task ? null : $this->featured_text( $task, $id );

				$created = $this->versions->create( $id, $input, null === $task ? array() : array( 'task_id' => $task->id ) );
				if ( null === $task || null === $text ) {
					return $created;
				}

				$this->featured->set(
					$task,
					array(
						'attachment_id' => $created['attachment_id'],
						'alt'           => $text['alt'],
						'caption'       => $text['caption'],
						'source'        => 'edit',
					)
				);

				return $created + array( 'featured_image' => $this->featured->shape_for_task( $task ) );
			}
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * The alt text and caption the new version takes as the featured image: the task's own when
	 * the edited image is its featured image, else the image's. Refused before any file is made
	 * when there is no alt text.
	 *
	 * @param Task $task          Task.
	 * @param int  $attachment_id Edited image.
	 * @return array{alt: string, caption: string}
	 * @throws RestError `400 eorb_featured_alt_required`.
	 */
	private function featured_text( Task $task, int $attachment_id ): array {
		$current = $this->featured->current( $task );
		if ( null !== $current && $current->attachment_id === $attachment_id && '' !== $current->alt ) {
			return array(
				'alt'     => $current->alt,
				'caption' => $current->caption,
			);
		}

		$alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		if ( '' === $alt ) {
			$message = __( 'Alt text is required. Describe what the image shows for people who can\'t see it.', 'editorialorbit' );
			throw new RestError( 'eorb_featured_alt_required', $message, 400, array( 'params' => array( 'alt' => $message ) ) );
		}

		$caption = get_post_field( 'post_excerpt', $attachment_id, 'raw' );

		return array(
			'alt'     => $alt,
			'caption' => is_string( $caption ) ? $caption : '',
		);
	}

	/**
	 * A JSON or form boolean.
	 *
	 * @param mixed $value Value.
	 */
	private static function truthy( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}
}
