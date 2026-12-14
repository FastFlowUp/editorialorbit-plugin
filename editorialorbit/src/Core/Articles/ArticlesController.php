<?php
/**
 * Related posts picks and the meaningful update (rest-api.md §2b; EO-CORE-023, EO-CORE-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use EditorialOrbit\Core\Rest\RequiredArgs;
use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET|PUT /posts/{id}/related`, `GET /related-posts/search`, `POST|DELETE
 * /posts/{id}/updated-date`. Post routes need `edit_post` on that post (a post the person
 * can't edit answers `404 eorb_not_found`, like a missing one); search needs `edit_posts`.
 */
final class ArticlesController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param RelatedPosts     $related  Related posts.
	 * @param UpdatedDate      $updated  Updated date.
	 * @param ArticlesSettings $settings Settings (how many readers see).
	 */
	public function __construct( private RelatedPosts $related, private UpdatedDate $updated, private ArticlesSettings $settings ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/related',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_related' ),
					'permission_callback' => array( $this, 'edit_post_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_related' ),
					'permission_callback' => array( $this, 'edit_post_check' ),
					'args'                => $id_arg + array(
						'picks' => array(
							// Required after the permission check (R730): signed out gets 401, not 400.
							'type'            => 'array',
							RequiredArgs::KEY => true,
							'maxItems'        => RelatedPosts::MAX_PICKS,
							'items'           => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/related-posts/search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search' ),
					'permission_callback' => array( $this, 'search_check' ),
					'args'                => array(
						'search'   => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 200,
						),
						'post_id'  => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 10,
							'minimum' => 1,
							'maximum' => 20,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/updated-date',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'stamp' ),
					'permission_callback' => array( $this, 'edit_post_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear' ),
					'permission_callback' => array( $this, 'edit_post_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * Logged in with `edit_posts` (else 401/403) and `edit_post` on the post (else 404).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function edit_post_check( $request ) {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return $this->forbidden();
		}
		$post = get_post( (int) $request->get_param( 'id' ) );
		if ( ! $post instanceof WP_Post || 'revision' === $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $this->not_found();
		}

		return true;
	}

	/**
	 * Logged in with `edit_posts`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function search_check( $request ) {
		unset( $request );

		return $this->authorize( 'edit_posts' );
	}

	/**
	 * `GET /posts/{id}/related` → `{post_id, picks: [PostRef], shown: [PostRef], max_picks}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function get_related( $request ) {
		return $this->respond( fn(): array => $this->related_shape( (int) $request->get_param( 'id' ) ) );
	}

	/**
	 * `PUT /posts/{id}/related` `{picks: int[]}` (≤ 10, each a public post, not this one).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function put_related( $request ) {
		$post_id = (int) $request->get_param( 'id' );
		$picks   = $request->get_param( 'picks' );
		if ( ! is_array( $picks ) ) {
			return $this->invalid_params( array( 'picks' => __( 'Send the list of picked posts.', 'editorialorbit' ) ) );
		}
		$picks = array_values( array_unique( array_map( 'intval', $picks ) ) );

		foreach ( $picks as $id ) {
			if ( $id === $post_id || ! RelatedPosts::is_public_id( $id ) ) {
				return $this->error(
					'eorb_related_post_invalid',
					__( 'Choose published posts other than this one.', 'editorialorbit' ),
					400,
					array( 'params' => array( 'picks' => __( 'Choose published posts other than this one.', 'editorialorbit' ) ) )
				);
			}
		}

		$this->related->set_picks( $post_id, $picks );

		return $this->respond( fn(): array => $this->related_shape( $post_id ) );
	}

	/**
	 * `GET /related-posts/search` → `[PostRef]`: published, public posts, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function search( $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$current = $post_id > 0 ? get_post( $post_id ) : null;
		$types   = $current instanceof WP_Post ? array( $current->post_type ) : array_values( get_post_types( array( 'public' => true ) ) );
		$types   = array_values( array_diff( $types, array( 'attachment' ) ) );
		$search  = trim( (string) $request->get_param( 'search' ) );

		$args = array(
			'post_type'           => $types,
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => (int) $request->get_param( 'per_page' ),
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			'post__not_in'        => $post_id > 0 ? array( $post_id ) : array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- one ID.
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$query = new WP_Query( $args );
		$out   = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post && RelatedPosts::is_public( $post ) ) {
				$out[] = self::post_ref( $post );
			}
		}

		return rest_ensure_response( $out );
	}

	/**
	 * `POST /posts/{id}/updated-date`: mark a meaningful update now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function stamp( $request ) {
		$post_id = (int) $request->get_param( 'id' );
		if ( null === $this->updated->stamp( $post_id, get_current_user_id() ) ) {
			return $this->error( 'eorb_not_published', __( 'Only a published post can be marked as updated.', 'editorialorbit' ), 409 );
		}

		return rest_ensure_response( $this->updated_shape( $post_id ) );
	}

	/**
	 * `DELETE /posts/{id}/updated-date`: readers see the publish date only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function clear( $request ) {
		$post_id = (int) $request->get_param( 'id' );
		$this->updated->clear( $post_id );

		return rest_ensure_response( $this->updated_shape( $post_id ) );
	}

	/**
	 * `{post_id, picks, shown, max_picks}`.
	 *
	 * @param int $post_id Post.
	 * @return array<string, mixed>
	 */
	private function related_shape( int $post_id ): array {
		$picks = array();
		foreach ( $this->related->picks( $post_id ) as $id ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post ) {
				$picks[] = self::post_ref( $post ) + array( 'public' => RelatedPosts::is_public( $post ) );
			}
		}

		$post  = get_post( $post_id );
		$shown = array();
		if ( $post instanceof WP_Post ) {
			$all = $this->settings->all();
			foreach ( $this->related->rank( $post, $all['related_count'], $all['related_same_campaign'] ) as $id ) {
				$item = get_post( $id );
				if ( $item instanceof WP_Post ) {
					$shown[] = self::post_ref( $item );
				}
			}
		}

		return array(
			'post_id'   => $post_id,
			'picks'     => $picks,
			'shown'     => $shown,
			'max_picks' => RelatedPosts::MAX_PICKS,
		);
	}

	/**
	 * `{post_id, updated_at, shown_at, published_at}`.
	 *
	 * @param int $post_id Post.
	 * @return array<string, mixed>
	 */
	private function updated_shape( int $post_id ): array {
		$post = get_post( $post_id );

		return array(
			'post_id'      => $post_id,
			'updated_at'   => UpdatedDate::iso( $this->updated->stamped( $post_id ) ),
			'shown_at'     => $post instanceof WP_Post ? UpdatedDate::iso( $this->updated->shown( $post ) ) : null,
			'published_at' => $post instanceof WP_Post && 'publish' === $post->post_status ? gmdate( 'c', RelatedPosts::published_at( $post ) ) : null,
		);
	}

	/**
	 * `{id, title, url, date, post_type}`.
	 *
	 * @param WP_Post $post Post.
	 * @return array<string, mixed>
	 */
	public static function post_ref( WP_Post $post ): array {
		$title = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );

		return array(
			'id'        => $post->ID,
			'title'     => '' === trim( $title ) ? __( '(no title)', 'editorialorbit' ) : $title,
			'url'       => (string) get_permalink( $post ),
			'date'      => gmdate( 'c', RelatedPosts::published_at( $post ) ),
			'post_type' => $post->post_type,
		);
	}
}
