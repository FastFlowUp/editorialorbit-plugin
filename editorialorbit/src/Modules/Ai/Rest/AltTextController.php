<?php
/**
 * Alt text routes (rest-api.md §8, EO-AI-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Ai\Features\AltText;
use EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /ai/alt-text` (one image, nothing saved), `POST /ai/alt-text/bulk` (1–50 images, 5 per
 * job), `GET /ai/alt-text/pending` (the review list) and `POST /ai/alt-text/pending/{id}`
 * (accept, edited or not; reject; retry). Accepting writes the alt text, logs `ai.decision`
 * and records provenance for the task the image is in.
 */
final class AltTextController extends AiRestController {

	/**
	 * Build it.
	 *
	 * @param AltText             $alt_text Feature.
	 * @param JobScheduler|null   $jobs     Jobs.
	 * @param TaskRepository|null $tasks    Tasks.
	 * @param ActivityLogger|null $activity Activity log.
	 */
	public function __construct( private AltText $alt_text, private ?JobScheduler $jobs = null, private ?TaskRepository $tasks = null, private ?ActivityLogger $activity = null ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/ai/alt-text',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'suggest' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->can_use( (int) $request->get_param( 'attachment_id' ) ),
				'args'                => array(
					'attachment_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'post_title'    => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 300,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/alt-text/bulk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk' ),
				'permission_callback' => fn() => $this->can_use(),
				'args'                => array(
					'attachment_ids' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/alt-text/pending',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'pending' ),
				'permission_callback' => fn() => $this->can_use(),
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/alt-text/pending/(?P<attachment_id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'decide' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->can_use( (int) $request->get_param( 'attachment_id' ) ),
				'args'                => array(
					'decision' => array(
						'type'     => 'string',
						'enum'     => array( 'accept', 'reject', 'retry' ),
						'required' => true,
					),
					'alt_text' => array(
						'type'      => 'string',
						'maxLength' => 300,
					),
				),
			)
		);
	}

