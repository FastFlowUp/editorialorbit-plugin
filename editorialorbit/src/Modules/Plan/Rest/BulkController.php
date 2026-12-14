<?php
/**
 * `POST /tasks/bulk`, `POST /tasks/bulk/preview`, `GET /tasks/bulk/options`,
 * `GET /tasks/bulk/jobs/{job_id}` and `POST /tasks/bulk/undo` (EO-PLAN-006, EO-PLAN-041).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Tasks\BulkEditService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_view_plan`; each task then needs `eorb_edit_task` (a task that
 * fails is reported in `failed`, the others are saved). Undo works for 30 seconds and only for
 * the person who made the edit. More than 50 tasks answer `202` with a background job whose
 * progress `GET /tasks/bulk/jobs/{job_id}` reports (EO-PLAN-041).
 */
final class BulkController extends RestController {

	/**
	 * Bulk edit.
	 *
	 * @var BulkEditService
	 */
	private BulkEditService $bulk;

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Labels on tasks (null while the Labels part isn't loaded).
	 *
	 * @var TaskLabels|null
	 */
	private ?TaskLabels $labels;

	/**
	 * Build the controller.
	 *
	 * @param BulkEditService $bulk     Bulk edit.
	 * @param StatusRegistry  $statuses Status list.
	 * @param TaskLabels|null $labels   Labels on tasks.
	 */
	public function __construct( BulkEditService $bulk, StatusRegistry $statuses, ?TaskLabels $labels ) {
		parent::__construct();
		$this->bulk     = $bulk;
		$this->statuses = $statuses;
		$this->labels   = $labels;
	}

	/**
	 * Register the routes. Required fields are checked in the callbacks, after the
	 * permission check, so a signed-out call always answers 401.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/bulk',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'ids'     => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'changes' => array( 'type' => 'object' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/bulk/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'ids'     => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'changes' => array( 'type' => 'object' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/bulk/options',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'options' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/bulk/jobs/(?P<job_id>[A-Za-z0-9]{20})',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'job' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/bulk/undo',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'undo' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'undo_token' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan`; each task is checked on its own.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `POST /tasks/bulk` → `{updated, failed, undo_token, undo_expires_at}`; more than 50 tasks
	 * → `202` and the job (`{job_id, status, total, done, …}`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply( $request ) {
		$valid = $this->validate( $request );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}
		[ $ids, $changes ] = $valid;

		if ( $this->bulk->runs_in_background( $ids ) ) {
			$response = $this->respond( fn(): array => $this->bulk->queue( $ids, $changes ) );
			if ( $response instanceof WP_REST_Response ) {
				$response->set_status( 202 );
			}

			return $response;
		}

		return $this->respond( fn(): array => $this->bulk->apply( $ids, $changes ) );
	}

	/**
	 * `POST /tasks/bulk/preview` → `{total, will_change, unchanged, blocked, needs_approval,
	 * background, failed}`; nothing changes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( $request ) {
		$valid = $this->validate( $request );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}

		return $this->respond( fn(): array => $this->bulk->preview( $valid[0], $valid[1] ) );
	}

	/**
	 * `GET /tasks/bulk/jobs/{job_id}`: a background edit's progress; a late batch runs now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function job( $request ) {
		$job_id = (string) $request->get_param( 'job_id' );

		return $this->respond(
			function () use ( $job_id ): array {
				$this->bulk->job( $job_id );
				$this->bulk->nudge( $job_id );

				return $this->bulk->job( $job_id );
			}
		);
	}

	/**
	 * `GET /tasks/bulk/options`: what the Bulk edit dialog offers (EO-PLAN-041): statuses,
	 * authors, label types with their mode, custom fields, campaigns (while the campaigns module
	 * is on), whether the person may publish.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function options( $request ) {
		$statuses = array();
		foreach ( $this->statuses->all() as $status ) {
			$slug = (string) $status['slug'];
			if ( '' === $slug || in_array( $slug, BulkEditService::BLOCKED_STATUSES, true ) || StatusRegistry::NEEDS_CHANGES === $slug ) {
				continue;
			}
			if ( ! in_array( $slug, BulkEditService::PUBLISH_STATUSES, true ) && ! $this->statuses->is_selectable( $slug ) ) {
				continue;
			}
			$statuses[] = array(
				'slug'    => $slug,
				'label'   => (string) $status['label'],
				'color'   => (string) $status['color'],
				'publish' => in_array( $slug, BulkEditService::PUBLISH_STATUSES, true ),
			);
		}

		$authors = array();
		foreach ( get_users(
			array(
				'capability' => array( 'edit_posts' ),
				'orderby'    => 'display_name',
				'number'     => 500,
				'fields'     => array( 'ID', 'display_name' ),
			)
		) as $user ) {
			$authors[] = array(
				'id'   => (int) $user->ID,
				'name' => (string) $user->display_name,
			);
		}

		$label_types = array();
		if ( null !== $this->labels ) {
			foreach ( $this->labels->filter_types() as $type ) {
				$object        = $this->labels->types()[ $type['slug'] ] ?? null;
				$label_types[] = $type + array(
					'taxonomy'     => null === $object ? '' : $object->taxonomy,
					'single_value' => null !== $object && $object->single_value,
				);
			}
		}

		$campaigns = array();
		$service   = $this->bulk->campaigns_service();
		if ( null !== $service && in_array( 'campaign_id', $this->bulk->allowed_changes(), true ) ) {
			foreach ( $service->choices() as $campaign ) {
				$campaigns[] = array(
					'id'    => $campaign['id'],
					'ref'   => $campaign['ref'],
					'title' => $campaign['title'],
					'color' => $campaign['color'],
					'depth' => $campaign['depth'],
				);
			}
		}

		$fields  = array();
		$service = $this->bulk->fields_service();
		if ( null !== $service && in_array( 'fields', $this->bulk->allowed_changes(), true ) ) {
			foreach ( self::task_fields( $service[0] ) as $field ) {
				if ( Field::IMAGE === $field->type ) {
					continue;
				}
				$fields[] = array(
					'key'        => $field->key,
					'label'      => $field->label,
					'type'       => $field->type,
					'choices'    => $field->choices,
					'post_types' => $field->post_types,
				);
			}
		}

		return rest_ensure_response(
			array(
				'statuses'    => $statuses,
				'authors'     => $authors,
				'label_types' => $label_types,
				'fields'      => $fields,
				'campaigns'   => $campaigns,
				'can_publish' => current_user_can( 'eorb_publish' ),
				'sync_limit'  => BulkEditService::SYNC_LIMIT,
				'changes'     => $this->bulk->allowed_changes(),
			)
		);
	}

	/**
	 * The IDs and checked changes of a request, or the `400`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{0: list<int>, 1: array<string, mixed>}|WP_Error
	 */
	private function validate( $request ) {
		$errors = array();

		$ids = $request->get_param( 'ids' );
		$ids = is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) ) : array();
		if ( array() === $ids || count( $ids ) > BulkEditService::MAX_IDS ) {
			/* translators: %d: most tasks in one bulk edit. */
			$errors['ids'] = sprintf( __( 'Choose between 1 and %d tasks.', 'editorialorbit' ), BulkEditService::MAX_IDS );
		}

