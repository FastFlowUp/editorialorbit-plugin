<?php
/**
 * "Save as template": the payload of an existing campaign or task (EO-PLAN-029 AC1,
 * SCR-PLAN-15).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignLabels;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a campaign (its sub-campaign tree and the tasks whose primary campaign it is) or a
 * task, and writes the raw payload TemplatePayload::clean() checks. It stores titles, post
 * types, sets of steps, labels, custom fields and briefs; dates become day offsets from the
 * campaign's start (or the task's planned date). The writing itself, step history, comments
 * and files are never read; assignees only when asked for.
 */
class TemplateBuilder {

	/**
	 * Build the builder.
	 *
	 * @param CampaignRepository   $campaigns      Campaigns.
	 * @param CampaignLabels       $campaign_labels Campaign labels.
	 * @param TaskRepository       $tasks          Tasks.
	 * @param TaskLabels|null      $task_labels    Task labels.
	 * @param FieldValues|null     $fields         Custom field values.
	 * @param BriefRepository|null $briefs         Briefs (Briefs module).
	 * @param RunRepository|null   $runs           Runs (Workflows module).
	 */
	public function __construct(
		private CampaignRepository $campaigns,
		private CampaignLabels $campaign_labels,
		private TaskRepository $tasks,
		private ?TaskLabels $task_labels = null,
		private ?FieldValues $fields = null,
		private ?BriefRepository $briefs = null,
		private ?RunRepository $runs = null
	) {}

	/**
	 * The raw payload of a campaign template.
	 *
	 * @param Campaign            $campaign   Campaign.
	 * @param array<string, bool> $choices    Cleaned "Include" choices.
	 * @param string              $dates      `relative` or `none`.
	 * @param string              $visibility `everyone` or `me`.
	 * @return array<string, mixed>
	 */
	public function from_campaign( Campaign $campaign, array $choices, string $dates, string $visibility ): array {
		$all      = $this->campaigns->all_live();
		$children = array();
		foreach ( $all as $other ) {
			if ( null !== $other->parent_id ) {
				$children[ $other->parent_id ][] = $other;
			}
		}

		$base = $campaign->start_date ?? $this->earliest_date( $campaign, $children, $choices );

		return array(
			'dates'      => $dates,
			'visibility' => $visibility,
			'include'    => $choices,
			'campaign'   => $this->node( $campaign, $children, $choices, $base, 1 ),
		);
	}

	/**
	 * The raw payload of a task template.
	 *
	 * @param Task                $task       Task.
	 * @param array<string, bool> $choices    Cleaned "Include" choices.
	 * @param string              $dates      `relative` or `none`.
	 * @param string              $visibility `everyone` or `me`.
	 * @return array<string, mixed>
	 */
	public function from_task( Task $task, array $choices, string $dates, string $visibility ): array {
		$planned = self::local( $task->planned_at );
		$due     = self::local( $task->due_at );
		$base    = $planned['date'] ?? $due['date'] ?? null;

		return array(
			'dates'      => $dates,
			'visibility' => $visibility,
			'include'    => $choices,
			'task'       => $this->skeleton( $task, $choices, $base ),
		);
	}

	/**
	 * One campaign node.
	 *
	 * @param Campaign                   $campaign Campaign.
	 * @param array<int, list<Campaign>> $children Live campaigns by parent ID.
	 * @param array<string, bool>        $choices  "Include" choices.
	 * @param string|null                $base     The root's start date (offsets count from it).
	 * @param int                        $level    1 for the root.
	 * @return array<string, mixed>
	 */
	private function node( Campaign $campaign, array $children, array $choices, ?string $base, int $level ): array {
		$node = array(
			'title'        => $campaign->title,
			'description'  => $campaign->description,
			'color'        => $campaign->color,
			'start_offset' => null === $base || null === $campaign->start_date ? null : TemplatePayload::days_between( $base, $campaign->start_date ),
			'duration'     => null === $campaign->start_date || null === $campaign->end_date ? null : max( 0, TemplatePayload::days_between( $campaign->start_date, $campaign->end_date ) ),
			'owner_id'     => $choices['assignees'] ? $campaign->owner_id : null,
			'labels'       => array(),
			'fields'       => array(),
			'brief'        => null,
			'tasks'        => array(),
			'children'     => array(),
		);

		if ( $choices['fields'] ) {
			$labels = $this->campaign_labels->for_many( array( $campaign->id ) )[ $campaign->id ] ?? array();
			foreach ( $labels as $type => $terms ) {
				$node['labels'][ $type ] = array_values( array_map( static fn( array $term ): string => $term['slug'], $terms ) );
			}
			$node['fields'] = null === $this->fields ? array() : self::filled( $this->fields->values_for( 'campaign', $campaign->id ) );
		}

		if ( $choices['tasks'] ) {
			foreach ( $this->own_tasks( $campaign ) as $task ) {
				$node['tasks'][] = $this->skeleton( $task, $choices, $base );
			}
		}

		if ( $choices['sub_campaigns'] && $level < TemplatePayload::MAX_LEVELS ) {
			foreach ( $children[ $campaign->id ] ?? array() as $child ) {
				$node['children'][] = $this->node( $child, $children, $choices, $base, $level + 1 );
			}
		}

		return $node;
	}

