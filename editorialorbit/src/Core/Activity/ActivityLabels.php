<?php
/**
 * Plain-language labels for activity actions (EO-CORE-008, R48).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity;

defined( 'ABSPATH' ) || exit;

/**
 * Action => label, filtered through `eorb_activity_labels` so modules and Pro add their own.
 */
final class ActivityLabels {

	/**
	 * Filtered labels, built on first use.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $labels = null;

	/**
	 * The label for one action. Actions without a label read "Made a change".
	 *
	 * @param string $action Action name.
	 */
	public function label( string $action ): string {
		$labels = $this->all();

		return $labels[ $action ] ?? __( 'Made a change', 'editorialorbit' );
	}

	/**
	 * Every label.
	 *
	 * @return array<string, string>
	 */
	public function all(): array {
		if ( null !== $this->labels ) {
			return $this->labels;
		}

		$filtered = self::filter( self::defaults() );

		$labels = array();
		foreach ( is_array( $filtered ) ? $filtered : self::defaults() as $action => $label ) {
			if ( is_string( $action ) && is_string( $label ) && '' !== $label ) {
				$labels[ $action ] = $label;
			}
		}

		$this->labels = $labels;

		return $labels;
	}

	/**
	 * Run the `eorb_activity_labels` filter.
	 *
	 * @param array<string, string> $labels Built-in labels.
	 * @return mixed What the filter returned.
	 */
	private static function filter( array $labels ) {
		/**
		 * Filters the activity action labels shown in History and the Activity log.
		 *
		 * @param array<string, string> $labels Action => label.
		 */
		return apply_filters( 'eorb_activity_labels', $labels );
	}