		$raw     = $request->get_param( 'changes' );
		$raw     = is_array( $raw ) ? $raw : array();
		$changes = $this->clean_changes( $raw, $errors );

		if ( ! isset( $errors['changes'] ) && array() === $changes ) {
			$errors['changes'] = __( 'Choose what to change.', 'editorialorbit' );
		}

		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		return array( $ids, $changes );
	}

	/**
	 * `POST /tasks/bulk/undo` → `{restored, failed}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function undo( $request ) {
		$token = $request->get_param( 'undo_token' );
		if ( ! is_string( $token ) || '' === trim( $token ) ) {
			return $this->invalid_params( array( 'undo_token' => __( 'The undo token is missing.', 'editorialorbit' ) ) );
		}

		return $this->respond( fn(): array => $this->bulk->undo( trim( $token ) ) );
	}

	/**
	 * The known changes, validated (rest-api.md §3 `POST /tasks/bulk`).
	 *
	 * @param array<string, mixed>  $raw    `changes` from the request.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>
	 */
	private function clean_changes( array $raw, array &$errors ): array {
		$changes = array();

		if ( array_key_exists( 'assignee_id', $raw ) ) {
			$value = $raw['assignee_id'];
			if ( null === $value || '' === $value || 0 === $value || '0' === $value ) {
				$changes['assignee_id'] = null;
			} elseif ( is_numeric( $value ) && (int) $value > 0 ) {
				$changes['assignee_id'] = (int) $value;
			} else {
				$errors['assignee_id'] = __( 'Choose someone to assign.', 'editorialorbit' );
			}
		}

		if ( array_key_exists( 'shift_days', $raw ) ) {
			$value = $raw['shift_days'];
			if ( ! is_numeric( $value ) || (int) $value != $value || abs( (int) $value ) > BulkEditService::MAX_SHIFT_DAYS ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "3" and 3 are both whole numbers.
				/* translators: %d: largest shift in days. */
				$errors['shift_days'] = sprintf( __( 'Move dates by a whole number of days, up to %d either way.', 'editorialorbit' ), BulkEditService::MAX_SHIFT_DAYS );
			} elseif ( 0 !== (int) $value ) {
				$changes['shift_days'] = (int) $value;
			}
		}

		if ( array_key_exists( 'status', $raw ) ) {
			$value = is_string( $raw['status'] ) ? $raw['status'] : '';
			if ( in_array( $value, BulkEditService::BLOCKED_STATUSES, true ) ) {
				$errors['status'] = __( 'Approve tasks one at a time.', 'editorialorbit' );
			} elseif ( in_array( $value, BulkEditService::PUBLISH_STATUSES, true ) ) {
				if ( current_user_can( 'eorb_publish' ) ) {
					$changes['status'] = $value;
				} else {
					$errors['status'] = __( 'Only people who can publish can schedule or publish tasks.', 'editorialorbit' );
				}
			} elseif ( ! $this->statuses->is_selectable( $value ) ) {
				$errors['status'] = StatusRegistry::NEEDS_CHANGES === $value
					? __( 'Needs changes is set only by Ask for changes.', 'editorialorbit' )
					: __( 'Choose one of the statuses.', 'editorialorbit' );
			} else {
				$changes['status'] = $value;
			}
		}

		foreach ( array( 'labels_add', 'labels_remove' ) as $key ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			$clean = null === $this->labels ? null : $this->labels->clean_changes( $raw[ $key ] );
			if ( null === $clean ) {
				$errors[ $key ] = __( 'Choose labels that exist.', 'editorialorbit' );
			} elseif ( array() !== $clean ) {
				$changes[ $key ] = $clean;
			}
		}

		if ( array_key_exists( 'labels_set', $raw ) ) {
			$set = $this->clean_label_set( $raw['labels_set'] );
			if ( null === $set ) {
				$errors['labels_set'] = __( 'Choose labels that exist.', 'editorialorbit' );
			} elseif ( array() !== $set ) {
				$changes['labels_set'] = $set;
			}
		}

		if ( array_key_exists( 'author_id', $raw ) ) {
			$value = $raw['author_id'];
			$user  = is_numeric( $value ) && (int) $value > 0 ? get_userdata( (int) $value ) : false;
			if ( $user instanceof WP_User ) {
				$changes['author_id'] = (int) $user->ID;
			} else {
				$errors['author_id'] = __( 'Choose an author.', 'editorialorbit' );
			}
		}

		if ( array_key_exists( 'fields', $raw ) ) {
			$fields = $this->clean_fields( $raw['fields'], $errors );
			if ( array() !== $fields ) {
				$changes['fields'] = $fields;
			}
		}

		if ( array_key_exists( 'campaign_id', $raw ) ) {
			$value     = $raw['campaign_id'];
			$campaigns = in_array( 'campaign_id', $this->bulk->allowed_changes(), true ) ? $this->bulk->campaigns_service() : null;
			if ( null === $value || '' === $value || ( is_numeric( $value ) && (int) $value >= 0 ) ) {
				$value = null === $value || '' === $value || 0 === (int) $value ? null : (int) $value;
				// With campaigns off the key passes on and each task reports it (TC-PLAN-006k);
				// with them on the campaign must be live and visible, as for one task.
				if ( null !== $value && null !== $campaigns && ! $campaigns->can_use( $value ) ) {
					$errors['campaign_id'] = __( 'Choose a campaign that exists.', 'editorialorbit' );
				} else {
					$changes['campaign_id'] = $value;
				}
			} else {
				$errors['campaign_id'] = __( 'Choose a campaign.', 'editorialorbit' );
			}
		}

		return $changes;
	}

	/**
	 * `labels_set`: known types, existing terms; an empty list clears the type.
	 *
	 * @param mixed $value `{type: [slug, …]}`.
	 * @return array<string, list<string>>|null Null when a type or term is unknown.
	 */
	private function clean_label_set( $value ): ?array {
		if ( null === $this->labels || ! is_array( $value ) ) {
			return null;
		}

		$types = $this->labels->types();
		$out   = array();
		foreach ( $value as $slug => $terms ) {
			if ( ! isset( $types[ (string) $slug ] ) || ! is_array( $terms ) ) {
				return null;
			}
			if ( array() === $terms ) {
				$out[ (string) $slug ] = array();
				continue;
			}
			$clean = $this->labels->clean_changes( array( (string) $slug => $terms ) );
			if ( null === $clean ) {
				return null;
			}
			$out[ (string) $slug ] = $clean[ (string) $slug ] ?? array();
		}

		return $out;
	}

	/**
	 * `fields`: active fields, values of the field's type (each task's post type is checked
	 * when it changes).
	 *
	 * @param mixed                 $value  `{key: value}`.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>
	 */
	private function clean_fields( $value, array &$errors ): array {
		$service = $this->bulk->fields_service();
		if ( null === $service ) {
			$errors['fields'] = __( 'Custom fields are turned off on this site.', 'editorialorbit' );
			return array();
		}
		if ( ! is_array( $value ) || array() === $value ) {
			$errors['fields'] = __( 'Choose a field and its value.', 'editorialorbit' );
			return array();
		}

		$out = array();
		foreach ( $value as $key => $raw ) {
			$field = self::task_fields( $service[0] )[ (string) $key ] ?? null;
			if ( null === $field || Field::IMAGE === $field->type ) {
				$errors[ 'fields.' . $key ] = __( 'There’s no field with this key.', 'editorialorbit' );
				continue;
			}
			if ( null === $raw || '' === $raw || array() === $raw ) {
				$out[ (string) $key ] = null;
				continue;
			}
			$result = FieldValues::normalise( $field, $raw );
			if ( null !== $result['error'] ) {
				$errors[ 'fields.' . $key ] = $result['error'];
				continue;
			}
			$out[ (string) $key ] = $result['value'];
		}

		return $out;
	}

	/**
	 * Every active field used on tasks of some post type, by key.
	 *
	 * @param FieldValues $values Fields service.
	 * @return array<string, Field>
	 */
	private static function task_fields( FieldValues $values ): array {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ) ) as $post_type ) {
			foreach ( $values->fields_for( 'task', (string) $post_type ) as $field ) {
				$out[ $field->key ] = $field;
			}
		}

		return $out;
	}
}
