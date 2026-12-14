/**
 * One List cell per column (SCR-PLAN-03 "Elements").
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	AvatarGroup,
	Badge,
	IconCalendar,
	IconComments,
	IconDocument,
	StatusPill,
	Tooltip,
} from '@editorialorbit/ui';
import { CampaignTag } from '../../../common/components/CampaignTag';
import { RefChip } from '../../../common/components/RefChip';
import { taskStatusSlug, taskStep } from '../../../common/components/TaskCard';
import { WithoutApprovalBadge } from '../../../common/components/WithoutApprovalBadge';
import { shortDate } from '../../../common/dates';
import { FIELD_COLUMN, LABEL_COLUMN, fieldText, taskLabels } from './columns';

/** Statuses StatusPill names itself (custom ones pass their label). */
const BUILT_IN = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

const NONE = '—';

/**
 * A person with a small avatar.
 *
 * @param {Object} props
 * @param {Object} props.person   `{id, name}`.
 * @param {Array}  [props.people] Everyone on the step: two or more show as a stack.
 * @param {string} [props.text]   Text after the avatar (defaults to the name).
 */
function Person( { person, people = [], text } ) {
	return (
		<span className="eo-list-view__person">
			{ people.length > 1 ? (
				<AvatarGroup
					size="sm"
					max={ 3 }
					className="eo-list-view__people"
				>
					{ people.map( ( entry ) => (
						<Avatar
							key={ entry.id || entry.name }
							name={ entry.name || '' }
							id={ entry.id }
							size="sm"
						/>
					) ) }
				</AvatarGroup>
			) : (
				<Avatar
					name={ person?.name || '' }
					id={ person?.id }
					size="sm"
					decorative
				/>
			) }
			<span className="eo-list-view__person-text">
				{ text || person?.name }
			</span>
		</span>
	);
}

/**
 * Label tags.
 *
 * @param {Object} props
 * @param {Array}  props.labels `[{type, slug, name}]`.
 */
function Labels( { labels } ) {
	if ( ! labels.length ) {
		return NONE;
	}
	return (
		<span className="eo-list-view__tags">
			{ labels.map( ( label ) => (
				<Badge
					key={ `${ label.type }:${ label.slug }` }
					variant="tag"
					size="sm"
				>
					{ label.name }
				</Badge>
			) ) }
		</span>
	);
}

/**
 * StatusPill props for a task: a built-in status by its slug; a custom one with its word
 * and its colour from `meta.statuses` (the list the Calendar and Board use, R295).
 *
 * @param {Object}      task Task (`status`, `status_label`).
 * @param {Object|null} meta `GET /tasks/filters`.
 * @return {{status: string, label?: string, color?: string}} Props.
 */
export function statusPillProps( task, meta ) {
	const slug = taskStatusSlug( task );
	if ( BUILT_IN.includes( slug ) ) {
		return { status: slug };
	}
	const custom = ( meta?.statuses || [] ).find(
		( entry ) => entry.slug === slug
	);
	return {
		status: slug,
		label: custom?.label || task.status_label || slug,
		color: custom?.color || undefined,
	};
}

/**
 * A task page URL with one more query parameter (`tab=write`, `rail=comments`).
 *
 * @param {string} url   Task page URL.
 * @param {string} param `key=value`.
 * @return {string} URL.
 */
function withParam( url, param ) {
	return `${ url }${ url.includes( '?' ) ? '&' : '?' }${ param }`;
}

/**
 * Quiet row actions at the end of the title cell (round 6): straight to the task's Write
 * tab or its Comments. They show on row hover and whenever one has keyboard focus; the row is their
 * context (WCAG 2.4.4), so their names stay short.
 *
 * @param {Object} props
 * @param {Object} props.task Task.
 */
function RowActions( { task } ) {
	if ( ! task.page_url ) {
		return null;
	}
	const actions = [
		{
			key: 'write',
			href: withParam( task.page_url, 'tab=write' ),
			label: __( 'Write', 'editorialorbit' ),
			Icon: IconDocument,
		},
		{
			key: 'comments',
			href: withParam( task.page_url, 'rail=comments' ),
			label: __( 'Comments', 'editorialorbit' ),
			Icon: IconComments,
		},
	];
	return (
		<span className="eo-list-view__actions">
			{ actions.map( ( { key, href, label, Icon } ) => (
				<Tooltip key={ key } content={ label }>
					<a
						className="eo-list-view__action"
						href={ href }
						aria-label={ label }
					>
						<Icon size={ 15 } strokeWidth={ 1.75 } aria-hidden />
					</a>
				</Tooltip>
			) ) }
		</span>
	);
}

/**
 * The cell of one column.
 *
 * @param {string}      id            Column ID.
 * @param {Object}      task          Task.
 * @param {Object}      ctx           Context.
 * @param {Object}      ctx.dates     Date adapter.
 * @param {Object|null} ctx.meta      `GET /tasks/filters`.
 * @param {boolean}     [ctx.tree]    Rows sit under their campaign (no campaign tag).
 * @param {boolean}     [ctx.showRef] The Ref ID column is hidden: the ref goes under the title.
 * @return {import('react').ReactNode} Content.
 */
