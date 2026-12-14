<?php
/**
 * "Start from template": create a campaign tree or a task from a template (EO-PLAN-029 AC2).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use DateTimeImmutable;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Briefs\BriefService;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\TaskFields;
use EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefService;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignLabels;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignService;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;
use Exception;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Everything is created through the same services as the screens (CampaignService,
 * TaskService), so validation, activity, hooks and the site locale (R114) apply. Dates are the
 * start date plus each offset, in site time. Labels, fields, people and sets of steps that no
 * longer exist are skipped rather than refusing the whole template; a sub-campaign or task
 * that still can't be created is counted in `skipped`. Records keep `template_id` (and tasks
 * `origin = template`); later template changes never touch them.
 */
class TemplateApplier {

	/**
	 * Set of steps the task being created should run (read by `eorb_workflow_for_task`).
	 *
	 * @var int|null
	 */
	private static ?int $workflow_override = null;

	/**
	 * Build the applier.
	 *
	 * @param CampaignService           $campaign_service Campaign rules.
	 * @param CampaignRepository        $campaigns        Campaigns.
	 * @param CampaignLabels            $campaign_labels  Campaign labels.
	 * @param TaskService               $task_service     Task rules.
	 * @param TaskRepository            $tasks            Tasks.
	 * @param TaskCampaigns             $task_campaigns   Task ↔ campaign links.
	 * @param ActivityLogger            $activity         Activity log.
	 * @param TaskLabels|null           $task_labels      Task labels.
	 * @param FieldValues|null          $field_values     Custom field checks.
	 * @param TaskFields|null           $task_fields      Custom field writes.
	 * @param BriefService|null         $briefs           Briefs (Briefs module).
	 * @param CampaignBriefService|null $campaign_briefs  Campaign briefs (Briefs module, M1-T107).
	 */
	public function __construct(
		private CampaignService $campaign_service,
		private CampaignRepository $campaigns,
		private CampaignLabels $campaign_labels,
		private TaskService $task_service,
		private TaskRepository $tasks,
		private TaskCampaigns $task_campaigns,
		private ActivityLogger $activity,
		private ?TaskLabels $task_labels = null,
		private ?FieldValues $field_values = null,
		private ?TaskFields $task_fields = null,
		private ?BriefService $briefs = null,
		private ?CampaignBriefService $campaign_briefs = null
	) {}

	/**
	 * `eorb_workflow_for_task`: the template's set of steps while one of its tasks is created.
	 *
	 * @param mixed $workflow_id Workflow chosen so far.
	 * @return mixed
	 */
	public static function workflow_for_task( $workflow_id ) {
		return null === self::$workflow_override ? $workflow_id : self::$workflow_override;
	}

	/**
	 * Use the template's set of steps for the next task created (null: the usual one).
	 *
	 * @param int|null $workflow_id Workflow.
	 */
	public static function set_workflow_override( ?int $workflow_id ): void {
		self::$workflow_override = $workflow_id;
	}

