<?php
/**
 * Object-level meta capabilities, resolved on `map_meta_cap`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities;

use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\StepAssignment;
use EditorialOrbit\Core\Capabilities\Lookups\TaskFacts;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Maps each meta capability to primitives once the object check passes, or to
 * `do_not_allow` when it fails (docs/03-architecture/capabilities.md §3). `$args[0]` is the object ID.
 */
final class MetaCaps {

	public const VIEW_TASK     = 'eorb_view_task';
	public const EDIT_TASK     = 'eorb_edit_task';
	public const ACT_ON_STEP   = 'eorb_act_on_step';
	public const APPROVE_TASK  = 'eorb_approve_task';
	public const VIEW_CAMPAIGN = 'eorb_view_campaign';
	public const REOPEN_RUN    = 'eorb_reopen_run';

	/**
	 * The meta capabilities handled here.
	 *
	 * @var array<string, true>
	 */
	public const HANDLED = array(
		self::VIEW_TASK     => true,
		self::EDIT_TASK     => true,
		self::ACT_ON_STEP   => true,
		self::APPROVE_TASK  => true,
		self::VIEW_CAMPAIGN => true,
		self::REOPEN_RUN    => true,
	);

	private const DENY = array( 'do_not_allow' );

	/**
	 * Task facts source.
	 *
	 * @var TaskLookup
	 */
	private TaskLookup $tasks;

	/**
	 * Campaign facts source.
	 *
	 * @var CampaignLookup
	 */
	private CampaignLookup $campaigns;

	/**
	 * Team membership source.
	 *
	 * @var TeamMembership
	 */
	private TeamMembership $teams;

	/**
	 * Build the mapper.
	 *
	 * @param TaskLookup     $tasks     Task facts source.
	 * @param CampaignLookup $campaigns Campaign facts source.
	 * @param TeamMembership $teams     Team membership source.
	 */
	public function __construct( TaskLookup $tasks, CampaignLookup $campaigns, TeamMembership $teams ) {
		$this->tasks     = $tasks;
		$this->campaigns = $campaigns;
		$this->teams     = $teams;
	}

	/**
	 * Whether a capability is one of the meta capabilities mapped here.
	 *
	 * @param string $cap Capability name.
	 */
	public static function handles( string $cap ): bool {
		return isset( self::HANDLED[ $cap ] );
	}

	/**
	 * The `map_meta_cap` callback.
	 *
	 * @param array<int, string> $caps    Primitive capabilities so far.
	 * @param string             $cap     Capability being checked.
	 * @param int                $user_id  User ID.
	 * @param array<int, mixed>  $args    Extra arguments; `$args[0]` is the object ID.
	 * @return array<int, string>
	 */
	public function map( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! self::handles( $cap ) ) {
			return $caps;
		}

		$object_id = isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		if ( $object_id <= 0 || $user_id <= 0 ) {
			return self::DENY;
		}

		if ( self::VIEW_CAMPAIGN === $cap ) {
			return $this->view_campaign( $user_id, $object_id );
		}

		$task = $this->tasks->find( $object_id );
		if ( null === $task ) {
			return self::DENY;
		}

		switch ( $cap ) {
			case self::VIEW_TASK:
				return $this->can_view_task( $user_id, $task ) ? array( 'eorb_view_plan' ) : self::DENY;
			case self::EDIT_TASK:
				return $this->can_edit_task( $user_id, $task ) ? array( 'eorb_view_plan' ) : self::DENY;
			case self::ACT_ON_STEP:
				return $this->act_on_step( $user_id, $task );
			case self::APPROVE_TASK:
				return $this->approve_task( $user_id, $task );
			case self::REOPEN_RUN:
				return $this->reopen_run( $user_id, $task );
		}

