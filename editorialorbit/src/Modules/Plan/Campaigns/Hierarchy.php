<?php
/**
 * Sub-campaigns: move a campaign to a new parent and delete a parent (EO-PLAN-012,
 * EO-PLAN-022, EO-PLAN-023).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Rules (rest-api.md §3, Plan rule 13):
 *
 * - Nesting is at most 5 levels (`depth` 0–4) and never cyclic. A move takes the whole
 *   subtree; it is refused with `400 eorb_campaign_cycle` when the target is the campaign or
 *   one of its descendants, and with `400 eorb_campaign_depth` (naming the deepest branch in
 *   `data.deepest`) when any descendant would sit deeper than level 5.
 * - A move writes one `campaign.moved` entry with the old and new parent and fires
 *   `eorb_campaign_moved`. Members and labels follow the new parent at once while the
 *   campaign inherits, because they are read through the parent chain (EO-PLAN-024); one that
 *   doesn't inherit keeps its own. A campaign that inherits and becomes top level keeps the
 *   values it had (Inheritance::keep_before_top_level()), also when its top-level parent is
 *   deleted with "Move sub-campaigns up a level".
 * - Deleting a parent needs `children: move_up|delete`. Move up gives each direct child the
 *   deleted campaign's parent (or the top level); delete soft-deletes the whole subtree. Tasks
 *   are unlinked, never deleted.
 *
 * @phpstan-type DeleteResult array{deleted: list<int>, moved_up: list<int>, tasks_unlinked: int}
 * @phpstan-type MoveResult array{campaign: Campaign, moved_descendants: int, moved: bool}
 */
class Hierarchy {

	public const CHILDREN = array( 'move_up', 'delete' );

	/**
	 * Storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Task storage, whose cache is cleared after tasks lose a campaign.
	 *
	 * @var TaskRepository|null
	 */
	private ?TaskRepository $tasks;

	/**
	 * Inheritance from the parent (null: values are not kept on reaching the top level).
	 *
	 * @var Inheritance|null
	 */
	private ?Inheritance $inheritance;

	/**
	 * Build the hierarchy rules.
	 *
	 * @param CampaignRepository  $campaigns   Storage.
	 * @param ActivityLogger      $activity    Activity log.
	 * @param TaskRepository|null $tasks       Task storage.
	 * @param Inheritance|null    $inheritance Inheritance from the parent.
	 */
	public function __construct( CampaignRepository $campaigns, ActivityLogger $activity, ?TaskRepository $tasks = null, ?Inheritance $inheritance = null ) {
		$this->campaigns   = $campaigns;
		$this->activity    = $activity;
		$this->tasks       = $tasks;
		$this->inheritance = $inheritance;
	}

