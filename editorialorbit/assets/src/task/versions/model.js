/**
 * Version history helpers (SCR-WF-06, EO-WF-027): the `versions=13..current` URL value,
 * which side of a comparison is older, and the words a version row shows.
 */
import { __, sprintf } from '@wordpress/i18n';

/** The live content, newer than every kept version. */
export const CURRENT = 'current';

/**
 * A version key from the URL or a Select: a version number or `current`.
 *
 * @param {any} value Value.
 * @return {number|string|null} Key, or null.
 */
export function versionKey( value ) {
	if ( value === CURRENT ) {
		return CURRENT;
	}
	const number = Number.parseInt( String( value ?? '' ), 10 );
	return Number.isFinite( number ) && number > 0 ? number : null;
}

/**
 * `versions=13..14` (selected..compared with) as keys.
 *
 * @param {string|null} value The URL value.
 * @return {{selected: (number|string|null), against: (number|string|null)}} Keys.
 */
export function parseVersionsParam( value ) {
	const [ selected, against ] = String( value || '' ).split( '..' );
	return {
		selected: versionKey( selected ),
		against: versionKey( against ),
	};
}

/**
 * The URL value for a selection.
 *
 * @param {number|string} selected The version looked at.
 * @param {number|string} against  The one it is compared with.
 * @return {string} `13..current`.
 */
export function versionsParam( selected, against ) {
	return `${ selected }..${ against }`;
}

/**
 * The current URL with `tab=versions&versions=…`.
 *
 * @param {string} href  Current URL.
 * @param {string} value `versions` value.
 * @return {string} URL.
 */
export function versionsUrl( href, value ) {
	const url = new URL( href );
	url.searchParams.delete( 'view' );
	url.searchParams.set( 'tab', 'versions' );
	url.searchParams.set( 'versions', value );
	return url.toString();
}

/**
 * Order of a key: the current text is the newest.
 *
 * @param {number|string} key Key.
 * @return {number} Rank.
 */
function rank( key ) {
	return key === CURRENT ? Number.POSITIVE_INFINITY : Number( key );
}

/**
 * The older and newer side of a comparison: the diff always reads from older to newer.
 *
 * @param {number|string} selected Selected key.
 * @param {number|string} against  Compared key.
 * @return {{older: (number|string), newer: (number|string)}} Sides.
 */
export function sides( selected, against ) {
	return rank( selected ) <= rank( against )
		? { older: selected, newer: against }
		: { older: against, newer: selected };
}

/**
 * A short name for a key: "v13" or "Current text".
 *
 * @param {number|string} key Key.
 * @return {string} Name.
 */
export function keyName( key ) {
	return key === CURRENT
		? __( 'Current text', 'editorialorbit' )
		: sprintf(
				/* translators: %d: version number. */
				__( 'v%d', 'editorialorbit' ),
				key
		  );
}

/**
 * The selection to open with: the URL's when it names versions that exist, else the newest
 * version compared with the current text.
 *
 * @param {{selected: any, against: any}} wanted   From the URL.
 * @param {Object[]}                      versions Versions, newest first.
 * @return {{selected: (number|string), against: (number|string)}|null} Selection, or null
 *                                                                     without versions.
 */
export function initialSelection( wanted, versions ) {
	if ( ! versions.length ) {
		return null;
	}
	const known = ( key ) =>
		key === CURRENT ||
		versions.some( ( version ) => version.version === key );
	const selected = known( wanted?.selected )
		? wanted.selected
		: versions[ 0 ].version;
	let against = known( wanted?.against ) ? wanted.against : CURRENT;
	if ( against === selected ) {
		against = selected === CURRENT ? versions[ 0 ].version : CURRENT;
	}
	return { selected, against };
}

/**
 * The selection after picking a row: the compared side stays unless it is the row picked.
 *
 * @param {{selected: any, against: any}} selection Selection now.
 * @param {number|string}                 key       Row picked.
 * @param {Object[]}                      versions  Versions, newest first.
 * @return {{selected: (number|string), against: (number|string)}} Selection.
 */
export function pick( selection, key, versions ) {
	if ( key !== selection.against ) {
		return { selected: key, against: selection.against };
	}
	// Picking the compared row swaps the two.
	if ( selection.selected !== key ) {
		return { selected: key, against: selection.selected };
	}
	return {
		selected: key,
		against: key === CURRENT ? versions[ 0 ]?.version ?? CURRENT : CURRENT,
	};
}

/**
 * The words for a step event (`eorb_content_versions.step_event`).
 *
 * @param {string|null} event Event.
 * @return {string} Words, or ''.
 */
export function eventLabel( event ) {
	switch ( event ) {
		case 'submitted':
			return __( 'Submitted for review', 'editorialorbit' );
		case 'approved':
			return __( 'Approved', 'editorialorbit' );
		case 'changes_requested':
			return __( 'Changes asked for', 'editorialorbit' );
		case 'sent_back':
			return __( 'Sent back', 'editorialorbit' );
		default:
			return '';
	}
}

/**
 * The name of the step a version was kept at, from the task's run.
 *
 * @param {Object}      version Version `{step_id}`.
 * @param {Object|null} run     The task's run with `steps`.
 * @return {string} Step name, or ''.
 */
export function stepName( version, run ) {
	if ( ! version?.step_id ) {
		return '';
	}
	const step = ( run?.steps || [] ).find(
		( item ) => Number( item.id ) === Number( version.step_id )
	);
	return step?.name || '';
}

/**
 * What a version row says under its number: the restore label or the step event, with the
 * step's name ("Approved · Review").
 *
 * @param {Object}      version Version.
 * @param {Object|null} run     The task's run.
 * @return {string} Text, or ''.
 */
export function versionNote( version, run ) {
	const parts = [];
	if ( version?.label ) {
		parts.push( version.label );
	}
	const event = eventLabel( version?.step_event );
	if ( event ) {
		parts.push( event );
	}
	const step = stepName( version, run );
	if ( step ) {
		parts.push( step );
	}
	return parts.join( ' · ' );
}

/**
 * The toast after a restore (SCR-WF-06: "Restored as v15").
 *
 * @param {Object} result `POST …/restore` answer `{kept_as, restored_from}`.
 * @return {string} Message.
 */
export function restoredMessage( result ) {
	return result?.kept_as
		? sprintf(
				/* translators: %d: the new version number. */
				__( 'Restored as v%d', 'editorialorbit' ),
				result.kept_as
		  )
		: __( 'Restored', 'editorialorbit' );
}
