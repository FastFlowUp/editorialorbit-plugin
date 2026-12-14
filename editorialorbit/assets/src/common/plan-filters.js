/**
 * Unified Plan filters (EO-PLAN-007, SCR-PLAN-16): one set of filters for Calendar, Board,
 * List and Timeline, written to the URL so a filtered view can be bookmarked and survives a
 * view switch.
 *
 * URL: `&f[status]=draft,in-review&f[assignee]=4&f[overdue]=1&f[dates]=2026-12-01..2026-12-31
 * &f[label:audience]=smb&f[field:target_market]=EMEA&f[field:launch]=2026-01-01..2026-03-31
 * &search=launch` (SCR-PLAN-16). Custom fields with "Show in filters" come from
 * `GET /tasks/filters` `fields[]` and go to `GET /tasks` as `field[]=key:value` or
 * `field[]=key:from..to` (EO-SET-007). With the campaigns, "Sub-campaigns" is a `single`
 * filter whose only stored value is `0` (`&f[include_sub_campaigns]=0`): leaving it out means
 * the default, sub-campaigns included (EO-PLAN-025).
 *
 *   const defs = planFilterDefs( meta );        // FilterBar `filters`
 *   const { view, filters, search } = readPlanUrl( location.search );
 *   const params = filtersToParams( filters, search );     // GET /tasks parameters
 *   history.replaceState( null, '', writePlanUrl( location.href, { view, filters, search } ) );
 */
import { __ } from '@wordpress/i18n';

/** The Plan views in tab order (R43). `timeline` needs its bundle. */
export const PLAN_VIEWS = [ 'calendar', 'board', 'list', 'timeline' ];

/** Search needs this many characters (EO-PLAN-007). */
export const SEARCH_MIN_LENGTH = 2;

const RANGE = '..';

/** Prefix of a custom field's filter: `field:target_market`. */
export const FIELD_FILTER = 'field:';

/**
 * Filter type per ID; label filters (`label:<type>`) are `multiple`.
 *
 * @type {Object<string, string>}
 */
const TYPES = {
	status: 'multiple',
	post_type: 'multiple',
	assignee: 'person',
	author: 'person',
	mine: 'boolean',
	created_by_me: 'boolean',
	watched: 'boolean',
	assignee_current_step_only: 'boolean',
	category: 'multiple',
	workflow: 'multiple',
	step: 'single',
	site: 'multiple',
	campaign: 'multiple',
	include_sub_campaigns: 'single',
	no_campaign: 'boolean',
	dates: 'date-range',
	overdue: 'boolean',
	no_post: 'boolean',
	waiting: 'boolean',
	ai_assisted: 'single',
};

/** Boolean filters sent as `key=1`. */
const FLAGS = [
	'mine',
	'created_by_me',
	'watched',
	'assignee_current_step_only',
	'overdue',
	'no_post',
	'waiting',
	'no_campaign',
];

/**
 * The type of a filter ID.
 *
 * @param {string} id Filter ID.
 * @return {string|undefined} FilterBar type.
 */
export function filterType( id ) {
	if ( id.startsWith( 'label:' ) || id.startsWith( FIELD_FILTER ) ) {
		return 'multiple';
	}
	return TYPES[ id ];
}

/**
 * Read the view, filters and search from a query string.
 *
 * @param {string} search `location.search`.
 * @return {{view: string, filters: Object<string, any>, search: string}} State; `view` is '' when absent or unknown.
 */
