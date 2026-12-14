/**
 * Download the List as CSV (EO-AI-015 AC4, M3-T46): every task matching the Plan filters, the
 * columns on screen plus **AI share** when the site has AI help to report. The file is built in
 * the browser from `GET /tasks` (pages of 100, at most EXPORT_LIMIT tasks), so it never holds a
 * task the person can't see. Cells are plain text; a cell that starts with `=`, `+`, `-` or
 * `@` gets a leading apostrophe so a spreadsheet never runs it as a formula.
 */
import { __ } from '@wordpress/i18n';
import { taskStep } from '../../../common/components/TaskCard';
import { FIELD_COLUMN, LABEL_COLUMN, fieldText, taskLabels } from './columns';

/** The most tasks one download holds. */
export const EXPORT_LIMIT = 2000;

/** Tasks per request. */
const PAGE = 100;

/**
 * A task's AI share as text: "18%" for AI-assisted tasks, "0%" otherwise.
 *
 * @param {Object} task Task (`ai: {assisted, share}`).
 * @return {string} Text.
 */
export function aiShareText( task ) {
	if ( ! task?.ai?.assisted ) {
		return '0%';
	}
	return `${ Math.max( 0, Math.min( 100, Number( task.ai.share ) || 0 ) ) }%`;
}

/**
 * One cell as plain text.
 *
 * @param {string}      id   Column ID.
 * @param {Object}      task Task.
 * @param {Object|null} meta `GET /tasks/filters`.
 * @return {string} Text.
 */
export function csvCell( id, task, meta ) {
	if ( id.startsWith( LABEL_COLUMN ) ) {
		return taskLabels( task, meta, id.slice( LABEL_COLUMN.length ) )
			.map( ( label ) => label.name )
			.join( ', ' );
	}
	if ( id.startsWith( FIELD_COLUMN ) ) {
		return fieldText( task, meta, id.slice( FIELD_COLUMN.length ) );
	}
	const day = ( value ) => ( value ? String( value ).slice( 0, 10 ) : '' );
	switch ( id ) {
		case 'title':
			return task.display_title || task.title || '';
		case 'ref':
			return task.ref || '';
		case 'status':
			return task.status_label || task.status || '';
		case 'step': {
			const { step, person } = taskStep( task );
			return [ step, person?.name ].filter( Boolean ).join( ' · ' );
		}
		case 'post_type':
			return (
				( meta?.post_types || [] ).find(
					( entry ) => entry.slug === task.post_type
				)?.label ||
				task.post_type ||
				''
			);
		case 'assignee':
			return task.assignee?.name || '';
		case 'planned':
			return day( task.planned_at );
		case 'due':
			return day( task.due_at );
		case 'depends_on':
			return ( task.waiting_on || [] )
				.map( ( entry ) => entry.ref )
				.join( ', ' );
		case 'sites':
			return ( task.targets || [] )
				.map( ( target ) => target.site_name || target.domain )
				.filter( Boolean )
				.join( ', ' );
		case 'labels':
			return taskLabels( task, meta )
				.map( ( label ) => label.name )
				.join( ', ' );
		case 'campaign':
			return task.campaign?.title || '';
		case 'updated':
			return day( task.updated_at );
		case 'post_updated':
			return day( task.post_updated_at );
		case 'ai_share':
			return aiShareText( task );
		default:
			return '';
	}
}

/**
 * One CSV field: quoted when needed, formulas defused.
 *
 * @param {string} value Text.
 * @return {string} Field.
 */
export function csvField( value ) {
	let text = String( value ?? '' );
	if ( /^[=+\-@\t\r]/.test( text ) ) {
		text = `'${ text }`;
	}
	return /[",\n\r]/.test( text ) ? `"${ text.replace( /"/g, '""' ) }"` : text;
}

/**
 * The CSV text (UTF-8 with a byte-order mark, so spreadsheets read accents).
 *
 * @param {Array<Object>}                      tasks   Tasks.
 * @param {Array<{id: string, label: string}>} columns Columns, in order.
 * @param {Object|null}                        meta    `GET /tasks/filters`.
 * @return {string} CSV.
 */
export function listCsv( tasks, columns, meta ) {
	const lines = [ columns.map( ( column ) => csvField( column.label ) ) ];
	tasks.forEach( ( task ) =>
		lines.push(
			columns.map( ( column ) =>
				csvField( csvCell( column.id, task, meta ) )
			)
		)
	);
	return '\uFEFF' + lines.map( ( line ) => line.join( ',' ) ).join( '\r\n' );
}

/**
 * The columns of the file: the visible ones, then AI share when the site offers it.
 *
 * @param {string[]}                           visible Visible column IDs.
 * @param {Array<{id: string, label: string}>} all     Every column.
 * @param {Object|null}                        meta    `GET /tasks/filters`.
 * @return {Array<{id: string, label: string}>} Columns.
 */
export function csvColumns( visible, all, meta ) {
	const byId = Object.fromEntries( all.map( ( c ) => [ c.id, c ] ) );
	const out = visible.map( ( id ) => byId[ id ] || { id, label: id } );
	if ( meta?.ai_assisted && ! visible.includes( 'ai_share' ) ) {
		out.push( {
			id: 'ai_share',
			label: __( 'AI share', 'editorialorbit' ),
		} );
	}
	return out;
}

/**
 * Every task matching the query, page by page.
 *
 * @param {Function} api   REST client (`api.list`).
 * @param {Object}   query `GET /tasks` parameters (filters, sort).
 * @return {Promise<{tasks: Array<Object>, total: number}>} Tasks.
 */
export async function fetchAllTasks( api, query ) {
	const tasks = [];
	let total = 0;
	for ( let page = 1; tasks.length < EXPORT_LIMIT; page++ ) {
		const result = await api.list( '/tasks', {
			query: { ...query, page, per_page: PAGE },
		} );
		const data = Array.isArray( result?.data ) ? result.data : [];
		total = Number( result?.total ) || data.length;
		tasks.push( ...data );
		if ( data.length < PAGE || tasks.length >= total ) {
			break;
		}
	}
	return { tasks: tasks.slice( 0, EXPORT_LIMIT ), total };
}

/**
 * Save text as a file.
 *
 * @param {string} name  File name.
 * @param {string} text  Contents.
 * @param {Window} [win] Window.
 */
export function saveFile( name, text, win = window ) {
	const blob = new win.Blob( [ text ], { type: 'text/csv;charset=utf-8' } );
	const url = win.URL.createObjectURL( blob );
	const link = win.document.createElement( 'a' );
	link.href = url;
	link.download = name;
	win.document.body.appendChild( link );
	link.click();
	link.remove();
	win.setTimeout( () => win.URL.revokeObjectURL( url ), 1000 );
}

/**
 * `tasks-2026-12-06.csv`.
 *
 * @param {Date} [now] Now.
 * @return {string} File name.
 */
export function csvFileName( now = new Date() ) {
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return `tasks-${ now.getFullYear() }-${ pad( now.getMonth() + 1 ) }-${ pad(
		now.getDate()
	) }.csv`;
}
