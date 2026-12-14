<?php
/**
 * `GET /sso/scim-log` (EO-SSO-016, SCR-SSO-02 Recent changes).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Sso\Scim\ScimLogRepository;
use EditorialOrbit\Support\Dates;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Plain sentences ("Turned off Daniel Okafor"), a result (Done, Refused, Couldn't apply) and the
 * reference code of each row. Filters: result, person, dates.
 */
final class ScimLogController extends RestController {

	/**
	 * Log rows.
	 *
	 * @var ScimLogRepository
	 */
	private ScimLogRepository $log;

	/**
	 * Build.
	 *
	 * @param ScimLogRepository $log Log rows.
	 */
	public function __construct( ScimLogRepository $log ) {
		parent::__construct();
		$this->log = $log;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/sso/scim-log',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_sso' ),
				'args'                => array(
					'connection_id' => array( 'type' => 'integer' ),
					'result'        => array(
						'type' => 'string',
						'enum' => array( 'done', 'refused', 'failed' ),
					),
					'user_id'       => array( 'type' => 'integer' ),
					'from'          => array( 'type' => 'string' ),
					'to'            => array( 'type' => 'string' ),
					'page'          => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page'      => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
			)
		);
	}

	/**
	 * The log.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ): WP_REST_Response {
		$result   = (string) $request->get_param( 'result' );
		$per_page = (int) $request->get_param( 'per_page' );
		$page     = (int) $request->get_param( 'page' );
		$filters  = array(
			'refused' => '' === $result ? null : 'done' !== $result,
			'user_id' => (int) $request->get_param( 'user_id' ),
		);
		foreach ( array( 'from', 'to' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== $value ) {
				$filters[ $key ] = Dates::to_utc( $value );
			}
		}
		$found = $this->log->rows( $filters, ( $page - 1 ) * $per_page, $per_page );
		$items = array();
		foreach ( $found['rows'] as $row ) {
			$status = (int) ( $row['meta']['status'] ?? 0 );
			$state  = 'scim.request_refused' === $row['action'] ? ( $status >= 500 ? 'failed' : 'refused' ) : 'done';
			if ( 'failed' === $result && 'failed' !== $state ) {
				continue;
			}
			$user    = in_array( $row['object_type'], array( 'scim', 'sso' ), true ) && ! str_starts_with( (string) $row['action'], 'scim.group' ) ? get_userdata( (int) $row['object_id'] ) : false;
			$items[] = array(
				'at'      => Dates::to_iso( (string) $row['created_at'] ),
				'action'  => (string) $row['action'],
				'summary' => self::summary( $row, false === $user ? '' : (string) $user->display_name ),
				'result'  => $state,
				'status'  => $status > 0 ? $status : ( 'done' === $state ? 200 : 400 ),
				'ref'     => (string) ( $row['meta']['ref'] ?? '' ),
				'user'    => false === $user ? null : array(
					'id'   => $user->ID,
					'name' => (string) $user->display_name,
				),
			);
		}

		return $this->with_pagination( new WP_REST_Response( $items ), $found['total'], $per_page );
	}

	/**
	 * One row in words.
	 *
	 * @param array<string, mixed> $row  Row.
	 * @param string               $name Person.
	 */
	private static function summary( array $row, string $name ): string {
		$meta  = (array) $row['meta'];
		$group = (string) ( $meta['group'] ?? '' );
		$count = (int) ( $meta['count'] ?? 0 );
		switch ( $row['action'] ) {
			case 'scim.user_created':
				/* translators: %s: person. */
				return sprintf( __( 'Created %s', 'editorialorbit' ), $name );
			case 'scim.user_updated':
				/* translators: %s: person. */
				return sprintf( __( 'Updated %s', 'editorialorbit' ), $name );
			case 'scim.user_deactivated':
			case 'sso.user_deactivated':
				/* translators: %s: person. */
				return sprintf( __( 'Turned off %s', 'editorialorbit' ), $name );
			case 'sso.user_reactivated':
				/* translators: %s: person. */
				return sprintf( __( 'Turned %s back on', 'editorialorbit' ), $name );
			case 'scim.user_deleted':
				/* translators: %s: person. */
				return sprintf( __( 'Removed %s from automatic account updates', 'editorialorbit' ), $name );
			case 'sso.tasks_reassigned':
				/* translators: %s: person. */
				return sprintf( __( 'Handed on the open work of %s', 'editorialorbit' ), $name );
			case 'scim.group_created':
				/* translators: %s: group. */
				return sprintf( __( 'Created the group %s', 'editorialorbit' ), $group );
			case 'scim.group_updated':
				/* translators: %s: group. */
				return sprintf( __( 'Renamed the group to %s', 'editorialorbit' ), $group );
			case 'scim.group_deleted':
				/* translators: %s: group. */
				return sprintf( __( 'Removed the group %s', 'editorialorbit' ), $group );
			case 'scim.group_member_added':
				/* translators: 1: number of people, 2: group. */
				return sprintf( _n( 'Added %1$d person to %2$s', 'Added %1$d people to %2$s', $count, 'editorialorbit' ), $count, $group );
			case 'scim.group_member_removed':
				/* translators: 1: number of people, 2: group. */
				return sprintf( _n( 'Removed %1$d person from %2$s', 'Removed %1$d people from %2$s', $count, 'editorialorbit' ), $count, $group );
			case 'scim.request_refused':
				/* translators: %s: reason. */
				return sprintf( __( 'Refused a request: %s', 'editorialorbit' ), (string) ( $meta['detail'] ?? '' ) );
			default:
				return (string) $row['action'];
		}
	}
}
