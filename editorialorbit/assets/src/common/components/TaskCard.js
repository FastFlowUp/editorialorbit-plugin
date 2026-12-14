/**
 * TaskCard (R42 board cards, EO-PLAN-004; SCR-PLAN-02 "Card"): the title first, then the
 * campaign as a tinted tag, then current step + who (an avatar stack when several people
 * share the step), site icons and the due date chip (red with "!" when overdue; R862). The column or day
 * already says the status, so the card carries no status chip. The whole card opens the
 * task page (`page=eorb-task&id=…`, R44): the title is a link stretched over the card, so
 * drag handles and menus layered above it still work.
 *
 *   <TaskCard task={ task } peek />                         // board: hover shows TaskPeek
 *   <TaskCard task={ task } fields={ { ref: true } } />     // show the ref ID too
 *   <TaskCard task={ task } compact />                      // calendar chip size
 *
 * Built from Orbit UI Avatar, StatusPill and Popover (through TaskPeek).
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	AvatarGroup,
	IconCalendar,
	useDateAdapter,
} from '@editorialorbit/ui';
import { shortDate } from '../dates';
import { RefChip } from './RefChip';
import { TaskPeek } from './TaskPeek';
import { WithoutApprovalBadge } from './WithoutApprovalBadge';
import { WaitingOnBadge } from './WaitingOnBadge';
import './task-card.scss';

/** Card fields shown by default ("Card fields" popover; ref ID off by default). */
export const DEFAULT_CARD_FIELDS = Object.freeze( {
	ref: false,
	campaign: true,
	step: true,
	sites: true,
	due: true,
} );

/**
 * The status word slug to show for a task: Needs changes is a status (R48) even though it is
 * stored as `draft` + `is_sent_back`.
 *
 * @param {Object} task Task.
 * @return {string} Status slug.
 */
export function taskStatusSlug( task ) {
	if ( task?.is_sent_back && task.status === 'draft' ) {
		return 'needs-changes';
	}
	return task?.status || 'draft';
}

/**
 * The current step name and the person on it, for "Approval · Priya Shah".
 *
 * @param {Object} task Task.
 * @return {{step: string, person: Object|null}} Step name ('' without a run) and person.
 */
export function taskStep( task ) {
	const current = task?.run?.current_step;
	const person =
		current?.assignees?.find( ( entry ) => entry?.name ) ||
		task?.assignee ||
		null;
	return { step: current?.name || '', person };
}

/**
 * The date a card shows: the task's due date, else its current step's due date (EO-WF-013),
 * else the planned date.
 *
 * @param {Object} task Task.
 * @return {string|null} ISO date-time.
 */
export const cardDate = ( task ) =>
	task?.due_at || task?.run?.current_step?.due_at || task?.planned_at || null;

/**
 * Whether peeks can show: not on touch screens (SCR-WF-05).
 *
 * @return {boolean} True with a mouse.
 */
const canHover = () =>
	typeof window === 'undefined' ||
	! window.matchMedia ||
	! window.matchMedia( '(hover: none)' ).matches;

/**
 * @param {Object}   props
 * @param {Object}   props.task        Task (rest-api.md §1.4).
 * @param {Object}   [props.fields]    Which fields show (DEFAULT_CARD_FIELDS keys).
 * @param {boolean}  [props.peek]      Show the board peek on hover.
 * @param {boolean}  [props.compact]   Title and status dot only (calendar chips).
 * @param {string}   [props.href]      Where the card goes (the task page by default).
 * @param {Function} [props.onOpen]    Called on click; call `event.preventDefault()` to stay.
 * @param {Object}   [props.linkProps] Extra props for the title link.
 * @param {boolean}  [props.asLink]    `false` when the card itself is the control (the
 *                                     Board's draggable button): the title is plain text,
 *                                     since a link inside a button is a nested control
 *                                     (axe `nested-interactive`), and Ctrl/Cmd or middle
 *                                     click still opens the task in a new tab.
 * @param {string}   [props.className] Extra class.
 */
