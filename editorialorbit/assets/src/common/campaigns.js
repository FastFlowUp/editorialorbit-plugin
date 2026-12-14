/**
 * Campaign helpers shared by the Campaigns list (SCR-PLAN-07) and the campaign page
 * (SCR-PLAN-08): tree flattening, parent choices, date ranges, progress text and the form's
 * request body. Pure functions, unit tested in test/campaigns.test.js.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Deepest level a campaign can sit at (0-based): five levels in all (EO-PLAN-012). */
export const MAX_DEPTH = 4;

/** Longest title `POST /campaigns` takes. */
export const TITLE_MAX = 200;

/**
 * Rows for a tree table: each campaign followed by its children (when expanded), with its
 * level and whether it has children.
 *
 * @param {Array}       campaigns Top-level campaigns, each with `children`.
 * @param {Set<number>} collapsed IDs whose children are hidden.
 * @param {number}      [level]   Level of `campaigns`.
 * @return {Array<Object>} `{campaign, level, hasChildren, expanded}` in display order.
 */
export function flattenTree( campaigns, collapsed = new Set(), level = 0 ) {
	const rows = [];
	for ( const campaign of campaigns || [] ) {
		const kids = Array.isArray( campaign.children )
			? campaign.children
			: [];
		const expanded = kids.length > 0 && ! collapsed.has( campaign.id );
		rows.push( {
			campaign,
			level,
			hasChildren: kids.length > 0,
			expanded,
		} );
		if ( expanded ) {
			rows.push( ...flattenTree( kids, collapsed, level + 1 ) );
		}
	}
	return rows;
}

/**
 * Count campaigns in a tree: top level and below.
 *
 * @param {Array} campaigns Tree.
 * @return {{top: number, sub: number}} Counts.
 */
export function countTree( campaigns ) {
	let sub = 0;
	const walk = ( list ) => {
		for ( const campaign of list || [] ) {
			const kids = campaign.children || [];
			sub += kids.length;
			walk( kids );
		}
	};
	walk( campaigns );
	return { top: ( campaigns || [] ).length, sub };
}

/**
 * Keep the campaigns (and their ancestors) that match a predicate.
 *
 * @param {Array}    campaigns Tree.
 * @param {Function} keep      `( campaign ) => boolean`.
 * @return {Array} Pruned tree.
 */
export function filterTree( campaigns, keep ) {
	const out = [];
	for ( const campaign of campaigns || [] ) {
		const kids = filterTree( campaign.children || [], keep );
		if ( keep( campaign ) || kids.length ) {
			out.push( { ...campaign, children: kids } );
		}
	}
	return out;
}

/**
 * Campaigns a new or edited campaign can sit under: not itself or its descendants, and not at
 * the deepest level. Indented by level.
 *
 * @param {Array}  campaigns Flat list (`id`, `parent_id`, `depth`, `title`), any order.
 * @param {number} [selfId]  The campaign being edited.
 * @return {Array<{value: string, label: string, depth: number}>} Options in tree order.
 */
export function parentOptions( campaigns, selfId ) {
	const byParent = new Map();
	for ( const campaign of campaigns || [] ) {
		const key = campaign.parent_id || 0;
		if ( ! byParent.has( key ) ) {
			byParent.set( key, [] );
		}
		byParent.get( key ).push( campaign );
	}
	const out = [];
	const walk = ( parentId ) => {
		const kids = ( byParent.get( parentId ) || [] )
			.slice()
			.sort( ( a, b ) => a.title.localeCompare( b.title ) );
		for ( const campaign of kids ) {
			if ( campaign.id === selfId ) {
				continue;
			}
			if ( ( campaign.depth || 0 ) < MAX_DEPTH ) {
				out.push( {
					value: String( campaign.id ),
					label: campaign.depth
						? `${ '\u00A0\u00A0'.repeat( campaign.depth ) }↳ ${
								campaign.title
						  }`
						: campaign.title,
					depth: campaign.depth || 0,
				} );
			}
			walk( campaign.id );
		}
	};
	walk( 0 );
	return out;
}

/**
 * Flatten a tree to a list.
 *
 * @param {Array} campaigns Tree.
 * @return {Array} Every campaign.
 */
export function treeToList( campaigns ) {
	const out = [];
	const walk = ( list ) => {
		for ( const campaign of list || [] ) {
			out.push( campaign );
			walk( campaign.children );
		}
	};
	walk( campaigns );
	return out;
}