export function readPlanUrl( search ) {
	const params = new URLSearchParams( search );
	const view = params.get( 'view' ) || '';
	const filters = {};
	params.forEach( ( raw, name ) => {
		const match = /^f\[([a-z0-9_:-]+)\]$/i.exec( name );
		if ( ! match ) {
			return;
		}
		const id = match[ 1 ];
		const type = filterType( id );
		const value = String( raw ).trim();
		if ( ! type || value === '' ) {
			return;
		}
		// A field's date or number range reads like `dates`; anything else is a list.
		if ( id.startsWith( FIELD_FILTER ) && value.includes( RANGE ) ) {
			const range = fieldRange( value );
			if ( range ) {
				filters[ id ] = range;
			}
			return;
		}
		if ( type === 'boolean' ) {
			if ( value === '1' || value === 'true' ) {
				filters[ id ] = true;
			}
		} else if ( type === 'date-range' ) {
			const [ from = '', to = '' ] = value.split( RANGE );
			const range = {};
			if ( /^\d{4}-\d{2}-\d{2}$/.test( from ) ) {
				range.from = from;
			}
			if ( /^\d{4}-\d{2}-\d{2}$/.test( to ) ) {
				range.to = to;
			}
			if ( range.from || range.to ) {
				filters[ id ] = range;
			}
		} else if ( type === 'single' ) {
			filters[ id ] = value;
		} else {
			const list = value
				.split( ',' )
				.map( ( item ) => item.trim() )
				.filter( Boolean );
			if ( list.length ) {
				filters[ id ] = list;
			}
		}
	} );
	return {
		view: PLAN_VIEWS.includes( view ) ? view : '',
		filters,
		search: ( params.get( 'search' ) || '' ).trim(),
	};
}

/**
 * A field range from URL text: `from..to`, numbers as numbers.
 *
 * @param {string} value Text.
 * @return {Object|null} `{from?, to?}`, or null when empty.
 */
function fieldRange( value ) {
	const [ from = '', to = '' ] = value.split( RANGE );
	const part = ( text ) => {
		const trimmed = text.trim();
		if ( /^\d{4}-\d{2}-\d{2}$/.test( trimmed ) ) {
			return trimmed;
		}
		return trimmed !== '' && Number.isFinite( Number( trimmed ) )
			? Number( trimmed )
			: undefined;
	};
	const range = {};
	if ( part( from ) !== undefined ) {
		range.from = part( from );
	}
	if ( part( to ) !== undefined ) {
		range.to = part( to );
	}
	return range.from !== undefined || range.to !== undefined ? range : null;
}

/**
 * Write the view, filters and search into a URL, keeping its other parameters.
 *
 * @param {string} href            Current URL.
 * @param {Object} state           The state.
 * @param {string} [state.view]    View.
 * @param {Object} [state.filters] FilterBar value.
 * @param {string} [state.search]  Search text.
 * @return {string} New URL.
 */
export function writePlanUrl( href, { view, filters = {}, search = '' } ) {
	const url = new URL( href );
	[ ...url.searchParams.keys() ]
		.filter( ( name ) => name.startsWith( 'f[' ) )
		.forEach( ( name ) => url.searchParams.delete( name ) );
	if ( view ) {
		url.searchParams.set( 'view', view );
	}
	Object.entries( filters ).forEach( ( [ id, value ] ) => {
		const text = serialise( value );
		if ( text !== '' ) {
			url.searchParams.set( `f[${ id }]`, text );
		}
	} );
	if ( search ) {
		url.searchParams.set( 'search', search );
	} else {
		url.searchParams.delete( 'search' );
	}
	return url.toString();
}

/**
 * One filter value as URL text ('' when empty).
 *
 * @param {any} value FilterBar value.
 * @return {string} Text.
 */
function serialise( value ) {
	if ( value === true ) {
		return '1';
	}
	if ( Array.isArray( value ) ) {
		return value.join( ',' );
	}
	if ( value && typeof value === 'object' ) {
		return value.from || value.to
			? `${ value.from || '' }${ RANGE }${ value.to || '' }`
			: '';
	}
	return value === false || value === undefined || value === null
		? ''
		: String( value );
}

/**
 * The end of a day as an ISO instant in UTC (date ranges include their last day).
 *
 * @param {string}  day `YYYY-MM-DD`.
 * @param {boolean} end Whether it is the end of the range.
 * @return {string} `YYYY-MM-DDT00:00:00Z` or `…T23:59:59Z`.
 */
const dayBound = ( day, end ) => `${ day }T${ end ? '23:59:59' : '00:00:00' }Z`;

/**
 * The search text that filters: trimmed, and empty below SEARCH_MIN_LENGTH characters, so a
 * single letter neither asks the server nor counts as a filter (EO-PLAN-007, TC-PLAN-007f).
 *
 * @param {string} search Search text as typed.
 * @return {string} Search to apply.
 */
export function activeSearch( search ) {
	const text = String( search || '' ).trim();
	return text.length >= SEARCH_MIN_LENGTH ? text : '';
}

