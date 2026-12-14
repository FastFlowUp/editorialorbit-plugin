/**
 * The brief's history as changes to show (EO-BRF-007 AC1): each save's changed sections with
 * their previous and new value, and a word diff from the Version history's diff. Loaded
 * with the Brief panel's chunk only.
 */
import { __, sprintf } from '@wordpress/i18n';
import { diffTokens, tokenize } from '../../editor/versions/diff';
import { sectionLabel } from './model';

/**
 * A value as plain text for the history: links one per line ("Label — URL").
 *
 * @param {*} value Section value or link list.
 * @return {string} Text.
 */
export function valueText( value ) {
	if ( Array.isArray( value ) ) {
		return value
			.map( ( link ) =>
				link?.label ? `${ link.label } — ${ link.url }` : link?.url
			)
			.filter( Boolean )
			.join( '\n' );
	}
	if ( value === null || value === undefined ) {
		return '';
	}
	return String( value );
}

/**
 * A word-level diff of two plain texts, with the Version history's diff.
 *
 * @param {string} before Old text.
 * @param {string} after  New text.
 * @return {Array<{op: string, text: string}>} Segments: `equal`, `insert`, `delete`.
 */
export function textDiff( before, after ) {
	const tokens = ( text ) =>
		tokenize( text ? [ { type: 'text', text: String( text ) } ] : [] );
	return diffTokens( tokens( before ), tokens( after ) ).map(
		( segment ) => ( {
			op: segment.op === 'format' ? 'equal' : segment.op,
			text: segment.text,
		} )
	);
}

/**
 * One brief history entry ready to show: who, when, what, and each changed section with its
 * previous and new value (EO-BRF-007 AC1).
 *
 * @param {Object}      entry    `GET /activity` entry.
 * @param {Object|null} template Template, for labels.
 * @return {Object} `{id, action, label, actor, created_at, version, changes[]}`.
 */
export function historyEntry( entry, template ) {
	const before = entry?.before || {};
	const after = entry?.after || {};
	let changes = [];
	if ( entry?.action === 'brief.created' ) {
		const sections = after.sections || {};
		changes = Object.keys( sections ).map( ( key ) => ( {
			key,
			label: sectionLabel( key, template ),
			before: '',
			after: valueText( sections[ key ] ),
		} ) );
		if ( Array.isArray( after.links ) && after.links.length ) {
			changes.push( {
				key: 'links',
				label: sectionLabel( 'links', template ),
				before: '',
				after: valueText( after.links ),
			} );
		}
	} else if ( entry?.action === 'brief.updated' ) {
		const keys = entry.meta?.changed_sections?.length
			? entry.meta.changed_sections
			: Object.keys( { ...before, ...after } );
		changes = keys.map( ( key ) => ( {
			key,
			label: sectionLabel( key, template ),
			before: valueText( before[ key ] ),
			after: valueText( after[ key ] ),
		} ) );
	}
	return {
		id: entry?.id,
		action: entry?.action,
		label: entry?.label || '',
		actor: entry?.actor || null,
		created_at: entry?.created_at,
		version: entry?.meta?.version ?? null,
		changes,
	};
}

/**
 * "Changed Audience and Key messages", "Changed 4 sections".
 *
 * @param {Array<{label: string}>} changes Changed sections.
 * @return {string} Summary, or '' without changes.
 */
export function changesSummary( changes ) {
	const labels = ( changes || [] ).map( ( change ) => change.label );
	if ( ! labels.length ) {
		return '';
	}
	if ( labels.length === 1 ) {
		/* translators: %s: section name. */
		return sprintf( __( 'Changed %s', 'editorialorbit' ), labels[ 0 ] );
	}
	if ( labels.length === 2 ) {
		return sprintf(
			/* translators: 1, 2: section names. */
			__( 'Changed %1$s and %2$s', 'editorialorbit' ),
			labels[ 0 ],
			labels[ 1 ]
		);
	}
	return sprintf(
		/* translators: %d: number of sections. */
		__( 'Changed %d sections', 'editorialorbit' ),
		labels.length
	);
}
