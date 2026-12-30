/**
 * Campaign and task templates in the browser (EO-PLAN-029, M1-T110; SCR-PLAN-14, SCR-PLAN-15,
 * "+ New › Start from template…"): pure helpers shared by the Settings card and the dialogs.
 *
 * REST shapes are rest-api.md "Campaigns" (R204): a Template is `{id, type, name, description,
 * visibility, dates, summary:{campaigns, tasks, brief, workflows[]}, used, created_by,
 * created_by_name, can:{edit, use}}`, plus `payload` from `GET /templates/{id}`.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Longest template name `POST /templates` takes (R204 wins over SCR-PLAN-15's 80). */
export const NAME_MAX = 191;

/** Longest description. */
export const DESCRIPTION_MAX = 1000;

/** Longest campaign or task title. */
export const TITLE_MAX = 200;

/** Template types. */
export const TYPES = [ 'campaign', 'task' ];

/** Largest day offset, either way (TemplatePayload::MAX_DAYS). */
export const MAX_DAYS = 3650;

/**
 * The template type in a URL's `&type=` (SCR-PLAN-14), campaign by default.
 *
 * @param {string} search `location.search`.
 * @return {'campaign'|'task'} Type.
 */
export function typeFromSearch( search ) {
	const type = new URLSearchParams( search || '' ).get( 'type' );
	return type === 'task' ? 'task' : 'campaign';
}

/**
 * A URL with `&type=` set.
 *
 * @param {string} href Current URL.
 * @param {string} type Type.
 * @return {string} URL.
 */
export function typeUrl( href, type ) {
	const url = new URL( href );
	url.searchParams.set( 'type', type === 'task' ? 'task' : 'campaign' );
	return url.toString();
}

/**
 * A problem with a template name, or ''.
 *
 * @param {string} name Name.
 * @return {string} Message.
 */
export function nameError( name ) {
	const value = String( name || '' ).trim();
	if ( ! value ) {
		return __( 'Name the template.', 'editorialorbit' );
	}
	if ( value.length > NAME_MAX ) {
		return sprintf(
			/* translators: %d: most characters. */
			__( 'Use up to %d characters.', 'editorialorbit' ),
			NAME_MAX
		);
	}
	return '';
}

/**
 * What a template creates (the Creates column and the picker): "Campaign · 8 tasks · brief".
 *
 * @param {Object} template Template.
 * @return {string} Text.
 */
export function createsText( template ) {
	const summary = template?.summary || {};
	const parts = [];
	if ( template?.type === 'task' ) {
		parts.push( __( 'Task', 'editorialorbit' ) );
	} else {
		parts.push( __( 'Campaign', 'editorialorbit' ) );
		const subs = Math.max( 0, ( summary.campaigns || 1 ) - 1 );
		if ( subs > 0 ) {
			parts.push(
				sprintf(
					/* translators: %d: number of sub-campaigns. */
					_n(
						'%d sub-campaign',
						'%d sub-campaigns',
						subs,
						'editorialorbit'
					),
					subs
				)
			);
		}
		const tasks = summary.tasks || 0;
		parts.push(
			sprintf(
				/* translators: %d: number of tasks. */
				_n( '%d task', '%d tasks', tasks, 'editorialorbit' ),
				tasks
			)
		);
	}
	if ( summary.brief ) {
		parts.push( __( 'brief', 'editorialorbit' ) );
	}
	return parts.join( ' · ' );
}

/**
 * The sets of steps a template uses (the Steps column).
 *
 * @param {Object} template Template.
 * @return {string} Text.
 */
export function stepsText( template ) {
	const names = ( template?.summary?.workflows || [] )
		.map( ( workflow ) => workflow?.name )
		.filter( Boolean );
	if ( ! names.length ) {
		return __( 'Default steps', 'editorialorbit' );
	}
	return names.join( ', ' );
}

/**
 * Templates of a type that match the search and owner filters, by name.
 *
 * @param {Array}  list            Templates.
 * @param {Object} filters
 * @param {string} filters.type    `campaign` or `task`.
 * @param {string} [filters.q]     Search text.
 * @param {string} [filters.owner] Creator ID, '' for anyone.
 * @return {Array} Templates.
 */
