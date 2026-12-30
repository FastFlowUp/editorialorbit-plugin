<?php
/**
 * Whose name an import may run in.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * An import works with the capabilities of one person. That is the person who starts it, or
 * someone they manage and who can do no more than they can, so starting an import never gives
 * anyone rights they don't have. WP-CLI may name any user: whoever runs it already controls the
 * site.
 */
final class RunAs {

	/**
	 * Whether a person may start an import that runs as another.
	 *
	 * @param int $actor_id  Who starts it.
	 * @param int $target_id Who it runs as.
	 */
	public static function allowed( int $actor_id, int $target_id ): bool {
		if ( $actor_id <= 0 || $target_id <= 0 ) {
			return false;
		}
		if ( $actor_id === $target_id ) {
			return true;
		}
		$actor  = get_userdata( $actor_id );
		$target = get_userdata( $target_id );
		if ( ! $actor instanceof WP_User || ! $target instanceof WP_User
			|| ! user_can( $actor, 'edit_user', $target_id ) || ! user_can( $actor, 'promote_user', $target_id )
			|| ( is_multisite() && is_super_admin( $target_id ) && ! is_super_admin( $actor_id ) )
		) {
			return false;
		}
		if ( is_multisite() && is_super_admin( $actor_id ) ) {
			return true;
		}
		foreach ( array_keys( array_filter( $target->allcaps ) ) as $cap ) {
			// A role's name is listed among its holder's capabilities; it gives nothing itself.
			if ( ! in_array( $cap, $target->roles, true ) && ! $actor->has_cap( (string) $cap ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- each capability the target has.
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a stored run may still go on: the person who started it, and their right to act as
	 * the other one, are checked again before every batch.
	 *
	 * @param ImportRun $run        Run.
	 * @param string    $capability Capability an import needs.
	 */
	public static function still_allowed( ImportRun $run, string $capability ): bool {
		return 'cli' === $run->origin
			|| ( user_can( $run->created_by, $capability ) && self::allowed( $run->created_by, $run->run_as_user_id ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the import capability.
	}
}
