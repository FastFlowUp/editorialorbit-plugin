/**
 * What a task looks like on the Plan calendar (EO-PLAN-001 AC1, SCR-PLAN-01 "Task chip"):
 * status dot, the time on the site's clock when the task has one (week view, Scheduled
 * mode), the title (two lines), a type icon for anything other than a post, and the
 * assignee's avatar. Overdue tasks get a red outline. Built on CalendarChip's classes so
 * it matches the Orbit UI calendar; Calendar wraps it in the link that opens the task.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Avatar, IconFile, StatusPill } from '@editorialorbit/ui';

/**
 * @param {Object}  props
 * @param {Object}  props.event      Calendar event from toEvent() (`task`, `time`, status).
 * @param {Object}  [props.types]    Post type slug → label (`meta.post_types`).
 * @param {boolean} [props.showTime] Show the time (week view and Scheduled mode).
 */
export function PlanChip( { event, types = {}, showTime = false } ) {
	const task = event.task || {};
	const type =
		task.post_type && task.post_type !== 'post' ? task.post_type : '';
	const assignee = task.assignee;
	const classes = [
		'eo-calendar-chip',
		'eo-calendar-chip--full',
		'eo-plan-chip',
		event.flag === 'overdue' && 'is-overdue',
	]
		.filter( Boolean )
		.join( ' ' );

	return (
		<span
			className={ classes }
			style={
				event.campaignColor
					? { '--eo-plan-chip-campaign': event.campaignColor }
					: undefined
			}
		>
			<StatusPill
				status={ event.status }
				color={ event.statusColor }
				label={ event.statusLabel }
				variant="dot"
				className="eo-calendar-chip__dot"
			/>
			<span className="eo-plan-chip__body">
				{ showTime && event.time && (
					<time className="eo-plan-chip__time">{ event.time }</time>
				) }
				<span className="eo-plan-chip__title">{ event.title }</span>
			</span>
			{ event.flag === 'overdue' && (
				<span className="eo-visually-hidden">
					{ __( 'Overdue', 'editorialorbit' ) }
				</span>
			) }
			{ type && (
				<span
					className="eo-plan-chip__type"
					role="img"
					aria-label={ types[ type ] || type }
					title={ types[ type ] || type }
				>
					<IconFile size={ 12 } aria-hidden="true" />
				</span>
			) }
			{ assignee?.name && (
				<Avatar
					className="eo-plan-chip__avatar"
					name={ assignee.name }
					id={ assignee.id }
					src={ assignee.avatar }
					size="xs"
					aria-label={ sprintf(
						/* translators: %s: person's name. */
						__( 'Assigned to %s', 'editorialorbit' ),
						assignee.name
					) }
				/>
			) }
		</span>
	);
}
