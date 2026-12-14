<?php
/**
 * Campaign roll-ups: figures across a campaign and all its sub-campaigns (EO-PLAN-020).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

defined( 'ABSPATH' ) || exit;

/**
 * For each campaign: `own` (tasks linked directly to it) and `rollup` (its tasks and those of
 * every live descendant, each task once even when linked at several levels), both with task
 * counts by status, percent published, overdue, on-time rate and a date range; plus the
 * progress bar from the roll-up. The roll-up's date range runs from the earliest start to the
 * latest end across the subtree. One task read covers every campaign asked for.
 *
 * @phpstan-import-type Stats from CampaignProgress
 * @phpstan-import-type Progress from CampaignProgress
 * @phpstan-type Range array{start: string|null, end: string|null}
 * @phpstan-type Figures array{own: array<string, mixed>, rollup: array<string, mixed>, progress: Progress}
 */
class Rollup {

	/**
	 * Storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Build the roll-up.
	 *
	 * @param CampaignRepository $campaigns Storage.
	 */
	public function __construct( CampaignRepository $campaigns ) {
		$this->campaigns = $campaigns;
	}

	/**
	 * Figures for several campaigns.
	 *
	 * @param Campaign[] $campaigns Campaigns to count.
	 * @param Campaign[] $all       Every live campaign (for the subtrees).
	 * @return array<int, Figures> By campaign ID.
	 */
	public function for_many( array $campaigns, array $all ): array {
		$subtree = array();
		$wanted  = array();
		foreach ( $campaigns as $campaign ) {
			$subtree[ $campaign->id ] = self::subtree_ids( $campaign, $all );
			$wanted                   = array_merge( $wanted, $subtree[ $campaign->id ] );
		}

		$rows     = $this->campaigns->task_rows( array_values( array_unique( $wanted ) ) );
		$timezone = wp_timezone();
		$by_id    = array();
		foreach ( $all as $item ) {
			$by_id[ $item->id ] = $item;
		}

		$out = array();
		foreach ( $campaigns as $campaign ) {
			$own    = CampaignProgress::stats( $rows, array( $campaign->id ), $timezone );
			$rollup = CampaignProgress::stats( $rows, $subtree[ $campaign->id ], $timezone );

			$out[ $campaign->id ] = array(
				'own'      => $own + array(
					'date_range' => array(
						'start' => $campaign->start_date,
						'end'   => $campaign->end_date,
					),
				),
				'rollup'   => $rollup + array( 'date_range' => self::date_range( $campaign, $subtree[ $campaign->id ], $by_id ) ),
				'progress' => CampaignProgress::progress( $rollup ),
			);
		}

		return $out;
	}

	/**
	 * The campaign and its live descendants.
	 *
	 * @param Campaign   $campaign Campaign.
	 * @param Campaign[] $all      Every live campaign.
	 * @return list<int>
	 */
	public static function subtree_ids( Campaign $campaign, array $all ): array {
		$ids = array( $campaign->id );
		foreach ( $all as $item ) {
			if ( $item->id !== $campaign->id && str_starts_with( $item->path, $campaign->path ) ) {
				$ids[] = $item->id;
			}
		}

		return $ids;
	}

	/**
	 * Earliest start and latest end across the subtree (EO-PLAN-020).
	 *
	 * @param Campaign             $campaign Campaign.
	 * @param int[]                $ids      Subtree IDs.
	 * @param array<int, Campaign> $by_id    Live campaigns by ID.
	 * @return Range
	 */
	public static function date_range( Campaign $campaign, array $ids, array $by_id ): array {
		$start = $campaign->start_date;
		$end   = $campaign->end_date;
		foreach ( $ids as $id ) {
			$item = $by_id[ $id ] ?? null;
			if ( null === $item ) {
				continue;
			}
			if ( null !== $item->start_date && ( null === $start || $item->start_date < $start ) ) {
				$start = $item->start_date;
			}
			if ( null !== $item->end_date && ( null === $end || $item->end_date > $end ) ) {
				$end = $item->end_date;
			}
		}

		return array(
			'start' => $start,
			'end'   => $end,
		);
	}

	/**
	 * Whether a campaign's dates fall outside its parent's: a warning, never a block
	 * (EO-PLAN-021). Dates are stored as they are; this is computed on every read.
	 *
	 * @param Campaign      $campaign        Campaign.
	 * @param Campaign|null $parent_campaign Its parent.
	 */
	public static function outside( Campaign $campaign, ?Campaign $parent_campaign ): bool {
		if ( null === $parent_campaign ) {
			return false;
		}

		if ( null !== $parent_campaign->start_date && null !== $campaign->start_date && $campaign->start_date < $parent_campaign->start_date ) {
			return true;
		}

		return null !== $parent_campaign->end_date && null !== $campaign->end_date && $campaign->end_date > $parent_campaign->end_date;
	}
}