	/**
	 * Create a campaign, its sub-campaigns and their tasks from a campaign template. Request
	 * fields win over the template's for the top campaign.
	 *
	 * @param Template             $template Campaign template.
	 * @param array<string, mixed> $input    `start_date?` plus any `POST /campaigns` field.
	 * @return array{campaign: Campaign, warnings: list<string>, created: array{campaigns: int, tasks: int, skipped: int}}
	 * @throws RestError `400 rest_invalid_param` (bad start date), `400 eorb_campaign_depth`, or the campaign's own errors.
	 */
	public function create_campaign( Template $template, array $input ): array {
		$root  = is_array( $template->payload['campaign'] ?? null ) ? $template->payload['campaign'] : array();
		$start = $this->start_date( $input );

		$parent = null;
		if ( isset( $input['parent_id'] ) && is_numeric( $input['parent_id'] ) && (int) $input['parent_id'] > 0 ) {
			$parent = $this->campaigns->get( (int) $input['parent_id'] );
		}
		$top_depth = null === $parent ? 0 : $parent->depth + 1;
		if ( $top_depth + TemplatePayload::levels( $root ) - 1 > Campaign::MAX_DEPTH ) {
			throw new RestError( 'eorb_campaign_depth', __( 'Campaigns can be nested 5 levels deep.', 'editorialorbit' ), 400, null === $parent ? array() : array( 'deepest' => $parent->id ) );
		}

		$vars = self::date_vars( $start );

		$fields = $input;
		unset( $fields['start_date'], $fields['template_id'] );
		$title            = isset( $input['title'] ) && is_string( $input['title'] ) && '' !== trim( $input['title'] ) ? $input['title'] : TemplatePayload::fill_title( (string) ( $root['title'] ?? '' ), $vars + array( 'campaign' => '' ), $template->name );
		$fields['title']  = $title;
		$fields          += $this->node_fields( $root, $start );
		$template_labels  = $this->campaign_label_input( $root['labels'] ?? array() );
		$fields['labels'] = isset( $input['labels'] ) && is_array( $input['labels'] ) ? array_merge( $template_labels, $input['labels'] ) : $template_labels;
		if ( array_key_exists( 'start_date', $input ) ) {
			$fields['start_date'] = $start;
		}

		$result   = $this->campaign_service->create( $fields );
		$campaign = $result['campaign'];

		$counts           = array(
			'campaigns' => 1,
			'tasks'     => 0,
			'skipped'   => 0,
		);
		$vars['campaign'] = $campaign->title;

		$this->finish_campaign( $template, $campaign, $root, $start, $vars, $counts );

		$this->campaigns->forget();
		$campaign = $this->campaigns->get( $campaign->id ) ?? $campaign;

		$this->log_applied( $template, $campaign, $counts );

		return array(
			'campaign' => $campaign,
			'warnings' => $result['warnings'],
			'created'  => $counts,
		);
	}

	/**
	 * Fill in what `POST /tasks` doesn't take from a task template's skeleton: the request
	 * fields the person left out (title, type, dates, assignee, whether to create a post).
	 *
	 * @param Template             $template Task template.
	 * @param array<string, mixed> $input    The request's fields.
	 * @param string|null          $start    Start date (`YYYY-MM-DD`), or null for no dates.
	 * @param string               $campaign Title of the task's campaign, for `{campaign}`.
	 * @return array<string, mixed> Fields to add to the request.
	 */
	public function task_defaults( Template $template, array $input, ?string $start, string $campaign = '' ): array {
		$skeleton = is_array( $template->payload['task'] ?? null ) ? $template->payload['task'] : array();
		$defaults = $this->task_input( $template, $skeleton, $start, self::date_vars( $start ) + array( 'campaign' => $campaign ) );

		return array_diff_key( $defaults, $input );
	}

	/**
	 * After a task was created from a task template: link it to the template and add its
	 * labels, fields and brief. Field keys the request set itself are left alone.
	 *
	 * @param Template $template    Task template.
	 * @param Task     $task        The new task.
	 * @param string[] $skip_fields Field keys the request set.
	 */
	public function finish_task( Template $template, Task $task, array $skip_fields = array() ): Task {
		$skeleton = is_array( $template->payload['task'] ?? null ) ? $template->payload['task'] : array();
		$task     = $this->task_extras( $template, $task, $skeleton, null, $skip_fields );

		$this->log_applied(
			$template,
			$task,
			array(
				'campaigns' => 0,
				'tasks'     => 1,
				'skipped'   => 0,
			)
		);

		return $task;
	}