	/**
	 * `{alt_text, available}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function suggest( $request ) {
		return $this->run_ai(
			fn(): array => array( 'alt_text' => $this->alt_text->suggest( (int) $request->get_param( 'attachment_id' ), (string) $request->get_param( 'post_title' ) ) )
		);
	}

	/**
	 * `202 {queued}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk( $request ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $request->get_param( 'attachment_ids' ) ) ) ) );
		if ( array() === $ids || count( $ids ) > 50 ) {
			return $this->invalid_params( array( 'attachment_ids' => __( 'Select 1 to 50 images.', 'editorialorbit' ) ) );
		}
		if ( ! $this->alt_text->available() ) {
			return $this->error( 'eorb_model_no_images', __( 'Your selected model can\'t read images.', 'editorialorbit' ), 400 );
		}
		$ids = array_values( array_filter( $ids, static fn( int $id ): bool => current_user_can( 'edit_post', $id ) && wp_attachment_is_image( $id ) ) );
		if ( null === $this->jobs ) {
			return $this->error( 'eorb_jobs_unavailable', __( 'Background jobs aren\'t running on this site.', 'editorialorbit' ), 503 );
		}
		AltTextBatchJob::start( get_current_user_id(), count( $ids ) );
		foreach ( array_chunk( $ids, AltTextBatchJob::BATCH ) as $chunk ) {
			$this->jobs->schedule_single(
				time(),
				AltTextBatchJob::HOOK,
				array(
					'ids'     => $chunk,
					'user_id' => get_current_user_id(),
				),
				'ai',
				false
			);
		}
		$response = rest_ensure_response( array( 'queued' => count( $ids ) ) );
		$response->set_status( 202 );

		return $response;
	}

	/**
	 * `[{attachment_id, thumb, current_alt, suggestion, status, error, created_at}]`, with the
	 * person's bulk job in `X-EO-Job-Done` and `X-EO-Job-Total`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response
	 */
	public function pending( $request ) {
		$per_page = (int) $request->get_param( 'per_page' );
		$query    = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => AltText::PENDING_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the review list: postmeta's meta_key index, one page of per_page (max 100) IDs.
				'posts_per_page' => $per_page,
				'paged'          => (int) $request->get_param( 'page' ),
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);
		$rows     = array();
		foreach ( $query->posts as $id ) {
			$id   = (int) ( is_object( $id ) ? $id->ID : $id );
			$meta = get_post_meta( $id, AltText::PENDING_META, true );
			if ( ! is_array( $meta ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$rows[] = array(
				'attachment_id' => $id,
				'title'         => get_the_title( $id ),
				'thumb'         => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
				'current_alt'   => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'suggestion'    => (string) ( $meta['suggestion'] ?? '' ),
				'status'        => (string) ( $meta['status'] ?? 'pending' ),
				'error'         => (string) ( $meta['error'] ?? '' ),
				'created_at'    => (string) ( $meta['created_at'] ?? '' ),
			);
		}

		$response = $this->with_pagination( rest_ensure_response( $rows ), (int) $query->found_posts, $per_page );
		// This person's latest bulk request, for "Writing descriptions: 18 of 30" (SCR-AI-02).
		$job = AltTextBatchJob::progress( get_current_user_id() );
		$response->header( 'X-EO-Job-Done', (string) $job['done'] );
		$response->header( 'X-EO-Job-Total', (string) $job['total'] );

		return $response;
	}

	/**
	 * Accept (with an edit), reject or retry one suggestion.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function decide( $request ) {
		$id       = (int) $request->get_param( 'attachment_id' );
		$decision = (string) $request->get_param( 'decision' );
		$meta     = get_post_meta( $id, AltText::PENDING_META, true );
		if ( ! is_array( $meta ) ) {
			return $this->not_found();
		}

		if ( 'retry' === $decision ) {
			return $this->run_ai(
				function () use ( $id ): array {
					$parent = (int) wp_get_post_parent_id( $id );
					$text   = $this->alt_text->suggest( $id, $parent > 0 ? get_the_title( $parent ) : '' );
					AltTextBatchJob::pending( $id, 'pending', $text, get_current_user_id() );

					return array(
						'attachment_id' => $id,
						'suggestion'    => $text,
						'status'        => 'pending',
					);
				}
			);
		}

		$alt = '';
		if ( 'accept' === $decision ) {
			$edited = $request->get_param( 'alt_text' );
			$alt    = sanitize_text_field( is_string( $edited ) ? $edited : (string) ( $meta['suggestion'] ?? '' ) );
			if ( '' === $alt ) {
				return $this->invalid_params( array( 'alt_text' => __( 'Enter alt text.', 'editorialorbit' ) ) );
			}
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		delete_post_meta( $id, AltText::PENDING_META );

		$parent = (int) wp_get_post_parent_id( $id );
		$task   = $parent > 0 && null !== $this->tasks ? $this->tasks->find_by_post( $parent ) : null;
		$this->activity?->log(
			'ai.decision',
			null !== $task ? 'task' : 'attachment',
			null !== $task ? $task->id : $id,
			array(
				'actor_id' => get_current_user_id(),
				'meta'     => array(
					'feature'       => 'alt_text',
					'decision'      => 'accept' === $decision ? 'accepted' : 'rejected',
					'attachment_id' => $id,
				),
			)
		);
		/** This action is documented in src/Modules/Ai/Rest/AiController.php */
		do_action(
			'eorb_ai_decision',
			'alt_text',
			'accept' === $decision ? 'accepted' : 'rejected',
			get_current_user_id(),
			array(
				'task_id'       => null !== $task ? $task->id : 0,
				'post_id'       => $parent,
				'part'          => 'alt_text',
				'chars'         => mb_strlen( $alt ),
				'attachment_id' => $id,
			) + $this->alt_text->source()
		);

		return rest_ensure_response(
			array(
				'attachment_id' => $id,
				'alt_text'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			)
		);
	}
}
