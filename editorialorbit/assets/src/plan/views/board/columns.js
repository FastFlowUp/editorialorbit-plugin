/**
 * Board rules without React (SCR-PLAN-02, EO-PLAN-004): columns in Settings order, tasks by
 * column and by swimlane, which moves a card may make and what a move sends.
 *
 * The server decides every move (`PATCH /tasks/{id}` `{status}` runs
 * `WorkflowService::transition()`, rest-api.md §3); these rules only keep the board from
 * offering drops the server always refuses, and name what is missing while a card is held:
 *
 * - Needs changes is set only by Ask for changes (R48, R92): never a drop target.
 * - Published tasks don't move (`409 eorb_published_locked`); people who can't edit the task
 *   can't drag it (TC-PLAN-004i).
 * - Approved needs `eorb_approve_task`; Scheduled and Published need `eorb_publish` and a
 *   linked post (TC-PLAN-004c, 004d). The publish gate itself is checked by the server: a
 *   refused drop snaps back with its message (TC-PLAN-004e).
 * - A task without a post stays in Draft or a custom status before In review (Plan rule 5).
 */
import { __, sprintf } from '@wordpress/i18n';
import { taskStatusSlug } from '../../../common/components/TaskCard';

/** The six built-in statuses in their default order (R51a). */
export const BUILT_IN = [
	'draft',
	'needs-changes',
	'in-review',
	'approved',
	'scheduled',
	'published',
];

/** Columns folded until the person unfolds them (SCR-PLAN-02 "Column header"). */
export const DEFAULT_FOLDED = [ 'published' ];

/** Swimlane choices (SCR-PLAN-02 "Swimlanes"). */
export const LANES = [ 'none', 'assignee', 'campaign', 'site' ];

/**
 * The built-in status words (ux-guidelines §3.1).
 *
 * @return {Object<string, string>} Slug → label.
 */
export const builtInLabels = () => ( {
	draft: __( 'Draft', 'editorialorbit' ),
	'needs-changes': __( 'Needs changes', 'editorialorbit' ),
	'in-review': __( 'In review', 'editorialorbit' ),
	approved: __( 'Approved', 'editorialorbit' ),
	scheduled: __( 'Scheduled', 'editorialorbit' ),
	published: __( 'Published', 'editorialorbit' ),
} );

/**
 * Columns in Settings order (`GET /tasks/filters` statuses), falling back to the six status
 * words while the filters load.
 *
 * @param {Object|null} meta `GET /tasks/filters`.
 * @return {Array<{slug: string, label: string, color?: string, builtin: boolean}>} Columns.
 */
export function boardColumns( meta ) {
	const labels = builtInLabels();
	const list = meta?.statuses?.length
		? meta.statuses
		: BUILT_IN.map( ( slug ) => ( { slug } ) );
	return list.map( ( status ) => ( {
		...status,
		label: status.label || labels[ status.slug ] || status.slug,
		builtin: BUILT_IN.includes( status.slug ),
	} ) );
}

/**
 * Tasks by column slug, in the order the server sent them. A task whose status has no column
 * (a status just deleted) gets its own group, so it is never lost.
 *
 * @param {Object[]} tasks   Tasks.
 * @param {Object[]} columns Columns.
 * @return {Object<string, Object[]>} Groups.
 */
export function groupByStatus( tasks, columns ) {
	const groups = Object.fromEntries(
		columns.map( ( column ) => [ column.slug, [] ] )
	);
	tasks.forEach( ( task ) => {
		const slug = taskStatusSlug( task );
		( groups[ slug ] || ( groups[ slug ] = [] ) ).push( task );
	} );
	return groups;
}

/**
 * Whether a column is Draft or a custom status ordered before In review (R51a): where quick
 * create may start a task and where a task without a post may go (Plan rule 5).
 *
 * @param {string}   slug    Status slug.
 * @param {Object[]} columns Columns in Settings order.
 * @return {boolean} True before review.
 */
