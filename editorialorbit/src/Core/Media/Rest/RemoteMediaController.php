<?php
/**
 * `POST /media/from-url/preview` and `POST /media/from-url/import` (R66, EO-WF-044).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Media\RemoteMediaFetcher;
use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Both routes need WordPress's `upload_files`; a preview made for a task (`task_id`) also needs
 * `eorb_view_task` (else `404`) and `eorb_edit_task` (else `403`). The body is read in the
 * callbacks, after the permission check, so a signed-out call always answers `401`.
 */
final class RemoteMediaController extends RestController {

	/**
	 * The fetcher.
	 *
	 * @var RemoteMediaFetcher
	 */
	private RemoteMediaFetcher $fetcher;

	/**
	 * Build the controller.
	 *
	 * @param RemoteMediaFetcher $fetcher The fetcher.
	 */
	public function __construct( RemoteMediaFetcher $fetcher ) {
		parent::__construct();
		$this->fetcher = $fetcher;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/media/from-url/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'preview_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/from-url/import',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => array( $this, 'import_permissions_check' ),
				),
			)
		);
	}

	/**
	 * `upload_files`, and with `task_id` view then edit that task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function preview_permissions_check( $request ) {
		$allowed = $this->authorize( 'upload_files' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task_id = $request->get_param( 'task_id' );
		if ( null === $task_id || '' === $task_id ) {
			return true;
		}

		$task_id = is_numeric( $task_id ) ? (int) $task_id : 0;
		if ( $task_id <= 0 || ! current_user_can( MetaCaps::VIEW_TASK, $task_id ) ) {
			return $this->not_found();
		}

		return current_user_can( MetaCaps::EDIT_TASK, $task_id ) ? true : $this->forbidden();
	}

	/**
	 * `upload_files` (the token also has to belong to the same user).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function import_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'upload_files' );
	}

	/**
	 * `POST /media/from-url/preview` `{url, task_id?}` → `{token, preview_data_url, mime, width,
	 * height, bytes, filename, host, final_url, expires_at}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( $request ) {
		$url = $request->get_param( 'url' );
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return $this->error( 'eorb_url_invalid', __( 'Use a web address that starts with https:// or http://.', 'editorialorbit' ), 400 );
		}

		return $this->respond( fn() => $this->fetcher->preview( $url, get_current_user_id() ) );
	}

	/**
	 * `POST /media/from-url/import` `{token, alt, caption?, title?}` → `201 {attachment_id, url,
	 * mime, width, height, alt}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function import( $request ) {
		$token   = $request->get_param( 'token' );
		$alt     = $request->get_param( 'alt' );
		$caption = $request->get_param( 'caption' );
		$title   = $request->get_param( 'title' );

		$response = $this->respond(
			fn() => $this->fetcher->import(
				is_string( $token ) ? $token : '',
				get_current_user_id(),
				is_string( $alt ) ? $alt : '',
				is_string( $caption ) ? $caption : '',
				is_string( $title ) ? $title : ''
			)
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}
}
