/**
 * The `yoastseo` analysis Web Worker (EO-WF-033, M3-T37; GPL-3.0 yoastseo, pinned, R47a).
 *
 * Built by its own webpack config (no WordPress externals: a worker has no `window.wp`) into
 * build/seo-analysis.worker.js; each language's Researcher is a chunk of its own, loaded the
 * first time a post in that language is analysed. Nothing here makes a network request
 * except loading those chunks from the plugin's build folder.
 *
 * Message in:  `{ id, paper: { text, attributes }, language }`
 * Message out: `{ id, result: { seo: {score, results}|null, readability: {score, results},
 *               language, supported } }` or `{ id, error }`.
 * A result is `{ id, score, text, marks: [string] }`.
 */
/* eslint-env worker */
/* global OffscreenCanvas */
import './core-lodash'; // First: the rest needs WordPress's lodash.
import Paper from 'yoastseo/build/values/Paper';
import SeoAssessor from 'yoastseo/build/scoring/assessors/seoAssessor';
import ContentAssessor from 'yoastseo/build/scoring/assessors/contentAssessor';
import { languageFor } from './languages';

// Started from a same-origin stand-in (analyzer.js), the worker's own address is a blob:
// URL, so it is told where its language chunks are.
/* eslint-disable camelcase, no-undef -- webpack's own global. */
if (
	typeof self !== 'undefined' &&
	typeof self.eorbSeoAnalysisBase === 'string'
) {
	__webpack_public_path__ = self.eorbSeoAnalysisBase;
}
/* eslint-enable camelcase, no-undef */

const researchers = new Map();

/**
 * The Researcher class of a language (a lazy chunk).
 *
 * @param {string} language yoastseo language code or `_default`.
 * @return {Promise<Function>} The class.
 */
async function researcherClass( language ) {
	if ( ! researchers.has( language ) ) {
		researchers.set(
			language,
			import(
				/* webpackChunkName: "seo-analysis-lang-[request]" */
				`yoastseo/build/languageProcessing/languages/${ language }/Researcher.js`
			).then( ( module ) => module.default || module )
		);
	}
	return researchers.get( language );
}

/**
 * Pixel width of the search title as Google shows it (20px Arial), when the worker can
 * measure text; 0 skips the title-width check.
 *
 * @param {string} title Title.
 * @return {number} Width.
 */
function titleWidth( title ) {
	try {
		if ( typeof OffscreenCanvas === 'undefined' || ! title ) {
			return 0;
		}
		const context = new OffscreenCanvas( 1, 1 ).getContext( '2d' );
		context.font = '20px arial';
		return Math.round( context.measureText( title ).width );
	} catch ( error ) {
		return 0;
	}
}

/**
 * The passages a result marks, as text.
 *
 * @param {Object} result AssessmentResult.
 * @param {string} text   The paper's HTML.
 * @return {string[]} Passages.
 */
function marksOf( result, text ) {
	const marks = Array.isArray( result.marks ) ? result.marks : [];
	return marks
		.map( ( mark ) => {
			const original =
				typeof mark?.getOriginal === 'function'
					? mark.getOriginal()
					: '';
			if ( original ) {
				return String( original );
			}
			const start =
				typeof mark?.getPositionStart === 'function'
					? mark.getPositionStart()
					: undefined;
			const end =
				typeof mark?.getPositionEnd === 'function'
					? mark.getPositionEnd()
					: undefined;
			return typeof start === 'number' && typeof end === 'number'
				? text.slice( start, end )
				: '';
		} )
		.filter( Boolean );
}

/**
 * Run one assessor.
 *
 * @param {Object} assessor Assessor.
 * @param {Object} paper    Paper.
 * @param {string} text     HTML.
 * @return {{score: number, results: Array}} Score and results.
 */
function run( assessor, paper, text ) {
	assessor.assess( paper );
	return {
		score: assessor.calculateOverallScore(),
		results: assessor.getValidResults().map( ( result ) => ( {
			id: result.getIdentifier(),
			score: result.getScore(),
			text: result.getText(),
			marks: marksOf( result, text ),
		} ) ),
	};
}

/**
 * Analyse a paper.
 *
 * @param {Object} input `{ text, attributes }`.
 * @return {Promise<Object>} Raw result.
 */
export async function analyse( input ) {
	const attributes = { ...( input?.attributes || {} ) };
	const text = String( input?.text || '' );
	const { language, supported } = languageFor( attributes.locale );
	const Researcher = await researcherClass( language );
	attributes.titleWidth = titleWidth( attributes.title );

	const readPaper = new Paper( text, attributes );
	const readability = run(
		new ContentAssessor( new Researcher( readPaper ) ),
		readPaper,
		text
	);

	let seo = null;
	if ( attributes.keyword ) {
		const seoPaper = new Paper( text, attributes );
		seo = run(
			new SeoAssessor( new Researcher( seoPaper ) ),
			seoPaper,
			text
		);
	}

	return { seo, readability, language, supported };
}

if (
	typeof self !== 'undefined' &&
	typeof self.addEventListener === 'function'
) {
	self.addEventListener( 'message', async ( event ) => {
		const { id, paper } = event.data || {};
		try {
			self.postMessage( { id, result: await analyse( paper ) } );
		} catch ( error ) {
			self.postMessage( {
				id,
				error: String( error?.message || error || 'Analysis failed' ),
			} );
		}
	} );
}