export function isBeforeReview( slug, columns ) {
	if ( slug === 'draft' ) {
		return true;
	}
	const at = columns.findIndex( ( column ) => column.slug === slug );
	const review = columns.findIndex(
		( column ) => column.slug === 'in-review'
	);
	return (
		at >= 0 &&
		review >= 0 &&
		at < review &&
		! columns[ at ].builtin &&
		! BUILT_IN.includes( slug )
	);
}

/**
 * Whether this person may pick the card up at all.
 *
 * @param {Object} task Task.
 * @return {boolean} False for published tasks and tasks they can't edit.
 */
export function isMovable( task ) {
	return task?.can?.edit !== false && task?.status !== 'published';
}

/**
 * Why a card can't be dropped in a column, or '' when the server may accept it.
 *
 * @param {Object}   task    Task.
 * @param {string}   to      Column slug.
 * @param {Object[]} columns Columns in Settings order.
 * @return {string} The hint shown while the card is held ('' = allowed).
 */
export function refusalHint( task, to, columns ) {
	if ( ! task ) {
		return '';
	}
	if ( to === taskStatusSlug( task ) ) {
		return '';
	}
	if ( to === 'needs-changes' ) {
		return __( 'Set only by Ask for changes', 'editorialorbit' );
	}
	if ( ! isMovable( task ) ) {
		return __( 'You can’t move this task', 'editorialorbit' );
	}
	if ( ! task.post_id && ! isBeforeReview( to, columns ) ) {
		return __( 'Needs a linked post first', 'editorialorbit' );
	}
	if ( to === 'approved' && task.can?.approve === false ) {
		const from = taskStatusSlug( task );
		if ( from === 'needs-changes' || isBeforeReview( from, columns ) ) {
			return __( 'Submit for review first', 'editorialorbit' );
		}
		const names = ( task.run?.current_step?.assignees || [] )
			.map( ( person ) => person?.name )
			.filter( Boolean );
		if ( names.length ) {
			return sprintf(
				/* translators: %s: names of the people who can approve. */
				__( 'Only %s can approve this step', 'editorialorbit' ),
				names.join( ', ' )
			);
		}
		return __( 'Only approvers can approve', 'editorialorbit' );
	}
	if (
		( to === 'scheduled' || to === 'published' ) &&
		task.can?.publish === false
	) {
		return __( 'You don’t have permission to publish', 'editorialorbit' );
	}
	return '';
}

/**
 * What a move sends (`PATCH /tasks/{id}`) and what the card shows while it saves. Leaving
 * Needs changes clears `is_sent_back` on screen, because the server stores it as Draft.
 *
 * @param {string} to Column slug.
 * @return {{changes: Object, optimistic: Object}} Request body and optimistic fields.
 */
export function moveRequest( to ) {
	return {
		changes: { status: to },
		optimistic: { status: to, is_sent_back: false },
	};
}

/**
 * The sentence for a refused move: the server's own words (they name what is missing,
 * "Needs approval before publishing", "Only approvers can approve a task."), plus the missing
 * items of a `409 eorb_transition_invalid`.
 *
 * @param {Object} error apiFetch error `{code, message, data}`.
 * @return {string} Message.
 */
export function refusalMessage( error ) {
	if ( error?.code === 'fetch_error' || error?.name === 'TypeError' ) {
		return __(
			'Couldn’t reach the site. Check your connection and try again.',
			'editorialorbit'
		);
	}
	if ( error?.code === 'eorb_publish_gate' && ! error.message ) {
		return __( 'Needs approval before publishing', 'editorialorbit' );
	}
	let message =
		typeof error?.message === 'string' && error.message
			? error.message
			: __( 'Couldn’t move the task.', 'editorialorbit' );
	const missing = Array.isArray( error?.data?.missing )
		? error.data.missing
				.map( ( item ) => item?.label )
				.filter( Boolean )
				.filter( ( label ) => ! message.includes( label ) )
		: [];
	if ( missing.length ) {
		message = sprintf(
			/* translators: 1: the refusal, 2: comma-separated missing items. */
			__( '%1$s Missing: %2$s.', 'editorialorbit' ),
			message,
			missing.join( ', ' )
		);
	}
	return message;
}