	/**
	 * The start date of a request: `start_date` (`YYYY-MM-DD`), else null.
	 *
	 * @param array<string, mixed> $input Request fields.
	 * @throws RestError `400 rest_invalid_param` for a date that isn't one.
	 */
	public function start_date( array $input ): ?string {
		$raw = $input['start_date'] ?? null;
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		if ( ! TemplatePayload::is_date( $raw ) ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), 'start_date' ),
				400,
				array( 'params' => array( 'start_date' => __( 'Use a date like 2026-02-01.', 'editorialorbit' ) ) )
			);
		}

		return (string) $raw;
	}

	/**
	 * Template link, fields, tasks and sub-campaigns of a campaign just created.
	 *
	 * @param Template              $template Template.
	 * @param Campaign              $campaign The campaign.
	 * @param array<string, mixed>  $node     Its node.
	 * @param string|null           $start    Start date.
	 * @param array<string, string> $vars     Title placeholders.
	 * @param array<string, int>    $counts   Created and skipped so far.
	 */
	private function finish_campaign( Template $template, Campaign $campaign, array $node, ?string $start, array $vars, array &$counts ): void {
		$this->campaigns->update( $campaign->id, array( 'template_id' => $template->id ), false );

		$values = $this->checked_fields( is_array( $node['fields'] ?? null ) ? $node['fields'] : array(), 'campaign', '' );
		if ( array() !== $values && null !== $this->task_fields ) {
			$this->task_fields->save_campaign( $campaign->id, $values );
		}

		$brief = $node['brief'] ?? null;
		if ( is_array( $brief ) && null !== $this->campaign_briefs ) {
			try {
				$this->campaign_briefs->save( $campaign, $brief, get_current_user_id(), 'template' );
			} catch ( RestError $e ) {
				// A brief that no longer passes the brief rules is left out; the campaign stays (R204).
				unset( $e );
			}
		}

		foreach ( is_array( $node['tasks'] ?? null ) ? $node['tasks'] : array() as $skeleton ) {
			if ( ! is_array( $skeleton ) ) {
				continue;
			}
			try {
				self::set_workflow_override( isset( $skeleton['workflow_id'] ) && is_int( $skeleton['workflow_id'] ) ? $skeleton['workflow_id'] : null );
				$task = $this->task_service->create( $this->task_input( $template, $skeleton, $start, $vars ) );
				self::set_workflow_override( null );
				$this->task_extras( $template, $task, $skeleton, $campaign->id, array() );
				++$counts['tasks'];
			} catch ( RestError $e ) {
				self::set_workflow_override( null );
				++$counts['skipped'];
			}
		}

		foreach ( is_array( $node['children'] ?? null ) ? $node['children'] : array() as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$fields              = $this->node_fields( $child, $start );
			$fields['title']     = TemplatePayload::fill_title( (string) ( $child['title'] ?? '' ), $vars, $template->name );
			$fields['parent_id'] = $campaign->id;
			$fields['labels']    = $this->campaign_label_input( $child['labels'] ?? array() );
			if ( ! array_key_exists( 'start_date', $fields ) ) {
				// No dates in the template: don't take the parent's either.
				$fields['start_date'] = null;
				$fields['end_date']   = null;
			}
			try {
				$created = $this->campaign_service->create( $fields )['campaign'];
				++$counts['campaigns'];
			} catch ( RestError $e ) {
				++$counts['skipped'];
				continue;
			}
			$this->finish_campaign( $template, $created, $child, $start, $vars, $counts );
		}
	}

	/**
	 * Template link, campaign, labels, fields and brief of a task just created.
	 *
	 * @param Template             $template    Template.
	 * @param Task                 $task        The task.
	 * @param array<string, mixed> $skeleton    Its skeleton.
	 * @param int|null             $campaign_id Campaign to link it to.
	 * @param string[]             $skip_fields Field keys to leave alone.
	 */
	private function task_extras( Template $template, Task $task, array $skeleton, ?int $campaign_id, array $skip_fields ): Task {
		$this->tasks->update(
			$task->id,
			array(
				'template_id' => $template->id,
				'origin'      => 'template',
			)
		);
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;

		if ( null !== $campaign_id ) {
			$task = $this->task_campaigns->save( $task, array( 'campaign_id' => $campaign_id ) );
		}

		$labels = is_array( $skeleton['labels'] ?? null ) ? $skeleton['labels'] : array();
		if ( array() !== $labels && null !== $this->task_labels ) {
			$this->task_labels->change( $task, $labels, array() );
		}

		$fields = array_diff_key( is_array( $skeleton['fields'] ?? null ) ? $skeleton['fields'] : array(), array_flip( $skip_fields ) );
		$values = $this->checked_fields( $fields, 'task', $task->post_type );
		if ( array() !== $values && null !== $this->task_fields ) {
			$this->task_fields->save_task( $task, $values );
		}

		$brief = $skeleton['brief'] ?? null;
		if ( is_array( $brief ) && null !== $this->briefs ) {
			try {
				$this->briefs->save(
					$task,
					array(
						'sections' => is_array( $brief['sections'] ?? null ) ? $brief['sections'] : array(),
						'links'    => is_array( $brief['links'] ?? null ) ? $brief['links'] : array(),
					),
					get_current_user_id()
				);
			} catch ( RestError $e ) {
				// A brief that no longer passes the brief rules is left out; the task stays.
				unset( $e );
			}
		}

		$this->tasks->forget( $task->id );

		return $this->tasks->get( $task->id ) ?? $task;
	}

	/**
	 * `TaskService::create()` input for a skeleton.
	 *
	 * @param Template              $template Template.
	 * @param array<string, mixed>  $skeleton Skeleton.
	 * @param string|null           $start    Start date.
	 * @param array<string, string> $vars     Title placeholders.
	 * @return array<string, mixed>
	 */
	private function task_input( Template $template, array $skeleton, ?string $start, array $vars ): array {
		$input = array(
			'title'       => TemplatePayload::fill_title( (string) ( $skeleton['title'] ?? '' ), $vars, $template->name ),
			'post_type'   => isset( $skeleton['post_type'] ) && is_string( $skeleton['post_type'] ) ? $skeleton['post_type'] : 'post',
			'create_post' => ! array_key_exists( 'create_post', $skeleton ) || true === $skeleton['create_post'],
		);

		if ( null !== $start ) {
			$planned = self::moment( $start, $skeleton['planned_offset'] ?? null, $skeleton['planned_time'] ?? null );
			if ( null !== $planned ) {
				$input['planned_at']      = $planned;
				$input['planned_all_day'] = true === ( $skeleton['planned_all_day'] ?? false );
			}
			$due = self::moment( $start, $skeleton['due_offset'] ?? null, $skeleton['due_time'] ?? null );
			if ( null !== $due ) {
				$input['due_at'] = $due;
			}
		}

		$assignee = isset( $skeleton['assignee_id'] ) && is_int( $skeleton['assignee_id'] ) ? get_userdata( $skeleton['assignee_id'] ) : false;
		if ( $assignee instanceof WP_User && user_can( $assignee, 'eorb_view_plan' ) ) {
			$input['assignee_id'] = $assignee->ID;
		}

		return $input;
	}

	/**
	 * `CampaignService::create()` fields of a node, without title, parent and labels.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param string|null          $start Start date.
	 * @return array<string, mixed>
	 */
	private function node_fields( array $node, ?string $start ): array {
		$fields = array();
		if ( isset( $node['description'] ) && is_string( $node['description'] ) && '' !== $node['description'] ) {
			$fields['description'] = $node['description'];
		}
		if ( isset( $node['color'] ) && is_string( $node['color'] ) && '' !== $node['color'] ) {
			$fields['color'] = $node['color'];
		}
		if ( null !== $start && isset( $node['start_offset'] ) && is_int( $node['start_offset'] ) ) {
			$fields['start_date'] = TemplatePayload::add_days( $start, $node['start_offset'] );
			if ( isset( $node['duration'] ) && is_int( $node['duration'] ) ) {
				$fields['end_date'] = TemplatePayload::add_days( $fields['start_date'], $node['duration'] );
			}
		}
		$owner = isset( $node['owner_id'] ) && is_int( $node['owner_id'] ) ? get_userdata( $node['owner_id'] ) : false;
		if ( $owner instanceof WP_User ) {
			$fields['owner_id'] = $owner->ID;
		}

		return $fields;
	}

	/**
	 * Of a node's labels, the label types and terms that still apply to campaigns.
	 *
	 * @param mixed $labels `{type: [slug]}`.
	 * @return array<string, list<string>>
	 */
	private function campaign_label_input( $labels ): array {
		$out = array();
		foreach ( is_array( $labels ) ? $labels : array() as $type => $slugs ) {
			if ( ! is_string( $type ) || ! is_array( $slugs ) ) {
				continue;
			}
			foreach ( $slugs as $slug ) {
				if ( is_string( $slug ) && is_array( $this->campaign_labels->resolve( array( $type => array( $slug ) ) ) ) ) {
					$out[ $type ][] = $slug;
				}
			}
			if ( isset( $out[ $type ] ) && ! is_array( $this->campaign_labels->resolve( array( $type => $out[ $type ] ) ) ) ) {
				$out[ $type ] = array( $out[ $type ][0] ); // The type takes one value only.
			}
		}

		return $out;
	}

	/**
	 * Field values that pass today's field rules (others are left out).
	 *
	 * @param array<string, mixed> $values      Values by key.
	 * @param string               $object_type `task` or `campaign`.
	 * @param string               $post_type   The task's post type.
	 * @return array<string, mixed>
	 */
	private function checked_fields( array $values, string $object_type, string $post_type ): array {
		if ( array() === $values || null === $this->field_values ) {
			return array();
		}

		$checked = $this->field_values->check( $values, $object_type, $post_type );
		if ( array() === $checked['errors'] ) {
			return $checked['values'];
		}

		$good = array();
		foreach ( $values as $key => $value ) {
			$one = $this->field_values->check( array( $key => $value ), $object_type, $post_type );
			if ( array() === $one['errors'] ) {
				$good += $one['values'];
			}
		}

		return $good;
	}

	/**
	 * Write `template.applied` and fire `eorb_template_applied`.
	 *
	 * @param Template           $template Template.
	 * @param Task|Campaign      $created  What was created (the top campaign or the task).
	 * @param array<string, int> $counts   Created and skipped.
	 */
	private function log_applied( Template $template, $created, array $counts ): void {
		$is_task = $created instanceof Task;

		$this->activity->log(
			'template.applied',
			'template',
			$template->id,
			array(
				'task_id'     => $is_task ? $created->id : null,
				'campaign_id' => $is_task ? null : $created->id,
				'after'       => $counts,
				'meta'        => array(
					'template' => array(
						'id'   => $template->id,
						'name' => $template->name,
					),
					'created'  => array(
						'type'  => $is_task ? 'task' : 'campaign',
						'id'    => $created->id,
						'ref'   => $created->ref(),
						'title' => $created->title,
					),
				),
			)
		);

		/**
		 * Fires after a campaign (with its tree) or a task was created from a template.
		 *
		 * @param Template      $template The template.
		 * @param Task|Campaign $created  The task, or the top campaign.
		 */
		do_action( 'eorb_template_applied', $template, $created );
	}

	/**
	 * Placeholder values for a start date (empty without one).
	 *
	 * @param string|null $start Start date.
	 * @return array<string, string>
	 */
	private static function date_vars( ?string $start ): array {
		if ( null === $start ) {
			return array(
				'start_date' => '',
				'year'       => '',
				'month'      => '',
			);
		}

		$timestamp = (int) strtotime( $start . ' 12:00:00 UTC' );

		return array(
			'start_date' => (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $timestamp, new \DateTimeZone( 'UTC' ) ),
			'year'       => substr( $start, 0, 4 ),
			'month'      => (string) wp_date( 'F', $timestamp, new \DateTimeZone( 'UTC' ) ),
		);
	}

	/**
	 * The start date plus an offset, at a site time, as ISO 8601 in site time.
	 *
	 * @param string $start  Start date.
	 * @param mixed  $offset Days.
	 * @param mixed  $time   `HH:MM` or null (09:00).
	 */
	private static function moment( string $start, $offset, $time ): ?string {
		if ( ! is_int( $offset ) ) {
			return null;
		}
		$time = is_string( $time ) && '' !== $time ? $time : '09:00';
		try {
			$date = new DateTimeImmutable( TemplatePayload::add_days( $start, $offset ) . ' ' . $time . ':00', wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}

		return $date->format( DATE_ATOM );
	}
}
