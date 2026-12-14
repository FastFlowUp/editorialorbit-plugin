/**
 * The List view's columns (SCR-PLAN-03, EO-PLAN-005, R42, R48).
 *
 * Title always shows. By default: Status, Step and Due (R48; Sites joins them once the Sites
 * module offers publish targets). Columns offers every other one: Ref ID, Post type,
 * Assignee, Planned date, Depends on, Labels, one column per label type (no setup, R42),
 * Campaign, custom fields with "Show in filters" (EO-SET-007), AI share (when the site has AI
 * help to report, EO-AI-015), Last changed (the task) and Last updated (the post's
 * meaningful update readers see, EO-CORE-024).
 * The choice is remembered per user in
 * `eorb_plan_prefs.list_columns`.
 */
import { __ } from '@wordpress/i18n';
import { shortDate } from '../../../common/dates';

/** Columns shown until the person chooses their own (SCR-PLAN-03 "Columns", R48). */
export const LIST_DEFAULT_COLUMNS = [ 'title', 'status', 'step', 'due' ];

/** Prefix of a label type's column: `label:content_pillar`. */
export const LABEL_COLUMN = 'label:';

/** Prefix of a custom field's column: `field:target_market`. */
export const FIELD_COLUMN = 'field:';

/** Columns of lists and badges that wrap so the table fits its box (R295). */
const WRAPPING = [ 'status', 'depends_on', 'sites', 'labels', 'campaign' ];

/**
 * Whether a column's cells wrap instead of staying on one line: lists (labels, sites,
 * depends on), badges (a status with "Published without approval") and custom fields.
 * Titles wrap already; dates, people and IDs stay on one line.
 *
 * @param {string} id Column ID.
 * @return {boolean} The column wraps.
 */
export function columnWraps( id ) {
	return (
		WRAPPING.includes( id ) ||
		id.startsWith( LABEL_COLUMN ) ||
		id.startsWith( FIELD_COLUMN )
	);
}

/**
 * Every column the list offers.
 *
 * `sort` is the `GET /tasks` `orderby` for columns the server can sort. Step and Campaign are
 * in the API's list but not sorted by the server yet, so they don't offer sorting.
 *
 * @param {Object}      args
 * @param {Object|null} args.meta `GET /tasks/filters` (label types, sites, campaigns, custom fields).
 * @return {Array<{id: string, label: string, locked?: boolean, sort?: string}>} Columns.
 */
export function listColumns( { meta = null } = {} ) {
	const labelTypes = Array.isArray( meta?.label_types )
		? meta.label_types
		: [];
	const columns = [
		{
			id: 'title',
			label: __( 'Title', 'editorialorbit' ),
			locked: true,
			sort: 'title',
		},
		{ id: 'ref', label: __( 'Ref ID', 'editorialorbit' ) },
		{
			id: 'status',
			label: __( 'Status', 'editorialorbit' ),
			sort: 'status',
		},
		{ id: 'step', label: __( 'Step', 'editorialorbit' ) },
		{
			id: 'post_type',
			label: __( 'Post type', 'editorialorbit' ),
			sort: 'post_type',
		},
		{
			id: 'assignee',
			label: __( 'Assignee', 'editorialorbit' ),
			sort: 'assignee',
		},
		{
			id: 'planned',
			label: __( 'Planned date', 'editorialorbit' ),
			sort: 'planned_at',
		},
		{ id: 'due', label: __( 'Due', 'editorialorbit' ), sort: 'due_at' },
		{ id: 'depends_on', label: __( 'Depends on', 'editorialorbit' ) },
	];
	if ( ( meta?.sites || [] ).length > 1 ) {
		columns.push( { id: 'sites', label: __( 'Sites', 'editorialorbit' ) } );
	}
	if ( labelTypes.length ) {
		columns.push( {
			id: 'labels',
			label: __( 'Labels', 'editorialorbit' ),
		} );
		labelTypes.forEach( ( type ) =>
			columns.push( {
				id: `${ LABEL_COLUMN }${ type.slug }`,
				label: type.name || type.slug,
			} )
		);
	}
	// Only with campaigns (the `plan_pro` module adds `campaigns` to the meta, TC-PLAN-005b).
	if ( Array.isArray( meta?.campaigns ) ) {
		columns.push( {
			id: 'campaign',
			label: __( 'Campaign', 'editorialorbit' ),
		} );
	}
	( Array.isArray( meta?.fields ) ? meta.fields : [] ).forEach( ( field ) => {
		if ( field?.key ) {
			columns.push( {
				id: `${ FIELD_COLUMN }${ field.key }`,
				label: field.label || field.key,
			} );
		}
	} );
	if ( meta?.ai_assisted ) {
		// AI share (EO-AI-015): the part of the text written with accepted AI help.
		columns.push( {
			id: 'ai_share',
			label: __( 'AI share', 'editorialorbit' ),
		} );
	}
	columns.push( {
		id: 'updated',
		label: __( 'Last changed', 'editorialorbit' ),
		sort: 'updated_at',
	} );
	// The "Updated" date readers see: the post's last meaningful update (EO-CORE-024, R918).
	columns.push( {
		id: 'post_updated',
		label: __( 'Last updated', 'editorialorbit' ),
	} );
	return columns;
}

