<?php
/**
 * `GET /home` and `POST /me/recent` (EO-PLAN-038, EO-PLAN-039, EO-PLAN-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Onboarding\OnboardingService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Home\HomeQuery;
use EditorialOrbit\Modules\Plan\Home\RecentlyViewed;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskQuery;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Home's data: one tab's tasks (Task shape, as `GET /tasks`), the count of every tab, the
 * landing tab, and Recently viewed. Filters are those of `GET /tasks`; without `orderby`
 * the tab keeps the Home order (HomeQuery).
 *
 * @phpstan-import-type Audience from HomeQuery
 */
final class HomeController extends RestController {

	public const MAX_PER_PAGE = 500;

	/**
	 * `GET /tasks` filters that narrow a Home tab.
	 */
	public const FILTER_KEYS = array( 'start', 'end', 'unscheduled', 'status', 'post_type', 'assignee', 'author', 'label', 'category', 'workflow', 'step', 'overdue', 'no_post', 'mine', 'watched', 'created_by_me', 'assignee_current_step_only', 'site', 'waiting', 'no_campaign', 'scheduled_mode', 'campaign', 'search', 'orderby' );

	/**
	 * Home lists.
	 *
	 * @var HomeQuery
	 */
	private HomeQuery $query;

	/**
	 * Recently viewed.
	 *
	 * @var RecentlyViewed
	 */
	private RecentlyViewed $recent;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * The Task shape.
	 *
	 * @var TasksController
	 */
	private TasksController $task_shape;

	/**
	 * Status list (board order for `orderby=status`).
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Teams, when the teams service is loaded.
	 *
	 * @var TeamRepository|null
	 */
	private ?TeamRepository $teams;

	/**
	 * The setup checklist for people who manage settings (EO-CORE-012), when loaded.
	 *
	 * @var OnboardingService|null
	 */
	private ?OnboardingService $onboarding;

	/**
	 * Build the controller.
	 *
	 * @param HomeQuery              $query      Home lists.
	 * @param RecentlyViewed         $recent     Recently viewed.
	 * @param TaskRepository         $tasks      Tasks.
	 * @param TasksController        $task_shape The Task shape.
	 * @param StatusRegistry         $statuses   Status list.
	 * @param TeamRepository|null    $teams      Teams.
	 * @param OnboardingService|null $onboarding Setup checklist.
	 */
	public function __construct( HomeQuery $query, RecentlyViewed $recent, TaskRepository $tasks, TasksController $task_shape, StatusRegistry $statuses, ?TeamRepository $teams, ?OnboardingService $onboarding = null ) {
		parent::__construct();
		$this->query      = $query;
		$this->recent     = $recent;
		$this->tasks      = $tasks;
		$this->task_shape = $task_shape;
		$this->statuses   = $statuses;
		$this->teams      = $teams;
		$this->onboarding = $onboarding;
	}

	/**
	 * Register `GET /home` and `POST /me/recent`. Arguments are checked in the callbacks,
	 * after the permission check, so a signed-out request always gets 401.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/home',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_home' ),
					'permission_callback' => array( $this, 'view_plan_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/me/recent',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_recent' ),
					'permission_callback' => array( $this, 'view_plan_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Both routes: `eorb_view_plan` (Home and the items it lists are Plan's).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function view_plan_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `GET /home?tab=my_work|team|watching|approvals`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_home( $request ) {
		$tab = $request->get_param( 'tab' );
		if ( ! is_string( $tab ) || ! in_array( $tab, HomeQuery::TABS, true ) ) {
			return $this->invalid_params( array( 'tab' => __( 'Choose my_work, team, watching or approvals.', 'editorialorbit' ) ) );
		}

		$per_page = $request->get_param( 'per_page' );
		$per_page = null === $per_page ? 50 : (int) $per_page;
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		if ( $per_page < 1 || $per_page > self::MAX_PER_PAGE ) {
			return $this->invalid_params( array( 'per_page' => __( 'Use a number from 1 to 500.', 'editorialorbit' ) ) );
		}

		$user_id = get_current_user_id();
		$counts  = array();
		$visible = array();
		foreach ( HomeQuery::TABS as $each ) {
			$visible[ $each ] = $this->tab_ids( $each, $user_id );
			$counts[ $each ]  = count( $visible[ $each ] );
		}

		$ids   = $this->filtered( $visible[ $tab ], $request );
		$total = count( $ids );
		$slice = $this->tasks->get_many( array_slice( $ids, ( $page - 1 ) * $per_page, $per_page ) );
		self::prime_posts( $slice );

		$data = array(
			'tab'     => $tab,
			'tasks'   => $this->task_shape->prepare_many( $slice, $request ),
			'counts'  => $counts,
			'landing' => current_user_can( 'eorb_approve' ) && $counts['approvals'] > 0 ? 'approvals' : 'my_work',
			'recent'  => $this->recent->items( $user_id ),
		);

		// Only people who manage settings get the setup checklist (TC-CORE-012f).
		$checklist = null === $this->onboarding ? null : $this->onboarding->checklist( $user_id );
		if ( null !== $checklist ) {
			$data['setup_checklist'] = $checklist;
		}

		return $this->with_pagination( rest_ensure_response( $data ), $total, $per_page );
	}

	/**
	 * `POST /me/recent` → 204.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_recent( $request ) {
		$type = $request->get_param( 'type' );
		$id   = $request->get_param( 'id' );

		$errors = array();
		if ( ! is_string( $type ) || ! in_array( $type, RecentlyViewed::TYPES, true ) ) {
			$errors['type'] = __( 'Choose task or campaign.', 'editorialorbit' );
		}
		if ( ! is_numeric( $id ) || (int) $id < 1 ) {
			$errors['id'] = __( 'Give the ID of the task or campaign.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		if ( ! $this->recent->record( get_current_user_id(), (string) $type, (int) $id ) ) {
			return $this->not_found();
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * The visible task IDs of a tab, in Home order. Also used for `GET /tasks?my_tasks=1` and
	 * `team=1`, so both routes list the same rows (TC-PLAN-010g).
	 *
	 * @param string $tab     Tab.
	 * @param int    $user_id User.
	 * @return list<int>
	 */
	public function tab_ids( string $tab, int $user_id ): array {
		$ids = $this->query->task_ids( $tab, $this->audience( $user_id ), self::week_end() );

		if ( user_can( $user_id, 'eorb_edit_all_tasks' ) ) {
			return $ids;
		}

		$tasks = $this->tasks->get_many( $ids );
		self::prime_posts( $tasks );

		$visible = array();
		foreach ( $tasks as $task ) {
			if ( user_can( $user_id, 'eorb_view_task', $task->id ) ) {
				$visible[] = $task->id;
			}
		}

		return $visible;
	}