/**
 * "Oct 1 – Dec 31", "Nov 9 – 15" (in the locale's order), "From 1 Oct", "Until 31 Dec" or "No dates".
 *
 * @param {string|null} start  `YYYY-MM-DD`.
 * @param {string|null} end    `YYYY-MM-DD`.
 * @param {string}      [lang] Locale.
 * @return {string} Text.
 */
export function dateRange( start, end, lang ) {
	const format = ( day, options ) => {
		try {
			return new Intl.DateTimeFormat( lang || undefined, {
				...options,
				timeZone: 'UTC',
			} ).format( new Date( `${ day }T12:00:00Z` ) );
		} catch {
			return day;
		}
	};
	const thisYear = String( new Date().getUTCFullYear() );
	const withYear = ( day ) =>
		day.slice( 0, 4 ) !== thisYear
			? { day: 'numeric', month: 'short', year: 'numeric' }
			: { day: 'numeric', month: 'short' };

	if ( start && end ) {
		// The locale orders and shortens the pair (R295): "Dec 5 – 11" in English (US),
		// "5–11 Dec" in English (UK). Dropping the start's month by hand read "5 – Dec 11".
		const sameYear = start.slice( 0, 4 ) === end.slice( 0, 4 );
		const options = sameYear
			? withYear( end )
			: { day: 'numeric', month: 'short', year: 'numeric' };
		try {
			const formatter = new Intl.DateTimeFormat( lang || undefined, {
				...options,
				timeZone: 'UTC',
			} );
			const from = new Date( `${ start }T12:00:00Z` );
			const to = new Date( `${ end }T12:00:00Z` );
			if ( typeof formatter.formatRange === 'function' ) {
				return formatter.formatRange( from, to );
			}
			return `${ formatter.format( from ) } – ${ formatter.format(
				to
			) }`;
		} catch {
			return `${ start } – ${ end }`;
		}
	}
	if ( start ) {
		return sprintf(
			/* translators: %s: a date such as "1 Oct". */
			__( 'From %s', 'editorialorbit' ),
			format( start, withYear( start ) )
		);
	}
	if ( end ) {
		return sprintf(
			/* translators: %s: a date such as "31 Dec". */
			__( 'Until %s', 'editorialorbit' ),
			format( end, withYear( end ) )
		);
	}
	return __( 'No dates', 'editorialorbit' );
}

/**
 * The progress bar's numbers and its spoken text.
 *
 * @param {Object} campaign Campaign (`progress: {done, late, other, total}`).
 * @return {{done: number, late: number, open: number, total: number, text: string, label: string}} Numbers, "3/8" and "3 of 8 done, 2 late".
 */
export function progressOf( campaign ) {
	const progress = campaign?.progress || {};
	const done = Number( progress.done ) || 0;
	const late = Number( progress.late ) || 0;
	const total = Number( progress.total ) || 0;
	return {
		done,
		late,
		open: Math.max( 0, total - done - late ),
		total,
		text: `${ done }/${ total }`,
		label: sprintf(
			/* translators: 1: tasks done, 2: all tasks, 3: late tasks. */
			__( '%1$d of %2$d done, %3$d late', 'editorialorbit' ),
			done,
			total,
			late
		),
	};
}

/**
 * "2 sub" on a parent row.
 *
 * @param {number} count Sub-campaigns.
 * @return {string} Text.
 */
export function subLabel( count ) {
	return sprintf(
		/* translators: %d: number of sub-campaigns. Short: "2 sub". */
		_n( '%d sub', '%d sub', count, 'editorialorbit' ),
		count
	);
}

/**
 * The form's starting values.
 *
 * @param {Object} [campaign] A campaign to edit, or `{parent_id, start_date, end_date}` for a new one.
 * @return {Object} Values.
 */
export function formValues( campaign = {} ) {
	const labels = {};
	for ( const [ slug, terms ] of Object.entries( campaign.labels || {} ) ) {
		labels[ slug ] = ( terms || [] ).map( ( term ) => term.slug || term );
	}
	return {
		title: campaign.title || '',
		description: campaign.description || '',
		color: campaign.color || '',
		start_date: campaign.start_date || '',
		end_date: campaign.end_date || '',
		owner: campaign.owner?.id ? String( campaign.owner.id ) : '',
		parent: campaign.parent_id ? String( campaign.parent_id ) : '',
		labels,
	};
}

/**
 * Check the form; returns field => message.
 *
 * @param {Object} values Values.
 * @return {Object<string, string>} Errors.
 */
