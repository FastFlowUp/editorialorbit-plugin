/**
 * The "Published without approval" badge (EO-WF-019 AC5, TC-WF-019): a task whose approval
 * check was overridden (R19) carries it on the task page, Plan and Home.
 */
import { __ } from '@wordpress/i18n';
import { Badge } from '@editorialorbit/ui';

/**
 * Whether the task went live, or is scheduled, without approval (the "Published without
 * approval" badge, TC-WF-019): its run's approval check was overridden.
 *
 * @param {Object} task Task (any shape with `run.gate_state`).
 * @return {boolean} Overridden.
 */
export function publishedWithoutApproval( task ) {
	return (
		task?.run?.gate_state === 'overridden' &&
		( task.status === 'published' || task.status === 'scheduled' )
	);
}

/**
 * The "Published without approval" badge, or nothing.
 *
 * @param {Object} props
 * @param {Object} props.task   Task.
 * @param {string} [props.size] Badge size.
 */
export function WithoutApprovalBadge( { task, size = 'sm' } ) {
	if ( ! publishedWithoutApproval( task ) ) {
		return null;
	}
	return (
		<Badge variant="result" tone="warn" size={ size }>
			{ __( 'Published without approval', 'editorialorbit' ) }
		</Badge>
	);
}
