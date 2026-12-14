<?php
/**
 * Campaign routes: list, create, read, change, move and delete (EO-PLAN-011, EO-PLAN-012,
 * EO-PLAN-013, EO-PLAN-020…023).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignContent;
use EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefService;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignExtras;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignHealth;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignLabels;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignService;
use EditorialOrbit\Modules\Plan\Campaigns\Hierarchy;
use EditorialOrbit\Modules\Plan\Campaigns\Rollup;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Url;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Permissions (rest-api.md §3, capabilities.md): reads `eorb_view_plan`, rows and single
 * campaigns limited by `eorb_view_campaign` (a campaign the user can't see answers
 * `404 eorb_not_found`); writes `eorb_manage_campaigns`. The routes exist only while
 * `plan_pro` is loaded, so with Pro off or the module switched off they answer
 * `404 rest_no_route` (TC-PLAN-011g, TC-PLAN-011h).
 *
 * Every campaign carries `own` (its direct tasks) and `rollup` (its tasks and those of every
 * sub-campaign, each task once, Rollup), and `outside_parent_dates` (EO-PLAN-021). `health` is
 * the stored value that CampaignHealth works out (M1-T104, EO-PLAN-027); `PATCH` takes
 * `health` (null = automatic) and `health_note`, which the owner may send without
 * `eorb_manage_campaigns`. Moves and deletes follow Hierarchy. `labels` and `members` are the
 * values that apply after inheritance, with `inherited_from` naming where they come from
 * (EO-PLAN-024, Inheritance).
 *
 * @phpstan-import-type TaskRow from CampaignRepository
 */
final class CampaignsController extends RestController {

	/**
	 * `include[]` values of `GET /campaigns/{id}`. `watchers` and `attachments` come from
	 * CampaignExtras (M1-T105); `tree` is the hierarchy drawer (M1-T103, tree_of());
	 * `content` is the Content tab (M1-T106, CampaignContent); `brief` the campaign brief
	 * (M1-T107, CampaignBriefService; null when the campaign has none or Briefs is off).
	 *
	 * @var list<string>
	 */
	public const INCLUDES = array( 'tasks', 'ancestors', 'tree', 'content', 'brief', 'watchers', 'attachments' );

	/**
	 * Storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Campaign rules.
	 *
	 * @var CampaignService
	 */
	private CampaignService $service;

	/**
	 * Moves and deletes.
	 *
	 * @var Hierarchy
	 */
	private Hierarchy $hierarchy;

	/**
	 * Roll-ups.
	 *
	 * @var Rollup
	 */
	private Rollup $rollup;

	/**
	 * Labels.
	 *
	 * @var CampaignLabels
	 */
	private CampaignLabels $labels;

	/**
	 * Task storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Following and files (null when the Plan module's services are missing).
	 *
	 * @var CampaignExtras|null
	 */
	private ?CampaignExtras $extras;

	/**
	 * Health set by hand (null in tests that build the controller without it).
	 *
	 * @var CampaignHealth|null
	 */
	private ?CampaignHealth $health;

	/**
	 * The Content tab (null in tests that build the controller without it).
	 *
	 * @var CampaignContent|null
	 */
	private ?CampaignContent $content;

	/**
	 * Campaign briefs (null while the Briefs module is off).
	 *
	 * @var CampaignBriefService|null
	 */
	private ?CampaignBriefService $briefs;