export function validateForm( values ) {
	const errors = {};
	const title = values.title.trim();
	if ( ! title ) {
		errors.title = __( 'Give the campaign a title.', 'editorialorbit' );
	} else if ( title.length > TITLE_MAX ) {
		errors.title = __( 'Use 200 characters or fewer.', 'editorialorbit' );
	}
	if (
		values.start_date &&
		values.end_date &&
		values.end_date < values.start_date
	) {
		errors.end_date = __(
			'The end date can’t be before the start date.',
			'editorialorbit'
		);
	}
	return errors;
}

/**
 * The request body: every field for a new campaign, only the changes for an edit.
 *
 * @param {Object} values   Values.
 * @param {Object} [before] Starting values of an edit.
 * @return {Object} Body (`{}` when nothing changed).
 */
export function formRequest( values, before ) {
	const fields = ( from ) => {
		const out = {
			title: from.title.trim(),
			description: from.description,
			start_date: from.start_date || null,
			end_date: from.end_date || null,
			owner_id: from.owner ? Number( from.owner ) : null,
			labels: from.labels,
		};
		if ( from.color ) {
			out.color = from.color;
		}
		return out;
	};
	const body = fields( values );
	if ( ! before ) {
		if ( values.parent ) {
			body.parent_id = Number( values.parent );
		}
		if ( ! Object.keys( body.labels || {} ).length ) {
			delete body.labels;
		}
		if ( ! body.description ) {
			delete body.description;
		}
		return body;
	}
	const old = fields( before );
	const changed = {};
	for ( const [ key, value ] of Object.entries( body ) ) {
		if (
			JSON.stringify( value ?? null ) !==
			JSON.stringify( old[ key ] ?? null )
		) {
			changed[ key ] = value;
		}
	}
	return changed;
}

/**
 * Server field errors mapped to the form's keys (`400 rest_invalid_param`, `eorb_dates_invalid`).
 *
 * @param {any} error Rejection.
 * @return {Object<string, string>|null} Errors.
 */
export function serverErrors( error ) {
	const params = error?.data?.params;
	if ( ! params || typeof params !== 'object' ) {
		return null;
	}
	const map = { owner_id: 'owner', parent_id: 'parent' };
	return Object.fromEntries(
		Object.entries( params ).map( ( [ key, message ] ) => [
			map[ key ] || key,
			String( message ),
		] )
	);
}

/**
 * The campaign page URL.
 *
 * @param {string} adminUrl `boot.adminUrl`.
 * @param {number} id       Campaign ID.
 * @param {Object} [args]   Extra query (`tab`).
 * @return {string} URL.
 */
export function campaignUrl( adminUrl, id, args = {} ) {
	const params = new URLSearchParams( {
		page: 'eorb-campaigns',
		campaign: String( id ),
		...args,
	} );
	return `${ adminUrl || '' }admin.php?${ params.toString() }`;
}

/**
 * The Campaigns list URL.
 *
 * @param {string} adminUrl `boot.adminUrl`.
 * @param {Object} [args]   Extra query.
 * @return {string} URL.
 */
export function listUrl( adminUrl, args = {} ) {
	const params = new URLSearchParams( { page: 'eorb-campaigns', ...args } );
	return `${ adminUrl || '' }admin.php?${ params.toString() }`;
}

/**
 * The query argument the campaign page adds when it sends someone back to the list after a
 * delete, so the list says "Campaign deleted". Not `deleted`: WordPress strips that one (and
 * the other `wp_removable_query_args()`) from the address in the admin header, before the
 * list's script can read it (TC-PLAN-011d).
 */
export const DELETED_PARAM = 'campaign_deleted';

/**
 * IDs of every descendant of a campaign in a flat list (`id`, `parent_id`).
 *
 * @param {Array}  campaigns Flat list.
 * @param {number} id        Campaign ID.
 * @return {Array<number>} Descendant IDs, shallowest first.
 */
export function descendantIds( campaigns, id ) {
	const out = [];
	let level = [ id ];
	while ( level.length ) {
		const next = ( campaigns || [] )
			.filter( ( item ) => level.includes( item.parent_id ) )
			.map( ( item ) => item.id )
			.filter( ( childId ) => ! out.includes( childId ) );
		out.push( ...next );
		level = next;
	}
	return out;
}

/**
 * "Move to…" choices: Top level, then every other campaign in tree order, indented. The
 * campaign's own sub-campaigns stay in the list: choosing one is refused on confirm with
 * "A campaign can't be inside itself" (EO-PLAN-022), as is a move past 5 levels.
 *
 * @param {Array}  campaigns Flat list (`id`, `parent_id`, `depth`, `title`).
 * @param {Object} campaign  The campaign being moved.
 * @return {Array<{value: string, label: string}>} Options (`0` = top level).
 */
