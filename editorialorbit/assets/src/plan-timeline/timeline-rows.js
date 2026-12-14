/**
 * Plan › Timeline (M1-T51, SCR-PLAN-04, EO-PLAN-014, EO-PLAN-021): the pure parts, so they
 * can be tested without a page. Campaigns, sub-campaigns and tasks become Orbit UI Timeline
 * rows; a bar's new dates become the `PATCH` body that saves them.
 *
 * - A campaign's bar runs from its start to its end date. A sub-campaign outside its parent's
 *   dates carries the warning "Outside the dates of <parent>" (R32c): a warning, never a block.
 * - A task's bar runs from its due date to its planned (publish) date when it is due before
 *   it goes out; otherwise it is a milestone on its planned date (R207, proposed).
 * - "Colour by" Campaign (default), Status, Label or Assignee tints the task bars; campaign
 *   bars always keep their own colour.
 */
import { __ } from '@wordpress/i18n';
import {
	addDays,
	plannedOnDay,
	startOfWeek,
	wallTime,
	zonedToIso,
} from '../plan/views/calendar/calendar-dates';
import { hierarchyRows } from '../campaign-hierarchy/tree';
import { outsideParent, outsideText } from '../common/campaigns';

/** Zoom levels the Timeline offers (R207: "Day" is Week's day columns). */
export const ZOOMS = [ 'week', 'month', 'quarter' ];

/** "Colour by" choices; the first is the default. */
export const COLOUR_BY = [ 'campaign', 'status', 'label', 'assignee' ];

/** Statuses Orbit UI has colour tokens for; others take theirs from Settings › Statuses. */
const BUILT_IN = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

/**
 * A task's status slug as the Plan shows it: a draft sent back reads Needs changes.
 *
 * @param {Object} task Task.
 * @return {string} Slug.
 */
export function taskStatusSlug( task ) {
	if ( task?.is_sent_back && task.status === 'draft' ) {
		return 'needs-changes';
	}
	return task?.status || 'draft';
}

/**
 * The sentence for a refused change (SCR-PLAN-04 "Error"): the server's own words for the
 * refusals people can act on, else "Couldn't change the dates. Try again."
 *
 * @param {any} error What the request rejected with (`{code, message, data}`).
 * @return {string} Message.
 */
export function changeErrorMessage( error ) {
	const code = error?.code || '';
	if ( code === 'eorb_publish_gate' ) {
		return __( 'Needs approval before publishing', 'editorialorbit' );
	}
	if ( code === 'rest_invalid_param' ) {
		const params = error?.data?.params || {};
		const first = Object.values( params )[ 0 ];
		if ( typeof first === 'string' && first ) {
			return first;
		}
	}
	const known = [
		'eorb_no_publish_cap',
		'eorb_published_locked',
		'eorb_transition_invalid',
		'eorb_conflict',
		'eorb_dates_invalid',
		'rest_forbidden',
	];
	if ( known.includes( code ) && error?.message ) {
		return error.message;
	}
	return __( 'Couldn’t change the dates. Try again.', 'editorialorbit' );
}

/** Orbit UI's campaign colour names (tokens: `--eo-color-campaign-*`), for labels and people. */
const PALETTE = [
	'violet',
	'blue',
	'sky',
	'rose',
	'red',
	'green',
	'amber',
	'slate',
];

const HEALTH = {
	on_track: 'on-track',
	at_risk: 'at-risk',
	off_track: 'off-track',
};

/**
 * The zoom to show: a saved one Orbit UI has, `day` as Week, else Month (EO-PLAN-014).
 *
 * @param {string} saved `eorb_plan_prefs.timeline_zoom`.
 * @return {string} `week`, `month` or `quarter`.
 */
export function zoomFrom( saved ) {
	if ( saved === 'day' ) {
		return 'week';
	}
	return ZOOMS.includes( saved ) ? saved : 'month';
}

/**
 * A row ID: `c12` for a campaign, `t34` for a task, `none` for "No campaign".
 *
 * @param {string} kind `campaign` or `task`.
 * @param {number} id   ID.
 * @return {string} Row ID.
 */
