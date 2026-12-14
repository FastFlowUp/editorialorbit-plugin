<?php
/**
 * Finds, links or creates the WordPress user for a provider identity (EO-SSO-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Identity;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Order: link by the provider's stable ID → an existing user with the same verified email in an
 * allowed domain (never an administrator) → a new account when Create accounts on first sign-in
 * is on. `decide()` writes nothing (test sign-in); `apply()` carries the decision out.
 *
 * @phpstan-type Decision array{action: string, user_id: int, reason: string, link_id: int}
 */
class IdentityResolver {

	/**
	 * Links.
	 *
	 * @var IdentityLinkRepository
	 */
	private IdentityLinkRepository $links;

	/**
	 * Accounts.
	 *
	 * @var UserProvisioner
	 */
	private UserProvisioner $provisioner;

	/**
	 * Log.
	 *
	 * @var SsoLog
	 */
	private SsoLog $log;

	/**
	 * Build.
	 *
	 * @param IdentityLinkRepository $links       Links.
	 * @param UserProvisioner        $provisioner Accounts.
	 * @param SsoLog                 $log         Log.
	 */
	public function __construct( IdentityLinkRepository $links, UserProvisioner $provisioner, SsoLog $log ) {
		$this->links       = $links;
		$this->provisioner = $provisioner;
		$this->log         = $log;
	}

	/**
	 * What would happen: `existing`, `link`, `create` or `refuse` (with a reason code).
	 *
	 * @param Connection $connection Connection.
	 * @param Attributes $attributes Attributes.
	 * @return Decision
	 */
	public function decide( Connection $connection, Attributes $attributes ): array {
		if ( '' === $attributes->external_id ) {
			return self::decision( 'refuse', 0, 'idp_error' );
		}

		$link = $this->links->find_user( $connection->link_id(), $attributes->external_id );
		if ( null !== $link && $link['local_id'] > 0 && false !== get_userdata( $link['local_id'] ) ) {
			return self::decision( 'existing', $link['local_id'], '', $link['id'] );
		}

		$domain  = $attributes->email_domain();
		$allowed = $connection->allowed_domains();
		$owner   = '' !== $attributes->email ? email_exists( $attributes->email ) : false;

		if ( false !== $owner ) {
			if ( ! $attributes->email_verified ) {
				return self::decision( 'refuse', 0, 'email_not_verified' );
			}
			$user = get_userdata( (int) $owner );
			if (
				false === $user
				|| array() === $allowed
				|| ! in_array( $domain, $allowed, true )
				|| in_array( 'administrator', (array) $user->roles, true )
				|| ( is_multisite() && is_super_admin( (int) $owner ) )
				|| null !== $this->links->find_user_by_local( $connection->link_id(), (int) $owner )
			) {
				return self::decision( 'refuse', 0, 'email_in_use' );
			}

			return self::decision( 'link', (int) $owner, '' );
		}

		if ( '' === $attributes->email ) {
			return self::decision( 'refuse', 0, 'no_account' );
		}
		if ( array() !== $allowed && ! in_array( $domain, $allowed, true ) ) {
			return self::decision( 'refuse', 0, 'domain_not_allowed' );
		}
		if ( ! $connection->jit_enabled() ) {
			return self::decision( 'refuse', 0, 'no_account' );
		}
		if ( ! $attributes->email_verified ) {
			return self::decision( 'refuse', 0, 'email_not_verified' );
		}

		return self::decision( 'create', 0, '' );
	}

