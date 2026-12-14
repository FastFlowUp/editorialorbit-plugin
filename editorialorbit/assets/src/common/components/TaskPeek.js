/**
 * TaskPeek (SCR-WF-05 "Board peek", R44): the compact, read-only preview a board card shows
 * on hover: title, status and flags, owner, due date, campaign and the current step with its
 * person. No tabs, fields or actions; the card and "Open task" open the task page. A
 * non-modal Orbit UI Popover (`hover`): it never traps focus and Esc closes it. Not shown on
 * touch screens (TaskCard leaves it out).
 *
 *   <TaskPeek task={ task } trigger={ <a href={ task.page_url }>{ title }</a> } />
 */
import { __ } from '@wordpress/i18n';
import {
	Avatar,
	DescriptionList,
	Popover,
	StatusPill,
	useDateAdapter,
} from '@editorialorbit/ui';
import { shortDate } from '../dates';
import { RefChip } from './RefChip';
import { taskStatusSlug, taskStep } from './TaskCard';

const BUILT_IN = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

/**
 * The peek's rows as `{term, value}` for DescriptionList.
 *
 * @param {Object} task  Task.
 * @param {Object} dates Date adapter.
 * @return {Array<{term: string, value: any}>} Rows.
 */
export function peekRows( task, dates ) {
	const { step, person } = taskStep( task );
	const rows = [
		{
			term: __( 'Owner', 'editorialorbit' ),
			value: task.assignee ? (
				<span className="eo-task-peek__person">
					<Avatar
						name={ task.assignee.name }
						id={ task.assignee.id }
						size="xs"
						decorative
					/>
					{ task.assignee.name }
				</span>
			) : (
				__( 'Unassigned', 'editorialorbit' )
			),
		},
		{
			term: __( 'Due', 'editorialorbit' ),
			value:
				shortDate( dates, task.due_at ) ||
				__( 'No date', 'editorialorbit' ),
		},
	];
	if ( task.planned_at ) {
		rows.push( {
			term: __( 'Planned', 'editorialorbit' ),
			value: shortDate( dates, task.planned_at ),
		} );
	}
	if ( task.campaign ) {
		rows.push( {
			term: __( 'Campaign', 'editorialorbit' ),
			value: (
				<span className="eo-task-peek__campaign">
					<span
						className="eo-task-card__swatch"
						style={ {
							background: task.campaign.color || undefined,
						} }
						aria-hidden="true"
					/>
					{ task.campaign.title }
				</span>
			),
		} );
	}
	if ( step ) {
		rows.push( {
			term: __( 'Step', 'editorialorbit' ),
			value: person?.name ? `${ step } · ${ person.name }` : step,
		} );
	}
	return rows;
}

/**
 * @param {Object}      props
 * @param {Object}      props.task    Task.
 * @param {JSX.Element} props.trigger The element it is anchored to (the card's link).
 */
export function TaskPeek( { task, trigger } ) {
	const dates = useDateAdapter();
	const status = taskStatusSlug( task );
	const custom = ! BUILT_IN.includes( status );
	const title =
		task.display_title || task.title || __( 'Untitled', 'editorialorbit' );

	return (
		<Popover
			hover
			size="sm"
			placement="right-start"
			trigger={ trigger }
			aria-label={ title }
			className="eo-task-peek"
		>
			<div className="eo-task-peek__head">
				<RefChip value={ task.ref } />
				<p className="eo-task-peek__title">{ title }</p>
				<div className="eo-task-peek__flags">
					<StatusPill
						status={ status }
						label={ custom ? task.status_label : undefined }
						size="sm"
					/>
					{ task.is_overdue && (
						<StatusPill flag="overdue" size="sm" />
					) }
				</div>
			</div>
			<DescriptionList
				variant="compact"
				items={ peekRows( task, dates ) }
				className="eo-task-peek__rows"
			/>
			<a className="eo-task-peek__open" href={ task.page_url }>
				{ __( 'Open task', 'editorialorbit' ) }
			</a>
		</Popover>
	);
}

export default TaskPeek;