export function filterTemplates( list, { type, q = '', owner = '' } ) {
	const needle = String( q ).trim().toLowerCase();
	return ( list || [] )
		.filter( ( template ) => template.type === type )
		.filter(
			( template ) =>
				! owner || String( template.created_by ) === String( owner )
		)
		.filter(
			( template ) =>
				! needle ||
				String( template.name ).toLowerCase().includes( needle ) ||
				String( template.description || '' )
					.toLowerCase()
					.includes( needle )
		)
		.sort( ( a, b ) => String( a.name ).localeCompare( String( b.name ) ) );
}

/**
 * The people who made templates, for "Any owner".
 *
 * @param {Array} list Templates.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function ownerOptions( list ) {
	const seen = new Map();
	( list || [] ).forEach( ( template ) => {
		if (
			template.created_by &&
			! seen.has( String( template.created_by ) )
		) {
			seen.set(
				String( template.created_by ),
				template.created_by_name || `#${ template.created_by }`
			);
		}
	} );
	return [
		{ value: '', label: __( 'Any owner', 'editorialorbit' ) },
		...[ ...seen.entries() ]
			.sort( ( a, b ) => a[ 1 ].localeCompare( b[ 1 ] ) )
			.map( ( [ value, label ] ) => ( { value, label } ) ),
	];
}

/**
 * Save as template: starting values (SCR-PLAN-15). The name is the source's title.
 *
 * @param {Object} source `{type, id, title}`.
 * @return {Object} Values.
 */
export function saveValues( source ) {
	return {
		name: String( source?.title || '' ).slice( 0, NAME_MAX ),
		description: '',
		tasks: true,
		sub_campaigns: true,
		brief: true,
		fields: true,
		assignees: false,
		dates: 'relative',
		visibility: 'everyone',
	};
}

/**
 * The `POST /templates` body for Save as template.
 *
 * @param {Object} source `{type, id}`.
 * @param {Object} values Form values.
 * @return {Object} Body.
 */
export function saveRequest( source, values ) {
	const campaign = source.type === 'campaign';
	return {
		type: campaign ? 'campaign' : 'task',
		[ campaign ? 'from_campaign_id' : 'from_task_id' ]: Number( source.id ),
		name: String( values.name || '' ).trim(),
		description: String( values.description || '' ).trim(),
		include: {
			tasks: campaign ? Boolean( values.tasks ) : true,
			sub_campaigns: campaign ? Boolean( values.sub_campaigns ) : false,
			brief: Boolean( values.brief ),
			fields: Boolean( values.fields ),
			assignees: Boolean( values.assignees ),
		},
		dates: values.dates === 'none' ? 'none' : 'relative',
		visibility: values.visibility === 'me' ? 'me' : 'everyone',
	};
}

/**
 * The title a template gives the campaign or task it creates.
 *
 * @param {Object} template Template with `payload`.
 * @return {string} Title, placeholders kept.
 */
export function payloadTitle( template ) {
	const payload = template?.payload || {};
	const root = template?.type === 'task' ? payload.task : payload.campaign;
	return String( root?.title || '' );
}

/**
 * Whether a title still holds placeholders the server fills in (`{start_date}` …, R204).
 *
 * @param {string} title Title.
 * @return {boolean} True when it does.
 */
export function hasPlaceholders( title ) {
	return /\{(start_date|year|month|campaign)\}/.test( String( title || '' ) );
}

/**
 * Today in the site's time zone, `YYYY-MM-DD` (from the boot, else the browser's day).
 *
 * @param {string} [today] Boot value.
 * @return {string} Day.
 */
export function todayDay( today ) {
	if ( /^\d{4}-\d{2}-\d{2}$/.test( String( today || '' ) ) ) {
		return today;
	}
	const now = new Date();
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return `${ now.getFullYear() }-${ pad( now.getMonth() + 1 ) }-${ pad(
		now.getDate()
	) }`;
}

/**
 * Start from template: the route and body (EO-PLAN-029 AC2; `template_id` + `start_date`).
 * The title is sent only when the person changed it, so the template's own title (and its
 * placeholders) is used otherwise.
 *
 * @param {Object}  template           Template.
 * @param {Object}  values
 * @param {string}  values.title       Title in the form.
 * @param {boolean} values.titleEdited The person changed the title.
 * @param {string}  values.start_date  `YYYY-MM-DD`, or ''.
 * @return {{path: string, data: Object}} Request.
 */