	/**
	 * Carry a decision out: link or create, then refresh the profile and link attributes.
	 *
	 * @param Connection $connection Connection.
	 * @param Attributes $attributes Attributes.
	 * @param string     $source     `sso` or `scim`.
	 * @param string     $role       Role for a new account.
	 * @return Decision With `user_id` set (or `refuse`).
	 */
	public function apply( Connection $connection, Attributes $attributes, string $source = 'sso', string $role = '' ): array {
		$decision = $this->decide( $connection, $attributes );
		$actor    = 'scim' === $source ? SsoLog::ACTOR_SCIM : SsoLog::ACTOR_PROVIDER;

		if ( 'refuse' === $decision['action'] ) {
			return $decision;
		}

		if ( 'create' === $decision['action'] ) {
			try {
				$user_id = $this->provisioner->create( $attributes, $role );
			} catch ( Throwable $error ) {
				return self::decision( 'refuse', 0, 'no_account' );
			}
			$link_id = $this->insert_link( $connection, $attributes, $user_id, $source );
			$this->log->log(
				'scim' === $source ? 'scim.user_created' : 'sso.user_created',
				$user_id,
				array( 'connection' => $connection->slug() ),
				array(
					'object_type' => 'scim' === $source ? 'scim' : 'sso',
					'actor_id'    => 0,
					'actor_label' => $actor,
				)
			);
			$user = get_userdata( $user_id );
			if ( false !== $user ) {
				/**
				 * Fires after an account is created by single sign-on or SCIM.
				 *
				 * @param \WP_User $user   User.
				 * @param string   $source `sso` or `scim`.
				 */
				do_action( 'eorb_sso_user_provisioned', $user, $source );
			}

			return self::decision( 'create', $user_id, '', $link_id );
		}

		if ( 'link' === $decision['action'] ) {
			$link_id = $this->insert_link( $connection, $attributes, $decision['user_id'], $source );
			$this->log->log(
				'sso.user_linked',
				$decision['user_id'],
				array( 'connection' => $connection->slug() ),
				array(
					'actor_id'    => 0,
					'actor_label' => $actor,
				)
			);
			$this->refresh( $connection, $attributes, $decision['user_id'], $link_id, $source );

			return self::decision( 'link', $decision['user_id'], '', $link_id );
		}

		$this->refresh( $connection, $attributes, $decision['user_id'], $decision['link_id'], $source );

		return $decision;
	}

	/**
	 * Update the profile and the link's stored attributes.
	 *
	 * @param Connection $connection Connection.
	 * @param Attributes $attributes Attributes.
	 * @param int        $user_id    User.
	 * @param int        $link_id    Link.
	 * @param string     $source     `sso` or `scim`.
	 */
	public function refresh( Connection $connection, Attributes $attributes, int $user_id, int $link_id, string $source = 'sso' ): void {
		$result = $this->provisioner->update_profile( $user_id, $attributes );
		$link   = $this->links->find( $link_id );
		if ( null !== $link ) {
			$this->links->update(
				$link_id,
				array(
					'attributes'   => array_merge( $link['attributes'], $attributes->to_link_attributes() ),
					'email'        => '' !== $attributes->email ? $attributes->email : $link['email'],
					'display_name' => $attributes->name(),
				)
			);
		}
		if ( array() !== $result['changed'] || $result['clash'] ) {
			$this->log->log(
				'scim' === $source ? 'scim.user_updated' : 'sso.user_updated',
				$user_id,
				array(
					'connection'  => $connection->slug(),
					'changed'     => $result['changed'],
					'email_clash' => $result['clash'],
				),
				array(
					'object_type' => 'scim' === $source ? 'scim' : 'sso',
					'actor_id'    => 0,
					'actor_label' => 'scim' === $source ? SsoLog::ACTOR_SCIM : SsoLog::ACTOR_PROVIDER,
				)
			);
		}
	}

	/**
	 * Insert a `user` link.
	 *
	 * @param Connection $connection Connection.
	 * @param Attributes $attributes Attributes.
	 * @param int        $user_id    User.
	 * @param string     $source     Source.
	 */
	private function insert_link( Connection $connection, Attributes $attributes, int $user_id, string $source ): int {
		return $this->links->insert(
			array(
				'connection_id'  => $connection->link_id(),
				'object_type'    => 'user',
				'external_id'    => $attributes->external_id,
				'local_id'       => $user_id,
				'email'          => $attributes->email,
				'display_name'   => $attributes->name(),
				'source'         => $source,
				'active'         => 1,
				'attributes'     => $attributes->to_link_attributes(),
				'provisioned_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * A decision.
	 *
	 * @param string $action  Action.
	 * @param int    $user_id User.
	 * @param string $reason  Reason.
	 * @param int    $link_id Link.
	 * @return Decision
	 */
	private static function decision( string $action, int $user_id, string $reason, int $link_id = 0 ): array {
		return array(
			'action'  => $action,
			'user_id' => $user_id,
			'reason'  => $reason,
			'link_id' => $link_id,
		);
	}
}
