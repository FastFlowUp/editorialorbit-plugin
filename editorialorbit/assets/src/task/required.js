/**
 * What the current step still needs (EO-WF-020, M1-T98): the Run shape's `missing[]`
 * (`{type, key, label}`), the reason Submit, Complete step and Approve are disabled, and links
 * that jump to each missing label or custom field on the Details tab.
 */
import { __, sprintf } from '@wordpress/i18n';
import { taskUrl } from './url';
import { rowId, rowKey } from './details/model';

/** Step actions that wait until the step has what it needs. */
export const NEEDS_FILLED = [ 'submit', 'complete', 'approve' ];

/** Fired on `window` to scroll the Details tab to a row: `detail.id` is the row's DOM id. */
export const FIELD_JUMP = 'eorb:details-jump';

/** The hash prefix of a Details row. */
const ROW_HASH = '#eo-detail-';

/**
 * What the current step still needs, from `run.missing`.
 *
 * @param {Object} task Task with `run` (`include[]=run`).
 * @return {{type: string, key: string, label: string}[]} Items.
 */
export function runMissing( task ) {
	const list = task?.run?.missing;
	return Array.isArray( list )
		? list.filter( ( item ) => item && item.key )
		: [];
}

/**
 * Why an action can't be used yet, or '' (Submit, Complete step and Approve only).
 *
 * @param {Object} task Task.
 * @param {string} key  Action key.
 * @return {string} "Fill in Target market and Audience first."
 */
export function missingReason( task, key ) {
	const missing = runMissing( task );
	if ( ! NEEDS_FILLED.includes( key ) || ! missing.length ) {
		return '';
	}
	return sprintf(
		/* translators: %s: what is missing, comma-separated, e.g. "Target market, Audience". */
		__( 'Fill in %s first.', 'editorialorbit' ),
		missing.map( ( item ) => item.label || item.key ).join( ', ' )
	);
}

/**
 * Where a missing item is filled in: its Details row (labels and custom fields), the brief
 * beside the draft, or the Write tab for the linked post; '' otherwise.
 *
 * @param {Object} item Missing item.
 * @param {string} href The task page URL.
 * @return {string} URL.
 */
export function missingHref( item, href ) {
	if ( ! href ) {
		return '';
	}
	if ( item?.type === 'label' || item?.type === 'field' ) {
		const url = new URL( taskUrl( href, { tab: 'details' } ) );
		url.hash = rowId( rowKey( item.type, item.key ) );
		return url.toString();
	}
	if ( item?.type === 'brief' ) {
		const url = new URL( taskUrl( href, { tab: 'write' } ) );
		url.searchParams.set( 'rail', 'brief' );
		return url.toString();
	}
	if ( item?.type === 'post' ) {
		return taskUrl( href, { tab: 'write' } );
	}
	return '';
}

/**
 * Follow a link to a Details row without reloading: the page reads the new tab from the URL
 * (`popstate`) and the Details tab scrolls to the row (FIELD_JUMP, or the hash once it
 * mounts). Other links load as usual.
 *
 * @param {Event}  event Click.
 * @param {string} href  missingHref().
 */
export function followMissing( event, href ) {
	const url = new URL( href, window.location.href );
	if (
		! url.hash.startsWith( ROW_HASH ) ||
		url.pathname !== window.location.pathname ||
		event.metaKey ||
		event.ctrlKey ||
		event.shiftKey
	) {
		return;
	}
	event.preventDefault();
	window.history.replaceState( null, '', url.toString() );
	window.dispatchEvent( new window.PopStateEvent( 'popstate' ) );
	window.dispatchEvent(
		new window.CustomEvent( FIELD_JUMP, {
			detail: { id: url.hash.slice( 1 ) },
		} )
	);
}

/**
 * The Details row the URL points at (`#eo-detail-…`), or ''.
 *
 * @param {string} hash `location.hash`.
 * @return {string} Element id.
 */
export function jumpTarget( hash ) {
	return String( hash || '' ).startsWith( ROW_HASH )
		? String( hash ).slice( 1 )
		: '';
}
