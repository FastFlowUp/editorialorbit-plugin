/**
 * Pure helpers of the Write tab (M1-T79, SCR-WF-05): what the toolbar's save state shows,
 * what to do with a draft kept on this device, and whether the canvas can be edited.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The Orbit UI EditorToolbar save state for an autosave status.
 *
 * @param {{state: string, dirty: boolean}} status From createAutosaver().
 * @return {'saved'|'saving'|'offline'|'error'} Toolbar state.
 */
export function toolbarSaveState( status ) {
	switch ( status?.state ) {
		case 'offline':
			return 'offline';
		case 'error':
		case 'invalid':
		case 'conflict':
		case 'detached':
			return 'error';
		case 'saving':
		case 'retrying':
			return 'saving';
		default:
			return status?.dirty ? 'saving' : 'saved';
	}
}

/**
 * Whether two docs hold the same content (key order ignored).
 *
 * @param {any} a Doc.
 * @param {any} b Doc.
 * @return {boolean} Same.
 */
export function sameDoc( a, b ) {
	const sorted = ( value ) => {
		if ( Array.isArray( value ) ) {
			return value.map( sorted );
		}
		if ( value && typeof value === 'object' ) {
			return Object.keys( value )
				.sort()
				.reduce( ( out, key ) => {
					out[ key ] = sorted( value[ key ] );
					return out;
				}, {} );
		}
		return value;
	};
	return JSON.stringify( sorted( a ) ) === JSON.stringify( sorted( b ) );
}

/**
 * What to do with a draft this device kept (EO-WF-024 AC3: a lost connection keeps a local
 * draft):
 * - `none`: no draft, or the same as the server (clear it);
 * - `restore`: the server hasn't moved since the draft was made, so the draft is simply
 *   newer: open it and save it;
 * - `ask`: someone saved since; never pick for the person (EO-WF-024 AC4).
 *
 * @param {Object|null} draft   draftStore().read().
 * @param {Object}      content `GET /tasks/{id}/content`.
 * @return {'none'|'restore'|'ask'} Choice.
 */
export function draftChoice( draft, content ) {
	if ( ! draft?.doc || ! content || sameDoc( draft.doc, content.doc ) ) {
		return 'none';
	}
	return Number( draft.base_version ) === Number( content.version )
		? 'restore'
		: 'ask';
}

/**
 * Whether the canvas can be edited, and why not.
 *
 * @param {Object} content `GET /tasks/{id}/content`.
 * @param {Object} [lock]  useEditLock() (M1-T80).
 * @return {{editable: boolean, reason: ''|'no_permission'|'detached'|'locked'}} Result.
 */
export function editability( content, lock = {} ) {
	if ( content?.detached ) {
		return { editable: false, reason: 'detached' };
	}
	if ( ! content?.can_edit ) {
		return { editable: false, reason: 'no_permission' };
	}
	if ( lock.readOnly ) {
		return { editable: false, reason: 'locked' };
	}
	return { editable: true, reason: '' };
}

/**
 * "1,182 words · 5 min read".
 *
 * @param {number} words   Words.
 * @param {number} minutes Minutes.
 * @return {string} Text.
 */
export function wordsText( words, minutes ) {
	const count = sprintf(
		/* translators: %s: number of words. */
		_n( '%s word', '%s words', words, 'editorialorbit' ),
		words.toLocaleString()
	);
	if ( ! minutes ) {
		return count;
	}
	return sprintf(
		/* translators: 1: "120 words", 2: minutes. */
		__( '%1$s · %2$d min read', 'editorialorbit' ),
		count,
		minutes
	);
}