		return self::DENY;
	}

	/**
	 * Plan rule 6: read the linked post, or created the task, or assigned to the task or to
	 * any step of its current run, or `eorb_edit_all_tasks`.
	 *
	 * @param int       $user_id User ID.
	 * @param TaskFacts $task   Task.
	 */
	private function can_view_task( int $user_id, TaskFacts $task ): bool {
		if ( $this->edits_all_tasks( $user_id ) || $this->is_creator_or_assignee( $user_id, $task ) ) {
			return true;
		}

		if ( null !== $task->post_id && user_can( $user_id, 'read_post', $task->post_id ) ) {
			return true;
		}

		foreach ( $task->run_steps as $step ) {
			if ( $this->is_assigned( $user_id, $step, $task ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Linked post: `edit_post`. No post: task creator or assignee. Or `eorb_edit_all_tasks`.
	 *
	 * @param int       $user_id User ID.
	 * @param TaskFacts $task   Task.
	 */
	private function can_edit_task( int $user_id, TaskFacts $task ): bool {
		if ( $this->edits_all_tasks( $user_id ) ) {
			return true;
		}

		if ( null !== $task->post_id ) {
			return user_can( $user_id, 'edit_post', $task->post_id );
		}

		return $this->is_creator_or_assignee( $user_id, $task );
	}

	/**
	 * The current step's assignee (user, team member, role holder, or the task author), or
	 * `eorb_edit_all_tasks`. Being assigned never grants a capability by itself: an approval
	 * step still needs `eorb_approve`.
	 *
	 * @param int       $user_id User ID.
	 * @param TaskFacts $task   Task.
	 * @return array<int, string>
	 */
	private function act_on_step( int $user_id, TaskFacts $task ): array {
		$step = $task->current_step;
		if ( null === $step ) {
			return self::DENY;
		}

		if ( $this->edits_all_tasks( $user_id ) ) {
			return array( 'eorb_edit_all_tasks' );
		}

		if ( ! $this->is_assigned( $user_id, $step, $task ) ) {
			return self::DENY;
		}

		return $step->is_approval ? array( 'eorb_view_plan', 'eorb_approve' ) : array( 'eorb_view_plan' );
	}

	/**
	 * An assigned approver of the current approval step, or an Administrator (`manage_options`)
	 * on any approval step (R90). Never the task creator or the post author, unless they have
	 * `manage_options` (WF rule 6; the action logs `step.self_approved`).
	 *
	 * @param int       $user_id User ID.
	 * @param TaskFacts $task   Task.
	 * @return array<int, string>
	 */
	private function approve_task( int $user_id, TaskFacts $task ): array {
		$step = $task->current_step;
		if ( null === $step || ! $step->is_approval ) {
			return self::DENY;
		}
		if ( ! $this->is_assigned( $user_id, $step, $task ) && ! user_can( $user_id, 'manage_options' ) ) {
			return self::DENY;
		}

		if ( $this->is_own_work( $user_id, $task ) && ! user_can( $user_id, 'manage_options' ) ) {
			return self::DENY;
		}

		return array( 'eorb_approve' );
	}

	/**
	 * The last step's assignee, or `eorb_edit_all_tasks` (EO-WF-022).
	 *
	 * @param int       $user_id User ID.
	 * @param TaskFacts $task   Task.
	 * @return array<int, string>
	 */
	private function reopen_run( int $user_id, TaskFacts $task ): array {
		if ( $this->edits_all_tasks( $user_id ) ) {
			return array( 'eorb_edit_all_tasks' );
		}

		if ( null !== $task->last_step && $this->is_assigned( $user_id, $task->last_step, $task ) ) {
			return array( 'eorb_view_plan' );
		}

		return self::DENY;
	}

	/**
	 * Campaign members (own or inherited), the owner, or `eorb_manage_campaigns`.
	 *
	 * @param int $user_id     User ID.
	 * @param int $campaign_id Campaign ID.
	 * @return array<int, string>
	 */
	private function view_campaign( int $user_id, int $campaign_id ): array {
		$campaign = $this->campaigns->find( $campaign_id );
		if ( null === $campaign ) {
			return self::DENY;
		}

		if ( user_can( $user_id, 'eorb_manage_campaigns' )
			|| $campaign->owner_id === $user_id
			|| in_array( $user_id, $campaign->member_user_ids, true )
			|| array() !== array_intersect( $campaign->member_roles, self::roles_of( $user_id ) )
		) {
			return array( 'eorb_view_plan' );
		}

		return self::DENY;
	}

	/**
	 * Whether the user is the step's assignee.
	 *
	 * @param int            $user_id User ID.
	 * @param StepAssignment $step   Step run.
	 * @param TaskFacts      $task   Task.
	 */
	private function is_assigned( int $user_id, StepAssignment $step, TaskFacts $task ): bool {
		if ( null !== $step->user_id && $step->user_id === $user_id ) {
			return true;
		}

		if ( $step->to_author && $task->created_by === $user_id ) {
			return true;
		}

		if ( null !== $step->team_id && $this->teams->is_member( $user_id, $step->team_id ) ) {
			return true;
		}

		return null !== $step->role && in_array( $step->role, self::roles_of( $user_id ), true );
	}

	/**
	 * Whether the user created the task or is its assignee.
	 *
	 * @param int       $user_id User ID.
	 * @param TaskFacts $task   Task.
	 */
	private function is_creator_or_assignee( int $user_id, TaskFacts $task ): bool {
		return $task->created_by === $user_id || $task->assignee_id === $user_id;
	}

	/**
	 * Whether the user created the task or wrote its linked post.
	 *
	 * @param int       $user_id User ID.
	 * @param TaskFacts $task   Task.
	 */
	private function is_own_work( int $user_id, TaskFacts $task ): bool {
		if ( $task->created_by === $user_id ) {
			return true;
		}

		if ( null === $task->post_id ) {
			return false;
		}

		$post = get_post( $task->post_id );

		return $post instanceof WP_Post && (int) $post->post_author === $user_id;
	}

	/**
	 * Whether the user holds `eorb_edit_all_tasks`.
	 *
	 * @param int $user_id User ID.
	 */
	private function edits_all_tasks( int $user_id ): bool {
		return user_can( $user_id, 'eorb_edit_all_tasks' );
	}

	/**
	 * The user's roles on this site.
	 *
	 * @param int $user_id User ID.
	 * @return list<string>
	 */
	private static function roles_of( int $user_id ): array {
		$user = get_userdata( $user_id );

		return $user instanceof WP_User ? array_values( array_map( 'strval', $user->roles ) ) : array();
	}
}