	/**
	 * One task skeleton.
	 *
	 * @param Task                $task    Task.
	 * @param array<string, bool> $choices "Include" choices.
	 * @param string|null         $base    Date the offsets count from.
	 * @return array<string, mixed>
	 */
	private function skeleton( Task $task, array $choices, ?string $base ): array {
		$planned = self::local( $task->planned_at );
		$due     = self::local( $task->due_at );

		$labels = null === $this->task_labels ? array() : ( $this->task_labels->for_tasks( array( $task->id => $task ) )[ $task->id ] ?? array() );

		$workflow_id = null;
		if ( null !== $this->runs && null !== $task->current_run_id ) {
			$workflow_id = $this->runs->find( $task->current_run_id )?->workflow_id;
		}

		$brief = null;
		if ( $choices['brief'] && null !== $this->briefs ) {
			$found = $this->briefs->find_by_task( $task->id );
			if ( null !== $found ) {
				$brief = array(
					'sections' => $found->sections,
					'links'    => $found->links,
				);
			}
		}

		return array(
			'title'           => $task->title,
			'post_type'       => $task->post_type,
			'workflow_id'     => $workflow_id,
			'create_post'     => null !== $task->post_id,
			'planned_offset'  => null === $base || null === $planned ? null : TemplatePayload::days_between( $base, $planned['date'] ),
			'planned_time'    => null === $planned ? null : $planned['time'],
			'planned_all_day' => $task->planned_all_day,
			'due_offset'      => null === $base || null === $due ? null : TemplatePayload::days_between( $base, $due['date'] ),
			'due_time'        => null === $due ? null : $due['time'],
			'assignee_id'     => $choices['assignees'] ? $task->assignee_id : null,
			'labels'          => $labels,
			'fields'          => null === $this->fields ? array() : self::filled( $this->fields->values_for( 'task', $task->id, $task->post_type, $task->post_id ) ),
			'brief'           => $brief,
		);
	}

	/**
	 * Live tasks whose primary campaign this is, oldest first.
	 *
	 * @param Campaign $campaign Campaign.
	 * @return list<Task>
	 */
	private function own_tasks( Campaign $campaign ): array {
		$tasks = array();
		foreach ( $this->campaigns->task_rows( array( $campaign->id ) ) as $row ) {
			if ( $row['campaign_id'] !== $campaign->id ) {
				continue;
			}
			$task = $this->tasks->get( $row['task_id'] );
			if ( null !== $task && $task->campaign_id === $campaign->id && null === $task->archived_at ) {
				$tasks[ $task->id ] = $task;
			}
		}
		ksort( $tasks );

		return array_values( $tasks );
	}

	/**
	 * For a campaign without a start date: the earliest date in its tree, so the offsets still
	 * keep their spacing. Null when nothing has a date.
	 *
	 * @param Campaign                   $campaign Root.
	 * @param array<int, list<Campaign>> $children Live campaigns by parent ID.
	 * @param array<string, bool>        $choices  "Include" choices.
	 */
	private function earliest_date( Campaign $campaign, array $children, array $choices ): ?string {
		$dates = array();
		$queue = array( $campaign );
		while ( array() !== $queue ) {
			$node = array_shift( $queue );
			if ( null !== $node->start_date ) {
				$dates[] = $node->start_date;
			}
			if ( $choices['tasks'] ) {
				foreach ( $this->own_tasks( $node ) as $task ) {
					foreach ( array( $task->planned_at, $task->due_at ) as $value ) {
						$local = self::local( $value );
						if ( null !== $local ) {
							$dates[] = $local['date'];
						}
					}
				}
			}
			if ( $choices['sub_campaigns'] ) {
				foreach ( $children[ $node->id ] ?? array() as $child ) {
					$queue[] = $child;
				}
			}
		}

		return array() === $dates ? null : min( $dates );
	}

	/**
	 * A UTC database time as the site's date and `HH:MM`.
	 *
	 * @param string|null $utc UTC `Y-m-d H:i:s`.
	 * @return array{date: string, time: string}|null
	 */
	private static function local( ?string $utc ): ?array {
		if ( null === $utc || '' === $utc ) {
			return null;
		}
		try {
			$date = ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}

		return array(
			'date' => $date->format( 'Y-m-d' ),
			'time' => $date->format( 'H:i' ),
		);
	}

	/**
	 * Field values that hold something.
	 *
	 * @param array<string, mixed> $values Values by key.
	 * @return array<string, mixed>
	 */
	private static function filled( array $values ): array {
		return array_filter( $values, static fn( $value ): bool => null !== $value && '' !== $value && array() !== $value && false !== $value );
	}
}