export function rowId( kind, id ) {
	return `${ kind === 'campaign' ? 'c' : 't' }${ id }`;
}

/**
 * The kind and ID behind a row ID.
 *
 * @param {string} id Row ID.
 * @return {{kind: string, id: number}|null} `{kind: 'campaign'|'task', id}`, or null.
 */
export function parseRowId( id ) {
	const match = /^([ct])(\d+)$/.exec( String( id ) );
	if ( ! match ) {
		return null;
	}
	return {
		kind: match[ 1 ] === 'c' ? 'campaign' : 'task',
		id: Number( match[ 2 ] ),
	};
}

const addMonths = ( day, months ) => {
	const [ year, month ] = day.split( '-' ).map( Number );
	const date = new Date( Date.UTC( year, month - 1 + months, 1 ) );
	return date.toISOString().slice( 0, 10 );
};

const startOfMonth = ( day ) => `${ day.slice( 0, 7 ) }-01`;

/**
 * The window a zoom opens on, in whole periods like Orbit UI's: five weeks from the week
 * before this one, three months from last month, or a year from three months back.
 *
 * @param {string} today        `YYYY-MM-DD` on the site's clock.
 * @param {string} zoom         `week`, `month` or `quarter`.
 * @param {number} weekStartsOn 0 = Sunday … 6 = Saturday.
 * @return {{start: string, end: string}} Days.
 */
export function defaultWindow( today, zoom, weekStartsOn = 0 ) {
	if ( zoom === 'quarter' ) {
		const start = addMonths( startOfMonth( today ), -3 );
		return {
			start,
			end: addDays( addMonths( startOfMonth( today ), 9 ), -1 ),
		};
	}
	if ( zoom === 'month' ) {
		const first = addMonths( startOfMonth( today ), -1 );
		const last = addDays( addMonths( startOfMonth( today ), 2 ), -1 );
		return {
			start: startOfWeek( first, weekStartsOn ),
			end: addDays( startOfWeek( last, weekStartsOn ), 6 ),
		};
	}
	const start = addDays( startOfWeek( today, weekStartsOn ), -7 );
	return { start, end: addDays( start, 34 ) };
}

/**
 * Where a task's bar sits: from its due date to its planned date when it is due earlier,
 * else a milestone on its planned date. Null without a planned date.
 *
 * @param {Object} task     Task (`planned_at`, `due_at`).
 * @param {string} timeZone Site time zone.
 * @return {{start: string, end: string, kind: string}|null} Days and row kind.
 */
export function taskSpan( task, timeZone ) {
	const planned = task?.planned_at
		? wallTime( task.planned_at, timeZone )?.day
		: '';
	if ( ! planned ) {
		return null;
	}
	const due = task.due_at ? wallTime( task.due_at, timeZone )?.day : '';
	if ( due && due < planned ) {
		return { start: due, end: planned, kind: 'task' };
	}
	return { start: planned, end: planned, kind: 'milestone' };
}

/**
 * The `PATCH /tasks/{id}` body for a task's new bar: a milestone moves its planned date; a
 * range keeps each date's time of day, the due date following the start and the planned date
 * the end. Only fields that change are sent; null when nothing does.
 *
 * @param {Object}                       task     Task as it is.
 * @param {{start: string, end: string}} dates    New days.
 * @param {string}                       timeZone Site time zone.
 * @return {Object|null} Changes.
 */
export function taskChanges( task, dates, timeZone ) {
	const span = taskSpan( task, timeZone );
	if ( ! span ) {
		return null;
	}
	if ( span.kind === 'milestone' ) {
		const day = dates.start !== span.start ? dates.start : dates.end;
		return day === span.start ? null : plannedOnDay( task, day, timeZone );
	}
	const changes = {};
	if ( dates.end !== span.end ) {
		Object.assign( changes, plannedOnDay( task, dates.end, timeZone ) );
	}
	if ( dates.start !== span.start ) {
		const time = wallTime( task.due_at, timeZone )?.time || '12:00:00';
		changes.due_at = zonedToIso( dates.start, time, timeZone );
	}
	return Object.keys( changes ).length ? changes : null;
}