/**
 * Filters and search as `GET /tasks` parameters (rest-api.md §3).
 *
 * @param {Object<string, any>} filters FilterBar value.
 * @param {string}              search  Search text (sent from 2 characters).
 * @return {Object} Parameters.
 */
export function filtersToParams( filters = {}, search = '' ) {
	const params = {};
	const labels = [];
	const fields = [];
	Object.entries( filters ).forEach( ( [ id, value ] ) => {
		if ( id.startsWith( FIELD_FILTER ) ) {
			const key = id.slice( FIELD_FILTER.length );
			if ( Array.isArray( value ) ) {
				value.forEach( ( item ) =>
					fields.push( `${ key }:${ item }` )
				);
			} else if ( value && typeof value === 'object' ) {
				const from = value.from ?? '';
				const to = value.to ?? '';
				if ( from !== '' || to !== '' ) {
					fields.push( `${ key }:${ from }${ RANGE }${ to }` );
				}
			}
			return;
		}
		if ( id.startsWith( 'label:' ) ) {
			const type = id.slice( 'label:'.length );
			( Array.isArray( value ) ? value : [] ).forEach( ( term ) =>
				labels.push( `${ type }:${ term }` )
			);
			return;
		}
		if ( FLAGS.includes( id ) ) {
			if ( value === true ) {
				params[ id ] = true;
			}
			return;
		}
		if ( id === 'dates' ) {
			if ( value?.from ) {
				params.start = dayBound( value.from, false );
			}
			if ( value?.to ) {
				params.end = dayBound( value.to, true );
			}
			return;
		}
		if ( id === 'step' ) {
			if ( value ) {
				params.step = String( value );
			}
			return;
		}
		if ( id === 'ai_assisted' ) {
			// Yes / No (EO-AI-015); anything else means "either".
			if ( value === 'yes' || value === 'no' ) {
				params.ai_assisted = value;
			}
			return;
		}
		if ( id === 'include_sub_campaigns' ) {
			// Only "off" is sent, as `0` (the REST client drops `false`); the server's default
			// is on (EO-PLAN-025).
			if ( String( value ) === '0' ) {
				params.include_sub_campaigns = '0';
			}
			return;
		}
		if ( Array.isArray( value ) && value.length ) {
			params[ id ] = [ ...value ];
		}
	} );
	if ( labels.length ) {
		params.label = labels;
	}
	if ( fields.length ) {
		params.field = fields;
	}
	const text = activeSearch( search );
	if ( text ) {
		params.search = text;
	}
	return params;
}

/**
 * Options from a list of objects.
 *
 * @param {Array}    list    Items.
 * @param {Function} value   Item → value.
 * @param {Function} label   Item → label.
 * @param {Function} [extra] Item → extra option fields.
 * @return {Array<{value: string, label: string}>} Options.
 */
const options = ( list, value, label, extra = () => ( {} ) ) =>
	( Array.isArray( list ) ? list : [] ).map( ( item ) => ( {
		value: String( value( item ) ),
		label: String( label( item ) ?? '' ),
		...extra( item ),
	} ) );

/**
 * The FilterBar definitions for the Plan, from `GET /tasks/filters` (SCR-PLAN-16).
 * Filters whose module is off or that have nothing to offer are left out; every label type
 * becomes its own filter with no setup (R42).
 *
 * @param {Object|null} meta                    `GET /tasks/filters`.
 * @param {Object}      [opts]
 * @param {Function}    [opts.renderDateEditor] DatePicker editor for the date range.
 * @return {Array<Object>} FilterBar `filters`.
 */