	/**
	 * Who is asking: roles, teams, team members (`eorb_home_team_user_ids`) and whether they
	 * approve.
	 *
	 * @param int $user_id User.
	 * @phpstan-return Audience
	 * @return array
	 */
	public function audience( int $user_id ): array {
		$user     = get_userdata( $user_id );
		$team_ids = null === $this->teams ? array() : $this->teams->team_ids_for_user( $user_id );

		$members = array();
		foreach ( $team_ids as $team_id ) {
			foreach ( null === $this->teams ? array() : $this->teams->member_ids( $team_id ) as $member ) {
				$members[] = $member;
			}
		}

		$team_user_ids = array();
		if ( $user instanceof WP_User ) {
			/**
			 * Filters who counts as "my team" on Home › My team's work (R47b). Default: the
			 * members of the teams the user belongs to. The user is left out afterwards.
			 *
			 * @param int[]   $user_ids User IDs.
			 * @param WP_User $user     The user.
			 */
			$filtered = apply_filters( 'eorb_home_team_user_ids', array_values( array_unique( $members ) ), $user );
			foreach ( (array) $filtered as $member ) {
				if ( is_numeric( $member ) && (int) $member > 0 && (int) $member !== $user_id ) {
					$team_user_ids[] = (int) $member;
				}
			}
		}

		$roles = array();
		if ( $user instanceof WP_User ) {
			foreach ( $user->roles as $role ) {
				$roles[] = (string) $role;
			}
		}

		return array(
			'user_id'       => $user_id,
			'roles'         => $roles,
			'team_ids'      => $team_ids,
			'team_user_ids' => array_values( array_unique( $team_user_ids ) ),
			'can_approve'   => user_can( $user_id, 'eorb_approve' ),
		);
	}

	/**
	 * Narrow a tab by the `GET /tasks` filters (same query API, Plan rule 1). With `orderby`
	 * the filter order wins; otherwise the Home order is kept.
	 *
	 * @param array<int, int> $ids     Tab IDs, Home order.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param list<int> $ids
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return list<int>
	 */
	private function filtered( array $ids, $request ): array {
		$args   = $request->get_params();
		$active = false;
		foreach ( self::FILTER_KEYS as $key ) {
			if ( isset( $args[ $key ] ) && '' !== $args[ $key ] && array() !== $args[ $key ] && false !== $args[ $key ] ) {
				$active = true;
			}
		}
		if ( ! $active || array() === $ids ) {
			return $ids;
		}

		unset( $args['archived'], $args['my_tasks'], $args['team'] );

		/** This filter is documented in src/Modules/Plan/Rest/TasksController.php */
		$args = apply_filters( 'eorb_task_query_args', $args, $request );
		if ( ! is_array( $args ) ) {
			$args = $request->get_params();
		}

		$matching = $this->tasks->search_ids( TaskQuery::from_args( $args, get_current_user_id() ), array_column( $this->statuses->all(), 'slug' ) );

		if ( isset( $args['orderby'] ) ) {
			return array_values( array_intersect( $matching, $ids ) );
		}

		return array_values( array_intersect( $ids, $matching ) );
	}

	/**
	 * The end of this week in the site timezone (week starts on `start_of_week`), as UTC.
	 */
	public static function week_end(): string {
		$timezone = wp_timezone();
		$today    = new \DateTimeImmutable( 'today', $timezone );
		$start    = (int) get_option( 'start_of_week', 1 );
		$days     = ( $start - (int) $today->format( 'w' ) + 7 ) % 7;
		$end      = $today->modify( '+' . ( 0 === $days ? 7 : $days ) . ' days' );

		return $end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Prime the post caches of the linked posts.
	 *
	 * @param array<int, Task> $tasks Tasks.
	 */
	private static function prime_posts( array $tasks ): void {
		$post_ids = array_values( array_filter( array_map( static fn( Task $task ): ?int => $task->post_id, $tasks ) ) );
		if ( array() !== $post_ids ) {
			_prime_post_caches( $post_ids, true, true );
		}
	}
}
