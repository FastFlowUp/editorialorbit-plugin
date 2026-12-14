<?php
/**
 * `eorb_without_task` on core's post collections: posts "Link existing post" can offer.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

defined( 'ABSPATH' ) || exit;

/**
 * A post has at most one task (`eorb_tasks.post_id` unique; the reverse link is post meta
 * `_eorb_task_id`, PostLinker). The Write tab's "Link existing post" dialog searches
 * `wp/v2/<rest_base>?eorb_without_task=1`, so posts that already belong to a task are left out
 * instead of being refused after they're picked (EO-PLAN-008, R951). Linking still checks the
 * table (`409 eorb_post_already_linked`).
 */
final class LinkablePosts {

	/**
	 * The collection parameter.
	 */
	public const PARAM = 'eorb_without_task';

	/**
	 * `rest_api_init`: add the parameter to every post type in the REST API.
	 */
	public static function register(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'names' ) as $post_type ) {
			if ( 'attachment' === $post_type ) {
				continue;
			}
			add_filter( 'rest_' . $post_type . '_collection_params', array( self::class, 'params' ) );
			add_filter( 'rest_' . $post_type . '_query', array( self::class, 'query_args' ), 10, 2 );
		}
	}

	/**
	 * `rest_{post_type}_collection_params`.
	 *
	 * @param mixed $params Parameters.
	 * @return mixed
	 */
	public static function params( $params ) {
		if ( is_array( $params ) ) {
			$params[ self::PARAM ] = array(
				'description' => __( 'Only posts that don\'t belong to a task yet.', 'editorialorbit' ),
				'type'        => 'boolean',
				'default'     => false,
			);
		}

		return $params;
	}

	/**
	 * `rest_{post_type}_query`: leave out posts linked to a task.
	 *
	 * @param mixed $args    WP_Query arguments.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public static function query_args( $args, $request = null ) {
		if ( ! is_array( $args ) || ! $request instanceof \WP_REST_Request || ! in_array( $request->get_param( self::PARAM ), array( true, 1, '1', 'true' ), true ) ) {
			return $args;
		}

		$clause = array(
			'key'     => PostLinker::META_TASK_ID,
			'compare' => 'NOT EXISTS',
		);
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one search of at most 20 posts, typed by a person.
		$args['meta_query'] = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) && array() !== $args['meta_query']
			? array(
				'relation' => 'AND',
				$args['meta_query'],
				$clause,
			)
			: array( $clause );

		return $args;
	}
}
