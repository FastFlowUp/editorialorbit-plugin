/**
 * Runs the SEO and readability analysis while someone writes (EO-WF-033, M3-T37): 1.5 s
 * after the last change to the text, title, search title, search description, web address
 * or focus keyphrase. The previous result stays while a new one runs (SCR-WF-13 Loading).
 *
 *   const seo = useSeoAnalysis( { doc, title, seo, locale, onResult } );
 *   seo.status   // 'idle' | 'running' | 'ready' | 'error'
 *   seo.analysis // toAnalysis() shape, or null
 *   seo.retry()
 *
 * `onResult( analysis )` is called only when the result differs from the last one, so the
 * Write tab saves it with the text without extra saves.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { buildPaper } from './paper';
import { createAnalyzer } from './analyzer';
import { sameAnalysis, toAnalysis } from './results';

export const DEBOUNCE_MS = 1500;

let shared = null;

/**
 * One analyzer for the page.
 *
 * @return {Object} Analyzer.
 */
function analyzer() {
	if ( ! shared ) {
		shared = createAnalyzer();
	}
	return shared;
}

/**
 * Use another analyzer (tests).
 *
 * @param {Object|null} value Analyzer.
 */
export function setAnalyzer( value ) {
	shared = value;
}

/**
 * @param {Object}   input
 * @param {Object}   input.doc        Editor doc.
 * @param {string}   input.title      Task title.
 * @param {Object}   input.seo        SEO fields.
 * @param {string}   input.locale     Locale.
 * @param {Object}   [input.initial]  Analysis saved with the content.
 * @param {boolean}  [input.enabled]  False pauses the analysis.
 * @param {Function} [input.onResult] Called with a changed analysis.
 * @return {{status: string, analysis: Object|null, retry: Function}} State.
 */
export function useSeoAnalysis( {
	doc,
	title,
	seo,
	locale,
	initial = null,
	enabled = true,
	onResult,
} ) {
	const [ state, setState ] = useState( {
		status: initial ? 'ready' : 'idle',
		analysis: initial && initial.checks ? initial : null,
	} );
	const last = useRef( state.analysis );
	const onResultRef = useRef( onResult );
	onResultRef.current = onResult;
	const [ attempt, setAttempt ] = useState( 0 );

	const keyphrase = seo?.focus_keyword || '';
	const input = JSON.stringify( [
		title,
		seo?.title || '',
		seo?.description || '',
		seo?.slug || '',
		keyphrase,
		locale,
	] );

	useEffect( () => {
		if ( ! enabled || ! doc ) {
			return undefined;
		}
		let cancelled = false;
		const timer = setTimeout( async () => {
			const paper = buildPaper( { doc, title, seo, locale } );
			if ( last.current?.analysed_hash === paper.hash ) {
				return;
			}
			setState( ( current ) => ( { ...current, status: 'running' } ) );
			try {
				const raw = await analyzer().analyse( paper );
				if ( cancelled ) {
					return;
				}
				const analysis = toAnalysis(
					raw,
					paper.hash,
					paper.attributes.keyword
				);
				const changed = ! sameAnalysis( analysis, last.current );
				last.current = analysis;
				setState( { status: 'ready', analysis } );
				if ( changed ) {
					onResultRef.current?.( analysis );
				}
			} catch ( error ) {
				if ( ! cancelled ) {
					setState( ( current ) => ( {
						...current,
						status: 'error',
					} ) );
				}
			}
		}, DEBOUNCE_MS );
		return () => {
			cancelled = true;
			clearTimeout( timer );
		};
		// `input` stands for title, seo and locale.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ doc, input, enabled, attempt ] );

	const retry = useCallback( () => {
		last.current = last.current
			? { ...last.current, analysed_hash: '' }
			: null;
		setAttempt( ( value ) => value + 1 );
	}, [] );

	return { ...state, retry };
}
