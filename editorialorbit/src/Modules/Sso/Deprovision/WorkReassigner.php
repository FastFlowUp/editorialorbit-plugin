<?php
/**
 * Hands a turned-off person's open work on (EO-SSO-013, sso.md §3.5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Deprovision;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Target per task: "Give their open work to" (a user or a team) → the current step's team →
 * the campaign owner → nobody. Tasks keep their history ("Reassigned from {name} because their
 * access was turned off"); each new owner gets one summary notification; leftovers go to the
 * admins in one `sso_work_unassigned`. Campaigns the person owns move to a user target, or to
 * nobody when there's no user target (a team can't own a campaign).
 *
 * @phpstan-type Target array{type: string, id: int}
 */
class WorkReassigner {

	/**
	 * Collaborators.
	 *
	 * @var array{work: WorkRepository, tasks: TaskRepository, steps: StepRunRepository, campaigns: CampaignRepository, teams: TeamRepository, settings: SsoSettings, log: SsoLog, activity: ActivityLogger|null, notifier: Notifier|null}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param WorkRepository      $work      Open work.
	 * @param TaskRepository      $tasks     Tasks.
	 * @param StepRunRepository   $steps     Step runs.
	 * @param CampaignRepository  $campaigns Campaigns.
	 * @param TeamRepository      $teams     Teams.
	 * @param SsoSettings         $settings  Settings.
	 * @param SsoLog              $log       Log.
	 * @param ActivityLogger|null $activity  Task history.
	 * @param Notifier|null       $notifier  Notifications.
	 */
	public function __construct( WorkRepository $work, TaskRepository $tasks, StepRunRepository $steps, CampaignRepository $campaigns, TeamRepository $teams, SsoSettings $settings, SsoLog $log, ?ActivityLogger $activity, ?Notifier $notifier ) {
		$this->deps = array(
			'work'      => $work,
			'tasks'     => $tasks,
			'steps'     => $steps,
			'campaigns' => $campaigns,
			'teams'     => $teams,
			'settings'  => $settings,
			'log'       => $log,
			'activity'  => $activity,
			'notifier'  => $notifier,
		);
	}