	/**
	 * Build the controller.
	 *
	 * @param CampaignRepository        $campaigns Storage.
	 * @param CampaignService           $service   Campaign rules.
	 * @param Hierarchy                 $hierarchy Moves and deletes.
	 * @param Rollup                    $rollup    Roll-ups.
	 * @param CampaignLabels            $labels    Labels.
	 * @param TaskRepository            $tasks     Task storage.
	 * @param StatusRegistry            $statuses  Status list.
	 * @param CampaignExtras|null       $extras    Following and files.
	 * @param CampaignHealth|null       $health    Health set by hand.
	 * @param CampaignContent|null      $content   The Content tab.
	 * @param CampaignBriefService|null $briefs    Campaign briefs.
	 */
	public function __construct( CampaignRepository $campaigns, CampaignService $service, Hierarchy $hierarchy, Rollup $rollup, CampaignLabels $labels, TaskRepository $tasks, StatusRegistry $statuses, ?CampaignExtras $extras = null, ?CampaignHealth $health = null, ?CampaignContent $content = null, ?CampaignBriefService $briefs = null ) {
		parent::__construct();
		$this->campaigns = $campaigns;
		$this->service   = $service;
		$this->hierarchy = $hierarchy;
		$this->rollup    = $rollup;
		$this->labels    = $labels;
		$this->tasks     = $tasks;
		$this->statuses  = $statuses;
		$this->extras    = $extras;
		$this->health    = $health;
		$this->content   = $content;
		$this->briefs    = $briefs;
	}

