/**
 * Pure helpers for the ✦ AI panel (SCR-AI-01).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../cloud/model';

/**
 * Simple HTML of a ProseMirror doc: headings, paragraphs, list items. Enough for the AI to
 * see the structure; nothing is saved from it.
 *
 * @param {Object} doc Doc JSON.
 * @return {string} HTML.
 */
export function docToHtml( doc ) {
	const escape = ( text ) =>
		String( text )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	const walk = ( node ) => {
		if ( ! node || typeof node !== 'object' ) {
			return '';
		}
		switch ( node.type ) {
			case 'heading': {
				const level = Math.min(
					4,
					Math.max( 2, node.attrs?.level || 2 )
				);
				return `<h${ level }>${ inline( node ) }</h${ level }>`;
			}
			case 'paragraph':
				return `<p>${ inline( node ) }</p>`;
			case 'listItem':
				return `<li>${ ( node.content || [] )
					.map( walk )
					.join( '' ) }</li>`;
			case 'bulletList':
				return `<ul>${ ( node.content || [] )
					.map( walk )
					.join( '' ) }</ul>`;
			case 'orderedList':
				return `<ol>${ ( node.content || [] )
					.map( walk )
					.join( '' ) }</ol>`;
			case 'blockquote':
				return `<blockquote>${ ( node.content || [] )
					.map( walk )
					.join( '' ) }</blockquote>`;
			default:
				return ( node.content || [] ).map( walk ).join( '' );
		}
	};
	const inline = ( node ) =>
		( node.content || [] )
			.map( ( child ) =>
				child.type === 'text'
					? escape( child.text || '' )
					: inline( child )
			)
			.join( '' );
	return walk( doc );
}

/**
 * Words in a doc.
 *
 * @param {Object} doc Doc JSON.
 * @return {number} Words.
 */
export function wordCount( doc ) {
	const html = docToHtml( doc ).replace( /<[^>]+>/g, ' ' );
	return html.split( /\s+/ ).filter( Boolean ).length;
}

/**
 * Words in HTML or block markup (the block editor's content).
 *
 * @param {string} html HTML.
 * @return {number} Words.
 */
export function htmlWordCount( html ) {
	return String( html || '' )
		.replace( /<!--[\s\S]*?-->/g, ' ' )
		.replace( /<[^>]+>/g, ' ' )
		.replace( /&nbsp;|&#160;/g, ' ' )
		.split( /\s+/ )
		.filter( Boolean ).length;
}

/**
 * A provenance id for the AI mark.
 *
 * @return {string} Id.
 */
export function provenanceId() {
	return `ai-${ Date.now().toString( 36 ) }-${ Math.random()
		.toString( 36 )
		.slice( 2, 7 ) }`;
}

/**
 * The spend line under the panel.
 *
 * @param {Object} ai `window.eorbAi`.
 * @return {string} Sentence or ''.
 */
export function spendLine( ai ) {
	const cap = ai?.cap;
	if ( ! cap || cap.type === 'none' || ! ( Number( cap.value ) > 0 ) ) {
		return '';
	}
	if ( cap.pct >= 100 ) {
		return __( 'This month’s AI limit has been reached', 'editorialorbit' );
	}
	if ( cap.pct >= 80 ) {
		return sprintf(
			/* translators: %d: percent of the monthly limit used. */
			__( '%d%% of this month’s AI limit used', 'editorialorbit' ),
			cap.pct
		);
	}
	return '';
}

/**
 * A brand issue's kind chip.
 *
 * @param {string} source `blocked_term`, `preferred_term` or `ai`.
 * @return {string} Chip.
 */
export function issueKind( source ) {
	if ( source === 'blocked_term' ) {
		return __( 'Brand rules', 'editorialorbit' );
	}
	if ( source === 'preferred_term' ) {
		return __( 'Preferred word', 'editorialorbit' );
	}
	return __( 'Brand voice', 'editorialorbit' );
}

/**
 * "Uses 1 credit" before an action runs on EditorialOrbit Cloud (EO-CLD-025).
 *
 * @param {Object} ai      `window.eorbAi`.
 * @param {string} feature `seo`, `brief`, `brand_check`, `meta_description`, `geo_tips`.
 * @return {string} Line, or '' with your own key.
 */
export function costLine( ai, feature ) {
	const cost = ai?.creditCosts?.[ feature ];
	if ( typeof cost !== 'number' ) {
		return '';
	}
	return sprintf(
		/* translators: %s: AI credits an action uses, e.g. 1 or 0.2. */
		_n(
			'Uses %s credit',
			'Uses %s credits',
			cost === 1 ? 1 : 2,
			'editorialorbit'
		),
		formatNumber( cost )
	);
}

/**
 * The balance after an action that cost `cost`: monthly credits first, then pack credits
 * (EO-CLD-026). The next page load shows the cloud's own number.
 *
 * @param {Object|null} credits `{left, monthly_left, pack_left}`.
 * @param {number}      cost    Credits used.
 * @return {Object|null} New balance.
 */
export function spendCredits( credits, cost ) {
	if (
		! credits ||
		typeof credits.left !== 'number' ||
		typeof cost !== 'number'
	) {
		return credits;
	}
	const round = ( value ) => Math.max( 0, Math.round( value * 10 ) / 10 );
	const next = { ...credits, left: round( credits.left - cost ) };
	if ( typeof credits.monthly_left === 'number' ) {
		const fromMonthly = Math.min( credits.monthly_left, cost );
		next.monthly_left = round( credits.monthly_left - fromMonthly );
		if ( typeof credits.pack_left === 'number' ) {
			next.pack_left = round(
				credits.pack_left - ( cost - fromMonthly )
			);
		}
	}
	return next;
}
