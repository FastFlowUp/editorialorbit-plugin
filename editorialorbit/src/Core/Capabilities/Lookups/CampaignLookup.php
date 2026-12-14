<?php
/**
 * Finds the facts about a campaign for the meta capabilities.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by the campaigns repository; bound in the container as CampaignLookup::class.
 */
interface CampaignLookup {

	/**
	 * The campaign's facts, or null when it doesn't exist.
	 *
	 * @param int $id Campaign ID.
	 */
	public function find( int $id ): ?CampaignFacts;
}
