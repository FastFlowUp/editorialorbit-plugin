<?php
/**
 * `editorialorbit/v1/cloud/backups` (M8-T21, EO-CLD-030; rest-api.md §13c, R682).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Cloud\CloudBackups;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * For administrators (`manage_options`):
 *
 * | Route | What |
 * |---|---|
 * | `GET /cloud/backups?scope=organization` | `{backups, restore_requests, retention_days, key_fingerprint, last}` |
 * | `POST /cloud/backups` | Back up now |
 * | `POST /cloud/backups/{id}/dry-run {backup_key?}` | What a restore would do; nothing changes |
 * | `POST /cloud/backups/{id}/restore {confirm, restore_id?, backup_key?}` | Restore after typing the backup's date |
 * | `POST /cloud/backups/requests/{id}/decline {backup_id}` | Say no to a restore asked for in the account |
 * | `POST /cloud/backups/key` | The backup key, to keep somewhere safe |
 */
final class BackupsController extends RestController {

	private const ID = '(?P<id>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';

	/**
	 * Build the controller.
	 *
	 * @param CloudBackups $backups Backups.
	 */
	public function __construct( private CloudBackups $backups ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$admin = fn() => $this->authorize( 'manage_options' );
		$key   = array(
			'type'      => 'string',
			'maxLength' => 100,
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/backups',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $admin,
					'args'                => array(
						'scope' => array(
							'type' => 'string',
							'enum' => array( 'site', 'organization' ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn() => $this->answer( $this->backups->run( 'manual' ) ),
					'permission_callback' => $admin,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/backups/' . self::ID . '/dry-run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $request ) => $this->answer( $this->backups->dry_run( (string) $request['id'], self::text( $request->get_param( 'backup_key' ) ) ) ),
				'permission_callback' => $admin,
				'args'                => array( 'backup_key' => $key ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/backups/' . self::ID . '/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => $admin,
				'args'                => array(
					// Checked in the callback, after the permission check (401/403 before 400).
					'confirm'    => array( 'type' => 'string' ),
					'restore_id' => array( 'type' => 'string' ),
					'backup_key' => $key,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/backups/requests/' . self::ID . '/decline',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'decline' ),
				'permission_callback' => $admin,
				'args'                => array(
					// Checked in the callback, after the permission check (401/403 before 400).
					'backup_id' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/backups/key',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn() => $this->answer( $this->backups->key_text() ),
				'permission_callback' => $admin,
			)
		);
	}

	/**
	 * `GET /cloud/backups`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function index( WP_REST_Request $request ) {
		$out = $this->backups->list( 'organization' === $request->get_param( 'scope' ) );
		if ( $out instanceof WP_Error ) {
			return $out;
		}
		$out['last']     = $this->backups->cached()['last'] ?? null;
		$out['failures'] = (int) ( $this->backups->cached()['failures'] ?? 0 );

		return rest_ensure_response( $out );
	}

	/**
	 * `POST /cloud/backups/{id}/restore`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ) {
		if ( null === self::text( $request->get_param( 'confirm' ) ) ) {
			return $this->invalid_params( array( 'confirm' => __( 'Type the backup\'s date to confirm.', 'editorialorbit' ) ) );
		}
		$restore_id = self::text( $request->get_param( 'restore_id' ) );

		return $this->answer(
			$this->backups->restore(
				(string) $request['id'],
				(string) self::text( $request->get_param( 'confirm' ) ),
				null !== $restore_id && 1 === preg_match( '/^[0-9a-f-]{36}$/', $restore_id ) ? $restore_id : null,
				self::text( $request->get_param( 'backup_key' ) )
			)
		);
	}

	/**
	 * `POST /cloud/backups/requests/{id}/decline`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function decline( WP_REST_Request $request ) {
		$backup = (string) self::text( $request->get_param( 'backup_id' ) );
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/', $backup ) ) {
			return $this->invalid_params( array( 'backup_id' => __( 'Choose a backup.', 'editorialorbit' ) ) );
		}
		$out = $this->backups->decline( (string) $request['id'], $backup );

		return $out instanceof WP_Error ? $out : rest_ensure_response( array( 'declined' => true ) );
	}

	/**
	 * A text parameter, or null.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): ?string {
		return is_string( $value ) && '' !== trim( $value ) ? sanitize_text_field( $value ) : null;
	}

	/**
	 * An answer or the error.
	 *
	 * @param array<string, mixed>|WP_Error $out Out.
	 * @return WP_REST_Response|WP_Error
	 */
	private function answer( $out ) {
		return $out instanceof WP_Error ? $out : rest_ensure_response( $out );
	}
}