/**
 * The toast after a move: "Submitted for review" when Draft → In review starts the review
 * (TC-PLAN-004b), otherwise "Moved to In review".
 *
 * @param {string} from  Column the card left.
 * @param {string} to    Column it landed in.
 * @param {string} label The new column's name.
 * @return {string} Message.
 */
export function movedMessage( from, to, label ) {
	if ( to === 'in-review' && from !== 'approved' && from !== 'scheduled' ) {
		return __( 'Submitted for review', 'editorialorbit' );
	}
	/* translators: %s: status name, such as "In review". */
	return sprintf( __( 'Moved to %s', 'editorialorbit' ), label );
}

/**
 * Whether Undo can put a moved card back: never into Needs changes (only Ask for changes sets
 * it) and never out of Published (published tasks are locked).
 *
 * @param {string} from Column the card left.
 * @param {string} to   Column it landed in.
 * @return {boolean} True when Undo may show.
 */
export function canUndoMove( from, to ) {
	return from !== 'needs-changes' && to !== 'published';
}

/**
 * The lanes a task belongs to. A task with several sites shows in each site's lane.
 *
 * @param {Object} task Task.
 * @param {string} by   `assignee`, `campaign` or `site`.
 * @return {Array<{key: string, label: string, color?: string}>} Lanes.
 */
export function taskLanes( task, by ) {
	if ( by === 'assignee' ) {
		return task.assignee?.id
			? [
					{
						key: `u${ task.assignee.id }`,
						label: task.assignee.name || '',
					},
			  ]
			: [ { key: 'u0', label: __( 'Unassigned', 'editorialorbit' ) } ];
	}
	if ( by === 'campaign' ) {
		return task.campaign?.id
			? [
					{
						key: `c${ task.campaign.id }`,
						label: task.campaign.title || '',
						color: task.campaign.color,
					},
			  ]
			: [ { key: 'c0', label: __( 'No campaign', 'editorialorbit' ) } ];
	}
	if ( by === 'site' ) {
		const sites = Array.isArray( task.targets ) ? task.targets : [];
		return sites.length
			? sites.map( ( site ) => ( {
					key: `s${ site.site_id }`,
					label: site.site_name || '',
			  } ) )
			: [ { key: 's-none', label: __( 'No site', 'editorialorbit' ) } ];
	}
	return [ { key: 'all', label: '' } ];
}

/**
 * Tasks by swimlane, lanes sorted by name with the "none" lane last.
 *
 * @param {Object[]} tasks Tasks.
 * @param {string}   by    `none`, `assignee`, `campaign` or `site`.
 * @return {Array<{key: string, label: string, color?: string, tasks: Object[]}>} Lanes.
 */
export function groupByLane( tasks, by ) {
	if ( ! by || by === 'none' ) {
		return [ { key: 'all', label: '', tasks } ];
	}
	const lanes = new Map();
	tasks.forEach( ( task ) => {
		taskLanes( task, by ).forEach( ( lane ) => {
			if ( ! lanes.has( lane.key ) ) {
				lanes.set( lane.key, { ...lane, tasks: [] } );
			}
			lanes.get( lane.key ).tasks.push( task );
		} );
	} );
	const empty = ( key ) => /^(u0|c0|s-none)$/.test( key );
	return [ ...lanes.values() ].sort( ( a, b ) => {
		if ( empty( a.key ) !== empty( b.key ) ) {
			return empty( a.key ) ? 1 : -1;
		}
		return a.label.localeCompare( b.label );
	} );
}