	/**
	 * Move a campaign and all its descendants under a new parent (`POST /campaigns/{id}/move`).
	 *
	 * @param Campaign $campaign  Campaign to move.
	 * @param int      $parent_id New parent; 0 for the top level.
	 * @return MoveResult
	 * @throws RestError On a missing target, a cycle or too deep a tree.
	 */
	public function move( Campaign $campaign, int $parent_id ): array {
		$target = null;
		if ( $parent_id > 0 ) {
			if ( $parent_id === $campaign->id ) {
				self::fail_cycle();
			}
			$target = $this->campaigns->get( $parent_id );
			if ( null === $target || ! current_user_can( 'eorb_view_campaign', $target->id ) ) {
				throw new RestError(
					'rest_invalid_param',
					/* translators: %s: comma-separated field names. */
					sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), 'parent_id' ),
					400,
					array( 'params' => array( 'parent_id' => __( 'Choose a campaign that exists.', 'editorialorbit' ) ) )
				);
			}
			if ( str_starts_with( $target->path, $campaign->path ) ) {
				self::fail_cycle();
			}
		}

		$old_parent = $campaign->parent_id;
		$new_parent = null === $target ? null : $target->id;
		if ( $old_parent === $new_parent ) {
			return array(
				'campaign'          => $campaign,
				'moved_descendants' => 0,
				'moved'             => false,
			);
		}

		$new_depth = null === $target ? 0 : $target->depth + 1;
		$deepest   = $this->campaigns->deepest_in( $campaign );
		if ( $new_depth + ( $deepest->depth - $campaign->depth ) > Campaign::MAX_DEPTH ) {
			throw new RestError(
				'eorb_campaign_depth',
				sprintf(
					/* translators: %s: title of the deepest sub-campaign. */
					__( 'Campaigns can be nested 5 levels deep. Moving it there would put “%s” deeper than that.', 'editorialorbit' ),
					$deepest->title
				),
				400,
				array(
					'deepest' => array(
						'id'    => $deepest->id,
						'ref'   => $deepest->ref(),
						'title' => $deepest->title,
					),
				)
			);
		}

		if ( null === $target && null !== $this->inheritance ) {
			$this->inheritance->keep_before_top_level( array( $campaign ) );
		}

		$moved   = $this->campaigns->move_subtree( $campaign, $target );
		$updated = $this->campaigns->get( $campaign->id ) ?? $campaign;

		$this->activity->log(
			'campaign.moved',
			'campaign',
			$updated->id,
			array(
				'before' => array( 'parent_id' => $old_parent ),
				'after'  => array( 'parent_id' => $new_parent ),
				'meta'   => array( 'moved_descendants' => $moved ),
			)
		);

		/**
		 * Fires after a campaign and its sub-campaigns moved to a new parent.
		 *
		 * @param Campaign $campaign   The campaign, as it is now.
		 * @param int|null $old_parent The old parent (null = top level).
		 * @param int|null $new_parent The new parent (null = top level).
		 */
		do_action( 'eorb_campaign_moved', $updated, $old_parent, $new_parent );

		return array(
			'campaign'          => $updated,
			'moved_descendants' => $moved,
			'moved'             => true,
		);
	}

	/**
	 * Soft-delete a campaign (`DELETE /campaigns/{id}`). With sub-campaigns, `children` says
	 * whether they move up a level or are deleted too (EO-PLAN-023). Tasks lose the link only.
	 *
	 * @param Campaign    $campaign Campaign.
	 * @param string|null $children `move_up`, `delete`, or null.
	 * @return DeleteResult
	 * @throws RestError `400 eorb_children_choice_required` with `data.counts`.
	 */
	public function delete( Campaign $campaign, ?string $children ): array {
		if ( null !== $children && ! in_array( $children, self::CHILDREN, true ) ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), 'children' ),
				400,
				array( 'params' => array( 'children' => __( 'Choose move_up or delete.', 'editorialorbit' ) ) )
			);
		}

		$descendants = $this->campaigns->descendant_ids( $campaign );

		if ( array() !== $descendants && null === $children ) {
			throw new RestError(
				'eorb_children_choice_required',
				__( 'This campaign has sub-campaigns. Move them up a level or delete them too.', 'editorialorbit' ),
				400,
				array( 'counts' => $this->counts( $campaign, $descendants ) )
			);
		}

		$children = $children ?? 'delete';
		$moved_up = array();
		if ( 'move_up' === $children && array() !== $descendants ) {
			if ( null === $campaign->parent_id && null !== $this->inheritance ) {
				$this->inheritance->keep_before_top_level(
					array_values( array_filter( $this->campaigns->all_live(), static fn( Campaign $item ): bool => $item->parent_id === $campaign->id ) )
				);
			}
			$moved_up = $this->campaigns->move_children_up( $campaign, null === $campaign->parent_id ? null : $this->campaigns->get( $campaign->parent_id ) );
			$deleted  = array( $campaign->id );
		} else {
			$deleted = array_merge( array( $campaign->id ), $descendants );
		}

		$unlinked = $this->campaigns->unlink_tasks( $deleted );
		$this->campaigns->soft_delete( $deleted );
		if ( null !== $this->tasks ) {
			$this->tasks->forget();
		}

		foreach ( $deleted as $id ) {
			$this->activity->log(
				'campaign.deleted',
				'campaign',
				$id,
				array(
					'before' => $id === $campaign->id ? array( 'title' => $campaign->title ) : null,
					'meta'   => array(
						'children'       => $children,
						'tasks_unlinked' => count( $unlinked ),
						'deleted_with'   => $id === $campaign->id ? null : $campaign->id,
					),
				)
			);
		}

		/**
		 * Fires after a campaign is soft-deleted.
		 *
		 * @param Campaign $campaign The campaign, as it was.
		 * @param string   $children `move_up` or `delete` (`delete` also when it had none).
		 */
		do_action( 'eorb_campaign_deleted', $campaign, $children );

		return array(
			'deleted'        => $deleted,
			'moved_up'       => $moved_up,
			'tasks_unlinked' => count( $unlinked ),
		);
	}

	/**
	 * How many campaigns and tasks a delete of the whole subtree touches.
	 *
	 * @param Campaign $campaign    Campaign.
	 * @param int[]    $descendants Its live descendants.
	 * @return array{campaigns: int, tasks: int}
	 */
	public function counts( Campaign $campaign, array $descendants ): array {
		return array(
			'campaigns' => count( $descendants ) + 1,
			'tasks'     => count( $this->campaigns->task_ids( array_merge( array( $campaign->id ), $descendants ) ) ),
		);
	}

	/**
	 * Direct sub-campaigns whose dates now fall outside this campaign's (EO-PLAN-021).
	 *
	 * @param Campaign $campaign The parent.
	 * @return list<array{id: int, ref: string, title: string}>
	 */
	public function children_outside( Campaign $campaign ): array {
		$out = array();
		foreach ( $this->campaigns->all_live() as $item ) {
			if ( $item->parent_id === $campaign->id && Rollup::outside( $item, $campaign ) ) {
				$out[] = array(
					'id'    => $item->id,
					'ref'   => $item->ref(),
					'title' => $item->title,
				);
			}
		}

		return $out;
	}

	/**
	 * `400 eorb_campaign_cycle`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_cycle(): never {
		throw new RestError( 'eorb_campaign_cycle', __( 'A campaign can\'t be inside itself.', 'editorialorbit' ), 400 );
	}
}
