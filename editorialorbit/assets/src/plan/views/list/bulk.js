/**
 * Bulk edit in the list (EO-PLAN-006): what can be set, the request and the result.
 *
 *   const result = await bulkEdit( api, ids, { status: 'in-review' } );
 *   toast( bulkMessage( result, ids.length ) );           // "5 tasks updated"
 *   await undoBulk( api, result.undo_token );
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Statuses bulk edit never sets: they need their own checks (EO-PLAN-006). */
export const BLOCKED_STATUSES = [ 'approved', 'scheduled', 'published' ];

/**
 * The statuses offered in "Change status": Settings order, without Approved, Scheduled,
 * Published and Needs changes (set only by Ask for changes).
 *
 * @param {Object|null} meta `GET /tasks/filters`.
 * @return {Array<{slug: string, label: string, color?: string}>} Statuses.
 */
export function bulkStatuses( meta ) {
	return ( Array.isArray( meta?.statuses ) ? meta.statuses : [] ).filter(
		( status ) =>
			status?.slug &&
			! BLOCKED_STATUSES.includes( status.slug ) &&
			status.slug !== 'needs-changes' &&
			! status.derived
	);
}

/**
 * Whether the person may change a task (rows they can't edit have a locked checkbox).
 *
 * @param {Object} task Task.
 * @return {boolean} Editable.
 */
export const canEditTask = ( task ) => task?.can?.edit !== false;

/**
 * `POST /tasks/bulk`.
 *
 * @param {Function} api     Client from createApi().
 * @param {number[]} ids     Task IDs.
 * @param {Object}   changes `{assignee_id?, shift_days?, labels_add?, labels_remove?, campaign_id?, status?}`; `campaign_id: null` clears the campaign.
 * @return {Promise<{updated: number[], failed: Array<{id: number, code: string, message: string}>, undo_token: string|null}>} Result.
 */
export function bulkEdit( api, ids, changes ) {
	return api( '/tasks/bulk', {
		method: 'POST',
		data: { ids, changes },
	} );
}

/**
 * `POST /tasks/bulk/undo`.
 *
 * @param {Function} api   Client.
 * @param {string}   token Undo token.
 * @return {Promise<{restored: number[]}>} Result.
 */
export function undoBulk( api, token ) {
	return api( '/tasks/bulk/undo', {
		method: 'POST',
		data: { undo_token: token },
	} );
}

/**
 * The failed tasks, one entry per task (a task can fail for one change and pass another).
 *
 * @param {Object} result `POST /tasks/bulk` result.
 * @return {Array<{id: number, code: string, message: string}>} Failures.
 */
export function failures( result ) {
	const updated = new Set( result?.updated || [] );
	const seen = new Set();
	return ( result?.failed || [] ).filter( ( entry ) => {
		if ( updated.has( entry.id ) || seen.has( entry.id ) ) {
			return false;
		}
		seen.add( entry.id );
		return true;
	} );
}

/**
 * The toast text: "5 tasks updated", or "3 of 5 tasks updated" when some failed.
 *
 * @param {Object} result   `POST /tasks/bulk` result.
 * @param {number} selected Tasks chosen.
 * @return {string} Message.
 */
export function bulkMessage( result, selected ) {
	const updated = ( result?.updated || [] ).length;
	if ( updated === selected ) {
		return sprintf(
			/* translators: %d: number of tasks. */
			_n(
				'%d task updated',
				'%d tasks updated',
				updated,
				'editorialorbit'
			),
			updated
		);
	}
	return sprintf(
		/* translators: 1: tasks updated, 2: tasks chosen. */
		_n(
			'%1$d of %2$d task updated',
			'%1$d of %2$d tasks updated',
			selected,
			'editorialorbit'
		),
		updated,
		selected
	);
}

/**
 * Selected task IDs from a DataTable selection.
 *
 * @param {Object<string, boolean>} selection Row ID → selected.
 * @return {number[]} Task IDs.
 */
export function selectedIds( selection ) {
	return Object.keys( selection || {} )
		.filter( ( id ) => selection[ id ] )
		.map( ( id ) => parseInt( id, 10 ) )
		.filter( ( id ) => id > 0 );
}

/**
 * A whole number of days between −365 and 365, not 0; otherwise null.
 *
 * @param {string} text What was typed.
 * @return {number|null} Days.
 */