export function planFilterDefs( meta, { renderDateEditor } = {} ) {
	const data = meta || {};
	const quick = __( 'Quick filters', 'editorialorbit' );
	const task = __( 'Task', 'editorialorbit' );
	const people = __( 'People', 'editorialorbit' );
	const dates = __( 'Dates', 'editorialorbit' );
	const labelsGroup = __( 'Labels', 'editorialorbit' );

	const defs = [
		{
			id: 'mine',
			label: __( 'Assigned to me', 'editorialorbit' ),
			type: 'boolean',
			group: quick,
		},
		{
			id: 'created_by_me',
			label: __( 'Created by me', 'editorialorbit' ),
			type: 'boolean',
			group: quick,
		},
		{
			id: 'watched',
			label: __( 'Followed by me', 'editorialorbit' ),
			type: 'boolean',
			group: quick,
		},
		{
			id: 'status',
			label: __( 'Status', 'editorialorbit' ),
			type: 'multiple',
			group: task,
			options: options(
				data.statuses,
				( s ) => s.slug,
				( s ) => s.label
			),
		},
	];

	if ( Array.isArray( data.campaigns ) ) {
		defs.push( {
			id: 'campaign',
			label: __( 'Campaign', 'editorialorbit' ),
			type: 'multiple',
			group: task,
			options: options(
				data.campaigns,
				( c ) => c.id,
				( c ) => c.title,
				( c ) => ( { hint: c.depth ? '↳' : undefined } )
			),
		} );
		// Tasks outside every campaign, e.g. older ones once "Require a campaign" is on (EO-PLAN-030).
		defs.push( {
			id: 'no_campaign',
			label: __( 'No campaign', 'editorialorbit' ),
			type: 'boolean',
			group: task,
		} );
		// "Include sub-campaigns" is on by default; this filter turns it off (EO-PLAN-025).
		if ( data.campaigns.some( ( c ) => c.parent_id ) ) {
			defs.push( {
				id: 'include_sub_campaigns',
				label: __( 'Sub-campaigns', 'editorialorbit' ),
				type: 'single',
				group: task,
				options: [
					{
						value: '1',
						label: __( 'Include sub-campaigns', 'editorialorbit' ),
					},
					{
						value: '0',
						label: __(
							'Only the chosen campaigns',
							'editorialorbit'
						),
					},
				],
			} );
		}
	}

	defs.push(
		{
			id: 'assignee',
			label: __( 'Assignee', 'editorialorbit' ),
			type: 'person',
			group: people,
			options: options(
				data.users,
				( u ) => u.id,
				( u ) => u.name,
				( u ) => ( { avatarId: u.id } )
			),
		},
		{
			id: 'assignee_current_step_only',
			label: __( 'Current step only', 'editorialorbit' ),
			type: 'boolean',
			group: people,
		},
		{
			id: 'author',
			label: __( 'Author', 'editorialorbit' ),
			type: 'person',
			group: people,
			options: options(
				data.users,
				( u ) => u.id,
				( u ) => u.name,
				( u ) => ( { avatarId: u.id } )
			),
		}
	);

	if ( ( data.post_types || [] ).length > 1 ) {
		defs.push( {
			id: 'post_type',
			label: __( 'Post type', 'editorialorbit' ),
			type: 'multiple',
			group: task,
			options: options(
				data.post_types,
				( t ) => t.slug,
				( t ) => t.label
			),
		} );
	}

	if ( ( data.categories || [] ).length ) {
		defs.push( {
			id: 'category',
			label: __( 'Category', 'editorialorbit' ),
			type: 'multiple',
			group: task,
			options: options(
				data.categories,
				( c ) => c.id,
				( c ) => c.name
			),
		} );
	}

	const workflows = data.workflows || [];
	if ( workflows.length > 1 ) {
		defs.push( {
			id: 'workflow',
			label: __( 'Steps', 'editorialorbit' ),
			type: 'multiple',
			group: task,
			options: options(
				workflows,
				( w ) => w.id,
				( w ) => w.name
			),
		} );
	}
	const steps = new Map();
	workflows.forEach( ( workflow ) =>
		( workflow.steps || [] ).forEach( ( step ) => {
			const key = step.step_key || step.key;
			if ( key && ! steps.has( key ) ) {
				steps.set( key, step.name || key );
			}
		} )
	);
	if ( steps.size ) {
		defs.push( {
			id: 'step',
			label: __( 'Step', 'editorialorbit' ),
			type: 'single',
			group: task,
			options: [ ...steps ].map( ( [ value, label ] ) => ( {
				value,
				label,
			} ) ),
		} );
	}

	if ( ( data.sites || [] ).length > 1 ) {
		defs.push( {
			id: 'site',
			label: __( 'Site', 'editorialorbit' ),
			type: 'multiple',
			group: __( 'Sites', 'editorialorbit' ),
			options: options(
				data.sites,
				( s ) => s.id,
				( s ) => s.name || s.domain
			),
		} );
	}

	defs.push(
		{
			id: 'dates',
			label: __( 'Planned date', 'editorialorbit' ),
			type: 'date-range',
			group: dates,
			renderEditor: renderDateEditor,
		},
		{
			id: 'overdue',
			label: __( 'Overdue only', 'editorialorbit' ),
			type: 'boolean',
			group: dates,
		},
		{
			id: 'no_post',
			label: __( 'No linked post', 'editorialorbit' ),
			type: 'boolean',
			group: task,
		},
		{
			id: 'waiting',
			label: __( 'Waiting on another task', 'editorialorbit' ),
			type: 'boolean',
			group: task,
		}
	);

	// AI-assisted (EO-AI-015): offered once the server says AI help can exist on this site.
	if ( data.ai_assisted ) {
		defs.push( {
			id: 'ai_assisted',
			label: __( 'AI-assisted', 'editorialorbit' ),
			type: 'single',
			group: task,
			options: [
				{ value: 'yes', label: __( 'Yes', 'editorialorbit' ) },
				{ value: 'no', label: __( 'No', 'editorialorbit' ) },
			],
		} );
	}

	( data.label_types || [] ).forEach( ( type ) => {
		defs.push( {
			id: `label:${ type.slug }`,
			label: type.name || type.label || type.slug,
			type: 'multiple',
			group: labelsGroup,
			options: options(
				type.terms,
				( term ) => term.slug,
				( term ) => term.name || term.label || term.slug
			),
		} );
	} );

	( data.fields || [] ).forEach( ( field ) => {
		const def = fieldFilterDef( field, renderDateEditor );
		if ( def ) {
			defs.push( def );
		}
	} );

	return defs.map( ( def ) =>
		def.renderEditor === undefined ? omit( def, 'renderEditor' ) : def
	);
}

