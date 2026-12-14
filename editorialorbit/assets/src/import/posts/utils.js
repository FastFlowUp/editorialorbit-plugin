/**
 * Settings › Import & export › Posts (SCR-SET-20, EO-PLAN-042): request shapes and words.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** The tabs of Settings › Import & export (R911). */
export const SECTIONS = [ 'posts', 'cmp' ];

/**
 * The tab to open: `&section=`, else CMP for an import run (`&job=`), else Posts.
 *
 * @param {string} href Page URL.
 * @return {string} `posts` or `cmp`.
 */
export function sectionFromUrl( href ) {
	try {
		const params = new URL( href ).searchParams;
		const wanted = params.get( 'section' ) || '';
		if ( SECTIONS.includes( wanted ) ) {
			return wanted;
		}
		return params.get( 'job' ) ? 'cmp' : 'posts';
	} catch ( error ) {
		return 'posts';
	}
}

/**
 * An empty export form.
 *
 * @param {string[]} [columns] Default columns.
 * @return {Object} State.
 */
export function emptyExport( columns = [] ) {
	return {
		format: 'csv',
		columns: [ ...columns ],
		postTypes: [ 'post' ],
		statuses: [],
		from: '',
		to: '',
		category: '',
		campaign: '',
	};
}

/**
 * Whether a date field is empty or `YYYY-MM-DD`.
 *
 * @param {string} value Text.
 * @return {boolean} Valid.
 */
export function isDate( value ) {
	return ! value || /^\d{4}-\d{2}-\d{2}$/.test( String( value ).trim() );
}

/**
 * The filters of the export form, as `GET /posts/transfer` and `POST /posts/export` take them.
 *
 * @param {Object} form Export form.
 * @return {Object} Parameters.
 */
export function exportFilters( form ) {
	const out = {};
	if ( form.postTypes?.length ) {
		out.post_type = form.postTypes;
	}
	if ( form.statuses?.length ) {
		out.status = form.statuses;
	}
	[ 'from', 'to' ].forEach( ( key ) => {
		const value = String( form[ key ] || '' ).trim();
		if ( value && isDate( value ) ) {
			out[ key ] = value;
		}
	} );
	[ 'category', 'campaign' ].forEach( ( key ) => {
		const value = parseInt( form[ key ], 10 );
		if ( value > 0 ) {
			out[ key ] = value;
		}
	} );
	return out;
}

/**
 * The body of `POST /posts/export`.
 *
 * @param {Object} form Export form.
 * @return {Object} Body.
 */
export function exportBody( form ) {
	const body = { ...exportFilters( form ), format: form.format };
	if ( form.format === 'csv' ) {
		body.columns = form.columns;
	}
	return body;
}

/**
 * The columns grouped for the picker, in catalogue order.
 *
 * @param {Array<{key: string, label: string, group: string}>} columns Catalogue.
 * @return {Array<{group: string, title: string, columns: Array}>} Groups.
 */
export function columnGroups( columns = [] ) {
	const titles = {
		post: __( 'Post', 'editorialorbit' ),
		plan: __( 'Plan', 'editorialorbit' ),
		labels: __( 'Labels', 'editorialorbit' ),
		fields: __( 'Custom fields', 'editorialorbit' ),
	};
	const groups = [];
	columns.forEach( ( column ) => {
		let group = groups.find( ( item ) => item.group === column.group );
		if ( ! group ) {
			group = {
				group: column.group,
				title: titles[ column.group ] || column.group,
				columns: [],
			};
			groups.push( group );
		}
		group.columns.push( column );
	} );
	return groups;
}

/**
 * "Export 42 posts", or the same in the singular.
 *
 * @param {number} count Posts.
 * @return {string} Label.
 */
export function exportLabel( count ) {
	return sprintf(
		/* translators: %s: number of posts. */
		_n( 'Export %s post', 'Export %s posts', count, 'editorialorbit' ),
		Number( count || 0 ).toLocaleString()
	);
}

/**
 * The options for one column's "Goes to" select.
 *
 * @param {Array<{key: string, label: string}>} targets Mapping targets.
 * @return {Array<{value: string, label: string}>} Options, Skip first.
 */
export function targetOptions( targets = [] ) {
	return [
		{ value: '', label: __( 'Skip this column', 'editorialorbit' ) },
		...targets.map( ( target ) => ( {
			value: target.key,
			label: target.label,
		} ) ),
	];
}

/**
 * Whether the mapping can be checked: one column per field, and a title or a way to find
 * existing posts.
 *
 * @param {string[]} mapping Target per column.
 * @param {string}   matchBy `none`, `id`, `slug` or `external_key`.
 * @return {string} Why not, or '' when it can.
 */
export function mappingProblem( mapping = [], matchBy = 'none' ) {
	const used = mapping.filter( Boolean );
	if ( new Set( used ).size !== used.length ) {
		return __( 'Each field can take one column only.', 'editorialorbit' );
	}
	if (
		! used.some( ( key ) =>
			[ 'title', 'id', 'slug', 'external_key' ].includes( key )
		)
	) {
		return __(
			'Choose the column with the title, or one that finds existing posts.',
			'editorialorbit'
		);
	}
	if ( matchBy !== 'none' && ! used.includes( matchBy ) ) {
		return __( 'Map the column you match on first.', 'editorialorbit' );
	}
	return '';
}

/**
 * The result of a check or an import in one sentence.
 *
 * @param {Object}  counts `{created, updated, skipped, failed, warnings}`.
 * @param {boolean} dry    A check (nothing written yet).
 * @return {string} Sentence.
 */
export function countsSentence( counts = {}, dry = false ) {
	const created = counts.created || 0;
	const updated = counts.updated || 0;
	const skipped = counts.skipped || 0;
	const failed = counts.failed || 0;
	const parts = [
		dry
			? sprintf(
					/* translators: 1: posts to create, 2: posts to update. */
					__(
						'%1$d to create and %2$d to update.',
						'editorialorbit'
					),
					created,
					updated
			  )
			: sprintf(
					/* translators: 1: posts created, 2: posts updated. */
					__( '%1$d created and %2$d updated.', 'editorialorbit' ),
					created,
					updated
			  ),
	];
	if ( skipped ) {
		parts.push(
			sprintf(
				/* translators: %d: rows skipped. */
				_n(
					'%d row skipped.',
					'%d rows skipped.',
					skipped,
					'editorialorbit'
				),
				skipped
			)
		);
	}
	if ( failed ) {
		parts.push(
			sprintf(
				/* translators: %d: rows that can't be imported. */
				_n(
					'%d row can’t be imported.',
					'%d rows can’t be imported.',
					failed,
					'editorialorbit'
				),
				failed
			)
		);
	}
	return parts.join( ' ' );
}

/**
 * Whether an import is still working.
 *
 * @param {Object|null} run Import.
 * @return {boolean} Working.
 */
export function isWorking( run ) {
	return [ 'checking', 'queued', 'running' ].includes( run?.status );
}

/**
 * The step the import screen shows for an import.
 *
 * @param {Object|null} run Import.
 * @return {string} `upload`, `map`, `checked` or `import`.
 */
export function importStep( run ) {
	if ( ! run ) {
		return 'upload';
	}
	switch ( run.status ) {
		case 'uploaded':
		case 'checking':
			return 'map';
		case 'checked':
			return 'checked';
		default:
			return 'import';
	}
}