export function moveOptions( campaigns, campaign ) {
	const byParent = new Map();
	for ( const item of campaigns || [] ) {
		const key = item.parent_id || 0;
		if ( ! byParent.has( key ) ) {
			byParent.set( key, [] );
		}
		byParent.get( key ).push( item );
	}
	const out = [
		{
			value: '0',
			label: __( 'Top level (no parent)', 'editorialorbit' ),
		},
	];
	const walk = ( parentId ) => {
		const kids = ( byParent.get( parentId ) || [] )
			.slice()
			.sort( ( a, b ) => a.title.localeCompare( b.title ) );
		for ( const item of kids ) {
			if ( item.id !== campaign?.id ) {
				out.push( {
					value: String( item.id ),
					label: item.depth
						? `${ '  '.repeat( item.depth ) }↳ ${ item.title }`
						: item.title,
				} );
			}
			walk( item.id );
		}
	};
	walk( 0 );
	return out;
}

/**
 * Whether dates fall outside a parent's: a warning only, never a block (EO-PLAN-021).
 *
 * @param {string|null} start  `YYYY-MM-DD` or ''.
 * @param {string|null} end    `YYYY-MM-DD` or ''.
 * @param {Object}      parent `{start_date, end_date}`, or nothing.
 * @return {boolean} Outside.
 */
export function outsideParent( start, end, parent ) {
	if ( ! parent ) {
		return false;
	}
	if ( start && parent.start_date && start < parent.start_date ) {
		return true;
	}
	return !! ( end && parent.end_date && end > parent.end_date );
}

/**
 * "Outside the dates of Q4 Launch".
 *
 * @param {string} title Parent title.
 * @return {string} Text.
 */
export function outsideText( title ) {
	return sprintf(
		/* translators: %s: parent campaign title. */
		__( 'Outside the dates of %s', 'editorialorbit' ),
		title
	);
}

/**
 * What deleting a campaign with all its sub-campaigns touches: the campaigns, and its
 * rolled-up tasks (each once), as `DELETE` reports them (EO-PLAN-023).
 *
 * @param {Object} campaign  Campaign (`id`, `rollup.tasks_total`).
 * @param {Array}  campaigns Every live campaign, flat.
 * @return {{campaigns: number, subs: number, tasks: number}} Counts.
 */
export function deleteCounts( campaign, campaigns ) {
	const subs = descendantIds( campaigns, campaign?.id ).length;
	return {
		campaigns: subs + 1,
		subs: Math.max( subs, campaign?.child_count || 0 ),
		tasks: Number( campaign?.rollup?.tasks_total ) || 0,
	};
}

/**
 * The toast after a campaign save: "Saved", plus how many sub-campaigns now sit outside its
 * dates when there are any (`PATCH` `children_outside_dates`, EO-PLAN-021).
 *
 * @param {Object}  saved   Response.
 * @param {boolean} created Whether it was new.
 * @return {{variant: string, message: string}} Toast (`neutral` when some fell outside).
 */
export function savedToast( saved, created ) {
	const outside = Array.isArray( saved?.children_outside_dates )
		? saved.children_outside_dates
		: [];
	if ( created ) {
		return {
			variant: 'success',
			message: __( 'Campaign created', 'editorialorbit' ),
		};
	}
	if ( ! outside.length ) {
		return {
			variant: 'success',
			message: __( 'Saved', 'editorialorbit' ),
		};
	}
	return {
		variant: 'neutral',
		message: sprintf(
			/* translators: %d: number of sub-campaigns. */
			_n(
				'Saved. %d sub-campaign is now outside these dates.',
				'Saved. %d sub-campaigns are now outside these dates.',
				outside.length,
				'editorialorbit'
			),
			outside.length
		),
	};
}

/**
 * "3 campaigns · 6 tasks affected".
 *
 * @param {{campaigns: number, tasks: number}} counts Counts.
 * @return {string} Text.
 */
export function affectedText( counts ) {
	return sprintf(
		/* translators: 1: "3 campaigns", 2: "6 tasks". */
		__( '%1$s · %2$s affected', 'editorialorbit' ),
		sprintf(
			/* translators: %d: number of campaigns. */
			_n(
				'%d campaign',
				'%d campaigns',
				counts.campaigns,
				'editorialorbit'
			),
			counts.campaigns
		),
		sprintf(
			/* translators: %d: number of tasks. */
			_n( '%d task', '%d tasks', counts.tasks, 'editorialorbit' ),
			counts.tasks
		)
	);
}

