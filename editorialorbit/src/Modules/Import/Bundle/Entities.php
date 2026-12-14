<?php
/**
 * The entity files of bundle schema v1 (importer-bundle.md §1, R412).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * All eleven entity files are always in a bundle (R412).
 */
final class Entities {

	public const ALL = array( 'labels', 'fields', 'users', 'teams', 'workflows', 'campaigns', 'tasks', 'history', 'briefs', 'comments', 'assets' );

	/**
	 * Whether a name is a bundle entity.
	 *
	 * @param string $entity Name.
	 */
	public static function is_entity( string $entity ): bool {
		return in_array( $entity, self::ALL, true );
	}
}
