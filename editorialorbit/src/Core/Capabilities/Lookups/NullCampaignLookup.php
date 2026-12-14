<?php
/**
 * Stand-in until the campaigns repository exists: no campaign is ever found.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Every object check on a campaign fails closed while this is bound.
 */
final class NullCampaignLookup implements CampaignLookup {

	/**
	 * Nothing to find yet.
	 *
	 * @param int $id Campaign ID.
	 */
	public function find( int $id ): ?CampaignFacts {
		return null;
	}
}
