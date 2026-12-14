/**
 * Turns `yoastseo` assessment results into what the SEO panel shows and what is saved with
 * the content (`eorb_contents.analysis`, data-model.md: `{seo_score, readability_score,
 * checks:[{id, rating, text}], analysed_hash}`; R475).
 *
 * The worker sends plain results: `{id, score, text, marks: [string]}` (text is Yoast's HTML
 * feedback). Scores 1–4 are problems, 5–7 improvements, 8–9 good (Yoast's scoreToRating);
 * -1 (an assessment that failed) and 0 (feedback only) are left out of the list.
 */

/** Analysis format, stored as `version`. */
export const ANALYSIS_VERSION = 1;

/** The most passages kept per check, and their length. */
const MAX_HIGHLIGHTS = 10;
const MAX_HIGHLIGHT_LENGTH = 200;

/**
 * `good`, `ok` or `needs_improvement` for an overall score (0–100), as Yoast bands it.
 *
 * @param {number} score Score.
 * @return {string} Band.
 */
export function band( score ) {
	if ( score > 70 ) {
		return 'good';
	}
	if ( score > 40 ) {
		return 'ok';
	}
	return 'needs_improvement';
}

/**
 * A check's rating from its score.
 *
 * @param {number} score Assessment score.
 * @return {string|null} `problem`, `improve`, `good`, or null to leave it out.
 */
export function rating( score ) {
	if ( typeof score !== 'number' || score <= 0 ) {
		return null;
	}
	if ( score <= 4 ) {
		return 'problem';
	}
	if ( score <= 7 ) {
		return 'improve';
	}
	return 'good';
}

/**
 * Plain text from Yoast's feedback HTML.
 *
 * @param {string} html Feedback.
 * @return {string} Text.
 */
export function stripTags( html ) {
	return String( html || '' )
		.replace( /<[^>]*>/g, '' )
		.replace( /&nbsp;/g, ' ' )
		.replace( /&#8220;|&#8221;|&ldquo;|&rdquo;/g, '"' )
		.replace( /&#8217;|&rsquo;/g, '’' )
		.replace( /&quot;/g, '"' )
		.replace( /&lt;/g, '<' )
		.replace( /&gt;/g, '>' )
		.replace( /&amp;/g, '&' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * Split Yoast's "Check name: advice" into its parts.
 *
 * @param {string} text Plain feedback.
 * @return {{label: string, advice: string}} Parts.
 */
export function splitFeedback( text ) {
	const match = /^([^:.!?]{2,60}):\s+(.+)$/s.exec( text );
	return match
		? { label: match[ 1 ].trim(), advice: match[ 2 ].trim() }
		: { label: '', advice: text };
}

/**
 * One check.
 *
 * @param {Object} result `{id, score, text, marks}`.
 * @param {string} group  `seo` or `readability`.
 * @return {Object|null} `{id, group, rating, label, text, highlights}`.
 */
export function toCheck( result, group ) {
	const value = rating( result?.score );
	if ( ! value ) {
		return null;
	}
	const { label, advice } = splitFeedback( stripTags( result.text ) );
	const highlights = [];
	( Array.isArray( result.marks ) ? result.marks : [] ).forEach( ( mark ) => {
		const text = stripTags( mark ).slice( 0, MAX_HIGHLIGHT_LENGTH );
		if (
			text &&
			highlights.length < MAX_HIGHLIGHTS &&
			! highlights.includes( text )
		) {
			highlights.push( text );
		}
	} );
	return {
		id: String( result.id || '' ),
		group,
		rating: value,
		label,
		text: advice,
		highlights,
	};
}

const ORDER = { problem: 0, improve: 1, good: 2 };

/**
 * The checks of a group, problems first.
 *
 * @param {Array}  results Raw results.
 * @param {string} group   Group.
 * @return {Array} Checks.
 */
export function toChecks( results, group ) {
	return ( Array.isArray( results ) ? results : [] )
		.map( ( result ) => toCheck( result, group ) )
		.filter( Boolean )
		.sort( ( a, b ) => ORDER[ a.rating ] - ORDER[ b.rating ] );
}

/**
 * What is saved with the content and shown in the panel.
 *
 * @param {Object}  raw             The worker's answer.
 * @param {Object}  raw.seo         `{score, results}` or null (no keyphrase).
 * @param {Object}  raw.readability `{score, results}`.
 * @param {string}  raw.language    Language used (`_default` when unsupported).
 * @param {boolean} raw.supported   Whether the language is supported.
 * @param {string}  hash            Input hash (paper.js).
 * @param {string}  keyphrase       Focus keyphrase.
 * @return {Object} Analysis.
 */
export function toAnalysis( raw, hash, keyphrase ) {
	const seo = raw?.seo || null;
	const readability = raw?.readability || null;
	const seoChecks = seo ? toChecks( seo.results, 'seo' ) : [];
	const readChecks = readability
		? toChecks( readability.results, 'readability' )
		: [];
	const seoScore = seo ? Math.round( Number( seo.score ) || 0 ) : null;
	const readScore = readability
		? Math.round( Number( readability.score ) || 0 )
		: null;
	return {
		version: ANALYSIS_VERSION,
		seo_score: seoScore === null ? null : band( seoScore ),
		readability_score:
			readScore === null || readChecks.length === 0
				? null
				: band( readScore ),
		seo_score_value: seoScore,
		readability_score_value: readScore,
		keyphrase: String( keyphrase || '' ),
		language: String( raw?.language || '_default' ),
		supported: Boolean( raw?.supported ),
		checks: [ ...seoChecks, ...readChecks ],
		analysed_hash: String( hash || '' ),
	};
}

/**
 * Whether two analyses say the same (to skip saving an unchanged result).
 *
 * @param {Object|null} a Analysis.
 * @param {Object|null} b Analysis.
 * @return {boolean} Same.
 */
export function sameAnalysis( a, b ) {
	if ( ! a || ! b ) {
		return a === b;
	}
	const key = ( value ) =>
		JSON.stringify( [
			value.seo_score,
			value.readability_score,
			value.seo_score_value,
			value.readability_score_value,
			value.keyphrase,
			value.language,
			( value.checks || [] ).map( ( check ) => [
				check.id,
				check.rating,
				check.text,
				check.highlights,
			] ),
		] );
	return key( a ) === key( b );
}

/**
 * Counts by rating: `{problem, improve, good}`.
 *
 * @param {Array} checks Checks.
 * @return {{problem: number, improve: number, good: number}} Counts.
 */
export function countRatings( checks ) {
	const counts = { problem: 0, improve: 0, good: 0 };
	( checks || [] ).forEach( ( check ) => {
		if ( counts[ check.rating ] !== undefined ) {
			counts[ check.rating ]++;
		}
	} );
	return counts;
}