	/**
	 * Register the routes. Required fields and formats are checked in the callbacks, after the
	 * permission check, so a signed-out call always answers 401.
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

		$fields = array(
			'title'               => array(
				'description' => __( 'Title, 1 to 200 characters (required on create).', 'editorialorbit' ),
				'type'        => 'string',
			),
			'description'         => array( 'type' => 'string' ),
			'color'               => array(
				'description' => __( 'Colour as #rrggbb.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'start_date'          => array(
				'description' => __( 'Start date, YYYY-MM-DD.', 'editorialorbit' ),
				'type'        => array( 'string', 'null' ),
			),
			'end_date'            => array(
				'description' => __( 'End date, YYYY-MM-DD, not before the start.', 'editorialorbit' ),
				'type'        => array( 'string', 'null' ),
			),
			'owner_id'            => array( 'type' => array( 'integer', 'null' ) ),
			'labels'              => array( 'type' => 'object' ),
			'inherit_from_parent' => array( 'type' => 'boolean' ),
			'members'             => array( 'type' => array( 'object', 'null' ) ),
		);

		register_rest_route(
			self::NAMESPACE,
			'/campaigns',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'status'   => array(
							'type'    => 'string',
							'enum'    => array( 'active', 'completed', 'all' ),
							'default' => 'active',
						),
						'parent'   => array(
							'description' => __( '0 for top-level campaigns, or a campaign ID for its sub-campaigns.', 'editorialorbit' ),
							'type'        => 'integer',
							'minimum'     => 0,
						),
						'tree'     => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'search'   => array(
							'type'              => 'string',
							'maxLength'         => 200,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => 500,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $fields + array(
						'parent_id' => array(
							'description' => __( 'Parent campaign (sub-campaign); its dates are the default.', 'editorialorbit' ),
							'type'        => array( 'integer', 'null' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/campaigns/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id_arg + array(
						'include'               => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => self::INCLUDES,
							),
						),
						'include_sub_campaigns' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_permissions_check' ),
					'args'                => $id_arg + $fields + array(
						'status'      => array(
							'type' => 'string',
							'enum' => array( 'active', 'completed' ),
						),
						// No schema type: checked in update_item(), after the permission check.
						'health'      => array(
							'description' => __( 'Set health by hand: on_track, at_risk or off_track; null goes back to automatic.', 'editorialorbit' ),
						),
						'health_note' => array(
							'description' => __( 'Why the health was set by hand (required with a value, up to 500 characters).', 'editorialorbit' ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg + array(
						'children' => array(
							'description' => __( 'What happens to sub-campaigns: required when there are any.', 'editorialorbit' ),
							'type'        => 'string',
							'enum'        => Hierarchy::CHILDREN,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/campaigns/(?P<id>\d+)/move',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'move_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg + array(
						// No schema type: the value is checked in move_item(), after the permission check.
						'parent_id' => array(
							'description' => __( 'The new parent campaign, or 0 for the top level (required).', 'editorialorbit' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Lists: `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function read_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * One campaign: `eorb_view_plan` + `eorb_view_campaign`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', 'eorb_view_campaign', (int) $request->get_param( 'id' ) );
	}

	/**
	 * Writes: `eorb_manage_campaigns`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function write_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_campaigns' );
	}

	/**
	 * `PATCH /campaigns/{id}`: `eorb_manage_campaigns`; the campaign's owner may also change
	 * only `health` and `health_note` (rest-api.md §3, EO-PLAN-027). Checked before any value.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}
		if ( current_user_can( 'eorb_manage_campaigns' ) ) {
			return true;
		}

		$id      = (int) $request->get_param( 'id' );
		$allowed = $this->authorize( 'eorb_view_plan', 'eorb_view_campaign', $id );
		if ( true !== $allowed ) {
			return $allowed instanceof WP_Error && 'eorb_not_found' === $allowed->get_error_code() ? $allowed : $this->forbidden();
		}

		$campaign = $this->campaigns->get( $id );
		$others   = array_merge( CampaignService::PATCHABLE, array( 'parent_id' ) );
		foreach ( $others as $key ) {
			if ( $request->has_param( $key ) ) {
				return $this->forbidden();
			}
		}

		if ( null === $campaign || get_current_user_id() !== $campaign->owner_id || ! $request->has_param( 'health' ) ) {
			return $this->forbidden();
		}

		return true;
	}

	/**
	 * `GET /campaigns`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$status = (string) $request->get_param( 'status' );
		$status = in_array( $status, array( 'active', 'completed', 'all' ), true ) ? $status : 'active';
		$tree   = true === $request->get_param( 'tree' );
		$parent = $request->get_param( 'parent' );
		$parent = null === $parent ? ( $tree ? 0 : null ) : (int) $parent;
		$search = $request->get_param( 'search' );
		$search = is_string( $search ) ? trim( $search ) : '';

		$all = $this->campaigns->all_live();
		$ids = $this->campaigns->search_ids( $status, $tree && '' !== $search ? null : $parent, $search );
		$ids = array_values( array_filter( $ids, array( $this, 'can_view' ) ) );

		$total    = count( $ids );
		$per_page = max( 1, min( 500, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$slice    = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );

		$campaigns = $this->campaigns->get_many( $slice );
		$data      = $this->prepare_many( $campaigns, $all, $tree ? $status : null );

		return $this->with_pagination( rest_ensure_response( $data ), $total, $per_page );
	}

	/**
	 * `POST /campaigns` → `201 Campaign` (+ `warnings`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$response = $this->respond(
			function () use ( $request ): array {
				$result = $this->service->create( self::input( $request, CampaignService::CREATABLE ) );

				return $this->prepare_one( $result['campaign'] ) + array( 'warnings' => $result['warnings'] );
			}
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `GET /campaigns/{id}` with `include[]`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$campaign = $this->campaigns->get( (int) $request->get_param( 'id' ) );
		if ( null === $campaign ) {
			return $this->not_found();
		}

		$data    = $this->prepare_one( $campaign );
		$include = $request->get_param( 'include' );
		$include = is_array( $include ) ? $include : array();

		if ( in_array( 'ancestors', $include, true ) ) {
			$data['ancestors'] = array();
			foreach ( $this->campaigns->get_many( $campaign->ancestor_ids() ) as $ancestor ) {
				$data['ancestors'][] = array(
					'id'    => $ancestor->id,
					'ref'   => $ancestor->ref(),
					'title' => $ancestor->title,
					'color' => $ancestor->color,
					'depth' => $ancestor->depth,
				);
			}
		}

		if ( in_array( 'tasks', $include, true ) ) {
			$ids = array( $campaign->id );
			if ( false !== $request->get_param( 'include_sub_campaigns' ) ) {
				$ids = array_merge( $ids, $this->campaigns->descendant_ids( $campaign ) );
			}
			$data['tasks'] = $this->task_list( $this->campaigns->task_rows( $ids ) );
		}

		if ( in_array( 'tree', $include, true ) ) {
			$data['tree'] = $this->tree_of( $campaign );
		}

		if ( in_array( 'content', $include, true ) && null !== $this->content ) {
			$data['content'] = $this->content->for_campaign( $campaign, false !== $request->get_param( 'include_sub_campaigns' ) );
		}

		if ( null !== $this->extras ) {
			$data = $this->extras->add_includes( $data, $campaign->id, array_values( array_filter( $include, 'is_string' ) ) );
		}

		// Whether a brief exists, so the Brief tab doesn't ask `GET /campaigns/{id}/brief` for a
		// 404 (R565); without one, the templates a brief can start from. Null with Briefs off.
		$data['has_brief'] = null === $this->briefs ? null : null !== $this->briefs->find( $campaign->id );
		if ( false === $data['has_brief'] && null !== $this->briefs ) {
			$data['brief_templates'] = $this->briefs->templates();
		}

		if ( in_array( 'brief', $include, true ) ) {
			$brief         = null === $this->briefs ? null : $this->briefs->find( $campaign->id );
			$data['brief'] = null === $brief || null === $this->briefs ? null : $this->briefs->prepare( $brief );
		}

		return rest_ensure_response( $data );
	}

	/**
	 * `PATCH /campaigns/{id}` (`parent_id` is ignored: moves are `POST /campaigns/{id}/move`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$campaign = $this->campaigns->get( (int) $request->get_param( 'id' ) );
		if ( null === $campaign ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $campaign, $request ): array {
				$set_health = null !== $this->health && $request->has_param( 'health' );
				$health     = $request->get_param( 'health' );
				$health     = null === $health ? null : ( is_string( $health ) ? $health : '' );
				$note       = $request->get_param( 'health_note' );
				$note       = is_string( $note ) ? $note : null;
				if ( $set_health && null !== $health ) {
					// Refuse a bad value or a missing note before anything is saved.
					$note = CampaignHealth::check( $health, $note );
				}

				$input  = self::input( $request, CampaignService::PATCHABLE );
				$result = array() === $input
					? array(
						'campaign' => $campaign,
						'warnings' => $this->service->outside_parent_dates( $campaign ) ? array( 'outside_parent_dates' ) : array(),
					)
					: $this->service->update( $campaign, $input );

				// Read again: new dates may have changed the health (CampaignHealthJob::campaign_saved()).
				$result['campaign'] = $this->campaigns->get( $campaign->id ) ?? $result['campaign'];
				if ( $set_health && null !== $this->health ) {
					// Null goes back to automatic.
					$result['campaign'] = $this->health->set_by_hand( $result['campaign'], $health, $note );
				}

				$outside  = $this->hierarchy->children_outside( $result['campaign'] );
				$warnings = $result['warnings'];
				if ( array() !== $outside ) {
					$warnings[] = 'children_outside_dates';
				}

				return $this->prepare_one( $result['campaign'] ) + array(
					'warnings'               => $warnings,
					'children_outside_dates' => $outside,
				);
			}
		);
	}

	/**
	 * `POST /campaigns/{id}/move` → Campaign + `moved_descendants` (+ `warnings`). The
	 * parameter is checked here, after the permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function move_item( $request ) {
		$campaign = $this->campaigns->get( (int) $request->get_param( 'id' ) );
		if ( null === $campaign ) {
			return $this->not_found();
		}

		$parent = $request->get_param( 'parent_id' );
		if ( ! $request->has_param( 'parent_id' ) || ( null !== $parent && ( ! is_numeric( $parent ) || (int) $parent < 0 ) ) ) {
			return new WP_Error(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), 'parent_id' ),
				array(
					'status' => 400,
					'params' => array( 'parent_id' => __( 'Choose a campaign, or the top level.', 'editorialorbit' ) ),
				)
			);
		}

		return $this->respond(
			function () use ( $campaign, $parent ): array {
				$result  = $this->hierarchy->move( $campaign, (int) $parent );
				$moved   = $result['campaign'];
				$outside = $this->service->outside_parent_dates( $moved );

				return $this->prepare_one( $moved ) + array(
					'moved_descendants' => $result['moved_descendants'],
					'warnings'          => $outside ? array( 'outside_parent_dates' ) : array(),
				);
			}
		);
	}

	/**
	 * `DELETE /campaigns/{id}` → `{deleted, moved_up, tasks_unlinked}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$campaign = $this->campaigns->get( (int) $request->get_param( 'id' ) );
		if ( null === $campaign ) {
			return $this->not_found();
		}

		$children = $request->get_param( 'children' );

		return $this->respond( fn(): array => $this->hierarchy->delete( $campaign, is_string( $children ) && '' !== $children ? $children : null ) );
	}

	/**
	 * The hierarchy drawer (EO-PLAN-026): the campaign's tree from its top-level ancestor down,
	 * every status, each node a Campaign with its visible sub-campaigns in `children`. When the
	 * user can't see an ancestor, the tree starts at the highest one they can see without a
	 * hidden campaign between it and this one.
	 *
	 * @param Campaign $campaign The campaign the drawer opens from.
	 * @return array<string, mixed>
	 */
	private function tree_of( Campaign $campaign ): array {
		$root = $campaign->id;
		foreach ( array_reverse( $campaign->ancestor_ids() ) as $ancestor_id ) {
			if ( ! $this->can_view( $ancestor_id ) ) {
				break;
			}
			$root = $ancestor_id;
		}

		$all  = $this->campaigns->all_live();
		$top  = $root === $campaign->id ? $campaign : ( $this->campaigns->get( $root ) ?? $campaign );
		$tree = $this->prepare_many( array( $top ), $all, 'all' );

		return $tree[0];
	}