/** Health values, best first (EO-PLAN-027). */
export const HEALTH_VALUES = [ 'on_track', 'at_risk', 'off_track' ];

/** Longest note `PATCH /campaigns/{id}` keeps with a health set by hand. */
export const HEALTH_NOTE_MAX = 500;

/**
 * The plain word for a health value.
 *
 * @param {string} health `on_track`, `at_risk` or `off_track`.
 * @return {string} "On track", "At risk", "Off track", or ''.
 */
export function healthLabel( health ) {
	switch ( health ) {
		case 'on_track':
			return __( 'On track', 'editorialorbit' );
		case 'at_risk':
			return __( 'At risk', 'editorialorbit' );
		case 'off_track':
			return __( 'Off track', 'editorialorbit' );
		default:
			return '';
	}
}

/**
 * "2 hours ago", "yesterday"; a week or more: the date.
 *
 * @param {string} iso    ISO time.
 * @param {number} [now]  Now, ms.
 * @param {string} [lang] Locale.
 * @return {string} Text; '' without a time.
 */
export function timeAgo( iso, now = Date.now(), lang ) {
	const time = iso ? new Date( iso ).getTime() : NaN;
	if ( Number.isNaN( time ) ) {
		return '';
	}
	const seconds = Math.round( ( time - now ) / 1000 );
	const abs = Math.abs( seconds );
	if ( abs < 60 ) {
		return __( 'just now', 'editorialorbit' );
	}
	try {
		if ( abs >= 7 * 86400 ) {
			return new Intl.DateTimeFormat( lang || undefined, {
				day: 'numeric',
				month: 'short',
			} ).format( new Date( time ) );
		}
		const format = new Intl.RelativeTimeFormat( lang || undefined, {
			numeric: 'auto',
		} );
		if ( abs < 3600 ) {
			return format.format( Math.round( seconds / 60 ), 'minute' );
		}
		if ( abs < 86400 ) {
			return format.format( Math.round( seconds / 3600 ), 'hour' );
		}
		return format.format( Math.round( seconds / 86400 ), 'day' );
	} catch {
		return '';
	}
}

/**
 * Where the health came from: "Set by hand · 2 hours ago" or "Worked out from the tasks ·
 * 2 hours ago".
 *
 * @param {Object} campaign Campaign (`health_manual`, `health_updated_at`).
 * @param {number} [now]    Now, ms.
 * @return {string} Text.
 */
export function healthSource( campaign, now = Date.now() ) {
	const how = campaign?.health_manual
		? __( 'Set by hand', 'editorialorbit' )
		: __( 'Worked out from the tasks', 'editorialorbit' );
	const when = timeAgo( campaign?.health_updated_at, now );
	return when ? `${ how } · ${ when }` : how;
}

/**
 * The `PATCH /campaigns/{id}` body for a health choice.
 *
 * @param {string} choice `auto` or a health value.
 * @param {string} note   Why.
 * @return {{health: string|null, health_note?: string}} Body.
 */
export function healthRequest( choice, note ) {
	if ( ! HEALTH_VALUES.includes( choice ) ) {
		return { health: null };
	}
	return { health: choice, health_note: String( note || '' ).trim() };
}

/**
 * The body that puts the health back as it was (the toast's Undo).
 *
 * @param {Object} campaign Campaign before the change.
 * @return {{health: string|null, health_note?: string}} Body.
 */
export function healthUndoRequest( campaign ) {
	return campaign?.health_manual
		? healthRequest( campaign.health, campaign.health_note || '' )
		: { health: null };
}

/**
 * "Health set to At risk" or "Health worked out from the tasks again".
 *
 * @param {Object} campaign Campaign after the change.
 * @return {string} Toast text.
 */
export function healthToast( campaign ) {
	return campaign?.health_manual
		? sprintf(
				/* translators: %s: "On track", "At risk" or "Off track". */
				__( 'Health set to %s', 'editorialorbit' ),
				healthLabel( campaign.health )
		  )
		: sprintf(
				/* translators: %s: "On track", "At risk" or "Off track". */
				__(
					'Health is worked out from the tasks again: %s',
					'editorialorbit'
				),
				healthLabel( campaign?.health )
		  );
}

/**
 * What the campaign page says when the campaign answers 404: deleted and hidden campaigns
 * look the same to the browser (R198), so the sentence covers both (R308).
 *
 * @return {string} Sentence.
 */
export function unavailableMessage() {
	return __(
		'This campaign doesn’t exist, was deleted, or you don’t have access to it.',
		'editorialorbit'
	);
}
