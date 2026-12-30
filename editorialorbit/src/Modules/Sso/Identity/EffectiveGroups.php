<?php
/**
 * A person's groups: from this sign-in, else as their last sign-in sent them.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Identity;

use EditorialOrbit\Modules\Sso\Connections\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Effective groups, as sso.md §4 describes them.
 */
class EffectiveGroups {

	/**
	 * Links.
	 *
	 * @var IdentityLinkRepository
	 */
	private IdentityLinkRepository $links;

	/**
	 * Build.
	 *
	 * @param IdentityLinkRepository $links Links.
	 */
	public function __construct( IdentityLinkRepository $links ) {
		$this->links = $links;
	}

	/**
	 * Groups for a user.
	 *
	 * @param Connection      $connection Connection.
	 * @param int             $user_id    User (0 when not linked yet).
	 * @param Attributes|null $attributes This sign-in's attributes.
	 * @return list<string>
	 */
	public function for_user( Connection $connection, int $user_id, ?Attributes $attributes = null ): array {
		if ( null !== $attributes ) {
			return $attributes->groups;
		}
		$link = $user_id > 0 ? $this->links->find_user_by_local( $connection->link_id(), $user_id ) : null;

		return null === $link ? array() : array_values( array_map( 'strval', (array) ( $link['attributes']['groups'] ?? array() ) ) );
	}
}