	/**
	 * One campaign's REST shape.
	 *
	 * @param Campaign $campaign Campaign.
	 * @return array<string, mixed>
	 */
	public function prepare_one( Campaign $campaign ): array {
		return $this->prepare_many( array( $campaign ), $this->campaigns->all_live(), null )[0];
	}

	/**
	 * REST shapes, with counts computed in one task read. With `$tree_status`, each carries its
	 * visible sub-campaigns (of that status, `all` for every one) in `children`.
	 *
	 * @param Campaign[]  $campaigns   Campaigns to show.
	 * @param Campaign[]  $all         Every live campaign (for sub-campaigns).
	 * @param string|null $tree_status Nest children of this status; null for a flat list.
	 * @return list<array<string, mixed>>
	 */
	private function prepare_many( array $campaigns, array $all, ?string $tree_status ): array {
		$figures  = $this->rollup->for_many( $campaigns, $all );
		$children = $this->campaigns->child_counts( array_map( static fn( Campaign $c ): int => $c->id, $campaigns ) );
		$labels   = $this->labels->for_many( array_map( static fn( Campaign $c ): int => $c->id, $campaigns ) );
		$by_id    = array();
		foreach ( $all as $item ) {
			$by_id[ $item->id ] = $item;
		}

		$out = array();
		foreach ( $campaigns as $campaign ) {
			$data = $this->shape( $campaign, $children[ $campaign->id ] ?? 0, $labels[ $campaign->id ] ?? array() );

			$data['progress']             = $figures[ $campaign->id ]['progress'];
			$data['rollup']               = $figures[ $campaign->id ]['rollup'];
			$data['own']                  = $figures[ $campaign->id ]['own'];
			$data['outside_parent_dates'] = Rollup::outside( $campaign, null === $campaign->parent_id ? null : ( $by_id[ $campaign->parent_id ] ?? null ) );

			if ( null !== $tree_status ) {
				$kids = array_values(
					array_filter(
						$all,
						fn( Campaign $item ): bool => $item->parent_id === $campaign->id
							&& ( 'all' === $tree_status || $item->status === $tree_status )
							&& $this->can_view( $item->id )
					)
				);

				$data['children'] = array() === $kids ? array() : $this->prepare_many( $kids, $all, $tree_status );
			}

			$out[] = $data;
		}

		return $out;
	}

