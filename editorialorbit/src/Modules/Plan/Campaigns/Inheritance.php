<?php
/**
 * Sub-campaigns inherit members and labels from their parent (EO-PLAN-024).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Rules (R89, data-model.md `inherit_from_parent`):
 *
 * - Reads resolve inheritance at once: while `inherit_from_parent` is on, a sub-campaign's
 *   members and labels are those of the nearest ancestor that doesn't inherit (or the top-level
 *   one), so changes to the parent, and moves to a new parent, apply straight away
 *   (CampaignRepository::inheritance_source(), CampaignLabels::for_many(), `eorb_view_campaign`).
 * - The campaign's own members and labels are kept but not used while it inherits.
 * - Switching inheritance off starts from the values it had: the parent's members and labels
 *   are copied into its own (copy_from_parent()), then the request's own values apply.
 *   Switching it back on uses the parent's values again; the screen asks first.
 * - A sub-campaign that becomes top level while it inherits (moved to the top level, or its
 *   top-level parent deleted with "Move sub-campaigns up a level") keeps the values it had, so
 *   a members-only sub-campaign never opens up by losing its parent.
 */
class Inheritance {

	/**
	 * Storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Labels.
	 *
	 * @var CampaignLabels
	 */
	private CampaignLabels $labels;

	/**
	 * Build the rules.
	 *
	 * @param CampaignRepository $campaigns Storage.
	 * @param CampaignLabels     $labels    Labels.
	 */
	public function __construct( CampaignRepository $campaigns, CampaignLabels $labels ) {
		$this->campaigns = $campaigns;
		$this->labels    = $labels;
	}

	/**
	 * Whether the campaign takes its members and labels from a parent right now.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	public function inherits( Campaign $campaign ): bool {
		return $campaign->inherit_from_parent && null !== $campaign->parent_id;
	}

	/**
	 * Copy what the campaign's parent gives (its effective members and labels) into the
	 * campaign's own values. Does nothing for a top-level campaign.
	 *
	 * @param Campaign $campaign Campaign (with its parent still set).
	 * @param bool     $members  Copy the members.
	 * @param bool     $labels   Copy the labels.
	 */
	public function copy_from_parent( Campaign $campaign, bool $members = true, bool $labels = true ): void {
		$parent = null === $campaign->parent_id ? null : $this->campaigns->get( $campaign->parent_id );
		if ( null === $parent ) {
			return;
		}

		$source = $this->campaigns->inheritance_source( $parent );
		if ( $members ) {
			$this->campaigns->update( $campaign->id, array( 'members' => null === $source->members ? null : Json::encode( $source->members ) ) );
		}
		if ( $labels ) {
			$this->labels->copy( $source->id, $campaign->id );
		}
	}

	/**
	 * Before campaigns lose their parent: those that inherit keep the values they had.
	 *
	 * @param Campaign[] $campaigns Campaigns about to become top level.
	 */
	public function keep_before_top_level( array $campaigns ): void {
		foreach ( $campaigns as $campaign ) {
			if ( $this->inherits( $campaign ) ) {
				$this->copy_from_parent( $campaign );
			}
		}
	}
}