export function TaskCard( {
	task,
	fields,
	peek = false,
	compact = false,
	href,
	onOpen,
	linkProps,
	asLink = true,
	className,
	...rest
} ) {
	const dates = useDateAdapter();
	if ( ! task ) {
		return null;
	}
	const show = { ...DEFAULT_CARD_FIELDS, ...( fields || {} ) };
	const url = href || task.page_url || '#';
	const title =
		task.display_title || task.title || __( 'Untitled', 'editorialorbit' );
	const { step, person } = taskStep( task );
	const people = ( task?.run?.current_step?.assignees || [] ).filter(
		( entry ) => entry?.name
	);
	const when = cardDate( task );
	const overdue = !! task.is_overdue;
	const sites = Array.isArray( task.targets ) ? task.targets : [];
	const status = taskStatusSlug( task );

	const openInNewTab = ( event ) => {
		if ( '#' === url ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		window.open( url, '_blank', 'noopener' );
	};
	const link = asLink ? (
		<a
			className="eo-task-card__link"
			href={ url }
			onClick={ onOpen ? ( event ) => onOpen( event, task ) : undefined }
			{ ...linkProps }
		>
			{ title }
		</a>
	) : (
		// Pointer extras only: the card around it is the keyboard control (Enter opens).
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
		<span
			className="eo-task-card__link"
			onClick={ ( event ) => {
				if ( event.ctrlKey || event.metaKey || event.shiftKey ) {
					openInNewTab( event );
				}
			} }
			onAuxClick={ ( event ) => {
				if ( 1 === event.button ) {
					openInNewTab( event );
				}
			} }
		>
			{ title }
		</span>
	);

	const classes = [
		'eo-task-card',
		compact && 'eo-task-card--compact',
		overdue && 'is-overdue',
		className,
	]
		.filter( Boolean )
		.join( ' ' );

	const hasStep = show.step && ( step || person );
	const hasFooter =
		( show.sites && sites.length > 0 ) || ( show.due && when );

	return (
		<div
			className={ classes }
			data-task-id={ task.id }
			data-status={ status }
			{ ...rest }
		>
			<p className="eo-task-card__title">
				{ compact && (
					<span
						className={ `eo-task-card__dot eo-task-card__dot--${ status }` }
						aria-hidden="true"
					/>
				) }
				{ peek && canHover() ? (
					<TaskPeek task={ task } trigger={ link } />
				) : (
					link
				) }
			</p>
			{ ! compact && <WithoutApprovalBadge task={ task } /> }
			{ ! compact && task.waiting_on?.length > 0 && (
				<div className="eo-task-card__waiting">
					<WaitingOnBadge waiting={ task.waiting_on } />
				</div>
			) }
			{ ! compact &&
				( ( show.campaign && task.campaign ) || show.ref ) && (
					<div className="eo-task-card__tags">
						{ show.campaign && task.campaign && (
							<span
								className="eo-task-card__campaign"
								style={
									task.campaign.color
										? {
												'--eo-task-campaign':
													task.campaign.color,
										  }
										: undefined
								}
							>
								<span
									className="eo-task-card__swatch"
									aria-hidden="true"
								/>
								<span className="eo-task-card__campaign-name">
									{ task.campaign.title }
								</span>
							</span>
						) }
						{ show.ref && <RefChip value={ task.ref } /> }
					</div>
				) }
			{ ! compact && ( hasStep || hasFooter ) && (
				<div className="eo-task-card__meta">
					{ hasStep && (
						<div className="eo-task-card__step">
							{ people.length > 1 ? (
								<AvatarGroup
									size="xs"
									max={ 3 }
									className="eo-task-card__people"
								>
									{ people.map( ( entry ) => (
										<Avatar
											key={ entry.id || entry.name }
											name={ entry.name || '' }
											id={ entry.id }
											size="xs"
										/>
									) ) }
								</AvatarGroup>
							) : (
								<Avatar
									name={ person?.name || '' }
									id={ person?.id }
									size="xs"
									decorative
								/>
							) }
							{ step && (
								<strong className="eo-task-card__step-name">
									{ step }
								</strong>
							) }
							{ step && person?.name && (
								<span
									aria-hidden="true"
									className="eo-task-card__sep"
								>
									·
								</span>
							) }
							<span className="eo-task-card__person">
								{ person?.name ||
									__( 'Unassigned', 'editorialorbit' ) }
							</span>
						</div>
					) }
					{ hasFooter && (
						<div className="eo-task-card__footer">
							<span className="eo-task-card__sites">
								{ show.sites &&
									sites.map( ( site ) => (
										<span
											key={ site.site_id }
											className="eo-task-card__site"
											title={ site.site_name }
										>
											{ String( site.site_name || '?' )
												.charAt( 0 )
												.toUpperCase() }
										</span>
									) ) }
							</span>
							{ show.due && when && (
								<span
									className="eo-task-card__due"
									title={
										overdue
											? sprintf(
													/* translators: %s: a date, e.g. "6 Nov". */
													__(
														'Overdue, due %s',
														'editorialorbit'
													),
													shortDate( dates, when )
											  )
											: undefined
									}
								>
									{ overdue ? (
										<span
											aria-hidden="true"
											className="eo-task-card__bang"
										>
											!
										</span>
									) : (
										<IconCalendar
											size={ 13 }
											strokeWidth={ 2 }
											aria-hidden
											className="eo-task-card__due-icon"
										/>
									) }
									{ overdue && (
										<span className="eo-visually-hidden">
											{ __(
												'Overdue:',
												'editorialorbit'
											) }
										</span>
									) }
									{ shortDate( dates, when ) }
								</span>
							) }
						</div>
					) }
				</div>
			) }
		</div>
	);
}

export default TaskCard;
