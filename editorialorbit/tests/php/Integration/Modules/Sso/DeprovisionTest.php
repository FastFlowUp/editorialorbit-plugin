<?php
/**
 * Turning off access and handing work on (M6-T21).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sso\Deprovision\UserDeactivator;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Jobs\ReassignWorkJob;
use WP_Application_Passwords;
use WP_Session_Tokens;

/**
 * EO-SSO-013.
 */
final class DeprovisionTest extends SsoTestCase {

	/**
	 * Daniel.
	 *
	 * @var int
	 */
	private int $daniel = 0;

	/**
	 * Set up: Daniel, an Editor linked to the connection.
	 */
	public function set_up(): void {
		parent::set_up();
		$connection   = $this->connection(
			array(
				'default_role' => 'author',
				'group_rules'  => array(
					array(
						'group'    => 'lumen-content-team',
						'role'     => 'editor',
						'team_ids' => array(),
					),
				),
			)
		);
		$this->daniel = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Daniel Okafor',
				'user_email'   => 'daniel@lumen.com',
			)
		);
		( new IdentityLinkRepository() )->insert(
			array(
				'connection_id' => $connection,
				'object_type'   => 'user',
				'external_id'   => 'kc-daniel',
				'local_id'      => $this->daniel,
				'attributes'    => array( 'groups' => array( 'lumen-content-team' ) ),
			)
		);
	}

	/**
	 * A task assigned to Daniel.
	 *
	 * @param string $title       Title.
	 * @param int    $campaign_id Campaign.
	 */
	private function task( string $title, int $campaign_id = 0 ): int {
		return ( new TaskRepository() )->insert(
			array(
				'title'       => $title,
				'status'      => 'draft',
				'assignee_id' => $this->daniel,
				'created_by'  => 1,
				'campaign_id' => $campaign_id > 0 ? $campaign_id : null,
			)
		);
	}

	/**
	 * Put a task in an active run whose current step (assigned to Daniel) belongs to a team.
	 *
	 * @param int $task_id Task.
	 * @param int $team_id Team.
	 */
	private function in_team_step( int $task_id, int $team_id ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixtures.
		$wpdb->insert(
			$wpdb->prefix . 'eorb_steps',
			array(
				'workflow_version_id' => 1,
				'step_key'            => 'legal',
				'name'                => 'Legal review',
				'assignees'           => wp_json_encode(
					array(
						array(
							'type'  => 'team',
							'value' => $team_id,
						),
					)
				),
			)
		);
		$step_id = (int) $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->prefix . 'eorb_workflow_runs',
			array(
				'task_id'             => $task_id,
				'workflow_id'         => 1,
				'workflow_version_id' => 1,
				'status'              => 'active',
				'current_step_id'     => $step_id,
				'started_at'          => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$run_id = (int) $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->prefix . 'eorb_step_runs',
			array(
				'run_id'      => $run_id,
				'step_id'     => $step_id,
				'task_id'     => $task_id,
				'status'      => 'in_progress',
				'assignee_id' => $this->daniel,
			)
		);
		// phpcs:enable

		return (int) $wpdb->insert_id;
	}

	/**
	 * Turn Daniel off and run the hand-over job.
	 *
	 * @param array{type: string, id: int}|null $target Target.
	 * @return array{deactivated: bool, tasks_queued: int}
	 */
	private function turn_off( ?array $target = null ): array {
		$result = $this->container()->get( UserDeactivator::class )->deactivate( $this->daniel, 1, $target );
		$jobs   = $this->container()->get( JobScheduler::class );
		foreach ( $jobs->pending( UserDeactivator::JOB, array( 'user_id' => $this->daniel ), 'sso' ) as $action ) {
			$this->container()->get( ReassignWorkJob::class )->handle( $action['payload'] );
		}
		$jobs->unschedule_matching( UserDeactivator::JOB, array( 'user_id' => $this->daniel ), 'sso' );

		return $result;
	}

	/**
	 * Step team, then campaign owner, then nobody (with one admin notification).
	 *
	 * @covers TC-SSO-013b
	 */
	public function test_fallback_targets(): void {
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$maya     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$legal    = ( new TeamRepository() )->insert( 'Legal', 'legal-' . wp_rand(), '', 1 );
		$campaign = ( new CampaignRepository() )->insert(
			array(
				'title'    => 'Q4',
				'owner_id' => $maya,
			),
			null
		);
		$in_step  = $this->task( 'In a Legal step' );
		$step_run = $this->in_team_step( $in_step, $legal );
		$in_camp  = $this->task( 'In Maya\'s campaign', $campaign );
		$alone    = $this->task( 'On its own' );

		$result = $this->turn_off();

		$this->assertSame( 3, $result['tasks_queued'] );
		$tasks = new TaskRepository();
		$tasks->forget();
		$this->assertNull( $tasks->get( $in_step )->assignee_id );
		global $wpdb;
		$run = $wpdb->get_row( $wpdb->prepare( "SELECT assignee_id, assignee_team_id FROM {$wpdb->prefix}eorb_step_runs WHERE id = %d", $step_run ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$this->assertNull( $run['assignee_id'] );
		$this->assertSame( $legal, (int) $run['assignee_team_id'] );
		$this->assertSame( $maya, $tasks->get( $in_camp )->assignee_id );
		$this->assertNull( $tasks->get( $alone )->assignee_id );

		$unassigned = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_notifications WHERE event_type = 'sso_work_unassigned' AND user_id = %d", $admin ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$this->assertSame( 1, (int) $unassigned );
		$history = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = 'task.reassigned' AND object_id = %d", $in_camp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$this->assertSame( 1, (int) $history );
	}

	/**
	 * Everything goes to the chosen user; one summary notification for them.
	 *
	 * @covers TC-SSO-013
	 */
	public function test_chosen_target_and_summary(): void {
		$lead = self::factory()->user->create( array( 'role' => 'editor' ) );
		$a    = $this->task( 'A' );
		$b    = $this->task( 'B' );

		$this->turn_off(
			array(
				'type' => 'user',
				'id'   => $lead,
			)
		);

		$tasks = new TaskRepository();
		$tasks->forget();
		$this->assertSame( $lead, $tasks->get( $a )->assignee_id );
		$this->assertSame( $lead, $tasks->get( $b )->assignee_id );
		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_notifications WHERE user_id = %d", $lead ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$this->assertSame( 1, (int) $count );
	}

	/**
	 * Roles removed, sessions and app passwords ended, password sign-in refused.
	 *
	 * @covers TC-SSO-013c
	 */
	public function test_turned_off_password_refused(): void {
		wp_set_password( 'correct-horse', $this->daniel );
		WP_Session_Tokens::get_instance( $this->daniel )->create( time() + HOUR_IN_SECONDS );
		WP_Application_Passwords::create_new_application_password( $this->daniel, array( 'name' => 'Importer' ) );

		$this->turn_off();

		$this->assertSame( array(), array_values( get_userdata( $this->daniel )->roles ) );
		$this->assertSame( array(), WP_Session_Tokens::get_instance( $this->daniel )->get_all() );
		$this->assertSame( array(), WP_Application_Passwords::get_user_application_passwords( $this->daniel ) );
		$login = wp_authenticate( get_userdata( $this->daniel )->user_login, 'correct-horse' );
		$this->assertWPError( $login );
		$this->assertStringContainsString( 'turned off', $login->get_error_message() );
		$link = ( new IdentityLinkRepository() )->user_links_for( $this->daniel )[0];
		$this->assertSame( 0, $link['active'] );
	}

	/**
	 * Posts and Activity rows stay with Daniel.
	 *
	 * @covers TC-SSO-013d
	 */
	public function test_nothing_deleted(): void {
		$post    = self::factory()->post->create( array( 'post_author' => $this->daniel ) );
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post,
				'user_id'         => $this->daniel,
			)
		);

		$this->turn_off();

		$this->assertNotFalse( get_userdata( $this->daniel ) );
		$this->assertSame( $this->daniel, (int) get_post( $post )->post_author );
		$this->assertSame( $this->daniel, (int) get_comment( $comment )->user_id );
	}

	/**
	 * On again: role from the rules, tasks stay with their new owner.
	 *
	 * @covers TC-SSO-013e
	 */
	public function test_reactivate(): void {
		$lead = self::factory()->user->create( array( 'role' => 'editor' ) );
		$task = $this->task( 'A' );
		$this->turn_off(
			array(
				'type' => 'user',
				'id'   => $lead,
			)
		);
		$this->sign_in( 'administrator' );

		$response = $this->call( 'POST', '/sso/people/' . $this->daniel . '/reactivate' );

		$this->assertSame( 200, $response->get_status() );
		clean_user_cache( $this->daniel );
		$this->assertSame( array( 'editor' ), array_values( get_userdata( $this->daniel )->roles ) );
		$tasks = new TaskRepository();
		$tasks->forget();
		$this->assertSame( $lead, $tasks->get( $task )->assignee_id );
	}

	/**
	 * Someone who was an administrator gets that back from the administrator turning access on,
	 * whatever the provider's rules say.
	 *
	 * @covers TC-SSO-013g
	 */
	public function test_reactivated_administrator(): void {
		get_userdata( $this->daniel )->set_role( 'administrator' );
		$this->turn_off();
		$this->assertSame( array(), array_values( get_userdata( $this->daniel )->roles ) );

		$this->container()->get( UserDeactivator::class )->reactivate( $this->daniel, 1 );

		clean_user_cache( $this->daniel );
		$this->assertSame( array( 'administrator' ), array_values( get_userdata( $this->daniel )->roles ) );
	}

	/**
	 * The emergency admin can't be turned off; editors can't call the route.
	 *
	 * @covers TC-SSO-013f
	 */
	public function test_emergency_admin_refused(): void {
		$admin = $this->sign_in( 'administrator' );
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $admin ) );

		$response = $this->call( 'POST', '/sso/people/' . $admin . '/deactivate' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_sso_emergency_admin', $response->get_data()['code'] );
		$this->sign_in( 'editor' );
		$this->assertSame( 403, $this->call( 'POST', '/sso/people/' . $this->daniel . '/deactivate' )->get_status() );
	}

	/**
	 * The people list shows who is off.
	 *
	 * @covers TC-SSO-013
	 */
	public function test_people_list(): void {
		$this->turn_off();
		$this->sign_in( 'administrator' );

		$people = $this->call( 'GET', '/sso/people', array( 'status' => 'off' ) )->get_data();

		$this->assertSame( array( $this->daniel ), array_column( $people, 'user_id' ) );
		$this->assertFalse( $people[0]['active'] );
		$this->assertSame( array(), $this->call( 'GET', '/sso/people', array( 'status' => 'active' ) )->get_data() );
	}
}