/**
 * The default set, with Sites when the site offers it.
 *
 * @param {Array<{id: string}>} columns All columns.
 * @return {string[]} Column IDs.
 */
export function defaultColumns( columns ) {
	const ids = columns.map( ( column ) => column.id );
	return [
		...LIST_DEFAULT_COLUMNS,
		...( ids.includes( 'sites' ) ? [ 'sites' ] : [] ),
	];
}

/**
 * The columns to show, in order: Title first, then the saved choice (or the defaults),
 * leaving out columns the site no longer offers (a label type deleted, module off).
 *
 * @param {string[]|undefined}  chosen  `list_columns` preference.
 * @param {Array<{id: string}>} columns All columns.
 * @return {string[]} Column IDs.
 */
export function visibleColumns( chosen, columns ) {
	const known = new Set( columns.map( ( column ) => column.id ) );
	const list =
		Array.isArray( chosen ) && chosen.length
			? chosen
			: defaultColumns( columns );
	return [
		'title',
		...list.filter(
			( id, index ) =>
				id !== 'title' &&
				known.has( id ) &&
				list.indexOf( id ) === index
		),
	];
}

/**
 * Column ID → `orderby` for the sortable columns.
 *
 * @param {Array<{id: string, sort?: string}>} columns All columns.
 * @return {Object<string, string>} Sort keys.
 */
export function sortKeys( columns ) {
	return Object.fromEntries(
		columns
			.filter( ( column ) => column.sort )
			.map( ( column ) => [ column.id, column.sort ] )
	);
}

/**
 * A task's labels as names: `[{type, name}]`, in label-type order.
 *
 * @param {Object}      task   Task (`labels: {type: [slug]}`).
 * @param {Object|null} meta   `GET /tasks/filters`.
 * @param {string}      [only] One label type's slug.
 * @return {Array<{type: string, slug: string, name: string}>} Labels.
 */
export function taskLabels( task, meta, only ) {
	const labels = task?.labels || {};
	const types = Array.isArray( meta?.label_types ) ? meta.label_types : [];
	const out = [];
	types.forEach( ( type ) => {
		if ( only && type.slug !== only ) {
			return;
		}
		( labels[ type.slug ] || [] ).forEach( ( slug ) => {
			const term = ( type.terms || [] ).find(
				( entry ) => entry.slug === slug
			);
			out.push( {
				type: type.slug,
				slug,
				name: term?.name || slug,
			} );
		} );
	} );
	return out;
}

/**
 * A task's value of a custom field as text: lists joined, Yes / No, dates short, '' when
 * empty. Images and long text never get here (they can't be columns).
 *
 * @param {Object}      task  Task (`fields: {key: value}`).
 * @param {Object|null} meta  `GET /tasks/filters`.
 * @param {string}      key   Field key.
 * @param {Object}      dates Date adapter, optional.
 * @return {string} Text.
 */
export function fieldText( task, meta, key, dates ) {
	const value = task?.fields?.[ key ];
	if ( value === null || value === undefined || value === '' ) {
		return '';
	}
	if ( Array.isArray( value ) ) {
		return value.join( ', ' );
	}
	const field = ( Array.isArray( meta?.fields ) ? meta.fields : [] ).find(
		( item ) => item.key === key
	);
	if ( typeof value === 'boolean' || field?.type === 'checkbox' ) {
		return value === true || value === '1'
			? __( 'Yes', 'editorialorbit' )
			: __( 'No', 'editorialorbit' );
	}
	if ( field?.type === 'date' ) {
		return shortDate( dates, String( value ) ) || String( value );
	}
	return String( value );
}