export function parseShift( text ) {
	const value = String( text ?? '' )
		.trim()
		.replace( /^\+/, '' );
	if ( ! /^-?\d+$/.test( value ) ) {
		return null;
	}
	const days = parseInt( value, 10 );
	return days !== 0 && Math.abs( days ) <= 365 ? days : null;
}

/**
 * The bulk bar's sentence for a failed task.
 *
 * @param {Object}  entry `{id, message}`.
 * @param {Object=} task  The task, when it is on the page.
 * @return {string} "Lumen 3.0 launch FAQ: You can't edit this task."
 */
export function failureLine( entry, task ) {
	const name =
		task?.display_title ||
		task?.title ||
		sprintf(
			/* translators: %d: task ID. */
			__( 'Task %d', 'editorialorbit' ),
			entry.id
		);
	return `${ name }: ${ entry.message }`;
}

/* Bulk edit dialog (EO-PLAN-041): more changes, a preview and background runs. */

/** How often a background bulk edit is asked for its progress, in ms. */
export const JOB_POLL_MS = 1200;

/** The change modes for categories, tags and other label types. */
export const LABEL_MODES = [ 'set', 'add', 'remove' ];

/**
 * An empty dialog state.
 *
 * @return {Object} State.
 */
export function emptyBulkState() {
	return {
		labels: { on: false, type: '', mode: 'add', terms: [] },
		status: { on: false, value: '' },
		author: { on: false, value: '' },
		fields: { on: false, rows: [ { key: '', value: '' } ] },
		campaign: { on: false, value: '' },
	};
}

/**
 * The `changes` object of `POST /tasks/bulk` for the dialog's state; empty when nothing
 * is ready to apply.
 *
 * @param {Object} state   Dialog state.
 * @param {Object} options `GET /tasks/bulk/options`.
 * @return {Object} Changes.
 */
export function buildChanges( state, options ) {
	const changes = {};
	const labels = state?.labels;
	const type =
		labels?.type || ( options?.label_types || [] )[ 0 ]?.slug || '';
	if (
		labels?.on &&
		type &&
		LABEL_MODES.includes( labels.mode ) &&
		( labels.terms.length || labels.mode === 'set' )
	) {
		changes[ `labels_${ labels.mode }` ] = {
			[ type ]: [ ...labels.terms ],
		};
	}
	if ( state?.status?.on && state.status.value ) {
		changes.status = state.status.value;
	}
	const author = parseInt( state?.author?.value, 10 );
	if ( state?.author?.on && author > 0 ) {
		changes.author_id = author;
	}
	const campaign = campaignChange( state?.campaign?.value );
	if ( state?.campaign?.on && campaign !== undefined ) {
		changes.campaign_id = campaign;
	}
	if ( state?.fields?.on ) {
		const fields = {};
		( state.fields.rows || [] ).forEach( ( row ) => {
			if ( row?.key ) {
				fields[ row.key ] = fieldValue( row.value );
			}
		} );
		if ( Object.keys( fields ).length ) {
			changes.fields = fields;
		}
	}
	return changes;
}

/** The "No campaign" choice: clears the campaign. */
export const NO_CAMPAIGN = '0';

/**
 * The `campaign_id` change for a picked campaign: an ID, `null` for "No campaign", or
 * undefined when nothing is picked.
 *
 * @param {string|number} value Picked value.
 * @return {number|null|undefined} Change.
 */
export function campaignChange( value ) {
	if ( value === undefined || value === null || value === '' ) {
		return undefined;
	}
	const id = parseInt( String( value ), 10 );
	if ( Number.isNaN( id ) || id < 0 ) {
		return undefined;
	}
	return id > 0 ? id : null;
}

/**
 * The campaign choices of a picker: "No campaign", then the campaigns with their reference.
 *
 * @param {Array<{id: number, title: string, ref?: string}>} campaigns Campaigns.
 * @param {string}                                           none      Label of "No campaign".
 * @return {Array<{value: string, label: string, hint?: string}>} Options.
 */
export function campaignOptions( campaigns, none ) {
	return [
		{ value: NO_CAMPAIGN, label: none },
		...( Array.isArray( campaigns ) ? campaigns : [] ).map(
			( campaign ) => ( {
				value: String( campaign.id ),
				label: campaign.title,
				hint: campaign.ref || undefined,
			} )
		),
	];
}