	/**
	 * The plain fields.
	 *
	 * @param Campaign                                                        $campaign    Campaign.
	 * @param int                                                             $child_count Live sub-campaigns.
	 * @param array<string, list<array{id: int, slug: string, name: string}>> $labels Labels.
	 * @return array<string, mixed>
	 */
	private function shape( Campaign $campaign, int $child_count, array $labels ): array {
		$manage = current_user_can( 'eorb_manage_campaigns' );
		$source = $this->campaigns->inheritance_source( $campaign );

		return array(
			'id'                  => $campaign->id,
			'ref'                 => $campaign->ref(),
			'parent_id'           => $campaign->parent_id,
			'title'               => $campaign->title,
			'description'         => $campaign->description,
			'color'               => $campaign->color,
			'start_date'          => $campaign->start_date,
			'end_date'            => $campaign->end_date,
			'owner'               => self::person( $campaign->owner_id ),
			'status'              => $campaign->status,
			'completed_at'        => Dates::to_iso( $campaign->completed_at ),
			'depth'               => $campaign->depth,
			'child_count'         => $child_count,
			'health'              => $campaign->health,
			'health_manual'       => $campaign->health_manual,
			'health_note'         => $campaign->health_note,
			'health_updated_at'   => Dates::to_iso( $campaign->health_updated_at ),
			'labels'              => (object) $labels,
			'inherit_from_parent' => $campaign->inherit_from_parent,
			// Members and labels after inheritance (EO-PLAN-024); `inherited_from` names the
			// campaign they come from, null when the campaign uses its own.
			'inherited_from'      => $source->id === $campaign->id ? null : array(
				'id'    => $source->id,
				'ref'   => $source->ref(),
				'title' => $source->title,
			),
			'members'             => $manage ? $this->campaigns->effective_members( $campaign ) : null,
			'template_id'         => $campaign->template_id,
			'page_url'            => Url::admin( 'eorb-campaigns', array( 'campaign' => $campaign->id ) ),
			'can'                 => array(
				'edit'       => $manage,
				'delete'     => $manage,
				'set_health' => $manage || ( null !== $campaign->owner_id && get_current_user_id() === $campaign->owner_id ),
			),
			'created_by'          => $campaign->created_by,
			'created_at'          => Dates::to_iso( $campaign->created_at ),
			'updated_at'          => Dates::to_iso( $campaign->updated_at ),
		);
	}

