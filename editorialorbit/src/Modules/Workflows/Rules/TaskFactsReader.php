<?php
/**
 * Reads what a rule can test about a task (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Always fresh (no cache): rules are checked when a run reaches a step and when the task
 * changes, and must see the task as it is then.
 *
 * - labels: the task's labels (on its post, or on the task while it has none);
 * - categories: the linked post's WordPress categories (none without a post);
 * - campaigns: the primary and linked campaigns, each with every campaign above it, so a rule
 *   on a campaign also matches its sub-campaigns (Plan Pro; null without it);
 * - fields: custom field values (Fields; null without it);
 * - sites: `eorb_rule_task_sites` (the Sites module, M2; null until then).
 */
class TaskFactsReader {

	/**
	 * Build the reader.
	 *
	 * @param Container $container The plugin container.
	 */
	public function __construct( private Container $container ) {}

	/**
	 * The task's facts now.
	 *
	 * @param Task $task Task.
	 */
	public function read( Task $task ): TaskFacts {
		$labels = $this->container->has( TaskLabels::class ) ? ( $this->container->get( TaskLabels::class )->for_tasks( array( $task ) )[ $task->id ] ?? array() ) : array();

		$categories = array();
		if ( null !== $task->post_id && $task->post_id > 0 ) {
			$terms      = wp_get_post_categories( $task->post_id, array( 'fields' => 'ids' ) );
			$categories = is_array( $terms ) ? array_values( array_map( 'intval', $terms ) ) : array();
		}

		$fields = null;
		if ( $this->container->has( FieldValues::class ) ) {
			$fields = $this->container->get( FieldValues::class )->values_for( 'task', $task->id, $task->post_type, $task->post_id );
		}

		/**
		 * Filters the sites in a task's "Where to publish", for "Only when…" rules (EO-WF-037).
		 * The Sites module (M2, EO-HUB) answers with site IDs; null means it isn't available, so
		 * site conditions can't be checked and apply (fail closed).
		 *
		 * @param list<int>|null $sites Site IDs, or null.
		 * @param Task           $task  The task.
		 */
		$sites = apply_filters( 'eorb_rule_task_sites', null, $task );

		return new TaskFacts(
			$task->post_type,
			$labels,
			$categories,
			$this->campaigns( $task ),
			$fields,
			is_array( $sites ) ? array_values( array_map( 'intval', $sites ) ) : null
		);
	}

	/**
	 * The task's campaigns and every campaign above them; null without Plan Pro.
	 *
	 * @param Task $task Task.
	 * @return list<int>|null
	 */
	private function campaigns( Task $task ): ?array {
		if ( ! $this->container->has( CampaignRepository::class ) ) {
			return null;
		}

		$repository = $this->container->get( CampaignRepository::class );
		$ids        = $repository->linked_ids( array( $task->id ) )[ $task->id ] ?? array();
		if ( null !== $task->campaign_id ) {
			$ids[] = $task->campaign_id;
		}

		$out = array();
		foreach ( array_unique( $ids ) as $id ) {
			$campaign = $repository->get( (int) $id );
			if ( null === $campaign ) {
				continue;
			}
			// The path lists every campaign from the top down to this one: "/3/8/12/".
			foreach ( explode( '/', trim( $campaign->path, '/' ) ) as $part ) {
				if ( ctype_digit( $part ) ) {
					$out[] = (int) $part;
				}
			}
			$out[] = $campaign->id;
		}

		return array_values( array_unique( $out ) );
	}
}