	/**
	 * The built-in labels (hooks.md § Activity actions), in the words of ux-guidelines.md §3.
	 *
	 * @return array<string, string>
	 */
	private static function defaults(): array {
		return array(
			'task.created'                  => __( 'Created the task', 'editorialorbit' ),
			'task.intake_created'           => __( 'Created by intake', 'editorialorbit' ),
			'task.intake_updated'           => __( 'Updated by intake', 'editorialorbit' ),
			'task.updated'                  => __( 'Updated the task', 'editorialorbit' ),
			'task.status_changed'           => __( 'Changed the status', 'editorialorbit' ),
			'task.rescheduled'              => __( 'Changed the date', 'editorialorbit' ),
			'task.assigned'                 => __( 'Changed who it\'s assigned to', 'editorialorbit' ),
			'task.archived'                 => __( 'Archived the task', 'editorialorbit' ),
			'task.post_linked'              => __( 'Linked a post', 'editorialorbit' ),
			'task.post_unlinked'            => __( 'Unlinked the post', 'editorialorbit' ),
			'task.bulk_edited'              => __( 'Changed several tasks at once', 'editorialorbit' ),
			'task.bulk_undone'              => __( 'Undid a change to several tasks', 'editorialorbit' ),
			'task.submitted'                => __( 'Submitted for review', 'editorialorbit' ),
			'task.withdrawn'                => __( 'Took it back from review', 'editorialorbit' ),
			'task.watched'                  => __( 'Started following', 'editorialorbit' ),
			'task.unwatched'                => __( 'Stopped following', 'editorialorbit' ),
			'task.link_added'               => __( 'Linked a task', 'editorialorbit' ),
			'task.link_removed'             => __( 'Removed a linked task', 'editorialorbit' ),
			'task.attachment_added'         => __( 'Added a file', 'editorialorbit' ),
			'task.attachment_removed'       => __( 'Removed a file', 'editorialorbit' ),
			'run.started'                   => __( 'Started the steps', 'editorialorbit' ),
			'run.closed'                    => __( 'Finished the steps', 'editorialorbit' ),
			'run.migrated'                  => __( 'Moved to a newer set of steps', 'editorialorbit' ),
			'run.reopened'                  => __( 'Reopened the steps', 'editorialorbit' ),
			'run.switched'                  => __( 'Switched to another set of steps', 'editorialorbit' ),
			'step.started'                  => __( 'Started a step', 'editorialorbit' ),
			'step.completed'                => __( 'Completed a step', 'editorialorbit' ),
			'step.approved'                 => __( 'Approved', 'editorialorbit' ),
			'step.self_approved'            => __( 'Approved their own work', 'editorialorbit' ),
			'step.approval_undone'          => __( 'Undid an approval', 'editorialorbit' ),
			'step.review_approved'          => __( 'Approved as a reviewer', 'editorialorbit' ),
			'step.review_changes_requested' => __( 'Asked for changes as a reviewer', 'editorialorbit' ),
			'step.review_not_needed'        => __( 'Reviewers no longer needed', 'editorialorbit' ),
			'step.changes_requested'        => __( 'Asked for changes', 'editorialorbit' ),
			'step.sent_back'                => __( 'Asked for changes', 'editorialorbit' ),
			'step.skipped'                  => __( 'Skipped a step', 'editorialorbit' ),
			'step.reassigned'               => __( 'Reassigned a step', 'editorialorbit' ),
			'approval.reset'                => __( 'Approval reset after an edit', 'editorialorbit' ),
			'gate.passed'                   => __( 'Passed the approval check', 'editorialorbit' ),
			'gate.refused'                  => __( 'Stopped by the approval check', 'editorialorbit' ),
			'gate.overridden'               => __( 'Published without approval', 'editorialorbit' ),
			'gate.passed_imported'          => __( 'Approved before it was imported', 'editorialorbit' ),
			'checklist.advisory_failed'     => __( 'A suggested check didn\'t pass', 'editorialorbit' ),
			'scheduled.reverted'            => __( 'Scheduled publish stopped: needs approval', 'editorialorbit' ),
			'comment.created'               => __( 'Commented', 'editorialorbit' ),
			'comment.edited'                => __( 'Edited a comment', 'editorialorbit' ),
			'comment.deleted'               => __( 'Deleted a comment', 'editorialorbit' ),
			'comment.resolved'              => __( 'Resolved a comment', 'editorialorbit' ),
			'comment.reopened'              => __( 'Reopened a comment', 'editorialorbit' ),
			'brief.created'                 => __( 'Added a brief', 'editorialorbit' ),
			'brief.updated'                 => __( 'Edited the brief', 'editorialorbit' ),
			'brief.deleted'                 => __( 'Deleted the brief', 'editorialorbit' ),
			'brief.ai_accepted'             => __( 'Used an AI suggestion in the brief', 'editorialorbit' ),
			'drafting.started'              => __( 'Started writing', 'editorialorbit' ),
			'campaign.created'              => __( 'Created the campaign', 'editorialorbit' ),
			'campaign.updated'              => __( 'Updated the campaign', 'editorialorbit' ),
			'campaign.deleted'              => __( 'Deleted the campaign', 'editorialorbit' ),
			'campaign.completed'            => __( 'Completed the campaign', 'editorialorbit' ),
			'campaign.moved'                => __( 'Moved the campaign', 'editorialorbit' ),
			'campaign.health_changed'       => __( 'Campaign health changed', 'editorialorbit' ),
			'campaign.brief_updated'        => __( 'Edited the campaign brief', 'editorialorbit' ),
			'content.saved'                 => __( 'Saved a version', 'editorialorbit' ),
			'content.restored'              => __( 'Restored a version', 'editorialorbit' ),
			'content.synced'                => __( 'Updated the post', 'editorialorbit' ),
			'content.sync_failed'           => __( 'Couldn\'t update the post', 'editorialorbit' ),
			'content.detached'              => __( 'Moved to editing in WordPress', 'editorialorbit' ),
			'content.reattached'            => __( 'Moved back to editing in EditorialOrbit', 'editorialorbit' ),
			'content.write_refused'         => __( 'Stopped an edit made outside EditorialOrbit', 'editorialorbit' ),
			'suggestion.accepted'           => __( 'Accepted a suggestion', 'editorialorbit' ),
			'suggestion.rejected'           => __( 'Rejected a suggestion', 'editorialorbit' ),
			'template.created'              => __( 'Created the template', 'editorialorbit' ),
			'template.applied'              => __( 'Used the template', 'editorialorbit' ),
			'template.deleted'              => __( 'Deleted the template', 'editorialorbit' ),
			'agent.connected'               => __( 'Connected an agent', 'editorialorbit' ),
			'agent.disconnected'            => __( 'Disconnected an agent', 'editorialorbit' ),
			'agent.ability_enabled'         => __( 'Let agents do more', 'editorialorbit' ),
			'agent.ability_disabled'        => __( 'Let agents do less', 'editorialorbit' ),
			'agent.access_off'              => __( 'Turned off agent access', 'editorialorbit' ),
			'agent.access_on'               => __( 'Turned agent access back on', 'editorialorbit' ),
			'agent.refused'                 => __( 'An agent was refused', 'editorialorbit' ),
			'site.added'                    => __( 'Added a site', 'editorialorbit' ),
			'site.paired'                   => __( 'Connected a site', 'editorialorbit' ),
			'site.removed'                  => __( 'Removed a site', 'editorialorbit' ),
			'target.added'                  => __( 'Added a site to Where to publish', 'editorialorbit' ),
			'target.removed'                => __( 'Removed a site from Where to publish', 'editorialorbit' ),
			'target.synced'                 => __( 'Updated on the site', 'editorialorbit' ),
			'target.failed'                 => __( 'Couldn\'t publish', 'editorialorbit' ),
			'target.drift'                  => __( 'Changed on the site', 'editorialorbit' ),
			'target.resolved'               => __( 'Sorted out a change on the site', 'editorialorbit' ),
			'preview.link_copied'           => __( 'Copied a preview link', 'editorialorbit' ),
			'team.created'                  => __( 'Created the team', 'editorialorbit' ),
			'team.updated'                  => __( 'Updated the team', 'editorialorbit' ),
			'team.deleted'                  => __( 'Deleted the team', 'editorialorbit' ),
			'team.members_changed'          => __( 'Changed who is in the team', 'editorialorbit' ),
			'publishing.paused'             => __( 'Paused all publishing', 'editorialorbit' ),
			'publishing.resumed'            => __( 'Resumed publishing', 'editorialorbit' ),
			'workflow.saved'                => __( 'Saved a set of steps', 'editorialorbit' ),
			'workflow.deactivated'          => __( 'Turned off a set of steps', 'editorialorbit' ),
			'module.enabled'                => __( 'Turned on a feature', 'editorialorbit' ),
			'module.disabled'               => __( 'Turned off a feature', 'editorialorbit' ),
			'module.defaults_restored'      => __( 'Features reset to their defaults', 'editorialorbit' ),
			'settings.saved'                => __( 'Saved settings', 'editorialorbit' ),
			'roles.changed'                 => __( 'Changed what people can do', 'editorialorbit' ),
			'import.started'                => __( 'Started an import', 'editorialorbit' ),
			'import.finished'               => __( 'Finished an import', 'editorialorbit' ),
			'license.changed'               => __( 'License changed', 'editorialorbit' ),
			'db.migrated'                   => __( 'Database updated', 'editorialorbit' ),
			'instance.safe_mode_on'         => __( 'Paused publishing: this site\'s address changed', 'editorialorbit' ),
			'instance.safe_mode_off'        => __( 'Publishing is on again', 'editorialorbit' ),
			'instance.marked_copy'          => __( 'Marked this site as a copy', 'editorialorbit' ),
			'instance.moved'                => __( 'Made this site the new home', 'editorialorbit' ),
			'instance.use_as_staging'       => __( 'Set this copy as a staging site', 'editorialorbit' ),
			'scheduled.held'                => __( 'Held a scheduled post: publishing is paused', 'editorialorbit' ),
		);
	}
}
