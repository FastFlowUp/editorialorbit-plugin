<?php
/**
 * Turns a person's access off and back on (EO-SSO-013, SSO rules 3 and 4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Deprovision;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\GroupMapper;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_Application_Passwords;
use WP_Session_Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Off: roles removed (kept in user meta `eorb_sso_deactivated`), every session and app password
 * ended, links marked inactive, open work queued for hand-over. Nothing is deleted. On: the
 * role comes back from group rules (or the roles it had before), work stays where it went.
 * The emergency admin is never turned off.
 */
class UserDeactivator {

	public const META = 'eorb_sso_deactivated';
	public const JOB  = 'eorb_sso_reassign_work';

	/**
	 * Collaborators.
	 *
	 * @var array{settings: SsoSettings, links: IdentityLinkRepository, connections: ConnectionResolver, groups: EffectiveGroups, mapper: GroupMapper, work: WorkRepository, log: SsoLog, jobs: JobScheduler|null}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param SsoSettings            $settings    Settings.
	 * @param IdentityLinkRepository $links       Links.
	 * @param ConnectionResolver     $connections Connections.
	 * @param EffectiveGroups        $groups      Groups.
	 * @param GroupMapper            $mapper      Rules.
	 * @param WorkRepository         $work        Open work.
	 * @param SsoLog                 $log         Log.
	 * @param JobScheduler|null      $jobs        Jobs.
	 */
	public function __construct( SsoSettings $settings, IdentityLinkRepository $links, ConnectionResolver $connections, EffectiveGroups $groups, GroupMapper $mapper, WorkRepository $work, SsoLog $log, ?JobScheduler $jobs ) {
		$this->deps = array(
			'settings'    => $settings,
			'links'       => $links,
			'connections' => $connections,
			'groups'      => $groups,
			'mapper'      => $mapper,
			'work'        => $work,
			'log'         => $log,
			'jobs'        => $jobs,
		);
	}

	/**
	 * Turn access off.
	 *
	 * @param int        $user_id     User.
	 * @param string     $source      `scim` or `manual`.
	 * @param int        $actor       Who (0 for the provider).
	 * @param array|null $reassign_to `{type, id}` for this hand-over; the setting when null.
	 * @phpstan-param array{type: string, id: int}|null $reassign_to
	 * @return array{deactivated: bool, tasks_queued: int}
	 * @throws RestError `403 eorb_sso_emergency_admin`; `404 eorb_not_found`.
	 */
	public function deactivate( int $user_id, string $source, int $actor = 0, ?array $reassign_to = null ): array {
		if ( $this->deps['settings']->is_emergency_admin( $user_id ) ) {
			throw new RestError( 'eorb_sso_emergency_admin', esc_html__( 'The emergency admin can\'t be turned off.', 'editorialorbit' ), 403 );
		}
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			throw new RestError( 'eorb_not_found', esc_html__( 'This person doesn\'t exist.', 'editorialorbit' ), 404 );
		}
		if ( SignInFinisher::is_turned_off( $user_id ) ) {
			return array(
				'deactivated'  => true,
				'tasks_queued' => 0,
			);
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		update_user_meta(
			$user_id,
			self::META,
			array(
				'at'           => $now,
				'by'           => $actor,
				'source'       => $source,
				'roles_before' => array_values( (array) $user->roles ),
			)
		);
		$user->set_role( '' );
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		if ( class_exists( WP_Application_Passwords::class ) ) {
			WP_Application_Passwords::delete_all_application_passwords( $user_id );
		}
		foreach ( $this->deps['links']->user_links_for( $user_id ) as $link ) {
			$this->deps['links']->update(
				$link['id'],
				array(
					'active'         => 0,
					'deactivated_at' => $now,
				)
			);
		}

		$queued = $this->deps['work']->count_open( $user_id ) + count( $this->deps['work']->owned_campaigns( $user_id ) );
		$this->deps['log']->log(
			'sso.user_deactivated',
			$user_id,
			array(
				'source' => $source,
				'by'     => 'scim' === $source ? SsoLog::ACTOR_SCIM : $actor,
				'name'   => (string) $user->display_name,
			),
			'scim' === $source
				? array(
					'actor_id'    => 0,
					'actor_label' => SsoLog::ACTOR_SCIM,
				)
				: array( 'actor_id' => $actor )
		);

		/**
		 * Fires after a person's access is turned off.
		 *
		 * @param int    $user_id User.
		 * @param string $source  `scim` or `manual`.
		 */
		do_action( 'eorb_sso_user_deactivated', $user_id, $source );

		if ( $queued > 0 ) {
			$payload = array(
				'user_id'     => $user_id,
				'reassign_to' => $reassign_to,
			);
			$jobs    = $this->deps['jobs'];
			if ( null !== $jobs && $jobs->is_ready() ) {
				$jobs->enqueue_async( self::JOB, $payload, 'sso' );
			} else {
				do_action( 'eorb_sso_reassign_work', $payload );
			}
		}

		return array(
			'deactivated'  => true,
			'tasks_queued' => $queued,
		);
	}

	/**
	 * Turn access back on.
	 *
	 * @param int    $user_id User.
	 * @param string $source  `scim` or `manual`.
	 * @param int    $actor   Who.
	 * @return array{reactivated: bool, role: string}
	 * @throws RestError `404 eorb_not_found`.
	 */
	public function reactivate( int $user_id, string $source, int $actor = 0 ): array {
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			throw new RestError( 'eorb_not_found', esc_html__( 'This person doesn\'t exist.', 'editorialorbit' ), 404 );
		}
		$meta = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $meta ) || array() === $meta ) {
			return array(
				'reactivated' => true,
				'role'        => (string) ( $user->roles[0] ?? '' ),
			);
		}
		delete_user_meta( $user_id, self::META );

		$applied = false;
		foreach ( $this->deps['links']->user_links_for( $user_id ) as $link ) {
			$this->deps['links']->update(
				$link['id'],
				array(
					'active'         => 1,
					'deactivated_at' => null,
				)
			);
			$connection = $this->deps['connections']->by_link_id( $link['connection_id'] );
			if ( null === $connection || $applied ) {
				continue;
			}
			$groups = $this->deps['groups']->for_user( $connection, $user_id );
			$this->deps['mapper']->apply( $connection, $user_id, $groups, true );
			$applied = true;
		}
		clean_user_cache( $user_id );
		$user = get_userdata( $user_id );
		if ( false !== $user && ! $applied ) {
			foreach ( (array) ( $meta['roles_before'] ?? array() ) as $index => $role ) {
				if ( 0 === $index ) {
					$user->set_role( (string) $role );
				} else {
					$user->add_role( (string) $role );
				}
			}
		}
		$user = get_userdata( $user_id );
		$role = false === $user ? '' : (string) ( array_values( (array) $user->roles )[0] ?? '' );

		$this->deps['log']->log(
			'sso.user_reactivated',
			$user_id,
			array(
				'source' => $source,
				'role'   => $role,
			),
			'scim' === $source
				? array(
					'actor_id'    => 0,
					'actor_label' => SsoLog::ACTOR_SCIM,
				)
				: array( 'actor_id' => $actor )
		);

		return array(
			'reactivated' => true,
			'role'        => $role,
		);
	}
}