export function renderCell( id, task, { dates, meta, tree = false, showRef } ) {
	if ( id.startsWith( LABEL_COLUMN ) ) {
		return (
			<Labels
				labels={ taskLabels(
					task,
					meta,
					id.slice( LABEL_COLUMN.length )
				) }
			/>
		);
	}

	if ( id.startsWith( FIELD_COLUMN ) ) {
		return (
			fieldText( task, meta, id.slice( FIELD_COLUMN.length ), dates ) ||
			NONE
		);
	}

	switch ( id ) {
		case 'title': {
			const campaign =
				! tree && task.campaign?.title ? task.campaign : null;
			const ref = showRef ? task.ref : '';
			return (
				<span className="eo-list-view__title-cell">
					<span className="eo-list-view__title-main">
						<a
							className="eo-list-view__title"
							href={ task.page_url }
						>
							{ task.display_title || task.title }
						</a>
						{ ( campaign || ref ) && (
							<span className="eo-list-view__title-meta">
								{ ref && (
									<span className="eo-list-view__ref">
										{ ref }
									</span>
								) }
								<CampaignTag campaign={ campaign } size="sm" />
							</span>
						) }
					</span>
					<RowActions task={ task } />
				</span>
			);
		}
		case 'ref':
			return <RefChip value={ task.ref } />;
		case 'status': {
			return (
				<>
					<StatusPill
						{ ...statusPillProps( task, meta ) }
						size="sm"
					/>
					<WithoutApprovalBadge task={ task } />
				</>
			);
		}
		case 'step': {
			const { step, person } = taskStep( task );
			if ( ! step ) {
				return NONE;
			}
			const people = ( task?.run?.current_step?.assignees || [] ).filter(
				( entry ) => entry?.name
			);
			return person ? (
				<Person person={ person } people={ people } text={ step } />
			) : (
				step
			);
		}
		case 'post_type': {
			const type = ( meta?.post_types || [] ).find(
				( entry ) => entry.slug === task.post_type
			);
			return type?.label || task.post_type || NONE;
		}
		case 'assignee':
			return task.assignee ? (
				<Person person={ task.assignee } />
			) : (
				<span className="eo-list-view__muted">
					{ __( 'Unassigned', 'editorialorbit' ) }
				</span>
			);
		case 'planned':
			return shortDate( dates, task.planned_at ) || NONE;
		case 'due':
			return task.due_at ? (
				<span
					className={
						task.is_overdue
							? 'eo-list-view__due eo-list-view__due--over'
							: 'eo-list-view__due'
					}
				>
					{ task.is_overdue ? (
						<>
							<span
								className="eo-list-view__bang"
								aria-hidden="true"
							>
								!
							</span>
							<span className="eo-visually-hidden">
								{ __( 'Overdue:', 'editorialorbit' ) }
							</span>
						</>
					) : (
						<IconCalendar
							size={ 13 }
							strokeWidth={ 2 }
							aria-hidden
							className="eo-list-view__due-icon"
						/>
					) }
					{ shortDate( dates, task.due_at ) }
				</span>
			) : (
				NONE
			);
		case 'depends_on': {
			const waiting = task.waiting_on || [];
			if ( ! waiting.length ) {
				return NONE;
			}
			return (
				<span className="eo-list-view__waiting">
					<Badge variant="result" tone="warn" size="sm">
						{ sprintf(
							/* translators: %s: reference ID of the task this one waits for, e.g. TSK-40. */
							__( 'Waiting on %s', 'editorialorbit' ),
							waiting[ 0 ].ref
						) }
					</Badge>
					{ waiting.length > 1 && (
						<span className="eo-list-view__muted">
							{ sprintf(
								/* translators: %d: number of other tasks. */
								__( '+%d', 'editorialorbit' ),
								waiting.length - 1
							) }
						</span>
					) }
				</span>
			);
		}
		case 'sites': {
			const targets = task.targets || [];
			return targets.length
				? targets
						.map( ( target ) => target.site_name || target.domain )
						.filter( Boolean )
						.join( ', ' )
				: NONE;
		}
		case 'labels':
			return <Labels labels={ taskLabels( task, meta ) } />;
		case 'campaign':
			return task.campaign?.title ? (
				<CampaignTag campaign={ task.campaign } size="sm" />
			) : (
				NONE
			);
		case 'updated':
			return shortDate( dates, task.updated_at ) || NONE;
		case 'post_updated':
			return shortDate( dates, task.post_updated_at ) || NONE;
		case 'ai_share':
			return task.ai?.assisted
				? sprintf(
						/* translators: %d: percent of the text written with AI help. */
						__( '%d%%', 'editorialorbit' ),
						Number( task.ai.share ) || 0
				  )
				: NONE;
		default:
			return '';
	}
}

/**
 * The text a column sorts and reads by (the row's accessible name uses Title's).
 *
 * @param {string} id   Column ID.
 * @param {Object} task Task.
 * @return {string} Text.
 */
export function cellText( id, task ) {
	if ( id === 'title' ) {
		return task.display_title || task.title || '';
	}
	return '';
}