export function startRequest( template, values ) {
	const data = { template_id: Number( template.id ) };
	const title = String( values.title || '' ).trim();
	if ( values.titleEdited && title ) {
		data.title = title;
	}
	if ( template.dates !== 'none' && values.start_date ) {
		data.start_date = values.start_date;
	}
	return {
		path: template.type === 'task' ? '/tasks' : '/campaigns',
		data,
	};
}

/**
 * Problems in the Start from template form.
 *
 * @param {Object|null} template Chosen template.
 * @param {Object}      values   Form values.
 * @return {Object<string, string>} Field => message.
 */
export function startErrors( template, values ) {
	const errors = {};
	if ( ! template ) {
		errors.template = __( 'Choose a template.', 'editorialorbit' );
		return errors;
	}
	if ( template.dates !== 'none' && ! values.start_date ) {
		errors.start_date = __( 'Pick a start date.', 'editorialorbit' );
	}
	if (
		values.titleEdited &&
		String( values.title || '' ).length > TITLE_MAX
	) {
		errors.title = sprintf(
			/* translators: %d: most characters. */
			__( 'Titles can be up to %d characters.', 'editorialorbit' ),
			TITLE_MAX
		);
	}
	return errors;
}

/**
 * The toast after starting a campaign from a template: "Campaign created with 8 tasks".
 *
 * @param {Object} campaign `201 Campaign` with `template{campaigns, tasks, skipped}`.
 * @return {string} Message.
 */