	/**
	 * The campaign's tasks the user can see, with status and overdue flag (TC-PLAN-013c).
	 *
	 * @param array<int, mixed> $rows Task rows.
	 * @phpstan-param list<TaskRow> $rows
	 * @return list<array<string, mixed>>
	 */
	private function task_list( array $rows ): array {
		$ids  = array_values( array_unique( array_map( static fn( array $row ): int => $row['task_id'], $rows ) ) );
		$late = array();
		foreach ( $rows as $row ) {
			$late[ $row['task_id'] ] = $row['overdue'];
		}

		$edit_all = current_user_can( 'eorb_edit_all_tasks' );
		$out      = array();
		foreach ( $this->tasks->get_many( $ids ) as $task ) {
			if ( ! $task instanceof Task || ( ! $edit_all && ! current_user_can( 'eorb_view_task', $task->id ) ) ) {
				continue;
			}
			$out[] = array(
				'id'           => $task->id,
				'ref'          => $task->ref(),
				'title'        => $task->title,
				'status'       => $task->status,
				'status_label' => $this->statuses->label( $task->status, $task->is_sent_back ),
				'is_sent_back' => $task->is_sent_back,
				'campaign_id'  => $task->campaign_id,
				'assignee'     => self::person( $task->assignee_id ),
				'planned_at'   => Dates::to_iso( $task->planned_at ),
				'due_at'       => Dates::to_iso( $task->due_at ),
				'is_overdue'   => $late[ $task->id ] ?? false,
				'page_url'     => Url::task( $task->id ),
			);
		}

		return $out;
	}

	/**
	 * Whether the current user can see a campaign.
	 *
	 * @param int $id Campaign ID.
	 */
	public function can_view( int $id ): bool {
		return current_user_can( 'eorb_manage_campaigns' ) || current_user_can( 'eorb_view_campaign', $id );
	}

	/**
	 * The request fields of a list that are present.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string[]        $keys    Fields.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private static function input( WP_REST_Request $request, array $keys ): array {
		$input = array();
		foreach ( $keys as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		return $input;
	}

	/**
	 * `{id, name, avatar}` for a user, or null.
	 *
	 * @param int|null $user_id User.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	private static function person( ?int $user_id ): ?array {
		$user = null === $user_id || $user_id <= 0 ? false : get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}
}
