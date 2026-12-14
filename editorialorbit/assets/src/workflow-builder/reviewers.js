/**
 * Several reviewers on one approval step (EO-WF-036, SCR-WF-20, M1-T115): stored on the step
 * as `reviewers: [{key, name, assignee: {type, value}, condition}]` (up to 6), `review_mode:
 * all|any` and `min_distinct_approvers: 1|2`. A step without rows keeps its `assignees` (any
 * one of them approves). Pure helpers, so they're tested without a browser.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Most reviewer rows on one step (WorkflowValidator::MAX_REVIEWERS). */
export const MAX_REVIEWERS = 6;

/** Longest reviewer name (SCR-WF-20; the server allows up to 100). */
export const MAX_REVIEWER_NAME = 40;

let rowCounter = 0;

/**
 * A browser-only key for a reviewer row.
 *
 * @return {string} Key.
 */
function newRowUid() {
	rowCounter += 1;
	return `r${ rowCounter }`;
}

/**
 * A copy of an assignee with its display name, or null.
 *
 * @param {any} assignee `{type, value?, name?}`.
 * @return {Object|null} Assignee.
 */
function copyAssignee( assignee ) {
	if ( ! assignee || typeof assignee !== 'object' || ! assignee.type ) {
		return null;
	}
	return { ...assignee };
}

/**
 * The draft rows from a server step (`reviewers` is null without rows).
 *
 * @param {any} list `reviewers`.
 * @return {Object[]} Rows `{uid, key, name, assignee, condition}`.
 */
export function reviewersFromServer( list ) {
	return ( Array.isArray( list ) ? list : [] ).map( ( row ) => ( {
		uid: newRowUid(),
		key: typeof row?.key === 'string' ? row.key : '',
		name: typeof row?.name === 'string' ? row.name : '',
		assignee: copyAssignee( row?.assignee ),
		condition: row?.condition ?? null,
	} ) );
}

/**
 * The rows for the server: null without rows (the step keeps its `assignees`); a new row
 * has no key, so the server makes one from its name.
 *
 * @param {Object[]} rows Draft rows.
 * @return {Object[]|null} `reviewers`.
 */
export function reviewersToServer( rows ) {
	if ( ! Array.isArray( rows ) || ! rows.length ) {
		return null;
	}
	return rows.map( ( row ) => {
		const body = {
			name: row.name.trim(),
			assignee: row.assignee
				? { type: row.assignee.type, value: row.assignee.value }
				: null,
			condition: row.condition ?? null,
		};
		if ( row.key ) {
			body.key = row.key;
		}
		return body;
	} );
}

/**
 * Copies of the rows for a duplicated step (same keys: they are unique per step only).
 *
 * @param {Object[]} rows Rows.
 * @return {Object[]} Copies.
 */
export function copyReviewers( rows ) {
	return ( rows || [] ).map( ( row ) => ( {
		...row,
		uid: newRowUid(),
		assignee: copyAssignee( row.assignee ),
	} ) );
}

/**
 * Every row's assignee once: what the step's assignees become (the server does the same).
 *
 * @param {Object[]} rows Rows.
 * @return {Object[]} Assignees.
 */
export function reviewerAssignees( rows ) {
	const seen = new Map();
	( rows || [] ).forEach( ( row ) => {
		if ( row.assignee ) {
			seen.set(
				`${ row.assignee.type }:${ row.assignee.value ?? '' }`,
				row.assignee
			);
		}
	} );
	return [ ...seen.values() ];
}

/**
 * **Add reviewer**: the first click turns who approves into rows (one per assignee, named
 * after it) and adds an empty row; later clicks add one empty row, up to MAX_REVIEWERS.
 *
 * @param {Object} step Draft step.
 * @return {Object} Patch for the step.
 */
export function addReviewer( step ) {
	const rows = step.reviewers || [];
	if ( rows.length >= MAX_REVIEWERS ) {
		return {};
	}
	const blank = () => ( {
		uid: newRowUid(),
		key: '',
		name: '',
		assignee: null,
		condition: null,
	} );
	if ( rows.length ) {
		return { reviewers: [ ...rows, blank() ] };
	}
	const start = ( step.assignees || [] )
		.filter( ( item ) => item.type !== 'author' )
		.slice( 0, MAX_REVIEWERS - 1 )
		.map( ( assignee ) => ( {
			...blank(),
			name: String( assignee.name || '' ).slice( 0, MAX_REVIEWER_NAME ),
			assignee: copyAssignee( assignee ),
		} ) );
	return {
		reviewers: [ ...start, blank() ],
		review_mode: 'all',
		min_distinct_approvers: 1,
	};
}

