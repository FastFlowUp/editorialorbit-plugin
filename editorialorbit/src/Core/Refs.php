<?php
/**
 * Reference IDs: `TSK-{id}` for tasks, `CPN-{id}` for campaigns (EO-PLAN-032).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A reference is the prefix plus the row's auto-increment ID, so numbers come from each
 * table's own sequence and are never reused, even after archive or delete (data-model.md).
 */
final class Refs {

	public const TASK     = 'TSK';
	public const CAMPAIGN = 'CPN';

	/**
	 * Matches a reference, case-insensitive, with surrounding spaces allowed.
	 */
	public const PATTERN = '/^\s*(TSK|CPN)-(\d{1,19})\s*$/i';

	/**
	 * A task's reference.
	 *
	 * @param int $id Task ID.
	 */
	public static function task( int $id ): string {
		return self::TASK . '-' . $id;
	}

	/**
	 * A campaign's reference.
	 *
	 * @param int $id Campaign ID.
	 */
	public static function campaign( int $id ): string {
		return self::CAMPAIGN . '-' . $id;
	}

	/**
	 * A reference with its title, as notification headings show it (R172): `TSK-41 · Pricing
	 * explainer`; just the reference when there is no title.
	 *
	 * @param string $ref   E.g. `TSK-41`.
	 * @param string $title Task or campaign title.
	 */
	public static function heading( string $ref, string $title ): string {
		$title = trim( $title );

		return '' === $title ? $ref : $ref . ' · ' . $title;
	}

	/**
	 * Read a reference.
	 *
	 * @param string $ref E.g. `TSK-42` or `cpn-3`.
	 * @return array{type: 'task'|'campaign', id: int}|null Null when it isn't a reference.
	 */
	public static function parse( string $ref ): ?array {
		if ( 1 !== preg_match( self::PATTERN, $ref, $match ) ) {
			return null;
		}

		$id = (int) $match[2];
		if ( $id <= 0 ) {
			return null;
		}

		return array(
			'type' => self::TASK === strtoupper( $match[1] ) ? 'task' : 'campaign',
			'id'   => $id,
		);
	}
}
