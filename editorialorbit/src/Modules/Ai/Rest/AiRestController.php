<?php
/**
 * Base for the AI routes: errors as REST answers, with `Retry-After` on `429`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Every AI route is server-side only and goes through `editorialorbit/v1` (EO-AI-009).
 */
abstract class AiRestController extends RestController {

	/**
	 * Run a callback; a RestError becomes its answer, and a rate-limit answer carries
	 * `Retry-After` (security.md §4).
	 *
	 * @param callable $callback Returns the data or a response.
	 * @phpstan-param callable(): mixed $callback
	 * @return WP_REST_Response|WP_Error
	 */
	protected function run_ai( callable $callback ) {
		try {
			$result = $callback();
		} catch ( RestError $error ) {
			$wp_error = $error->to_wp_error();
			$data     = (array) $wp_error->get_error_data();
			if ( 429 === $error->status() && isset( $data['retry_after'] ) ) {
				$response = rest_convert_error_to_response( $wp_error );
				$response->header( 'Retry-After', (string) (int) $data['retry_after'] );

				return $response;
			}

			return $wp_error;
		}

		return $result instanceof WP_Error ? $result : rest_ensure_response( $result );
	}

	/**
	 * Feature permission: signed in, `eorb_use_ai`, and `edit_post` on the post when one is
	 * given; `eorb_edit_task` on the task when one is given.
	 *
	 * @param int $post_id Post (0 for none).
	 * @param int $task_id Task (0 for none).
	 * @return true|WP_Error
	 */
	protected function can_use( int $post_id = 0, int $task_id = 0 ) {
		$allowed = $this->authorize( 'eorb_use_ai' );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( $post_id > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
			return $this->not_found();
		}
		if ( $task_id > 0 && ! current_user_can( 'eorb_edit_task', $task_id ) ) {
			return $this->not_found();
		}

		return true;
	}
}