	/**
	 * Reassign everything open of a person.
	 *
	 * @param int        $user_id     Turned-off person.
	 * @param array|null $reassign_to `{type: user|team, id}` from the request; the setting when null.
	 * @param int        $actor       The administrator who turned access off.
	 * @phpstan-param Target|null $reassign_to
	 * @return array{reassigned: array<string, int>, unassigned: list<int>, campaigns: int}
	 */
	public function run( int $user_id, ?array $reassign_to = null, int $actor = 0 ): array {
		$work    = $this->deps['work'];
		$user    = get_userdata( $user_id );
		$name    = false === $user ? (string) $user_id : (string) $user->display_name;
		$default = $reassign_to ?? $this->deps['settings']->reassign_to();
		if ( null !== $default && 'user' === $default['type'] && ( $default['id'] === $user_id || false === get_userdata( $default['id'] ) ) ) {
			$default = null;
		}

		$tasks = array();
		foreach ( $work->open_tasks( $user_id ) as $task ) {
			$tasks[ $task['id'] ] = $task;
		}
		$steps_by_task = array();
		foreach ( $work->open_step_runs( $user_id ) as $step ) {
			$steps_by_task[ $step['task_id'] ][] = $step;
			if ( ! isset( $tasks[ $step['task_id'] ] ) ) {
				$facts                     = $this->deps['tasks']->get( $step['task_id'] );
				$tasks[ $step['task_id'] ] = array(
					'id'          => $step['task_id'],
					'title'       => null === $facts ? '' : (string) $facts->title,
					'campaign_id' => null === $facts ? 0 : (int) $facts->campaign_id,
					'step_only'   => true,
				);
			}
		}

		$counts     = array();
		$by_target  = array();
		$unassigned = array();
		foreach ( $tasks as $task_id => $task ) {
			$target = $this->target_for( $task, $default, $user_id );
			/**
			 * Filters where a turned-off person's open task goes.
			 *
			 * @param array|null $target  `{type: user|team, id}` or null (unassigned).
			 * @param int        $user_id Turned-off person.
			 * @param array      $item    `{id, title, campaign_id}`.
			 */
			$filtered = apply_filters( 'eorb_sso_reassign_target', $target, $user_id, $task );
			$target   = is_array( $filtered ) && in_array( $filtered['type'] ?? '', array( 'user', 'team' ), true ) && (int) ( $filtered['id'] ?? 0 ) > 0
				? array(
					'type' => (string) $filtered['type'],
					'id'   => (int) $filtered['id'],
				)
				: null;

			try {
				$this->move_task( $task, $steps_by_task[ $task_id ] ?? array(), $target, $user_id, $name, $actor );
			} catch ( Throwable $error ) {
				$target = null;
			}

			if ( null === $target ) {
				$unassigned[] = $task_id;
				continue;
			}
			$key               = $target['type'] . ':' . $target['id'];
			$counts[ $key ]    = ( $counts[ $key ] ?? 0 ) + 1;
			$by_target[ $key ] = $target;
		}

		$campaigns = 0;
		foreach ( $work->owned_campaigns( $user_id ) as $campaign_id ) {
			$owner = null !== $default && 'user' === $default['type'] ? $default['id'] : null;
			try {
				$this->deps['campaigns']->update( $campaign_id, array( 'owner_id' => $owner ) );
				++$campaigns;
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}

		$this->notify( $by_target, $counts, $name, $actor );
		$this->notify_unassigned( $unassigned, $tasks, $name, $user_id );

		$this->deps['log']->log(
			'sso.tasks_reassigned',
			$user_id,
			array(
				'counts'     => $counts,
				'unassigned' => count( $unassigned ),
				'campaigns'  => $campaigns,
			),
			array( 'actor_id' => $actor )
		);

		return array(
			'reassigned' => $counts,
			'unassigned' => $unassigned,
			'campaigns'  => $campaigns,
		);
	}

	/**
	 * Where a task goes before the filter.
	 *
	 * @param array<string, mixed> $task    Task.
	 * @param array|null           $chosen The chosen target.
	 * @param int                  $user_id Turned-off person.
	 * @phpstan-param Target|null $chosen
	 * @return Target|null
	 */
	private function target_for( array $task, ?array $chosen, int $user_id ): ?array {
		if ( null !== $chosen ) {
			return $chosen;
		}
		$team = $this->deps['work']->current_step_team( (int) $task['id'] );
		if ( $team > 0 && null !== $this->deps['teams']->find( $team ) ) {
			return array(
				'type' => 'team',
				'id'   => $team,
			);
		}
		$owner = $this->deps['work']->campaign_owner( (int) $task['campaign_id'] );
		if ( $owner > 0 && $owner !== $user_id && false !== get_userdata( $owner ) ) {
			return array(
				'type' => 'user',
				'id'   => $owner,
			);
		}

		return null;
	}

	/**
	 * Move one task and its current steps.
	 *
	 * @param array<string, mixed>           $task    Task.
	 * @param array<int, array<string, int>> $steps   The person's current step runs on it.
	 * @param array|null                     $target  Target.
	 * @param int                            $user_id Turned-off person.
	 * @param string                         $name    Their name.
	 * @param int                            $actor   Who turned access off.
	 * @phpstan-param Target|null $target
	 */
	private function move_task( array $task, array $steps, ?array $target, int $user_id, string $name, int $actor ): void {
		$new_user = null !== $target && 'user' === $target['type'] ? $target['id'] : null;
		$new_team = null !== $target && 'team' === $target['type'] ? $target['id'] : null;

		if ( empty( $task['step_only'] ) ) {
			$this->deps['tasks']->update( (int) $task['id'], array( 'assignee_id' => $new_user ) );
		}
		foreach ( $steps as $step ) {
			$this->deps['steps']->update(
				$step['id'],
				array(
					'assignee_id'      => $new_user,
					'assignee_team_id' => null !== $new_team ? $new_team : ( $step['assignee_team_id'] > 0 ? $step['assignee_team_id'] : null ),
				)
			);
		}

		$this->deps['activity']?->log(
			'task.reassigned',
			'task',
			(int) $task['id'],
			array(
				'actor_id' => $actor,
				'before'   => array( 'assignee_id' => $user_id ),
				'after'    => array(
					'assignee_id'      => $new_user,
					'assignee_team_id' => $new_team,
				),
				'meta'     => array(
					'reason'  => 'access_turned_off',
					/* translators: %s: person's name. */
					'summary' => sprintf( __( 'Reassigned from %s because their access was turned off', 'editorialorbit' ), $name ),
				),
			)
		);
	}

	/**
	 * One summary notification per new owner (team: each member).
	 *
	 * @param array<string, array{type: string, id: int}> $targets Targets.
	 * @param array<string, int>                          $counts  Tasks per target.
	 * @param string                                      $name    Turned-off person's name.
	 * @param int                                         $actor   Who turned access off.
	 */
	private function notify( array $targets, array $counts, string $name, int $actor ): void {
		$notifier = $this->deps['notifier'];
		if ( null === $notifier ) {
			return;
		}
		$admin = $actor > 0 ? get_userdata( $actor ) : false;
		$by    = false === $admin ? __( 'An administrator', 'editorialorbit' ) : (string) $admin->display_name;
		foreach ( $targets as $key => $target ) {
			$recipients = 'user' === $target['type'] ? array( $target['id'] ) : $this->deps['teams']->member_ids( $target['id'] );
			if ( array() === $recipients ) {
				continue;
			}
			$notifier->notify(
				'assigned',
				$recipients,
				array(
					'actor_id' => 0,
					'link'     => 'admin.php?page=eorb-plan',
					'vars'     => array(
						/* translators: 1: number of tasks, 2: person's name. */
						'task'  => sprintf( _n( '%1$d task from %2$s', '%1$d tasks from %2$s', $counts[ $key ], 'editorialorbit' ), $counts[ $key ], $name ),
						'step'  => __( 'their access was turned off', 'editorialorbit' ),
						'actor' => $by,
					),
				)
			);
		}
	}

	/**
	 * `sso_work_unassigned` to admins, once per turned-off person.
	 *
	 * @param array<int, int>                  $task_ids Unassigned tasks.
	 * @param array<int, array<string, mixed>> $tasks    Tasks by ID.
	 * @param string                           $name     Person's name.
	 * @param int                              $user_id  Person.
	 */
	private function notify_unassigned( array $task_ids, array $tasks, string $name, int $user_id ): void {
		$notifier = $this->deps['notifier'];
		if ( null === $notifier || array() === $task_ids ) {
			return;
		}
		$titles = array();
		foreach ( $task_ids as $task_id ) {
			$titles[] = (string) ( $tasks[ $task_id ]['title'] ?? '#' . $task_id );
		}
		$notifier->notify(
			'sso_work_unassigned',
			$notifier->users_with_capability( 'eorb_manage_sso' ),
			array(
				'actor_id'    => 0,
				'capability'  => 'eorb_manage_sso',
				'object_type' => 'user',
				'object_id'   => $user_id,
				'link'        => 'admin.php?page=eorb-plan',
				'vars'        => array(
					'n'       => (string) count( $task_ids ),
					'person'  => $name,
					'details' => implode( "\n", $titles ),
				),
			)
		);
	}
}