/**
 * The body that puts a task's dates back (Undo).
 *
 * @param {Object} task    Task as it was.
 * @param {Object} changes What was sent.
 * @return {Object} `PATCH` body.
 */
export function taskUndo( task, changes ) {
	const body = { confirm_past_date: true };
	if ( 'planned_at' in changes ) {
		body.planned_at = task.planned_at;
		body.planned_all_day = !! task.planned_all_day;
	}
	if ( 'due_at' in changes ) {
		body.due_at = task.due_at;
	}
	return body;
}

/**
 * Whether this person may drag a task's bar: they can edit it and it isn't published.
 *
 * @param {Object} task Task.
 * @return {boolean} Editable.
 */
export function canMoveTask( task ) {
	return !! task?.can?.edit && task.status !== 'published';
}

/**
 * A stable palette colour for a key (a label or a person).
 *
 * @param {string|number} key Key.
 * @return {string} Campaign colour name.
 */
export function paletteColour( key ) {
	const text = String( key );
	let hash = 0;
	for ( let i = 0; i < text.length; i++ ) {
		hash = ( hash * 31 + text.charCodeAt( i ) ) % 2147483647;
	}
	return PALETTE[ hash % PALETTE.length ];
}

/**
 * A task bar's tint for "Colour by".
 *
 * @param {Object}   task                 Task.
 * @param {string}   colourBy             `campaign`, `status`, `label` or `assignee`.
 * @param {Object}   context
 * @param {Object[]} [context.statuses]   `meta.statuses` (`{slug, color}`).
 * @param {Object[]} [context.labelTypes] `meta.label_types` (`{slug}`), in Settings order.
 * @param {Map}      [context.campaigns]  Campaign ID → campaign.
 * @return {string|undefined} Colour name, hex or CSS colour.
 */
export function taskColour( task, colourBy, context = {} ) {
	if ( colourBy === 'status' ) {
		const status = taskStatusSlug( task );
		if ( BUILT_IN.includes( status ) ) {
			return `var(--eo-color-status-${ status }-dot)`;
		}
		return (
			( context.statuses || [] ).find(
				( entry ) => entry.slug === status
			)?.color || undefined
		);
	}
	if ( colourBy === 'label' ) {
		const labels = task?.labels || {};
		const types = ( context.labelTypes || [] ).map( ( type ) => type.slug );
		Object.keys( labels ).forEach( ( slug ) => {
			if ( ! types.includes( slug ) ) {
				types.push( slug );
			}
		} );
		for ( const type of types ) {
			const first = Array.isArray( labels[ type ] )
				? labels[ type ][ 0 ]
				: '';
			if ( first ) {
				return paletteColour( `${ type }:${ first }` );
			}
		}
		return undefined;
	}
	if ( colourBy === 'assignee' ) {
		return task?.assignee?.id
			? paletteColour( `user:${ task.assignee.id }` )
			: undefined;
	}
	const id = task?.campaign?.id;
	return (
		task?.campaign?.color ||
		( id && context.campaigns?.get( id )?.color ) ||
		undefined
	);
}

/**
 * One task as a Timeline row, or null without a planned date.
 *
 * @param {Object} task             Task.
 * @param {Object} options
 * @param {string} options.timeZone Site time zone.
 * @param {string} options.colourBy "Colour by".
 * @param {Object} options.context  See taskColour().
 * @return {Object|null} Row.
 */