/**
 * A field's value for the request: empty text, an empty list or nothing clears it.
 *
 * @param {*} value Value from the control.
 * @return {*} Value or null.
 */
export function fieldValue( value ) {
	if ( value === undefined || value === '' ) {
		return null;
	}
	if ( Array.isArray( value ) && ! value.length ) {
		return null;
	}
	return value;
}

/**
 * `POST /tasks/bulk/preview`.
 *
 * @param {Function} api     Client.
 * @param {number[]} ids     Task IDs.
 * @param {Object}   changes Changes.
 * @return {Promise<Object>} `{total, will_change, unchanged, blocked, needs_approval, background, failed}`.
 */
export function previewBulk( api, ids, changes ) {
	return api( '/tasks/bulk/preview', {
		method: 'POST',
		data: { ids, changes },
	} );
}

/**
 * The preview as one sentence: "12 of 14 tasks will change. 2 need approval first."
 *
 * @param {Object} preview `POST /tasks/bulk/preview`.
 * @return {string} Sentence.
 */
export function previewSentence( preview ) {
	if ( ! preview ) {
		return '';
	}
	const parts = [
		sprintf(
			/* translators: 1: tasks that will change, 2: tasks chosen. */
			_n(
				'%1$d of %2$d task will change.',
				'%1$d of %2$d tasks will change.',
				preview.total,
				'editorialorbit'
			),
			preview.will_change,
			preview.total
		),
	];
	if ( preview.needs_approval ) {
		parts.push(
			sprintf(
				/* translators: %d: tasks waiting for approval. */
				_n(
					'%d needs approval first.',
					'%d need approval first.',
					preview.needs_approval,
					'editorialorbit'
				),
				preview.needs_approval
			)
		);
	}
	const other = ( preview.blocked || 0 ) - ( preview.needs_approval || 0 );
	if ( other > 0 ) {
		parts.push(
			sprintf(
				/* translators: %d: tasks that can't change. */
				_n(
					'%d can’t change.',
					'%d can’t change.',
					other,
					'editorialorbit'
				),
				other
			)
		);
	}
	if ( preview.background ) {
		parts.push(
			__(
				'This runs in the background; keep this page open to follow it.',
				'editorialorbit'
			)
		);
	}
	return parts.join( ' ' );
}

/**
 * Wait for the next poll.
 *
 * @param {number} ms Milliseconds.
 * @return {Promise<void>} Resolves later.
 */
const wait = ( ms ) =>
	new Promise( ( resolve ) => {
		setTimeout( resolve, ms );
	} );

/**
 * `POST /tasks/bulk`, following a background job (`202 {job_id}`) until it is done.
 *
 * @param {Function} api          Client.
 * @param {number[]} ids          Task IDs.
 * @param {Object}   changes      Changes.
 * @param {Function} [onProgress] Called with `{done, total}` while a job runs.
 * @param {number}   [pollMs]     Poll interval.
 * @return {Promise<Object>} `{updated, failed, undo_token, undo_expires_at}`.
 */
export async function runBulk(
	api,
	ids,
	changes,
	onProgress,
	pollMs = JOB_POLL_MS
) {
	let result = await bulkEdit( api, ids, changes );
	while ( result?.job_id && result.status !== 'done' ) {
		onProgress?.( { done: result.done || 0, total: result.total || 0 } );
		if ( result.status === 'failed' ) {
			break;
		}
		await wait( pollMs );
		result = await api( `/tasks/bulk/jobs/${ result.job_id }` );
	}
	if ( result?.job_id ) {
		onProgress?.( { done: result.total, total: result.total } );
	}
	return result;
}

/**
 * The kind of control a custom field takes in the dialog.
 *
 * @param {Object} field Field from `GET /tasks/bulk/options`.
 * @return {string} `text`, `textarea`, `number`, `checkbox`, `date`, `select`, `multi` or `url`.
 */
export function fieldControl( field ) {
	switch ( field?.type ) {
		case 'textarea':
			return 'textarea';
		case 'number':
			return 'number';
		case 'checkbox':
			return 'checkbox';
		case 'date':
			return 'date';
		case 'dropdown':
			return 'select';
		case 'multi_select':
			return 'multi';
		case 'url':
			return 'url';
		default:
			return 'text';
	}
}