export function campaignCreatedText( campaign ) {
	const tasks = Number( campaign?.template?.tasks || 0 );
	if ( ! tasks ) {
		return __( 'Campaign created', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %d: number of tasks. */
		_n(
			'Campaign created with %d task',
			'Campaign created with %d tasks',
			tasks,
			'editorialorbit'
		),
		tasks
	);
}

/**
 * How many things the template couldn't copy (labels, fields, people no longer valid).
 *
 * @param {Object} campaign `201 Campaign`.
 * @return {number} Count.
 */
export function skippedCount( campaign ) {
	const skipped = campaign?.template?.skipped;
	if ( Array.isArray( skipped ) ) {
		return skipped.length;
	}
	return Number( skipped || 0 );
}

/**
 * Days as a form value ('' for none).
 *
 * @param {number|null} days Offset.
 * @return {string} Text.
 */
function dayText( days ) {
	return days === null || days === undefined ? '' : String( days );
}

/**
 * Edit a template: form values from a template with `payload` (SCR-PLAN-14 "Edit").
 *
 * @param {Object|null} template Template, or null for a new one.
 * @param {string}      type     Type of a new one.
 * @return {Object} Values.
 */
export function editValues( template, type = 'campaign' ) {
	const kind = template?.type || type;
	const payload = template?.payload || {};
	const root = ( kind === 'task' ? payload.task : payload.campaign ) || {};
	const tasks =
		kind === 'task'
			? []
			: ( root.tasks || [] ).map( ( task, index ) => ( {
					key: `t${ index }`,
					index,
					title: String( task.title || '' ),
					due: dayText( task.due_offset ),
			  } ) );
	return {
		type: kind,
		name: template?.name || '',
		description: template?.description || '',
		visibility: template?.visibility === 'me' ? 'me' : 'everyone',
		dates: template?.dates === 'none' ? 'none' : 'relative',
		title: String( root.title || '' ),
		duration: kind === 'task' ? '' : dayText( root.duration ),
		due: kind === 'task' ? dayText( root.due_offset ) : '',
		tasks,
		subCampaigns: kind === 'task' ? 0 : ( root.children || [] ).length,
	};
}

/**
 * A day value from the form: null when empty, else a whole number.
 *
 * @param {string} text Text.
 * @return {number|null} Days.
 */
export function parseDays( text ) {
	const value = String( text ?? '' ).trim();
	if ( value === '' ) {
		return null;
	}
	const days = Number( value );
	return Number.isInteger( days ) ? days : NaN;
}

/**
 * Problems in the template form.
 *
 * @param {Object} values Form values.
 * @return {Object<string, string>} Field => message.
 */
export function editErrors( values ) {
	const errors = {};
	const name = nameError( values.name );
	if ( name ) {
		errors.name = name;
	}
	if ( String( values.description || '' ).length > DESCRIPTION_MAX ) {
		errors.description = sprintf(
			/* translators: %d: most characters. */
			__( 'Use up to %d characters.', 'editorialorbit' ),
			DESCRIPTION_MAX
		);
	}
	if ( ! String( values.title || '' ).trim() ) {
		errors.title =
			values.type === 'task'
				? __( 'Give the task a title.', 'editorialorbit' )
				: __( 'Give the campaign a title.', 'editorialorbit' );
	}
	const badDays = ( text ) => {
		const days = parseDays( text );
		return (
			Number.isNaN( days ) ||
			( days !== null && Math.abs( days ) > MAX_DAYS )
		);
	};
	const dayMessage = __(
		'Use a whole number of days, like 3.',
		'editorialorbit'
	);
	if ( values.dates !== 'none' ) {
		[ 'duration', 'due' ].forEach( ( key ) => {
			if ( badDays( values[ key ] ) ) {
				errors[ key ] = dayMessage;
			}
		} );
	}
	( values.tasks || [] ).forEach( ( task ) => {
		if ( ! String( task.title || '' ).trim() ) {
			errors[ `task.${ task.key }.title` ] = __(
				'Give the task a title.',
				'editorialorbit'
			);
		}
		if ( values.dates !== 'none' && badDays( task.due ) ) {
			errors[ `task.${ task.key }.due` ] = dayMessage;
		}
	} );
	return errors;
}

/**
 * A blank task skeleton (`POST /templates` fills the rest with defaults).
 *
 * @param {string} title Title.
 * @return {Object} Skeleton.
 */
function blankTask( title ) {
	return {
		title,
		post_type: 'post',
		workflow_id: null,
		create_post: true,
		planned_offset: null,
		planned_time: null,
		planned_all_day: false,
		due_offset: null,
		due_time: null,
		assignee_id: null,
		labels: {},
		fields: {},
		brief: null,
	};
}

/**
 * The payload after the form's changes. Everything the form doesn't show (labels, fields,
 * briefs, steps, sub-campaigns) is kept as it was; task rows keep their skeleton by index.
 *
 * @param {Object|null} template Template with `payload`, or null for a new one.
 * @param {Object}      values   Form values.
 * @return {Object} Payload.
 */
export function editPayload( template, values ) {
	const kind = template?.type || values.type;
	const before = template?.payload || {};
	const dates = values.dates === 'none' ? 'none' : 'relative';
	const payload = {
		...before,
		version: before.version || 1,
		dates,
		visibility: values.visibility === 'me' ? 'me' : 'everyone',
		include: before.include || {},
	};
	const days = ( text ) => ( dates === 'none' ? null : parseDays( text ) );

	if ( kind === 'task' ) {
		const task = before.task || blankTask( '' );
		payload.task = {
			...task,
			title: String( values.title || '' ).trim(),
			due_offset: days( values.due ),
		};
		return payload;
	}

	const root = before.campaign || {
		title: '',
		description: '',
		color: '',
		start_offset: 0,
		duration: null,
		owner_id: null,
		labels: {},
		fields: {},
		brief: null,
		tasks: [],
		children: [],
	};
	const oldTasks = root.tasks || [];
	payload.campaign = {
		...root,
		title: String( values.title || '' ).trim(),
		duration: days( values.duration ),
		tasks: ( values.tasks || [] ).map( ( row ) => {
			const base =
				Number.isInteger( row.index ) && oldTasks[ row.index ]
					? oldTasks[ row.index ]
					: blankTask( '' );
			return {
				...base,
				title: String( row.title || '' ).trim(),
				due_offset: days( row.due ),
			};
		} ),
	};
	return payload;
}

/**
 * Server field errors (`params["payload.campaign.tasks.2.title"]`) on the form's keys.
 *
 * @param {Object} params `data.params` of a `400`.
 * @param {Object} values Form values.
 * @return {Object<string, string>} Field => message.
 */
export function editServerErrors( params, values ) {
	const out = {};
	Object.entries( params || {} ).forEach( ( [ key, message ] ) => {
		if ( key === 'name' || key === 'description' ) {
			out[ key ] = message;
			return;
		}
		if ( /^payload\.(campaign|task)\.title$/.test( key ) ) {
			out.title = message;
			return;
		}
		const match =
			/^payload\.campaign\.tasks\.(\d+)\.(title|due_offset)$/.exec( key );
		if ( match && values.tasks?.[ Number( match[ 1 ] ) ] ) {
			const row = values.tasks[ Number( match[ 1 ] ) ];
			out[
				`task.${ row.key }.${
					match[ 2 ] === 'title' ? 'title' : 'due'
				}`
			] = message;
			return;
		}
		out.form = message;
	} );
	return out;
}