export function taskRow( task, { timeZone, colourBy, context } ) {
	const span = taskSpan( task, timeZone );
	if ( ! span ) {
		return null;
	}
	const status = taskStatusSlug( task );
	const custom = BUILT_IN.includes( status )
		? null
		: ( context?.statuses || [] ).find(
				( entry ) => entry.slug === status
		  );
	return {
		id: rowId( 'task', task.id ),
		label:
			task.display_title ||
			task.title ||
			__( 'Untitled', 'editorialorbit' ),
		kind: span.kind,
		start: span.start,
		end: span.end,
		status,
		statusLabel: custom?.label || undefined,
		statusColor: custom?.color || undefined,
		flag: task.is_overdue ? 'overdue' : undefined,
		color: taskColour( task, colourBy, context ),
		href: task.page_url || undefined,
		editable: canMoveTask( task ),
	};
}

/**
 * One campaign as a Timeline row (children added by the caller).
 *
 * @param {Object}      campaign  Campaign.
 * @param {Object|null} parent    Its parent campaign, for the dates warning.
 * @param {boolean}     canManage `eorb_manage_campaigns`.
 * @return {Object} Row.
 */
export function campaignRow( campaign, parent, canManage ) {
	const outside = parent
		? outsideParent( campaign.start_date, campaign.end_date, parent )
		: false;
	return {
		id: rowId( 'campaign', campaign.id ),
		label: campaign.title || __( 'Untitled', 'editorialorbit' ),
		kind: 'campaign',
		start: campaign.start_date || undefined,
		end: campaign.end_date || undefined,
		color: campaign.color || undefined,
		health: HEALTH[ campaign.health ] || undefined,
		href: campaign.page_url || undefined,
		editable: canManage && campaign.can?.edit !== false,
		warning: outside ? outsideText( parent.title || '' ) : undefined,
	};
}

/**
 * Whether a campaign's dates meet the window (a campaign without dates never does).
 *
 * @param {Object} campaign Campaign.
 * @param {Object} range    `{start, end}` days.
 * @return {boolean} Overlaps.
 */
function overlaps( campaign, range ) {
	const start = campaign.start_date || campaign.end_date;
	const end = campaign.end_date || campaign.start_date;
	return !! start && start <= range.end && end >= range.start;
}

/**
 * The Timeline's rows: campaigns with their tasks, then their sub-campaigns, nested (the
 * hierarchy, EO-PLAN-014), or the same rows one after another with "Show campaign hierarchy"
 * off; tasks without a campaign last under "No campaign".
 *
 * Without filters a campaign shows when its dates meet the window or it holds tasks; with
 * filters only campaigns holding matching tasks show (like the List's hierarchy).
 *
 * @param {Object[]} tasks              Tasks in the window (`GET /tasks`).
 * @param {Object[]} campaigns          Top-level campaigns with `children` (`GET /campaigns?tree=1`).
 * @param {Object}   options
 * @param {boolean}  options.hierarchy  Nest rows.
 * @param {boolean}  options.hasFilters Filters or search on.
 * @param {Object}   options.range      `{start, end}` days shown.
 * @param {string}   options.timeZone   Site time zone.
 * @param {string}   options.colourBy   "Colour by".
 * @param {boolean}  options.canManage  `eorb_manage_campaigns`.
 * @param {Object}   [options.meta]     `GET /tasks/filters` (statuses, label types).
 * @return {Object[]} Timeline rows.
 */
export function timelineRows( tasks, campaigns, options ) {
	const {
		hierarchy = true,
		hasFilters = false,
		range,
		timeZone,
		colourBy = 'campaign',
		canManage = false,
		meta = null,
	} = options;
	const byId = new Map();
	const collect = ( list ) =>
		( list || [] ).forEach( ( campaign ) => {
			byId.set( campaign.id, campaign );
			collect( campaign.children );
		} );
	collect( campaigns );
	const context = {
		statuses: meta?.statuses || [],
		labelTypes: meta?.label_types || [],
		campaigns: byId,
	};
	const dated = ( tasks || [] ).filter( ( task ) =>
		taskSpan( task, timeZone )
	);
	const { rows: grouped } = hierarchyRows( dated, campaigns, {
		hasFilters,
		noCampaign: __( 'No campaign', 'editorialorbit' ),
	} );

	const toRows = ( node, parent ) => {
		if ( ! node.hierarchy ) {
			return taskRow( node, { timeZone, colourBy, context } );
		}
		const { campaign, label } = node.hierarchy;
		const children = node.children
			.map( ( child ) => toRows( child, campaign ) )
			.filter( Boolean );
		if ( ! campaign ) {
			return children.length
				? {
						id: 'none',
						label,
						kind: 'campaign',
						editable: false,
						children,
				  }
				: null;
		}
		if (
			! children.length &&
			( hasFilters || ! overlaps( campaign, range ) )
		) {
			return null;
		}
		const row = campaignRow( campaign, parent, canManage );
		return children.length ? { ...row, children } : row;
	};

	const rows = grouped
		.map( ( node ) => toRows( node, null ) )
		.filter( Boolean );
	if ( hierarchy ) {
		return rows;
	}
	const flat = [];
	const walk = ( list ) =>
		list.forEach( ( { children, ...row } ) => {
			if ( row.id !== 'none' ) {
				flat.push( row );
			}
			walk( children || [] );
		} );
	walk( rows );
	return flat;
}