/**
 * Remove a row. Without rows the step goes back to one list of who approves, keeping the
 * last row's assignee so it still has someone.
 *
 * @param {Object} step Draft step.
 * @param {string} uid  Row.
 * @return {Object} Patch for the step.
 */
export function removeReviewer( step, uid ) {
	const rows = step.reviewers || [];
	const gone = rows.find( ( row ) => row.uid === uid );
	const next = rows.filter( ( row ) => row.uid !== uid );
	const patch = { reviewers: next };
	if ( next.length < 2 ) {
		patch.min_distinct_approvers = 1;
	}
	if ( ! next.length ) {
		patch.assignees = gone?.assignee
			? [ gone.assignee ]
			: step.assignees || [];
	}
	return patch;
}

/**
 * Change one row.
 *
 * @param {Object} step  Draft step.
 * @param {string} uid   Row.
 * @param {Object} patch Row fields.
 * @return {Object} Patch for the step.
 */
export function changeReviewer( step, uid, patch ) {
	return {
		reviewers: ( step.reviewers || [] ).map( ( row ) =>
			row.uid === uid ? { ...row, ...patch } : row
		),
	};
}

/**
 * Move a row up or down (order only affects display).
 *
 * @param {Object} step  Draft step.
 * @param {string} uid   Row.
 * @param {number} delta -1 or 1.
 * @return {Object} Patch for the step.
 */
export function moveReviewer( step, uid, delta ) {
	const rows = [ ...( step.reviewers || [] ) ];
	const from = rows.findIndex( ( row ) => row.uid === uid );
	const to = from + delta;
	if ( from < 0 || to < 0 || to >= rows.length ) {
		return {};
	}
	const [ row ] = rows.splice( from, 1 );
	rows.splice( to, 0, row );
	return { reviewers: rows };
}

/**
 * What's wrong with the rows, or ''. The server checks the same (WorkflowValidator).
 *
 * @param {Object} step Draft step.
 * @return {string} Message.
 */
export function reviewerProblem( step ) {
	const rows = step.reviewers || [];
	if ( ! rows.length ) {
		return '';
	}
	if ( rows.length > MAX_REVIEWERS ) {
		return sprintf(
			/* translators: %d: most reviewers on one step. */
			__( 'A step can have up to %d reviewers.', 'editorialorbit' ),
			MAX_REVIEWERS
		);
	}
	if (
		rows.some(
			( row ) =>
				! row.name.trim() || row.name.trim().length > MAX_REVIEWER_NAME
		)
	) {
		return sprintf(
			/* translators: %d: longest reviewer name. */
			__(
				'Give each reviewer a name of up to %d characters.',
				'editorialorbit'
			),
			MAX_REVIEWER_NAME
		);
	}
	if ( rows.some( ( row ) => ! row.assignee ) ) {
		return __( 'Choose who reviews in each row.', 'editorialorbit' );
	}
	return '';
}

/**
 * The step's "Who approves" line in the summary.
 *
 * @param {Object} step Draft step.
 * @return {string} Text.
 */
export function approvesText( step ) {
	if ( ! step.is_approval ) {
		return __( 'None', 'editorialorbit' );
	}
	const rows = step.reviewers || [];
	if ( ! rows.length ) {
		const list = step.assignees || [];
		return list.length === 1 && list[ 0 ].type === 'user'
			? __( 'The person listed', 'editorialorbit' )
			: __( 'Any one of them', 'editorialorbit' );
	}
	const parts = [
		step.review_mode === 'any'
			? __( 'Any one of them', 'editorialorbit' )
			: __( 'Everyone listed', 'editorialorbit' ),
		sprintf(
			/* translators: %d: number of reviewers. */
			_n( '%d reviewer', '%d reviewers', rows.length, 'editorialorbit' ),
			rows.length
		),
	];
	if ( Number( step.min_distinct_approvers ) === 2 ) {
		parts.push( __( 'two different people', 'editorialorbit' ) );
	}
	return parts.join( ' · ' );
}