/**
 * The filter of one custom field (`GET /tasks/filters` `fields[]`, EO-SET-007): lists
 * pick from their choices, Yes / no from yes and no, text and links from the values in use,
 * dates and numbers take a range. Null when there is nothing to offer.
 *
 * @param {Object}   field              `{key, label, type, choices[], options[]}`.
 * @param {Function} [renderDateEditor] DatePicker editor for date ranges.
 * @return {Object|null} FilterBar definition.
 */
export function fieldFilterDef( field, renderDateEditor ) {
	if ( ! field?.key ) {
		return null;
	}
	const base = {
		id: `${ FIELD_FILTER }${ field.key }`,
		label: field.label || field.key,
		group: __( 'Custom fields', 'editorialorbit' ),
	};
	const list = ( values ) =>
		( Array.isArray( values ) ? values : [] ).map( ( value ) => ( {
			value: String( value ),
			label: String( value ),
		} ) );

	switch ( field.type ) {
		case 'dropdown':
		case 'multi_select':
			return field.choices?.length
				? { ...base, type: 'multiple', options: list( field.choices ) }
				: null;
		case 'checkbox':
			return {
				...base,
				type: 'multiple',
				options: [
					{ value: '1', label: __( 'Yes', 'editorialorbit' ) },
					{ value: '0', label: __( 'No', 'editorialorbit' ) },
				],
			};
		case 'date':
			return {
				...base,
				type: 'date-range',
				renderEditor: renderDateEditor,
			};
		case 'number':
			return { ...base, type: 'number-range' };
		case 'text':
		case 'url':
			return field.options?.length
				? { ...base, type: 'multiple', options: list( field.options ) }
				: null;
		default:
			return null;
	}
}

/**
 * A copy without one key.
 *
 * @param {Object} object Object.
 * @param {string} key    Key.
 * @return {Object} Copy.
 */
function omit( object, key ) {
	const copy = { ...object };
	delete copy[ key ];
	return copy;
}

/**
 * Drop filters the definitions don't know (a module was turned off, a label type deleted).
 *
 * @param {Object<string, any>} filters Filter values.
 * @param {Array<Object>}       defs    Definitions.
 * @return {Object<string, any>} Known filters.
 */
export function knownFilters( filters, defs ) {
	const ids = new Set( defs.map( ( def ) => def.id ) );
	return Object.fromEntries(
		Object.entries( filters ).filter( ( [ id ] ) => ids.has( id ) )
	);
}