/**
 * The rows that fold (have children).
 *
 * @param {Object[]} rows Timeline rows.
 * @return {string[]} Row IDs.
 */
export function parentIds( rows ) {
	const out = [];
	const walk = ( list ) =>
		( list || [] ).forEach( ( row ) => {
			if ( row.children?.length ) {
				out.push( row.id );
				walk( row.children );
			}
		} );
	walk( rows );
	return out;
}

/**
 * Open rows from the folded campaign IDs kept in `eorb_plan_prefs.timeline_collapsed`.
 *
 * @param {Object[]} rows      Timeline rows.
 * @param {number[]} collapsed Campaign IDs.
 * @return {string[]} Row IDs to show open.
 */
export function expandedFrom( rows, collapsed ) {
	const folded = new Set(
		( collapsed || [] ).map( ( id ) => rowId( 'campaign', id ) )
	);
	return parentIds( rows ).filter( ( id ) => ! folded.has( id ) );
}

/**
 * The campaign IDs to keep folded after the Timeline's open rows changed: the ones folded
 * now among the rows shown, plus earlier ones not shown at the moment.
 *
 * @param {Object[]} rows      Timeline rows.
 * @param {string[]} expanded  Open row IDs.
 * @param {number[]} collapsed What was kept before.
 * @return {number[]} Campaign IDs, at most 500.
 */
export function collapsedFrom( rows, expanded, collapsed ) {
	const parents = parentIds( rows );
	const open = new Set( expanded );
	const shown = new Set(
		parents
			.map( parseRowId )
			.filter( Boolean )
			.map( ( entry ) => entry.id )
	);
	const kept = ( collapsed || [] ).filter( ( id ) => ! shown.has( id ) );
	const now = parents
		.filter( ( id ) => ! open.has( id ) )
		.map( parseRowId )
		.filter( Boolean )
		.map( ( entry ) => entry.id );
	return [ ...new Set( [ ...now, ...kept ] ) ].slice( 0, 500 );
}

/**
 * Update one campaign in the tree.
 *
 * @param {Object[]} campaigns Tree.
 * @param {number}   id        Campaign ID.
 * @param {Object}   change    Fields to set.
 * @return {Object[]} New tree.
 */
export function patchTree( campaigns, id, change ) {
	return ( campaigns || [] ).map( ( campaign ) => {
		if ( campaign.id === id ) {
			return { ...campaign, ...change };
		}
		return campaign.children?.length
			? {
					...campaign,
					children: patchTree( campaign.children, id, change ),
			  }
			: campaign;
	} );
}

/**
 * Find a campaign in the tree.
 *
 * @param {Object[]} campaigns Tree.
 * @param {number}   id        Campaign ID.
 * @return {Object|null} Campaign.
 */
export function findCampaign( campaigns, id ) {
	for ( const campaign of campaigns || [] ) {
		if ( campaign.id === id ) {
			return campaign;
		}
		const found = findCampaign( campaign.children, id );
		if ( found ) {
			return found;
		}
	}
	return null;
}
