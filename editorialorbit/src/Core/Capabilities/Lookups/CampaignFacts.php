<?php
/**
 * The facts about a campaign that `eorb_view_campaign` reads.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Effective members: the lookup resolves inheritance from the parent (EO-PLAN-024).
 */
final class CampaignFacts {

	/**
	 * Build the facts.
	 *
	 * @param int      $id            Campaign ID.
	 * @param int|null $owner_id       Campaign owner (`eorb_campaigns.owner_id`).
	 * @param int[]    $member_user_ids Member users (own or inherited).
	 * @param string[] $member_roles   Member roles (own or inherited).
	 */
	public function __construct(
		public readonly int $id,
		public readonly ?int $owner_id = null,
		public readonly array $member_user_ids = array(),
		public readonly array $member_roles = array()
	) {
	}
}
